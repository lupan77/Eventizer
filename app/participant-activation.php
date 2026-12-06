<?php
declare(strict_types=1);
defined('AMV') || exit;

function requestParticipantActivation(string $address,array $profile): never {
 query('INSERT INTO participant_applications(email,first_name,last_name,company,job,linkedin)
  VALUES(?,?,?,?,?,?) ON CONFLICT(email) DO NOTHING',
  [$address,$profile['first_name'],$profile['last_name'],$profile['company'],$profile['job'],$profile['linkedin']]);
 flash('Richiesta registrata. Dopo la verifica dell’identità, l’amministratore ti consegnerà il codice di attivazione in privato.');
 amvRedirect('participant-activate');
}

function verifiedParticipantAccount(string $address,array $details): array {
 query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
 $account=portalAccount($address,false);
 if(!$account&&($legacy=portalAccount($address,true))){
  $account=one('UPDATE portal_accounts SET test_only=false,announcements=false WHERE id=? RETURNING email',[$legacy['id']]);
 }
 saveParticipantProfile($account['email']??$address,false,$details);
 return portalAccount($address,false)??throw new DomainException('Impossibile salvare il profilo.');
}

function manageParticipantApplications(bool $isPost): string {
 if($isPost){
  $action=field('action');
  if(!in_array($action,['approve','reject'],true))error(405,'Operazione non disponibile.');
  $address=email();
  if($action==='approve'&&!isset($_POST['verified']))throw new DomainException('Conferma di aver verificato l’identità al di fuori del portale.');
  $code=$action==='approve'?bin2hex(random_bytes(16)):'';
  atomic(function()use($action,$address,$code){
   if($action==='approve'){
    $changed=query("UPDATE participant_applications SET activation_hash=?,activation_until=clock_timestamp()+interval '24 hours' WHERE email=?",
     [hash('sha256',$code),$address]);
   }else $changed=query('DELETE FROM participant_applications WHERE email=?',[$address]);
   if($changed->rowCount()!==1)throw new DomainException('Richiesta non più disponibile.');
   audit($action==='approve'?'verifica manuale account partecipante':'richiesta account respinta');
  });
  flash($action==='approve'?'Codice valido per 24 ore, da comunicare esclusivamente alla persona verificata: '.$code:'Richiesta rimossa.');
  amvRedirect('admin-users');
 }
 $applications=rows('SELECT email,first_name,last_name,requested_at,activation_until FROM participant_applications ORDER BY requested_at LIMIT 100');
 if(!$applications)return '';
 $body='<section class=surface><h2>Richieste di attivazione</h2><p>Verifica di persona o tramite un canale fidato che il richiedente controlli l’indirizzo indicato. Non inviare il codice a un recapito non verificato.</p><ul class=list>';
 foreach($applications as $row){
  $body.='<li><div><strong>'.h($row['first_name'].' '.$row['last_name']).'</strong><small>'.h($row['email']).' · '.
   h(formatEventTime($row['requested_at'])).'</small>'.($row['activation_until']?
   '<small>Scadenza codice: '.h(formatEventTime($row['activation_until'])).'</small>':'').'</div><div class=row>'.
   post('admin-users').'<input type=hidden name=email value="'.h($row['email']).'">'.
   check('Identità e indirizzo verificati','verified').
   '<button name=action value=approve>'.($row['activation_until']?'Nuovo codice':'Approva').'</button></form>'.
   post('admin-users').'<input type=hidden name=email value="'.h($row['email']).'">'.
   '<button class=secondary name=action value=reject>Rifiuta</button></form></div></li>';
 }
 return $body.'</ul></section>';
}

function participantActivate(bool $isPost): void {
 if($isPost){
  $address=email();
  if(!rateAttempt('participant-ip',$_SERVER['REMOTE_ADDR']??'',120)||!rateAttempt('participant-address',$address,8))
   error(429,'Troppi tentativi. Riprova tra dieci minuti.');
  $code=field('code',32);
  if(!preg_match('/\A[0-9a-f]{32}\z/',$code))throw new DomainException('Codice di attivazione non valido o scaduto.');
  $hash=makePassword('password');
  atomic(function()use($address,$code,$hash){
   $application=one('SELECT * FROM participant_applications WHERE email=? AND activation_until>clock_timestamp() FOR UPDATE',[$address]);
   if(!$application||!hash_equals($application['activation_hash'],hash('sha256',$code)))
    throw new DomainException('Codice di attivazione non valido o scaduto.');
   if(one('SELECT 1 FROM users WHERE identity_email=? AND NOT test_only',[$address]))
    throw new DomainException('Questo indirizzo usa le credenziali dell’account operativo.');
   $account=verifiedParticipantAccount($address,$application);
   if(query('UPDATE portal_accounts SET password_hash=? WHERE id=? AND password_hash IS NULL',[$hash,$account['id']])->rowCount()!==1)
    throw new DomainException('L’account è già attivo. Usa la tua password per accedere.');
   query('DELETE FROM participant_applications WHERE email=?',[$address]);
  });
  flash('Account attivato. Ora puoi accedere con la tua password.');
  amvRedirect('participant-login');
 }
 page('Attiva account',heading('Attiva account').'<section class="surface setup"><p>Inserisci il codice ricevuto in privato dall’amministratore e scegli una password.</p>'.
  post('participant-activate').in('Email','email','','email',true,'autocomplete=username').
  in('Codice di attivazione','code','','text',true,'maxlength=32 autocomplete=one-time-code').
  in('Password, almeno 8 caratteri','password','','password',true,'autocomplete=new-password').
  button('Attiva account').'</form></section>');
}
