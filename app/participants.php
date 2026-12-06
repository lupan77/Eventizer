<?php
declare(strict_types=1);
defined('AMV') || exit;

function activeParticipant(): ?string {
 $identity=$_SESSION['participant']??null;
 if(!is_array($identity)||$identity['expires']<=time())return null;
 if(!empty($identity['test_mode'])||!empty($identity['test_event'])){
  $settings=participantMailSettings();
  if(mailMode($settings)!=='test'||empty($identity['test_account'])||
   ($settings['test_revision']??null)!==($identity['test_revision']??null))return null;
 }
 return $identity['email'];
}

function mailLoginEligible(string $email,bool $test): bool {
 if(portalAccount($email,$test))return true;
 if($test)return false;
 if(operatingAccountExists($email,false))return true;
 [$owner,$args]=participantBookingOwner($email,false);
 return one('SELECT 1 FROM people p JOIN events e ON e.id=p.event_id
  WHERE p.registered AND p.eligible AND NOT e.test_only AND '.$owner.' LIMIT 1',$args)!==null;
}

function operatingAccountExists(string $email,bool $includeTest): bool {
 return one('SELECT 1 FROM users WHERE identity_email=? AND active AND (NOT test_only OR ?) LIMIT 1',[$email,(int)$includeTest])!==null;
}

function operatingName(string $name): array {
 $names=preg_split('/\s+/u',trim($name),2)?:[];
 return ['first_name'=>$names[0]??'','last_name'=>$names[1]??''];
}

function saveParticipantProfile(string $email,bool $test,array $details): void {
 query("INSERT INTO portal_accounts(email,test_only,first_name,last_name,company,job,linkedin)
  VALUES(?,?,?,?,?,?,?) ON CONFLICT(email,test_only) DO UPDATE
  SET first_name=coalesce(nullif(portal_accounts.first_name,''),excluded.first_name),
   last_name=coalesce(nullif(portal_accounts.last_name,''),excluded.last_name),
   company=coalesce(nullif(portal_accounts.company,''),excluded.company),
   job=coalesce(nullif(portal_accounts.job,''),excluded.job),
   linkedin=coalesce(nullif(portal_accounts.linkedin,''),excluded.linkedin)",
  [$email,(int)$test,$details['first_name']??'',$details['last_name']??'',$details['company']??'',$details['job']??'',$details['linkedin']??'']);
}

function clearParticipantSession(): void {
 unset($_SESSION['participant'],$_SESSION['participant_challenge'],$_SESSION['participant_prefill'],
  $_SESSION['participant_return_event'],$_SESSION['participant_return_route'],$_SESSION['participant_csrf'],$_SESSION['participant_password']);
}

function setParticipantSession(string $email,bool $test,mixed $revision): void {
 clearParticipantSession();
 $_SESSION['participant']=['email'=>$email,'expires'=>time()+8*3600,'test_mode'=>$test,
  'test_revision'=>$revision,'test_account'=>$test];
}

function signInPortalOperator(array $staff): void {
 $email=strtolower(trim($staff['email']));
 $test=flag($staff['test_only']);
 saveParticipantProfile($email,$test,operatingName($staff['name']));
 signIn($staff);
 setParticipantSession($email,$test,participantMailSettings()['test_revision']??null);
}

function continueParticipantSignIn(int $eventId,string $destination): never {
 if($eventId&&eventSlug($eventId))amvRedirect($destination,['e'=>$eventId]);
 amvRedirect('participant-home');
}

function participantReturnEvent(): ?array {
 $id=(int)($_SESSION['participant_return_event']??0);
 return $id?one('SELECT id,title,test_only,published,archived FROM events WHERE id=?',[$id]):null;
}

// A simulated login may resolve only registrations explicitly linked to its test profile.
function participantBookingOwner(string $address,bool $test): array {
 $linked='EXISTS(SELECT 1 FROM portal_accounts owner WHERE owner.id=p.portal_account_id AND owner.identity_email=?';
 return $test
  ?[$linked.' AND owner.test_only)',[$address]]
  :['('.$linked.') OR (p.portal_account_id IS NULL AND lower(btrim(p.email))=?))',[$address,$address]];
}

function participantSessionIsTest(): bool {
 return !empty($_SESSION['participant']['test_mode'])||!empty($_SESSION['participant']['test_event']);
}

function participantEvents(string $address,bool $test,int $eventId=0): array {
 $where=$eventId?' AND e.id=?':'';
 [$owner,$args]=participantBookingOwner($address,$test);
 $parameters=[(int)testModeActive(),(int)$test,...$args];
 if($eventId)$parameters[]=$eventId;
 return rows("SELECT e.*,bool_or(p.checked_in IS NOT NULL) AS attended,bool_or(p.sharing) AS sharing_enabled
  FROM events e JOIN people p ON p.event_id=e.id
  WHERE ((e.test_only AND CAST(? AS boolean)) OR (NOT e.test_only AND NOT CAST(? AS boolean)))
   AND p.eligible AND p.registered AND ".$owner.$where."
  GROUP BY e.id ORDER BY (e.end_at>=clock_timestamp()) DESC,
   CASE WHEN e.end_at>=clock_timestamp() THEN e.start_at END, e.start_at DESC",$parameters);
}

function participantMayAccessEvent(bool $testEvent): bool {
 return $testEvent?testModeActive():!participantSessionIsTest();
}

function participantHasEventBooking(array $event,string $identity): bool {
 if(!participantMayAccessEvent(flag($event['test_only'])))return false;
 [$owner,$args]=participantBookingOwner($identity,participantSessionIsTest());
 return one('SELECT 1 FROM people p WHERE p.event_id=? AND p.eligible AND p.registered AND '.$owner.' LIMIT 1',
  [$event['id'],...$args])!==null;
}

function participantEventAccount(string $address,bool $testEvent): ?array {
 return participantMayAccessEvent($testEvent)?portalAccount($address,$testEvent):null;
}

function participantRealAccess(string $identity,bool $isPost): void {
 if(!participantSessionIsTest())amvRedirect('participant-home');
 $notice='';
 if($isPost){
  foreach(staffPasswordMatches($identity,inputPassword('password')) as $staff){
   if(flag($staff['test_only']))continue;
   resetStaffAttempts($identity);
   signInPortalOperator($staff);
   amvRedirect('participant-home');
  }
  http_response_code(403);
  $notice='<p class=alert role=alert>Credenziali non valide per l’account reale.</p>';
 }
 page('Accedi alle iscrizioni reali',heading('Accedi alle iscrizioni reali').'<section class="surface setup">'.
  '<p>Se hai un account operativo reale, usa la sua password. Per accedere con un codice email serve il servizio email attivo.</p>'.
  $notice.post('participant-real-access').in('Email','email',$identity,'email',true,'autocomplete=username readonly').
  in('Password','password','','password',true,'autocomplete=current-password').button('Accedi').'</form>'.
  '<p>'.a('participant-home','Torna a I miei eventi').'</p></section>');
}

function participantPasswordStep(string $address): never {
 unset($_SESSION['participant_challenge']);
 $_SESSION['participant_password']=['email'=>$address,'expires'=>time()+600];
 amvRedirect('participant-staff');
}

function participantEntry(string $route,bool $isPost): void {
 global $cfg;
 $register=$route==='participant-register';
 $settings=participantMailSettings();
 $mode=mailMode($settings);
 $test=$mode==='test';
 $title=$register?'Registrati':'Accedi ai tuoi eventi';
 $otherRoute=$register?'participant-login':'participant-register';
 $accountActions='<div class="toolbar account-actions"><span>'.($register?'Hai già un account?':'Non hai un account?').'</span>'.
  a($otherRoute,$register?'Accedi':'Registrati',[],'button secondary').'</div>';
 if($register&&$mode==='off'&&!$isPost){
  page($title,heading($title).'<section class="surface setup"><p role=status>La registrazione sarà disponibile quando sarà attivo il servizio email.</p>'.
   $accountActions.'</section>');
  return;
 }
 $prefill=$_SESSION['participant_prefill'][$route]??'';
 if($isPost){
  $address=email();
  $ip=$_SERVER['REMOTE_ADDR']??'';
  if(!rateAttempt('participant-ip',$ip,120)||!rateAttempt('participant-address',$address,8))
   error(429,'Troppi tentativi. Riprova tra dieci minuti.');
  $return=participantReturnEvent();
  $realEventInTest=$test&&$return&&!flag($return['test_only']);
  if(operatingAccountExists($address,$test&&!$realEventInTest)){
   if($register)flash('L’account esiste già. Accedi per continuare.');
   participantPasswordStep($address);
  }
  if($mode==='off')error(503,'L’accesso tramite codice email è al momento disattivato.');
  if($realEventInTest){
   unset($_SESSION['participant_challenge']);
   error(403,'In modalità Test questo indirizzo non può accedere alle iscrizioni agli eventi reali.');
  }
  $hasProfile=mailLoginEligible($address,$test);
  if($register&&$hasProfile){
   unset($_SESSION['participant_challenge']);
   $_SESSION['participant_prefill']['participant-login']=$address;
   flash('Esiste già un account per questa email. Accedi per continuare.');
   amvRedirect('participant-login');
  }
  if(!$register&&!$hasProfile){
   unset($_SESSION['participant_challenge']);
   $_SESSION['participant_prefill']['participant-register']=$address;
   flash('Non risulta un account per questa email. Completa la registrazione.');
   amvRedirect('participant-register');
  }
  $first=$register?field('first_name',100):'';
  $last=$register?field('last_name',100):'';
  if($register&&($first===''||$last===''))throw new DomainException('Inserisci nome e cognome.');
  $company=$register?field('company',160):'';
  $job=$register?field('job',160):'';
  $linkedin=$register?linkedinProfileUrl(field('linkedin',512)):'';
  $code=str_pad((string)random_int(0,99999999),8,'0',STR_PAD_LEFT);
  $expires=time()+600;
  $id=queuePortalMail($settings,'code',$address,'Codice di verifica '.PRODUCT_NAME,
   "Il tuo codice di accesso è ".$code.".

Scade tra 10 minuti. Inseriscilo nella pagina del portale aperta nel browser.",$expires);
  $_SESSION['participant_challenge']=[
   'email'=>$address,'hash'=>hash_hmac('sha256',$address.'|'.$code,$cfg['secret']),
   'expires'=>$expires,'attempts'=>0,'issued'=>true,'mode'=>$mode,'register'=>$register,
   'first_name'=>$first,'last_name'=>$last,'company'=>$company,'job'=>$job,'linkedin'=>$linkedin,
   'test_revision'=>$test?($settings['test_revision']??null):null,
  ];
  if($test)$_SESSION['participant_challenge']['test_code']=$code;
  $async=!$test&&function_exists('fastcgi_finish_request');
  if($async){
   header('Location: '.url('participant-code'),true,303);
   session_write_close();
   fastcgi_finish_request();
  }
  if(!$test){
   try{processOneMail($settings,$id);}
   catch(Throwable $exception){error_log('AMV elaborazione codice email. '.$exception::class);}
  }
  if($async)exit;
  amvRedirect('participant-code');
 }
 $intro=$register?'Inserisci nome, cognome e email per creare un account '.PRODUCT_NAME.'.':
  'Inserisci la tua email per continuare.';
 if($test)$intro.=$register?' Modalità Test. Il codice compare nella pagina successiva.':
  ' Modalità Test. Se è previsto un codice di accesso, comparirà nella pagina successiva.';
 $fields=$register?'<div class=split>'.in('Nome','first_name','','text',true,'autocomplete=given-name maxlength=100').
  in('Cognome','last_name','','text',true,'autocomplete=family-name maxlength=100').'</div>':'';
 $optional=$register?'<div class=split>'.
  in('Azienda, associazione o community (facoltativo)','company','','text',false,'autocomplete=organization maxlength=160').
  in('Ruolo (facoltativo)','job','','text',false,'autocomplete=organization-title maxlength=160').'</div>'.linkedinProfileField(''):'';
 page($title,heading($title).'<section class="surface setup"><p>'.h($intro).'</p>'.
  post($route).$fields.in('Email','email',$prefill,'email',true,'autocomplete=email').$optional.
  button($register?($test?'Genera codice di prova':'Ricevi il codice'):'Continua').'</form>'.$accountActions.'</section>');
}

function participantStaffAccess(bool $isPost): void {
 if(activeParticipant())amvRedirect('participant-home');
 $pending=$_SESSION['participant_password']??null;
 if(!$pending||$pending['expires']<=time()){
  unset($_SESSION['participant_password']);
  amvRedirect('participant-login');
 }
 $event=participantReturnEvent();
 $address=$pending['email'];
 $message='';
 if($isPost){
  foreach(staffPasswordMatches($address,inputPassword('password')) as $staff){
   if($event&&!flag($event['test_only'])&&flag($staff['test_only']))continue;
   resetStaffAttempts($address);
   $destination=$_SESSION['participant_return_route']??'participant-enrol';
   signInPortalOperator($staff);
   continueParticipantSignIn($event?(int)$event['id']:0,$destination);
  }
  http_response_code(403);
  $message='<p class=alert role=alert>Credenziali non valide.</p>';
 }
 page('Accedi ai tuoi eventi',heading('Accedi ai tuoi eventi',$event['title']??'').'<section class="surface setup">'.$message.
  post('participant-staff').in('Email','email',$address,'email',true,'autocomplete=username readonly').
  in('Password','password','','password',true,'autocomplete=current-password').button('Accedi').'</form>'.
  '<p>'.a('participant-login','Usa un’altra email').'</p></section>');
}

function verifyParticipantCode(bool $isPost): void {
 global $cfg;
 $settings=participantMailSettings();
 $mode=mailMode($settings);
 $test=$mode==='test';
 $challenge=$_SESSION['participant_challenge']??null;
 if(!$challenge||($challenge['mode']??null)!==$mode||$challenge['expires']<=time()||$challenge['attempts']>=5||
  ($test&&(!isset($challenge['test_code'])||$challenge['test_revision']!==($settings['test_revision']??null)))){
  unset($_SESSION['participant_challenge']);
  amvRedirect('participant-login');
 }
 $message='';
 if($isPost){
  $code=field('code',8);
  $_SESSION['participant_challenge']['attempts']++;
  $address=$challenge['email'];
  $register=!empty($challenge['register']);
  $valid=preg_match('/\A[0-9]{8}\z/',$code)&&$challenge['issued']&&hash_equals($challenge['hash'],hash_hmac('sha256',$address.'|'.$code,$cfg['secret']));
  if($valid&&($register||mailLoginEligible($address,$test))){
   if(operatingAccountExists($address,$test))participantPasswordStep($address);
   $eventId=(int)($_SESSION['participant_return_event']??0);
   $destination=$_SESSION['participant_return_route']??'participant-enrol';
   saveParticipantProfile($address,$test,$challenge);
   clearStaffSession();
   session_regenerate_id(true);
   setParticipantSession($address,$test,$challenge['test_revision']);
   continueParticipantSignIn($eventId,$destination);
  }
  http_response_code(403);
  $message='<p role=alert class=alert>Codice non valido o scaduto.</p>';
 }
 $instructions=$test?'Inserisci il codice di prova qui sotto entro 10 minuti.':
  'Controlla la tua casella email. Il codice è valido per 10 minuti.';
 $retryRoute=!empty($challenge['register'])?'participant-register':'participant-login';
 $_SESSION['participant_prefill'][$retryRoute]=$challenge['email'];
 page('Inserisci il codice',heading($test?'Inserisci il codice di prova':'Controlla la tua email').'<section class="surface setup">'.$message.
  '<p>'.h($instructions).'</p>'.
  ($test?'<p class=notice>Codice di prova <strong>'.h($challenge['test_code']).'</strong></p>':'').
  post('participant-code').in('Codice di 8 cifre','code','','text',true,'inputmode=numeric autocomplete=one-time-code pattern="[0-9]{8}" maxlength=8').
  button('Verifica codice').'</form><p>'.a($retryRoute,'Richiedi un nuovo codice').'</p></section>');
}

function participantPortal(string $route,bool $isPost): void {
 if($route==='participant-unsubscribe'){campaignUnsubscribe($isPost);return;}
 if($route==='participant-staff-legacy')amvRedirect('participant-login');
 if($route==='participant-staff'){participantStaffAccess($isPost);return;}
 $identity=activeParticipant();
 if($route==='participant-enrol'){eventEnrolment(id('e'),$identity,$isPost);return;}
 if($route==='participant-logout'&&$isPost){
  clearParticipantSession();
  clearStaffSession();
  session_regenerate_id(true);
  amvRedirect('home');
 }
 if(in_array($route,['participant-login','participant-register','participant-code'],true)){
  if($identity)amvRedirect('participant-home');
  if(!$isPost&&$route==='participant-login')unset($_SESSION['participant_password']);
  if($route==='participant-code')verifyParticipantCode($isPost);
  else participantEntry($route,$isPost);
  return;
 }
 if(!$identity){
  if(!$isPost&&$route==='participant-cancel'&&id('e')){
   $_SESSION['participant_return_event']=id('e');
   $_SESSION['participant_return_route']='participant-cancel';
  }
  amvRedirect('participant-login');
 }
 $test=participantSessionIsTest();
 if($route==='participant-real-access'){participantRealAccess($identity,$isPost);return;}
 if(in_array($route,['participant-profile','participant-photo','participant-email-preference'],true)){
  $account=portalAccount($identity,$test)??error(404,'Profilo non disponibile.');
  if($route==='participant-photo'){
   if($isPost)error(405,'Operazione non disponibile.');
   serveParticipantPhoto($account);
  }
  if($route==='participant-email-preference'){participantEmailPreference($account,$isPost);return;}
  participantProfile($account,$isPost);
  return;
 }
 if($route==='participant-home'){
  if($isPost)amvRedirect('participant-profile');
  $items=participantEvents($identity,$test);
  $testNotice=$test?'<section class="surface event-waitlist"><p>Modalità Test. Qui trovi le iscrizioni di prova.</p>'.
   a('participant-real-access','Accedi alle iscrizioni reali',[],'button secondary').'</section>':'';
  page('I miei eventi','<div class=participant-area><div class=participant-area-header><h1>I miei eventi</h1></div>'.
   $testNotice.participantEventList($items).eventWaitlistSummary($identity,$test).'</div>');
  return;
 }
 if(in_array($route,['participant-cancel','participant-sharing','participant-ticket','participant-ticket-view','participant-agenda','participant-feedback','participant-ticket-resend'],true)){
  $eventId=id('e');
  $event=$eventId?participantEvents($identity,$test,$eventId)[0]??null:null;
  if(!$event)error(404,'Iscrizione non disponibile.');
  $testEvent=flag($event['test_only']);
  $account=participantEventAccount($identity,$testEvent);
  if(!$account&&$testEvent&&!$test&&($real=portalAccount($identity,false))){
   saveParticipantProfile($identity,true,$real);
   $account=participantEventAccount($identity,true);
  }
  if(!$account)error(404,'Profilo non disponibile.');
  if($route==='participant-ticket-resend'){
   if(!$isPost)error(405,'Operazione non disponibile.');
   $booking=participantBookingRows($eventId,$account)[0]??error(404,'Biglietto non disponibile.');
   resendEventTicket($event,(int)$booking['id'],$identity);
   amvRedirect('participant-event',['e'=>$eventId]);
  }
  if($route==='participant-ticket-view'){
   if($isPost)error(405,'Operazione non disponibile.');
   page('Biglietto',heading('Biglietto',$event['title']).'<section class="surface setup ticket-presentation"><p>Mostra il QR al desk per il check-in.</p>'.
    '<img src="'.h(url('participant-ticket',['e'=>$eventId])).'" width=360 height=360 alt="QR personale per il check-in">'.
    '<p>'.a('participant-event','Torna all’iscrizione',['e'=>$eventId]).'</p></section>');
   return;
  }
  if($route==='participant-agenda'){participantAgenda($event,$account,$isPost);return;}
  if($route==='participant-feedback'){participantFeedback($event,$account,$isPost);return;}
  if($route==='participant-ticket'){
   if($isPost)error(405,'Operazione non disponibile.');
   $booking=participantBookingRows($eventId,$account)[0]??error(404,'Biglietto non disponibile.');
   header('Content-Type: image/png');
   echo ticketPng($booking['badge']);
   exit;
  }
  if($route==='participant-cancel')participantCancel($eventId,$account,$isPost);
  else participantSponsorPreference($event,$account,$isPost);
  return;
 }
 if($isPost)error(405,'Operazione non disponibile.');
 if($route==='participant-event'){
  $eventId=id('e');
  if(!$eventId)error(404,'Evento non disponibile.');
  $event=participantEvents($identity,$test,$eventId)[0]??error(404,'L’evento non è disponibile per questo account.');
  participantBookingPage($event,$identity,flag($event['test_only']));
  return;
 }
 error(404,'Pagina non trovata.');
}
