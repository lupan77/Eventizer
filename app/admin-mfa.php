<?php
declare(strict_types=1);
defined('AMV') || exit;

const ADMIN_MFA_LIFETIME=600;

function adminMfaBase32(string $bytes): string {
 $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
 $output='';$buffer=0;$bits=0;
 foreach(str_split($bytes) as $byte){
  $buffer=($buffer<<8)|ord($byte);
  $bits+=8;
  while($bits>=5){
   $bits-=5;
   $output.=$alphabet[($buffer>>$bits)&31];
  }
  $buffer&=(1<<$bits)-1;
 }
 if($bits)$output.=$alphabet[$buffer<<(5-$bits)];
 return $output;
}

function adminMfaTotp(string $secret,int $counter): string {
 $digest=hash_hmac('sha1',pack('J',$counter),$secret,true);
 $offset=ord($digest[19])&15;
 $number=unpack('N',substr($digest,$offset,4))[1]&0x7fffffff;
 return sprintf('%06d',$number%1000000);
}

function adminMfaCounter(string $secret,string $code,int $now,int $last=-1): ?int {
 if(!preg_match('/\A[0-9]{6}\z/',$code))return null;
 $current=intdiv($now,30);
 foreach([$current,$current-1,$current+1] as $counter){
  if($counter>$last&&hash_equals(adminMfaTotp($secret,$counter),$code))return $counter;
 }
 return null;
}

function adminMfaKey(): string {
 global $cfg;
 if(!extension_loaded('openssl'))throw new DomainException('Abilita OpenSSL in PHP per la verifica in due passaggi.');
 if(!is_string($cfg['secret']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$cfg['secret']))
  throw new RuntimeException('Invalid portal secret for admin MFA.');
 return hash_hmac('sha256','eventizer/admin-mfa/v1',$cfg['secret'],true);
}

function sealAdminMfaSecret(int $uid,string $secret): string {
 $key=adminMfaKey();
 $nonce=random_bytes(12);
 $cipher=openssl_encrypt($secret,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,(string)$uid);
 if($cipher===false)throw new RuntimeException('Cannot encrypt admin MFA secret.');
 return base64_encode($nonce.$tag.$cipher);
}

function openAdminMfaSecret(int $uid,string $secret): string {
 $key=adminMfaKey();
 $data=base64_decode($secret,true);
 if($data===false||strlen($data)!==48)throw new RuntimeException('Invalid encrypted admin MFA secret.');
 $plain=openssl_decrypt(substr($data,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,
  substr($data,0,12),substr($data,12,16),(string)$uid);
 if($plain===false)throw new RuntimeException('Cannot decrypt admin MFA secret.');
 return $plain;
}

function adminMfaToken(int $bytes): string {
 return strtoupper(implode('-',str_split(bin2hex(random_bytes($bytes)),4)));
}

function adminMfaTokenHash(string $code): string {
 return hash('sha256',strtolower(str_replace(['-',' '],'',$code)));
}

function adminMfaAudit(int $uid,string $action): void {
 query('INSERT INTO audit(user_id,action) VALUES(?,?)',[$uid,$action]);
}

function adminMfaState(int $uid): ?array {
 return one('SELECT secret,last_counter,recovery_hashes,reset_hash,reset_expires>clock_timestamp() AS reset_valid
  FROM admin_mfa WHERE user_id=?',[$uid]);
}

function verifyAdminMfa(int $uid,int $version,string $code,?string $newSecret,string $resetCode,bool $existingOnly=false): ?array {
 if($existingOnly&&$newSecret!==null)throw new LogicException('La riconciliazione richiede un fattore già configurato.');
 return atomic(function()use($uid,$version,$code,$newSecret,$resetCode,$existingOnly){
  // Serialize enrollment, code consumption and CLI reset on the same account row.
  $user=one('SELECT id,admin FROM users WHERE id=? AND version=? AND active AND NOT test_only FOR UPDATE',[$uid,$version]);
  if(!$user||(!$existingOnly&&!staffRequiresMfa($user)))
   return null;
  $state=adminMfaState($uid);
  if($newSecret!==null){
   if($state&&($state['secret']!==null||!flag($state['reset_valid'])||
    !hash_equals($state['reset_hash'],adminMfaTokenHash($resetCode))))return null;
   $counter=adminMfaCounter($newSecret,$code,time());
   if($counter===null)return null;
   $codes=[];
   for($i=0;$i<8;$i++)$codes[]=adminMfaToken(12);
   query('INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes) VALUES(?,?,?,CAST(? AS jsonb))
    ON CONFLICT(user_id) DO UPDATE SET secret=excluded.secret,last_counter=excluded.last_counter,
     recovery_hashes=excluded.recovery_hashes,reset_hash=NULL,reset_expires=NULL',
    [$uid,sealAdminMfaSecret($uid,$newSecret),$counter,json_encode(array_map('adminMfaTokenHash',$codes),JSON_THROW_ON_ERROR)]);
   adminMfaAudit($uid,'verifica in due passaggi configurata');
   return $codes;
  }
  if(($state['secret']??null)===null)return null;
  if(preg_match('/\A[0-9]{6}\z/',$code)){
   $counter=adminMfaCounter(openAdminMfaSecret($uid,$state['secret']),$code,time(),(int)$state['last_counter']);
   if($counter===null)return null;
   query('UPDATE admin_mfa SET last_counter=? WHERE user_id=?',[$counter,$uid]);
  }else{
   $hashes=json_decode($state['recovery_hashes'],true,flags:JSON_THROW_ON_ERROR);
   $hash=adminMfaTokenHash($code);
   $index=array_search($hash,$hashes,true);
   if($index===false)return null;
   unset($hashes[$index]);
   query('UPDATE admin_mfa SET recovery_hashes=CAST(? AS jsonb) WHERE user_id=?',
    [json_encode(array_values($hashes),JSON_THROW_ON_ERROR),$uid]);
   adminMfaAudit($uid,'accesso con un codice di recupero');
  }
  return [];
 });
}

function resetAdminMfa(string $address): string {
 return atomic(function()use($address){
  query('SELECT pg_advisory_xact_lock(68170425)');
  $matches=staffAccounts($address);
  if(count($matches)!==1||!staffRequiresMfa($matches[0]))
   throw new DomainException('L’indirizzo deve identificare un solo amministratore o Organizer attivo.');
  $uid=(int)$matches[0]['id'];
  query('SELECT id FROM users WHERE id=? FOR UPDATE',[$uid]);
  $code=adminMfaToken(16);
  query("INSERT INTO admin_mfa(user_id,reset_hash,reset_expires) VALUES(?,?,clock_timestamp()+interval '15 minutes')
   ON CONFLICT(user_id) DO UPDATE SET secret=NULL,last_counter=NULL,recovery_hashes='[]',
    reset_hash=excluded.reset_hash,reset_expires=excluded.reset_expires",[$uid,adminMfaTokenHash($code)]);
  query('UPDATE users SET version=version+1 WHERE id=?',[$uid]);
  query('DELETE FROM operator_tokens WHERE user_id=?',[$uid]);
  query('DELETE FROM login_limits WHERE key=?',[hash('sha256','admin-mfa-account|'.$uid)]);
  adminMfaAudit($uid,'verifica in due passaggi reimpostata da CLI');
  return $code;
 });
}

function beginAdminMfa(array $user,array $context): never {
 revokeOperatorToken();
 clearStaffSession();
 clearParticipantSession();
 if(!session_regenerate_id(true))throw new RuntimeException('Cannot regenerate session ID.');
 $_SESSION['admin_mfa_pending']=['id'=>(int)$user['id'],'version'=>(int)$user['version'],
  'expires'=>time()+ADMIN_MFA_LIFETIME,'context'=>$context];
 amvRedirect('admin-mfa');
}

function finishAdminMfa(array $user,array $context): never {
 if($context['route']==='oidc-staff'){
  $binding=$context['binding']??null;
  if(!staffHasOperationalRole($user)||!staffOidcBindingValid((int)$user['id'],$binding))
   error(403,'Collegamento non più disponibile. Accedi di nuovo.');
  $account=one('SELECT * FROM portal_accounts WHERE id=? AND password_version=? AND NOT test_only',
   [(int)$binding['account_id'],(int)$binding['account_version']]);
  if(!$account)error(403,'Profilo non più disponibile. Accedi di nuovo.');
  signIn($user,['staff_oidc'=>$binding]);
  setParticipantSession($account,['id'=>(int)$user['id'],'version'=>(int)$user['version']]);
  $return=$context['return'];
  continueParticipantSignIn((int)$return['event_id'],$return['route'],$return['invite'],$return['room']);
 }
 if($context['route']==='oidc-link-reauth'){
  if(!staffRequiresMfa($user))error(403,'Abilitazione non più disponibile.');
  signIn($user,['admin_mfa_verified'=>true]);
  $_SESSION['staff_oidc_link']=['user_id'=>(int)$user['id'],'version'=>(int)$user['version'],
   'reference'=>bin2hex(random_bytes(24)),'expires'=>time()+ADMIN_MFA_LIFETIME];
  amvRedirect('participant-oidc-staff-link');
 }
 $return=$context['after_setup']??null;
 if($return!==null&&staffLoginAllowed($user,$return))$context=$return;
 elseif(!staffLoginAllowed($user,$context))error(403,'Accesso non più abilitato.');
 if($context['route']==='participant-staff'){
  signInPortalOperator($user,true);
  revokeOperatorToken();
  continueParticipantSignIn($context['event'],$context['destination'],$context['invite'],$context['room']??null);
 }
 finishStaffLogin($user,$context,true);
}

function adminMfaRecoveryPage(array $codes=[]): void {
 $list=$codes?'<p>Salva questi codici in un luogo sicuro: saranno mostrati soltanto ora. Ciascuno funziona una sola volta.</p>'.
  '<ul>'.implode('',array_map(static fn(string $code)=>'<li><code>'.h($code).'</code></li>',$codes)).'</ul>':'';
 page('Verifica configurata',heading('Verifica configurata').'<section class="surface setup">'.$list.
  post('admin-mfa').button('Continua').'</form></section>');
}

function adminMfaPage(bool $isPost): void {
 $pending=$_SESSION['admin_mfa_pending']??null;
 if(is_array($pending)&&($pending['context']['route']??null)==='oidc-staff'&&
  ($pending['expires']??0)>time()&&
  ($federated=activeStaff((int)$pending['id'],(int)$pending['version']))&&
  staffHasOperationalRole($federated)&&
  staffOidcBindingValid((int)$pending['id'],$pending['context']['binding']??null))
  finishAdminMfa($federated+['version'=>(int)$pending['version']],$pending['context']);
 if(!$pending||$pending['expires']<=time()||
  !($user=activeStaff($pending['id'],$pending['version']))||!staffRequiresMfa($user)||
  (($pending['context']['route']??null)==='oidc-staff'&&
   !staffOidcBindingValid((int)$pending['id'],$pending['context']['binding']??null))){
  $context=$pending['context']??['route'=>'admin-login'];
  if(in_array($context['route']??'',['oidc-staff','oidc-link-reauth'],true))
   $context=['route'=>'participant-staff'];
  unset($_SESSION['admin_mfa_pending']);
  amvRedirect(...staffLoginReturn($context));
 }
 $uid=$pending['id'];
 if(!empty($pending['confirmed'])){
  if($isPost)finishAdminMfa($user+['version'=>$pending['version']],$pending['context']);
  adminMfaRecoveryPage();
  return;
 }
 $state=adminMfaState($uid);
 $enrolling=($state['secret']??null)===null;
 $reset=$enrolling&&$state!==null;
 if($reset&&!flag($state['reset_valid']))
  error(403,'Il codice di riattivazione è scaduto. Richiedine uno nuovo a chi gestisce il server.');
 $secret=$enrolling?($_SESSION['admin_mfa_pending']['secret']??=random_bytes(20)):null;
 $message='';
 if($isPost){
  if(!rateAttempt('admin-mfa-account',(string)$uid,8)||
   !rateAttempt('admin-mfa-ip',$_SERVER['REMOTE_ADDR']??'',60))
   error(429,'Troppi tentativi. Riprova tra dieci minuti.');
  $codes=verifyAdminMfa($uid,$pending['version'],field('code',64),$secret,$reset?field('reset_code',64):'');
  if($codes!==null){
   if(!$enrolling)finishAdminMfa($user+['version'=>$pending['version']],$pending['context']);
   unset($_SESSION['admin_mfa_pending']['secret']);
   $_SESSION['admin_mfa_pending']['confirmed']=true;
   $_SESSION['admin_mfa_pending']['expires']=time()+ADMIN_MFA_LIFETIME;
   adminMfaRecoveryPage($codes);
   return;
  }
  http_response_code(403);
  $message='<p class=alert role=alert>Codice non valido, scaduto o già utilizzato.</p>';
 }
 $title=$enrolling?'Configura la verifica in due passaggi':'Verifica in due passaggi';
 $setup='';
 if($secret!==null){
  $key=adminMfaBase32($secret);
  $issuer=rawurlencode(PRODUCT_NAME);
  $uri='otpauth://totp/'.$issuer.':'.rawurlencode($user['email']).'?secret='.$key.'&issuer='.$issuer;
  $setup='<p>In Microsoft Authenticator scegli <strong>Altro account</strong> e scansiona il QR, oppure inserisci la chiave manualmente.</p>'.
   '<p><img width="220" height="220" alt="QR di configurazione" src="data:image/png;base64,'.base64_encode(qrPng($uri)).'"></p>'.
   '<p>Chiave: <code>'.h($key).'</code></p>';
 }
 page($title,heading($title).'<section class="surface setup">'.$message.$setup.post('admin-mfa').
  ($reset?in('Codice di riattivazione','reset_code','','password',true,'autocomplete=off maxlength=64'):'').
  in($enrolling?'Codice di sei cifre':'Codice dell’app o codice di recupero','code','','text',true,
   'autocomplete=one-time-code maxlength=64'.($enrolling?' inputmode=numeric':'')).
  button($enrolling?'Attiva la verifica':'Verifica').'</form></section>');
}
