<?php
declare(strict_types=1);
defined('AMV') || exit;

function passwordResetLink(): string {
 return '<p>'.a('participant-password-reset','Password dimenticata?').'</p>';
}

function resettablePassword(string $address): ?array {
 $operators=rows('SELECT id,version,admin FROM users WHERE identity_email=? AND active AND NOT test_only LIMIT 2',[$address]);
 if($operators){
  if(count($operators)!==1||flag($operators[0]['admin']))return null;
  return ['type'=>'operator','id'=>(int)$operators[0]['id'],'version'=>(int)$operators[0]['version']];
 }
 $account=portalAccount($address,false);
 return empty($account['password_hash'])?null:
  ['type'=>'participant','id'=>(int)$account['id'],'version'=>(int)$account['password_version']];
}

function createPasswordResetChallenge(array $settings,string $address): array {
 $challenge=emailCodeChallenge('reset',$address);
 $challenge['account']=resettablePassword($address);
 if($challenge['account']!==null)
  $challenge['outbox_id']=queueEmailCode($settings,$challenge,'Reimposta la password di '.PRODUCT_NAME,'Il tuo codice per reimpostare la password');
 unset($challenge['code']);
 return $challenge;
}

function requestPasswordReset(bool $isPost): void {
 $settings=participantMailSettings();
 if(mailMode($settings)!=='graph'){
  if($isPost)http_response_code(503);
  page('Password dimenticata',heading('Password dimenticata').'<section class="surface setup">'.
   '<p>Il recupero via email non è disponibile. Contatta chi gestisce il portale.</p>'.
   a('participant-login','Torna all’accesso').'</section>');
  return;
 }
 if($isPost){
  $address=email();
  if(!rateAttempt('reset-request-ip',$_SERVER['REMOTE_ADDR']??'',30)||!rateAttempt('reset-request-address',$address,3))
   error(429,'Troppi tentativi. Riprova tra dieci minuti.');
  $_SESSION['password_reset']=createPasswordResetChallenge($settings,$address);
  unset($_SESSION['participant_password'],$_SESSION['participant_challenge']);
  amvRedirect('participant-password-code');
 }
 page('Password dimenticata',heading('Password dimenticata').'<section class="surface setup">'.
  '<p>Inserisci l’indirizzo che usi per accedere. Il recupero via email non è disponibile per gli amministratori della piattaforma.</p>'.
  post('participant-password-reset').in('Email','email','','email',true,'autocomplete=username').
  button('Invia codice').'</form><p>'.a('participant-login','Torna all’accesso').'</p></section>');
}

function updatePasswordFromCode(array $challenge,string $hash): bool {
 return atomic(function()use($challenge,$hash){
  $address=$challenge['email'];
  $account=$challenge['account'];
  query('SELECT pg_advisory_xact_lock(68170425)');
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
  if(!emailCodeCurrent($challenge)||resettablePassword($address)!==$account)return false;
  if($account['type']==='operator')
   $updated=query('UPDATE users SET password_hash=?,version=version+1
    WHERE id=? AND version=? AND identity_email=? AND active AND NOT admin AND NOT test_only',
    [$hash,$account['id'],$account['version'],$address]);
  else
   $updated=query('UPDATE portal_accounts SET password_hash=?,password_version=password_version+1
    WHERE id=? AND password_version=? AND identity_email=? AND password_hash IS NOT NULL AND NOT test_only',
    [$hash,$account['id'],$account['version'],$address]);
  return $updated->rowCount()===1;
 });
}

function finishPasswordReset(bool $isPost): void {
 $challenge=$_SESSION['password_reset']??null;
 if(mailMode(participantMailSettings())!=='graph'||!$challenge||!emailCodeAvailable($challenge)){
  unset($_SESSION['password_reset']);
  flash('Codice scaduto o tentativi esauriti. Richiedi un nuovo codice.');
  amvRedirect('participant-password-reset');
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
    flash('Password aggiornata. Accedi con la nuova password.');
    amvRedirect('participant-login');
   }
  }
 }
 page('Reimposta la password',heading('Reimposta la password').'<section class="surface setup">'.
  ($message!==''?'<p class=alert role=alert>'.h($message).'</p>':'').
  '<p>Se l’account può usare il recupero via email, riceverai un codice valido per '.EMAIL_CODE_MINUTES.' minuti.</p>'.
  post('participant-password-code').emailCodeInput().newPasswordInput().
  button('Reimposta password').'</form><p>'.a('participant-password-reset','Richiedi un nuovo codice').'</p></section>');
}
