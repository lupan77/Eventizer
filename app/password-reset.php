<?php
declare(strict_types=1);
defined('AMV') || exit;

function passwordResetLink(): string {
 return '<p>'.a('participant-password-reset','Password dimenticata?').'</p>';
}

function operatingPasswordPending(string $address): bool {
 return resettablePassword($address,true)!==null;
}

function startOperatingPasswordSetup(string $address): never {
 unset($_SESSION['participant_password'],$_SESSION['participant_challenge'],$_SESSION['password_reset']);
 $_SESSION['participant_prefill']['participant-operating-password']=$address;
 amvRedirect('participant-operating-password');
}

function resettablePassword(string $address,bool $setup=false): ?array {
 $operators=rows('SELECT id,version,admin,password_hash IS NULL AS pending FROM users
  WHERE identity_email=? AND active AND NOT test_only LIMIT 2',[$address]);
 if($operators){
  if(count($operators)!==1||flag($operators[0]['pending'])!==$setup||(!$setup&&flag($operators[0]['admin'])))return null;
  return ['type'=>'operator','id'=>(int)$operators[0]['id'],'version'=>(int)$operators[0]['version']];
 }
 if($setup)return null;
 $account=portalAccount($address,false);
 return empty($account['password_hash'])?null:
  ['type'=>'participant','id'=>(int)$account['id'],'version'=>(int)$account['password_version']];
}

function createPasswordResetChallenge(array $settings,string $address,bool $setup=false): array {
 $challenge=emailCodeChallenge($setup?'operator-setup':'reset',$address);
 $challenge['account']=resettablePassword($address,$setup);
 if($challenge['account']!==null)
  $challenge['outbox_id']=queueEmailCode($settings,$challenge,
   ($setup?'Imposta la password operativa di ':'Reimposta la password di ').PRODUCT_NAME,
   $setup?'Il tuo codice per impostare la prima password operativa':'Il tuo codice per reimpostare la password');
 unset($challenge['code']);
 return $challenge;
}

function requestPasswordReset(bool $isPost,bool $setup=false): void {
 $settings=participantMailSettings();
 $route=$setup?'participant-operating-password':'participant-password-reset';
 $title=$setup?'Imposta la password operativa':'Password dimenticata';
 $login=$setup?'login':'participant-login';
 if(mailMode($settings)!=='graph'){
  if($isPost)http_response_code(503);
  page($title,heading($title).'<section class="surface setup">'.
   '<p>La verifica via email non è disponibile. Contatta chi gestisce il portale.</p>'.
   a($login,'Torna all’accesso').'</section>');
  return;
 }
 if($isPost){
  $address=email();
  if(!rateAttempt('reset-request-ip',$_SERVER['REMOTE_ADDR']??'',30)||!rateAttempt('reset-request-address',$address,3))
   error(429,'Troppi tentativi. Riprova tra dieci minuti.');
  $_SESSION['password_reset']=createPasswordResetChallenge($settings,$address,$setup);
  unset($_SESSION['participant_password'],$_SESSION['participant_challenge']);
  amvRedirect($setup?'participant-operating-password-code':'participant-password-code');
 }
 page($title,heading($title).'<section class="surface setup"><p>'.
  ($setup?'Verifica il tuo indirizzo email per scegliere la prima password operativa.':
   'Inserisci l’indirizzo che usi per accedere. Il recupero via email non è disponibile per gli amministratori della piattaforma.').'</p>'.
  post($route).in('Email','email',$setup?($_SESSION['participant_prefill'][$route]??''):'','email',true,'autocomplete=username').
  button('Invia codice').'</form><p>'.a($login,'Torna all’accesso').'</p></section>');
}

function updatePasswordFromCode(array $challenge,string $hash): bool {
 return atomic(function()use($challenge,$hash){
  $address=$challenge['email'];
  $account=$challenge['account'];
  $setup=$challenge['purpose']==='operator-setup';
  query('SELECT pg_advisory_xact_lock(68170425)');
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
  if(!$account||!emailCodeCurrent($challenge)||resettablePassword($address,$setup)!==$account)return false;
  if($account['type']==='operator')
   $updated=query('UPDATE users SET password_hash=?,version=version+1
    WHERE id=? AND version=? AND identity_email=? AND active AND NOT test_only AND '.
    ($setup?'password_hash IS NULL':'password_hash IS NOT NULL AND NOT admin'),
    [$hash,$account['id'],$account['version'],$address]);
  else
   $updated=query('UPDATE portal_accounts SET password_hash=?,password_version=password_version+1
    WHERE id=? AND password_version=? AND identity_email=? AND password_hash IS NOT NULL AND NOT test_only',
    [$hash,$account['id'],$account['version'],$address]);
  return $updated->rowCount()===1;
 });
}

function finishPasswordReset(bool $isPost,bool $setup=false): void {
 $challenge=$_SESSION['password_reset']??null;
 $route=$setup?'participant-operating-password':'participant-password-reset';
 $codeRoute=$setup?'participant-operating-password-code':'participant-password-code';
 $title=$setup?'Imposta la password operativa':'Reimposta la password';
 if(mailMode(participantMailSettings())!=='graph'||!$challenge||
  $challenge['purpose']!==($setup?'operator-setup':'reset')||!emailCodeAvailable($challenge)){
  unset($_SESSION['password_reset']);
  flash('Codice scaduto o tentativi esauriti. Richiedi un nuovo codice.');
  amvRedirect($route);
 }
 $message='';
 if($isPost){
  $_SESSION['password_reset']['attempts']++;
  $message='Codice non valido o scaduto.';
  http_response_code(403);
  if(verifyEmailCode($challenge)&&isset($challenge['outbox_id'])){
   try{
    $hash=makePassword('password');
   }catch(DomainException $ex){
    $message=$ex->getMessage();
    http_response_code(400);
   }
   if(isset($hash)&&updatePasswordFromCode($challenge,$hash)){
    clearStaffSession();
    clearParticipantSession();
    session_regenerate_id(true);
    flash($setup?'Password operativa impostata. Accedi con la nuova password.':'Password aggiornata. Accedi con la nuova password.');
    amvRedirect($setup?'login':'participant-login');
   }
  }
 }
 page($title,heading($title).'<section class="surface setup">'.
  ($message!==''?'<p class=alert role=alert>'.h($message).'</p>':'').
  '<p>Se l’account può usare il recupero via email, riceverai un codice valido per '.EMAIL_CODE_MINUTES.' minuti.</p>'.
  post($codeRoute).emailCodeInput().newPasswordInput().
  button($setup?'Imposta password':'Reimposta password').'</form><p>'.a($route,'Richiedi un nuovo codice').'</p></section>');
}
