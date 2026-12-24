<?php
declare(strict_types=1);
defined('AMV') || exit;

const PARTICIPANT_SESSION_IDLE_SECONDS=12*3600;

function activeParticipant(bool $renew=false): ?string {
 $identity=$_SESSION['participant']??null;
 $now=time();
 if(!is_array($identity)||$identity['expires']<=$now||participantSessionIsTest())return null;
 if(!array_key_exists('operator',$identity)||!isset($identity['account_id'])||!one(
  'SELECT 1 FROM portal_accounts WHERE id=? AND identity_email=? AND password_version=? AND NOT test_only',
  [$identity['account_id'],$identity['email'],$identity['password_version']??0])){
  unset($_SESSION['participant']);
  return null;
 }
 $operator=$identity['operator'];
 $authMethod=(string)($identity['auth_method']??'');
 if($operator===null&&str_starts_with($authMethod,'oidc-')){
  $provider=substr($authMethod,5);
  $externalIdentityId=(int)($identity['oidc_identity_id']??0);
  if(!in_array($provider,['microsoft','google','linkedin'],true)||$externalIdentityId<1||
   !one('SELECT 1 FROM portal_external_identities i JOIN portal_accounts a ON a.id=i.portal_account_id
    WHERE i.id=? AND i.portal_account_id=? AND i.provider=? AND NOT a.email_unverified AND NOT a.test_only',
    [$externalIdentityId,$identity['account_id'],$provider])){
   unset($_SESSION['participant']);
   return null;
  }
 }
 if($operator!==null&&(!standard()||$operator!==['id'=>$_SESSION['uid']??null,'version'=>$_SESSION['version']??null]||!me())){
  unset($_SESSION['participant']);
  return null;
 }
 if(!empty($identity['unverified'])&&mailMode(participantMailSettings())==='graph')return null;
 if($renew&&$operator===null)$_SESSION['participant']['expires']=$now+PARTICIPANT_SESSION_IDLE_SECONDS;
 return $identity['email'];
}

function mailLoginEligible(string $email): bool {
 if(portalAccount($email,false))return true;
 [$owner,$args]=participantBookingOwner($email);
 return one('SELECT 1 FROM people p JOIN events e ON e.id=p.event_id
  WHERE p.registered AND p.eligible AND NOT e.test_only AND '.$owner.' LIMIT 1',$args)!==null;
}

function operatingAccountExists(string $email): bool {
 return one('SELECT 1 FROM users WHERE identity_email=? AND active AND NOT test_only LIMIT 1',[$email])!==null;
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

function confirmParticipantEmail(string $email): ?array {
 return one('UPDATE portal_accounts SET email_unverified=false,verified_at=clock_timestamp(),
  password_hash=NULL,password_version=password_version+1
  WHERE identity_email=? AND NOT test_only AND email_unverified RETURNING *',[$email]);
}

function clearParticipantSession(): void {
 unset($_SESSION['participant'],$_SESSION['participant_challenge'],$_SESSION['participant_prefill'],
  $_SESSION['participant_return_event'],$_SESSION['participant_return_route'],$_SESSION['participant_return_invite'],$_SESSION['participant_return_room'],
  $_SESSION['participant_after_staff'],$_SESSION['participant_csrf'],$_SESSION['participant_password'],$_SESSION['password_reset'],
  $_SESSION['operating_password_return'],$_SESSION['participant_oidc_registrations'],$_SESSION['participant_oidc_pending_links'],
  $_SESSION['participant_oidc_merge_login'],$_SESSION['participant_oidc_merge_proposals']);
 unset($_SESSION['staff_reconciliation']);
}

function setParticipantSession(array $account,?array $operator=null,string $authMethod='email'): void {
 clearParticipantSession();
 $_SESSION['participant']=['email'=>$account['identity_email'],'account_id'=>(int)$account['id'],
  'expires'=>time()+($operator===null?PARTICIPANT_SESSION_IDLE_SECONDS:8*3600),
  'unverified'=>$operator===null&&flag($account['email_unverified']),'operator'=>$operator,
  'password_version'=>(int)$account['password_version'],'authenticated_at'=>time(),
  'auth_method'=>$operator===null?$authMethod:'operator'];
 if($operator===null&&str_starts_with($authMethod,'oidc-'))
  $_SESSION['participant']['oidc_identity_id']=(int)($account['external_identity_id']??0);
}

function signInPortalOperator(array $staff,bool $adminMfaVerified=false): void {
 $email=strtolower(trim($staff['email']));
 $account=atomic(function()use($email,$staff,$adminMfaVerified){
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$email]);
  if(!one('SELECT 1 FROM users WHERE id=? AND version=? AND active AND NOT test_only',[$staff['id'],$staff['version']]))
   error(403,'Credenziali non più valide. Accedi di nuovo.');
  if(!$adminMfaVerified)return verifiedParticipantAccount($email,[]);
  saveParticipantProfile($email,false,[]);
  return portalAccount($email,false)??error(404,'Profilo non disponibile.');
 });
 signIn($staff,['admin_mfa_verified'=>$adminMfaVerified]);
 setParticipantSession($account,['id'=>(int)$staff['id'],'version'=>(int)$staff['version']],'operator');
}

function continueParticipantSignIn(int $eventId,string $destination,?string $invite,?string $room=null,bool $newAccount=false): never {
 $identity=activeParticipant();
 if($identity&&($pending=pendingStaffEvent($identity))){
  if($eventId||$newAccount)$_SESSION['participant_after_staff']=[$eventId,$destination,$invite,$room,$newAccount];
  amvRedirect('participant-staff-questions',['e'=>$pending['id']]);
 }
 if($eventId&&$destination==='participant-enrol'){
  $event=one('SELECT * FROM events WHERE id=?',[$eventId]);
  if(!$event||!publicEventVisible($event)){
   flash('L’evento a cui volevi iscriverti non è più disponibile.');
   amvRedirect('participant-home');
  }
  try{
   eventRegistrationKind($eventId,$invite);
  }catch(DomainException $ex){
   flash($ex->getMessage());
   amvRedirect('participant-home');
  }
  if(eventRegistrationStatus($event)!=='open'&&(!$identity||!participantHasEventBooking($event,$identity))){
   flash(eventRegistrationMessage($event).'.');
   amvRedirect('participant-home');
  }
  routeEvent($event);
 }
 if($eventId&&in_array($destination,['participant-cancel','participant-ticket-view'],true)){
  if(!$identity||!participantEvents($identity,$eventId))amvRedirect('participant-home');
 }
 if($eventId&&eventSlug($eventId)){
  $params=['e'=>$eventId];
  if($destination==='participant-enrol'&&$invite!==null)$params['invito']=$invite;
  if($destination==='participant-gamification-room'&&$room!==null)$params['sala']=$room;
  amvRedirect($destination,$params);
 }
 amvRedirect($newAccount?'catalog':'participant-home');
}

function participantReturnEvent(?array $registration=null): ?array {
 $id=$registration!==null?(int)$registration['event_id']:
  (($_SESSION['participant_return_route']??null)==='participant-enrol'?(int)($_SESSION['participant_return_event']??0):0);
 return $id?one('SELECT id,title,start_at FROM events WHERE id=? AND published AND NOT archived AND NOT test_only',[$id]):null;
}

function participantEventContext(?array $event): string {
 return $event?$event['title'].' · '.formatEventTime($event['start_at']):'';
}

function participantBookingOwner(string $address): array {
 $session=$_SESSION['participant']??null;
 if(is_array($session)&&
  (str_starts_with((string)($session['auth_method']??''),'oidc-')||isset($_SESSION['staff_oidc']))&&
  ($session['email']??null)===$address&&isset($session['account_id'])&&
  (isset($_SESSION['staff_oidc'])||one('SELECT 1 FROM users WHERE identity_email=? UNION ALL
   SELECT 1 FROM portal_accounts WHERE identity_email=? AND id<>? AND NOT test_only LIMIT 1',
   [$address,$address,(int)$session['account_id']])))
  return ['p.portal_account_id=?',[(int)$session['account_id']]];
 return ['(EXISTS(SELECT 1 FROM portal_accounts owner WHERE owner.id=p.portal_account_id AND owner.identity_email=?
  AND NOT owner.test_only) OR (p.portal_account_id IS NULL AND lower(btrim(p.email))=? AND
  NOT EXISTS(SELECT 1 FROM portal_accounts owner WHERE owner.identity_email=lower(btrim(p.email))
   AND NOT owner.test_only AND owner.email_unverified)))',[$address,$address]];
}

function participantSessionIsTest(): bool {
 return !empty($_SESSION['participant']['test_mode'])||!empty($_SESSION['participant']['test_event']);
}

function participantEvents(string $address,int $eventId=0,bool $history=false): array {
 $where=$eventId?' AND e.id=?':'';
 [$owner,$parameters]=participantBookingOwner($address);
 $includeHistory=$history&&$owner!=='p.portal_account_id=?';
 $scope=$includeHistory?"((NOT e.test_only AND $owner) OR (e.test_only AND EXISTS(
  SELECT 1 FROM portal_accounts verified WHERE verified.identity_email=? AND NOT verified.test_only
   AND NOT verified.email_unverified AND verified.verified_at IS NOT NULL
   AND ((p.portal_account_id IS NULL AND lower(btrim(p.email))=verified.identity_email) OR EXISTS(
    SELECT 1 FROM portal_accounts linked WHERE linked.id=p.portal_account_id
     AND linked.identity_email=verified.identity_email)))))":"NOT e.test_only AND $owner";
 if($includeHistory)$parameters[]=$address;
 if($eventId)$parameters[]=$eventId;
 return rows("SELECT e.*,bool_or(p.checked_in IS NOT NULL) AS attended,bool_or(p.sharing) AS sharing_enabled,
  (SELECT hash FROM event_social_images WHERE event_id=e.id) AS social_image_hash,
  bool_or(p.sharing AND p.sharing_registrants) AS sharing_registrants_enabled,
  bool_or(p.admin_staff) AS admin_staff,bool_or(p.staff_questions_pending) AS staff_questions_pending,
  (array_agg(p.badge_kind ORDER BY p.admin_staff DESC,(p.portal_account_id IS NOT NULL) DESC,p.id))[1] AS registration_kind
  FROM events e JOIN people p ON p.event_id=e.id
  WHERE p.eligible AND p.registered AND NOT e.archived AND ".$scope.$where."
  GROUP BY e.id ORDER BY (NOT e.manually_completed AND e.end_at>CURRENT_TIMESTAMP) DESC,
   CASE WHEN NOT e.manually_completed AND e.end_at>CURRENT_TIMESTAMP THEN e.start_at END, e.start_at DESC",$parameters);
}

function participantMayAccessEvent(bool $testEvent): bool {
 return !$testEvent;
}

function participantHasEventBooking(array $event,string $identity): bool {
 if(!participantMayAccessEvent(flag($event['test_only'])))return false;
 [$owner,$args]=participantBookingOwner($identity);
 return one('SELECT 1 FROM people p WHERE p.event_id=? AND p.eligible AND p.registered AND '.$owner.' LIMIT 1',
  [$event['id'],...$args])!==null;
}

function participantEventAccount(string $address,bool $testEvent): ?array {
 if(!participantMayAccessEvent($testEvent))return null;
 $session=$_SESSION['participant']??null;
 if(is_array($session)&&($session['email']??null)===$address&&isset($session['account_id']))
  return one('SELECT * FROM portal_accounts WHERE id=? AND identity_email=? AND NOT test_only',
   [(int)$session['account_id'],$address]);
 return portalAccount($address,false);
}

function startStaffSignIn(string $address,array $user,array $context): never {
 unset($_SESSION['participant_password'],$_SESSION['participant_challenge'],$_SESSION['admin_mfa_pending']);
 $identity=['id'=>(int)$user['id'],'version'=>(int)$user['version']];
 $return=$context['route']==='login'&&$user['password_hash']!==null?operatingPasswordReturn($identity):null;
 unset($_SESSION['operating_password_return']);
 if(!staffRequiresMfa($user))
  sendParticipantCode(participantMailSettings(),$address,['staff'=>$identity,'staff_context'=>$context]);
 if(operatingPasswordPending($address))startOperatingPasswordSetup($address,$identity,$context);
 if($return!==null)$context['after_setup']=$return;
 $_SESSION['participant_password']=['email'=>$address,'expires'=>time()+600,'staff'=>$identity,'context'=>$context];
 amvRedirect('participant-staff');
}

function limitLoginCodeRequests(string $address): void {
 if(!rateAttempt('participant-ip',$_SERVER['REMOTE_ADDR']??'',120)||!rateAttempt('participant-address',$address,8))
  error(429,'Troppi tentativi. Riprova tra dieci minuti.');
}

function participantSignupEvent(): ?array {
 if(($_SESSION['participant_return_route']??null)!=='participant-enrol')return null;
 $id=(int)($_SESSION['participant_return_event']??0);
 if(!$id)return null;
 $event=event($id);
 if(!publicEventVisible($event))error(404,'Evento non disponibile.');
 if(eventRegistrationStatus($event)!=='open')error(409,eventRegistrationMessage($event).'.');
 eventRegistrationKind($id,$_SESSION['participant_return_invite']??null);
 return $event;
}

function createCollaudoParticipant(string $address,array $profile,string $hash): array {
 return atomic(function()use($address,$profile,$hash){
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
  if(portalAccount($address,false)||one('SELECT 1 FROM users WHERE identity_email=? AND NOT test_only',[$address])||
   one('SELECT 1 FROM people p JOIN events e ON e.id=p.event_id
    WHERE lower(btrim(p.email))=? AND NOT e.test_only LIMIT 1',[$address])||
   one('SELECT 1 FROM participant_applications WHERE email=? AND activation_until>clock_timestamp()',[$address]))
   throw new DomainException('Questo indirizzo è già in uso. Per accedere con un codice serve Exchange Online.');
  return one('INSERT INTO portal_accounts(email,password_hash,first_name,last_name,company,job,linkedin,email_unverified)
   VALUES(?,?,?,?,?,?,?,true) RETURNING *',
   [$address,$hash,$profile['first_name'],$profile['last_name'],$profile['company'],$profile['job'],$profile['linkedin']])
   ??throw new DomainException('Impossibile creare l’account.');
 });
}

function completeParticipantSignIn(array $account,?array $registration=null,string $authMethod='email',?array $pendingLink=null,bool $newAccount=false,?array $socialLogin=null): never {
 $eventId=(int)($_SESSION['participant_return_event']??0);
 $destination=$_SESSION['participant_return_route']??'participant-enrol';
 $invite=$_SESSION['participant_return_invite']??null;
 $room=$_SESSION['participant_return_room']??null;
 revokeOperatorToken();
 clearStaffSession();
 session_regenerate_id(true);
 setParticipantSession($account,null,$authMethod);
 if($socialLogin!==null)startAutomaticStaffLogin($account,$socialLogin);
 if($pendingLink!==null){
  $_SESSION['participant_oidc_pending_links'][$pendingLink['reference']]=$pendingLink;
  $_SESSION['participant_return_event']=$eventId;
  $_SESSION['participant_return_route']=$destination;
  $_SESSION['participant_return_invite']=$invite;
  $_SESSION['participant_return_room']=$room;
  amvRedirect('participant-oidc-verify-link',['ref'=>$pendingLink['reference']]);
 }
 if($registration!==null){
  $signupEvent=$registration['event_id'];
  $signupInvite=$registration['invite'];
  continueParticipantSignIn($signupEvent,'participant-enrol',$signupInvite,null,true);
 }
 continueParticipantSignIn($eventId,$destination,$invite,$room,$newAccount);
}

function participantEntry(string $route,bool $isPost): void {
 $register=$route==='participant-register';
 $settings=participantMailSettings();
 $collaudo=mailMode($settings)==='off';
 $event=$register?participantSignupEvent():participantReturnEvent();
 $invite=$_SESSION['participant_return_invite']??null;
 $signupContext=$event?hash('sha256',json_encode([(int)$event['id'],$invite],JSON_THROW_ON_ERROR)):'';
 $registerLabel=$event?'Crea account e continua':'Registrati';
 $title=$register?$registerLabel:'Accedi ai tuoi eventi';
 $oidcMerge=function_exists('participantOidcPendingMergeLogin')?participantOidcPendingMergeLogin():null;
 if($oidcMerge&&!participantOidcProviderAvailable($oidcMerge['provider'])){
  unset($_SESSION['participant_oidc_merge_login']);
  participantOidcRestoreReturnContext($oidcMerge['context']);
  flash('Questo provider non è più disponibile. Continua con email.');
  amvRedirect('participant-login');
 }
 if($oidcMerge&&!participantOidcMergeTargetAvailable($oidcMerge)){
  unset($_SESSION['participant_oidc_merge_login']);
  participantOidcRestoreReturnContext($oidcMerge['context']);
  flash('Il profilo non è più disponibile per il collegamento. Continua con email.');
  amvRedirect('participant-login');
 }
 if($oidcMerge&&$route!=='participant-login'){
  participantOidcRestoreReturnContext($oidcMerge['context']);
  amvRedirect('participant-login');
 }
 $prefill=$_SESSION['participant_prefill'][$route]??'';
 if($isPost){
  if($register&&!hash_equals($signupContext,field('signup_context',64)))
   throw new DomainException('L’evento selezionato è cambiato. Riapri il modulo di iscrizione.');
  $address=email();
  if($oidcMerge&&$address!==$oidcMerge['email'])
   throw new DomainException('Inserisci l’email del profilo Eventizer che vuoi collegare.');
  limitLoginCodeRequests($address);
  $operators=staffAccounts($address);
  if($oidcMerge&&$operators){
   unset($_SESSION['participant_oidc_merge_login']);
   flash('Per questo account, continua con il normale accesso operativo.');
   amvRedirect('participant-login');
  }
  if(count($operators)>1)error(403,'Accesso non disponibile. Contatta chi gestisce il portale.');
  if($operators){
   if($register)flash('L’account esiste già. Accedi per continuare.');
   startStaffSignIn($address,$operators[0],['route'=>'participant-staff',
    'event'=>(int)($_SESSION['participant_return_event']??0),
    'destination'=>$_SESSION['participant_return_route']??'participant-enrol','invite'=>$invite,
    'room'=>$_SESSION['participant_return_room']??null]);
  }
  $hasProfile=mailLoginEligible($address);
  if($collaudo&&!$register&&$hasProfile&&!$oidcMerge){
   $account=portalAccount($address,false);
   if(!$account||!flag($account['email_unverified'])||$account['password_hash']===null)requireLoginMail($settings);
   unset($_SESSION['participant_challenge']);
   $_SESSION['participant_password']=['email'=>$address,'expires'=>time()+600,
    'collaudo'=>['id'=>(int)$account['id'],'version'=>(int)$account['password_version']]];
   amvRedirect('participant-staff');
  }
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
  $first=$register?nameField('first_name'):'';
  $last=$register?nameField('last_name'):'';
  if($register&&($first===''||$last===''))throw new DomainException('Inserisci nome e cognome.');
  $company=$register?field('company',160):'';
  $job=$register?field('job',160):'';
  $linkedin=$register?linkedinProfileUrl(field('linkedin',512)):'';
  $profile=['first_name'=>$first,'last_name'=>$last,'company'=>$company,'job'=>$job,'linkedin'=>$linkedin];
  $registration=$register?['event_id'=>(int)($event['id']??0),'invite'=>$invite]:null;
  if($collaudo)completeParticipantSignIn(createCollaudoParticipant($address,$profile,makePassword('password')),$registration);
  sendParticipantCode($settings,$address,$profile+['registration'=>$registration]+
   ($oidcMerge?['oidc_merge'=>$oidcMerge]:[]));
 }
 $intro=$register?'Inserisci nome, cognome e email per creare un account '.PRODUCT_NAME.'.':
  'Inserisci la tua email per accedere o iscriverti.';
 if($register&&$event)$intro.=' Creare l’account non prenota un posto. Nel passaggio successivo potrai confermare l’iscrizione o, se attiva, entrare in lista d’attesa.';
 if($register&&$collaudo)$intro.=' Scegli una password per accedere mentre l’invio email è disattivato.';
 if($register)$intro.=' Gli aggiornamenti sugli eventi sono attivi per impostazione predefinita. Puoi disattivarli dal profilo.';
 $fields=$register?'<div class=split>'.in('Nome','first_name','','text',true,'autocomplete=given-name maxlength=100').
  in('Cognome','last_name','','text',true,'autocomplete=family-name maxlength=100').'</div>':'';
 $optional=$register?'<div class=split>'.
  in('Azienda, associazione o community (facoltativo)','company','','text',false,'autocomplete=organization maxlength=160').
  in('Ruolo (facoltativo)','job','','text',false,'autocomplete=organization-title maxlength=160').'</div>'.linkedinProfileField(''):'';
 $entryForm=post($route).($register&&$event?'<input type=hidden name=signup_context value="'.h($signupContext).'">':'').
  $fields.in('Email','email',$prefill,'email',true,'autocomplete=email').$optional.
  ($register&&$collaudo?newPasswordInput('Password'):'').
  button($register?$registerLabel:'Continua',$register?'participant-form-submit':'participant-login-submit').'</form>';
 $socialOptions=participantOidcButtons($register?'register':'login',$route);
 if($register){
  $body=heading($title,participantEventContext($event)).'<section class="surface setup"><p>'.h($intro).'</p>'.
   $entryForm.'</section>'.$socialOptions;
 }else{
  $body='<section class="surface setup participant-login-card">'.heading($title,participantEventContext($event)).
   '<p class=participant-login-intro>'.h($intro).'</p>'.$entryForm.$socialOptions.'</section>';
 }
 page($title,$body);
}

function requireLoginMail(array $settings): void {
 if(mailMode($settings)!=='graph')
  error(503,'L’accesso con codice via email non è disponibile: Exchange Online deve essere attivo.');
}

function sendParticipantCode(array $settings,string $address,array $context): never {
  requireLoginMail($settings);
  $challenge=emailCodeChallenge('access',$address,$settings);
  $id=queueAccessEmailCode($settings,$challenge);
  unset($challenge['code']);
  $_SESSION['participant_challenge']=['outbox_id'=>$id]+$challenge+$context;
  $async=function_exists('fastcgi_finish_request');
  if($async){
   header('Location: '.url('participant-code'),true,303);
   session_write_close();
   fastcgi_finish_request();
  }
  try{processOneMail($settings,$id);}
  catch(Throwable $exception){error_log('AMV elaborazione codice email. '.$exception::class);}
  if($async)exit;
  amvRedirect('participant-code');
}

function participantCollaudoAccess(array $pending,bool $isPost): void {
 $address=$pending['email'];
 $identity=$pending['collaudo'];
 if(mailMode(participantMailSettings())!=='off'||$pending['expires']<=time()||
  !($account=portalAccount($address,false))||!flag($account['email_unverified'])||$account['password_hash']===null||
  ['id'=>(int)$account['id'],'version'=>(int)$account['password_version']]!==$identity||operatingAccountExists($address)){
  unset($_SESSION['participant_password']);
  $_SESSION['participant_prefill']['participant-login']=$address;
  amvRedirect('participant-login');
 }
 $message='';
 if($isPost){
  if(!rateAttempt('participant-password-ip',$_SERVER['REMOTE_ADDR']??'',120)||
   !rateAttempt('participant-password-address',$address,8))
   error(429,'Troppi tentativi. Riprova tra dieci minuti.');
  if(password_verify(inputPassword('password'),$account['password_hash'])){
   query('DELETE FROM login_limits WHERE key=?',[hash('sha256','participant-password-address|'.$address)]);
   completeParticipantSignIn($account);
  }
  http_response_code(403);
  $message='<p class=alert role=alert>Credenziali non valide.</p>';
 }
 page('Accedi ai tuoi eventi',heading('Accedi ai tuoi eventi',participantEventContext(participantReturnEvent())).
  '<section class="surface setup">'.$message.post('participant-staff').
  in('Email','email',$address,'email',true,'autocomplete=username readonly').
  in('Password','password','','password',true,'autocomplete=current-password').button('Accedi','participant-form-submit').'</form>'.
  '<p>'.a('participant-login','Usa un’altra email').'</p></section>');
}

function participantStaffAccess(bool $isPost): void {
 $pending=$_SESSION['participant_password']??null;
 if(isset($pending['collaudo'])){participantCollaudoAccess($pending,$isPost);return;}
 $context=$pending['context']??['route'=>'participant-staff'];
 $identity=$pending['staff']??null;
 if(!$identity||$pending['expires']<=time()||
  !($operator=activeStaff($identity['id'],$identity['version']))||!staffRequiresMfa($operator)){
  unset($_SESSION['participant_password']);
  amvRedirect(...staffLoginReturn($context));
 }
 $event=$context['route']==='participant-staff'?participantReturnEvent():null;
 $address=$pending['email'];
 $message='';
 if($isPost){
  foreach(staffPasswordMatches($address,inputPassword('password')) as $staff){
   if(['id'=>(int)$staff['id'],'version'=>(int)$staff['version']]!==$identity||!staffLoginAllowed($staff,$context))continue;
   resetStaffAttempts($address);
   beginAdminMfa($staff,$context);
  }
  http_response_code(403);
  $message='<p class=alert role=alert>Credenziali non valide.</p>';
 }
 $title=$context['route']==='participant-staff'?'Accedi ai tuoi eventi':'Accesso operatori';
 page($title,heading($title,participantEventContext($event)).'<section class="surface setup">'.$message.
  post('participant-staff').in('Email','email',$address,'email',true,'autocomplete=username readonly').
  in('Password','password','','password',true,'autocomplete=current-password').button('Accedi','participant-form-submit').'</form>'.
  passwordResetLink().
  '<p>'.a(staffLoginReturn($context)[0],'Usa un’altra email',staffLoginReturn($context)[1]??[]).'</p></section>');
}

function verifyParticipantCode(bool $isPost): void {
 $settings=participantMailSettings();
 $mode=mailMode($settings);
 $challenge=$_SESSION['participant_challenge']??null;
 $context=$challenge['staff_context']??null;
 $retry=$context?staffLoginReturn($context):[isset($challenge['registration'])?'participant-register':'participant-login'];
 if($mode!=='graph'||!isset($challenge['outbox_id'])||!emailCodeAvailable($challenge)){
  unset($_SESSION['participant_challenge']);
  flash('Codice scaduto o tentativi esauriti. Richiedi un nuovo codice.');
  amvRedirect(...$retry);
 }
 if(one("SELECT 1 FROM mail_outbox WHERE id=? AND state IN ('failed','expired')",[$challenge['outbox_id']])){
  unset($_SESSION['participant_challenge']);
  http_response_code(503);
  page('Codice non disponibile',heading('Codice non disponibile').'<section class="surface setup">'.
   '<p>Non è stato possibile inviare il codice via email.</p>'.
   a($retry[0],'Richiedi un nuovo codice',$retry[1]??[]).'</section>');
  return;
 }
 $message='';
 if($isPost){
  $_SESSION['participant_challenge']['attempts']++;
  $address=$challenge['email'];
  $registration=$challenge['registration']??null;
  $valid=verifyEmailCode($challenge);
  if($valid&&$context&&emailCodeCurrent($challenge)){
   $identity=$challenge['staff'];
   $operators=staffAccounts($address);
   if(count($operators)===1){
    $staff=$operators[0];
    if(['id'=>(int)$staff['id'],'version'=>(int)$staff['version']]===$identity&&
     !staffRequiresMfa($staff)&&staffLoginAllowed($staff,$context)){
     $confirmed=atomic(function()use($address,$identity,$challenge){
      query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
      if(!emailCodeCurrent($challenge)||!one('SELECT 1 FROM users WHERE id=? AND version=? AND identity_email=?
       AND active AND NOT test_only',[$identity['id'],$identity['version'],$address]))return false;
      confirmParticipantEmail($address);
      return true;
     });
     if($confirmed){
      unset($_SESSION['participant_challenge']);
      if($context['route']!=='participant-staff')finishStaffLogin($staff,$context);
      signInPortalOperator($staff);
      revokeOperatorToken();
      continueParticipantSignIn($context['event'],$context['destination'],$context['invite'],$context['room']);
     }
    }
   }
  }elseif($valid&&!$context&&($registration!==null||mailLoginEligible($address)||
   is_array($challenge['oidc_registration']??null)||is_array($challenge['oidc_merge']??null))){
   $verified=atomic(function()use($address,$challenge){
    query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
    if(operatingAccountExists($address)||!emailCodeCurrent($challenge))return null;
    $oidcMerge=$challenge['oidc_merge']??null;
    if(is_array($oidcMerge)){
     $pending=participantOidcPendingMergeLogin();
     if(!$pending||$pending['reference']!==($oidcMerge['reference']??null)||
      $pending['provider']!==($oidcMerge['provider']??null)||
      $pending['issuer']!==($oidcMerge['issuer']??null)||
      $pending['subject']!==($oidcMerge['subject']??null)||
      $pending['email']!==$address||$pending['email']!==($oidcMerge['email']??null)||
      !emailCodeCurrent($challenge))return ['blocked'=>true];
     try{$account=participantOidcCompleteEmailMerge($address,$pending);}
     catch(DomainException){return ['blocked'=>true];}
     return $account?['account'=>$account,'merge_linked'=>true]:['blocked'=>true];
    }
    $oidcRegistration=$challenge['oidc_registration']??null;
    if(is_array($oidcRegistration)){
     $provider=$oidcRegistration['provider']??null;
     $issuer=$oidcRegistration['issuer']??null;
     $subject=$oidcRegistration['subject']??null;
     if(!is_string($provider)||!is_string($issuer)||!is_string($subject)||
      !in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true)||$subject===''||
      !participantOidcFeatureEnabled($provider,true))return ['blocked'=>true];
     $account=portalAccount($address,false);
     if($account){
      if(!participantOidcAccountEligible($account))return ['blocked'=>true];
      if(one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=?',[$account['id']]))
       return ['blocked'=>true];
      if(flag($account['email_unverified'])){
       $confirmed=confirmParticipantEmail($address);
       if(!$confirmed)return ['blocked'=>true];
       $account=$confirmed;
      }
      $context=is_array($challenge['oidc_context']??null)?$challenge['oidc_context']:participantOidcReturnContext();
      return ['account'=>$account,'pending_link'=>participantOidcPendingLinkRecord(
       $provider,$issuer,$subject,$account,$context,true)];
     }
     if(participantOidcEmailConflict($address))return ['blocked'=>true];
     if(!participantOidcRegistrationEnabled(true))return ['blocked'=>true];
     $profile=[
      'first_name'=>$challenge['first_name']??'',
      'last_name'=>$challenge['last_name']??'',
      'company'=>$challenge['company']??'',
      'job'=>$challenge['job']??'',
      'linkedin'=>$challenge['linkedin']??'',
     ];
     $account=participantOidcCreateAccountInTransaction($provider,$issuer,$subject,$address,
      $profile['first_name'],$profile['last_name'],$profile);
     return ['account'=>$account,'new_account'=>true];
    }
    $profileExisted=portalAccount($address,false)!==null;
    $testProfileExisted=portalAccount($address,true)!==null;
    $account=verifiedParticipantAccount($address,$challenge);
    if(!$profileExisted&&!$testProfileExisted)queuePortalWelcome($account);
    query('DELETE FROM participant_applications WHERE email=?',[$address]);
    return ['account'=>$account];
   });
   if($verified&&($verified['blocked']??false)){
    unset($_SESSION['participant_challenge'],$_SESSION['participant_oidc_merge_login']);
    flash('Non è stato creato un profilo. Accedi con il tuo account Eventizer o contatta il Desk.');
    amvRedirect('participant-login');
   }
   if(is_array($verified['account']??null)){
    if($verified['merge_linked']??false){
     unset($_SESSION['participant_oidc_merge_login']);
     flash('Account collegato. Hai verificato il profilo Eventizer con il codice email.');
    }
    completeParticipantSignIn($verified['account'],$registration,'email',$verified['pending_link']??null,
     $verified['new_account']??false);
   }
  }
  http_response_code(403);
  $message='<p role=alert class=alert>Codice non valido o scaduto.</p>';
 }
 $_SESSION['participant_prefill'][$retry[0]]=$challenge['email'];
 $event=$context&&$context['route']!=='participant-staff'?null:participantReturnEvent($challenge['registration']??null);
 page('Inserisci il codice',heading('Controlla la tua email',participantEventContext($event)).'<section class="surface setup">'.$message.
  '<p class="participant-code-message">Il codice inviato via email è valido per '.(int)($challenge['minutes']??5).' minuti.<br>'.
  '<em>Se non ricevi il codice controlla nello spam</em></p>'.
  post('participant-code').emailCodeInput().
  '<div class="participant-code-submit">'.button('Verifica codice').'</div></form>'.
  '<p class="participant-code-retry">'.a($retry[0],'Richiedi un nuovo codice',$retry[1]??[]).'</p></section>');
}

function participantPortal(string $route,bool $isPost): void {
 if(str_starts_with($route,'participant-oidc-')){participantOidcRoute($route,$isPost);return;}
 if($route==='participant-unsubscribe'){campaignUnsubscribe($isPost);return;}
 if($route==='participant-staff-legacy')amvRedirect('participant-login');
 if($route==='participant-real-access')amvRedirect('participant-login');
 if($route==='participant-staff'){participantStaffAccess($isPost);return;}
 if($route==='participant-password-reset'){requestPasswordReset($isPost);return;}
 if($route==='participant-password-code'){finishPasswordReset($isPost);return;}
 if($route==='participant-operating-password'){requestPasswordReset($isPost,true);return;}
 if($route==='participant-operating-password-code'){finishPasswordReset($isPost,true);return;}
 $identity=activeParticipant(renew:true);
 if($route==='participant-enrol'){eventEnrolment(id('e'),$identity,$isPost);return;}
 if($route==='participant-activate'){
  if($identity)amvRedirect('participant-home');
  participantActivate($isPost);return;
 }
 if($route==='participant-logout'){
  if($isPost){
   revokeOperatorToken();
   participantOidcClearAttempts();
   clearParticipantSession();
   clearStaffSession();
   session_regenerate_id(true);
   amvRedirect('home');
  }
  if(!$identity&&!isset($_SESSION['uid'])&&operatorCookieHash()===null)amvRedirect('home');
  page('Esci',heading('Esci').'<section class="surface setup">'.
   '<p>Conferma per uscire dalla sessione corrente.</p>'.post('participant-logout').
   '<div class=row>'.button('Conferma uscita').a('home','Annulla',[],'button secondary').'</div></form></section>',['noindex'=>true]);
  return;
 }
 if(in_array($route,['participant-login','participant-register','participant-code'],true)){
  if($identity&&($route!=='participant-code'||!isset($_SESSION['participant_challenge']['staff_context'])))amvRedirect('participant-home');
  if(!$isPost&&$route==='participant-login'){
   if(($_GET['origine']??null)==='menu'){participantOidcClearAttempts();clearParticipantSession();}
   else unset($_SESSION['participant_password']);
  }
  if($route==='participant-code')verifyParticipantCode($isPost);
  else participantEntry($route,$isPost);
  return;
 }
 if(!$identity){
  if(!$isPost&&in_array($route,['participant-cancel','participant-ticket-view','participant-gamification-room'],true)&&id('e')){
   $room=$route==='participant-gamification-room'?gamificationRoomParameter():null;
   $_SESSION['participant_return_event']=id('e');
   $_SESSION['participant_return_route']=$route;
   unset($_SESSION['participant_return_invite']);
   $_SESSION['participant_return_room']=$room;
  }
  amvRedirect('participant-login');
 }
 if($route==='participant-sponsor-preferences'){
  if($isPost)error(405,'Operazione non disponibile.');
  participantSponsorPreferences($identity);
  return;
 }
 if(in_array($route,['participant-profile','participant-photo','participant-email-preference'],true)){
  $account=participantEventAccount($identity,false)??error(404,'Profilo non disponibile.');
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
  if($pending=pendingStaffEvent($identity))amvRedirect('participant-staff-questions',['e'=>$pending['id']]);
  $items=participantEvents($identity,0,true);
  $reconciliation=function_exists('staffReconciliationForParticipant')?staffReconciliationForParticipant():null;
  $notice=$reconciliation?'<section class=surface><h2>Richiesta di accesso operativo</h2><p>'.
   h(staffReconciliationRolesText(json_decode($reconciliation['roles'],true,flags:JSON_THROW_ON_ERROR))).
   '</p><p>Per continuare sono necessari un nuovo accesso al provider e la MFA operativa già configurata.</p>'.
   a('participant-oidc-reconcile','Esamina richiesta',[],'button secondary').'</section>':'';
  page('I miei eventi','<div class=participant-area><div class=participant-area-header><h1>I miei eventi</h1></div>'.
   $notice.participantEventList($items).eventWaitlistSummary($identity).'</div>');
  return;
 }
 if(in_array($route,['participant-cancel','participant-sharing','participant-ticket','participant-ticket-view','participant-wallet','participant-agenda','participant-address-book','participant-address-book-logo','participant-feedback','participant-ticket-resend','participant-staff-questions','participant-gamification','participant-gamification-ranking','participant-gamification-room'],true)){
  $eventId=id('e');
  $event=$eventId?participantEvents($identity,$eventId)[0]??null:null;
  if($route==='participant-staff-questions'){
   if(!$event)resumeAfterStaffQuestions($identity);
   participantStaffQuestions($event,$identity,$isPost);
   return;
  }
  if(!$event)error(404,'Iscrizione non disponibile.');
  $testEvent=flag($event['test_only']);
  $account=participantEventAccount($identity,$testEvent);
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
    walletButtons($event).
    '<p>'.a('participant-event','Torna all’iscrizione',['e'=>$eventId]).'</p></section>');
   return;
  }
  if($route==='participant-wallet'){
   if(!$isPost)error(405,'Operazione non disponibile.');
   $booking=participantBookingRows($eventId,$account)[0]??error(404,'Biglietto non disponibile.');
   serveWalletTicket($event,$booking['badge'],field('wallet',12));
  }
  if($route==='participant-agenda'){participantAgenda($event,$account,$isPost);return;}
  if($route==='participant-gamification-room'){participantGamificationRoom($event,$account,$isPost);return;}
  if(in_array($route,['participant-gamification','participant-gamification-ranking'],true)){
   participantGamification($event,$account,$route==='participant-gamification-ranking',$isPost);
   return;
  }
  if(in_array($route,['participant-address-book','participant-address-book-logo'],true)){
   if($isPost)error(405,'Operazione non disponibile.');
   if($route==='participant-address-book-logo'){
    $sponsorId=id('s');
    if(!$sponsorId||!participantContactSponsors($eventId,$identity,$sponsorId))error(404,'Logo non disponibile.');
    outputSponsorLogo($eventId,$sponsorId);
   }
   participantAddressBook($event,$identity);
   return;
  }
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
  $event=participantEvents($identity,$eventId,true)[0]??error(404,'L’evento non è disponibile per questo account.');
  if(flag($event['test_only'])){
   page('Iscrizione storica',heading($event['title'],'Iscrizione storica di prova').'<section class=surface><p>'.
    h(formatEventTime($event['start_at'])).'</p><p>Questa iscrizione è consultabile nello storico. Non genera un biglietto operativo.</p>'.
    a('participant-home','Torna a I miei eventi').'</section>',['noindex'=>true]);
   return;
  }
  participantBookingPage($event,$identity,flag($event['test_only']));
  return;
 }
 error(404,'Pagina non trovata.');
}
