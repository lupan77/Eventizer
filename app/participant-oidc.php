<?php
declare(strict_types=1);
defined('AMV') || exit;

const PARTICIPANT_OIDC_ATTEMPT_SECONDS=600;
const PARTICIPANT_OIDC_RECENT_AUTH_SECONDS=600;

function participantOidcReturnContext(): array {
 $eventId=max(0,(int)($_SESSION['participant_return_event']??0));
 $route=$_SESSION['participant_return_route']??'participant-enrol';
 if(!in_array($route,['participant-enrol','participant-cancel','participant-ticket-view','participant-gamification-room'],true))
  $route='participant-enrol';
 $invite=$_SESSION['participant_return_invite']??null;
 $room=$_SESSION['participant_return_room']??null;
 return ['event_id'=>$eventId,'route'=>$route,
  'invite'=>is_string($invite)&&strlen($invite)<=512?$invite:null,
  'room'=>is_string($room)&&strlen($room)<=256?$room:null];
}

function participantOidcRestoreReturnContext(array $context): void {
 $eventId=filter_var($context['event_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
 $route=$context['route']??'participant-enrol';
 if($eventId===false||!in_array($route,['participant-enrol','participant-cancel','participant-ticket-view','participant-gamification-room'],true))
  throw new DomainException('Contesto di accesso non valido.');
 $_SESSION['participant_return_event']=$eventId;
 $_SESSION['participant_return_route']=$route;
 $_SESSION['participant_return_invite']=is_string($context['invite']??null)?$context['invite']:null;
 $_SESSION['participant_return_room']=is_string($context['room']??null)?$context['room']:null;
}

function participantOidcAttemptContext(array $attempt): array {
 $context=$attempt['return_context']??[];
 if(is_string($context)){
  try{$context=json_decode($context,true,8,JSON_THROW_ON_ERROR);}catch(JsonException){$context=[];}
 }
 return is_array($context)?$context:[];
}

function participantOidcPendingMergeLogin(): ?array {
 $pending=$_SESSION['participant_oidc_merge_login']??null;
 if(!is_array($pending)||(int)($pending['expires_at']??0)<=time()||
  !in_array($pending['provider']??null,PARTICIPANT_OIDC_PROVIDER_NAMES,true)||
  !is_string($pending['issuer']??null)||$pending['issuer']===''||
  !is_string($pending['subject']??null)||$pending['subject']===''||
  !is_string($pending['email']??null)||!is_string($pending['reference']??null)||
  !preg_match('/\A[a-f0-9]{48}\z/',$pending['reference'])){
  unset($_SESSION['participant_oidc_merge_login']);
  return null;
 }
 return $pending;
}

function participantOidcMergeProposal(string $reference,bool $isPost): void {
 $pending=$_SESSION['participant_oidc_merge_proposals'][$reference]??null;
 if(!preg_match('/\A[a-f0-9]{48}\z/',$reference)||!is_array($pending)||
  (int)($pending['expires_at']??0)<=time()){
  unset($_SESSION['participant_oidc_merge_proposals'][$reference]);
  flash('La richiesta è scaduta. Continua con email.');
  amvRedirect('participant-login');
 }
 participantOidcRestoreReturnContext($pending['context']);
 $provider=$pending['provider'];
 $label=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['label'];
 if(!participantOidcMergeTargetAvailable($pending)){
  unset($_SESSION['participant_oidc_merge_proposals'][$reference]);
  flash('Il profilo non è più disponibile per il collegamento. Continua con email.');
  amvRedirect('participant-login');
 }
 if($isPost){
  if(!hash_equals($reference,field('reference',48)))throw new DomainException('Richiesta non valida.');
  $action=field('action',16);
  unset($_SESSION['participant_oidc_merge_proposals'][$reference]);
  if($action==='cancel'){
   flash('Nessun collegamento effettuato. Puoi continuare con il tuo accesso email.');
   amvRedirect('participant-login');
  }
  if($action!=='confirm')throw new DomainException('Operazione non disponibile.');
  if(!participantOidcProviderAvailable($provider)){
   flash('Questo provider non è più disponibile. Continua con email.');
   amvRedirect('participant-login');
  }
  $pending['reference']=bin2hex(random_bytes(24));
  $pending['expires_at']=time()+PARTICIPANT_OIDC_ATTEMPT_SECONDS;
  $_SESSION['participant_oidc_merge_login']=$pending;
  $_SESSION['participant_prefill']['participant-login']=$pending['email'];
  flash('Per collegare '.$label.', accedi con la tua email Eventizer e il relativo codice.');
  amvRedirect('participant-login');
 }
 $body=heading('Collega un account esistente').
  '<section class="surface setup"><h2>Hai già un account Eventizer?</h2>'.
  '<p>Vuoi collegare il tuo account '.$label.' al profilo Eventizer esistente? Manterrai tutte le iscrizioni, i biglietti e le preferenze personali.</p>'.
  '<p>Per verificare la titolarità, dovrai accedere con l’email e il codice Eventizer associati al profilo.</p>'.
  post('participant-oidc-merge',['ref'=>$reference]).'<input type=hidden name=reference value="'.h($reference).'">'.
  '<div class=row><button name=action value=confirm>Collega account</button>'.
  '<button class=secondary name=action value=cancel>No, grazie</button></div></form></section>';
 page('Collega account',$body,['noindex'=>true]);
}

function participantOidcRecentlyAuthenticated(array $account): bool {
 $session=$_SESSION['participant']??null;
 return is_array($session)&&($session['operator']??null)===null&&
  (int)($session['account_id']??0)===(int)$account['id']&&
  (int)($session['password_version']??-1)===(int)$account['password_version']&&
  is_int($session['authenticated_at']??null)&&
  $session['authenticated_at']>=time()-PARTICIPANT_OIDC_RECENT_AUTH_SECONDS;
}

function participantOidcStart(bool $isPost,bool $link=false): never {
 if(!$isPost)error(405,'Operazione non disponibile.');
 $provider=field('provider',16);
 if(!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true)||!participantOidcProviderAvailable($provider))
  error(503,'Questo accesso non è disponibile.');
 $action=$link?'link':field('action',16);
 if(!$link&&!in_array($action,['login','register'],true))error(400,'Operazione non disponibile.');
 if($action==='register'&&!participantOidcRegistrationEnabled())
  error(503,'La registrazione con questo provider non è disponibile.');
 $source=$link?'participant-profile':field('source',32);
 if(!in_array($source,['participant-login','participant-register','participant-profile'],true)||
  ($action==='login'&&$source!=='participant-login')||($action==='register'&&$source!=='participant-register')||
  ($action==='link'&&$source!=='participant-profile'))
  error(400,'Operazione non disponibile.');
 $binding=participantOidcBrowserBinding();
 $ip=$_SERVER['REMOTE_ADDR']??'';
 if(!rateAttempt('participant-oidc-session',$binding,10)||
  !rateAttempt('participant-oidc-ip',is_string($ip)?$ip:'',60))
  error(429,'Troppi tentativi. Riprova tra dieci minuti.');
 $account=null;
 if($link){
  $account=participantOidcCurrentAccount();
  if(!$account||!participantOidcAccountEligible($account)||!participantOidcRecentlyAuthenticated($account))
   error(403,'Per collegare un metodo, accedi di nuovo con il tuo account Eventizer.');
 }
 $config=participantOidcProviderConfiguration($provider);
 if(!$config)error(503,'Questo accesso non è configurato.');
 $client=participantOidcClient($provider,$config);
 $authorization=$client->captureAuthorizationRequest();
 $context=participantOidcReturnContext();
 $attemptExpires=time()+PARTICIPANT_OIDC_ATTEMPT_SECONDS;
 atomic(function()use($binding,$provider,$action,$source,$authorization,$context,$account,$attemptExpires){
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$binding]);
  query('DELETE FROM portal_oidc_attempts WHERE expires_at<=clock_timestamp()');
  if((int)one('SELECT count(*) AS n FROM portal_oidc_attempts WHERE browser_binding=?',[$binding])['n']>=5)
   throw new DomainException('Hai già avviato troppi accessi. Riprova dopo aver completato o chiuso una scheda.');
  if(!participantOidcFeatureEnabled($provider,true))throw new DomainException('Questo accesso non è più disponibile.');
  if($account){
   $current=one('SELECT * FROM portal_accounts WHERE id=? AND identity_email=? AND password_version=?
    AND NOT test_only FOR UPDATE',
    [(int)$account['id'],$account['identity_email'],(int)$account['password_version']]);
   if(!$current||!participantOidcAccountEligible($current)||!participantOidcRecentlyAuthenticated($current))
    throw new DomainException('Per collegare un metodo, accedi di nuovo con il tuo account Eventizer.');
  }
  if($action==='register'&&!participantOidcRegistrationEnabled(true))
   throw new DomainException('La registrazione con questo provider non è disponibile.');
  query('INSERT INTO portal_oidc_attempts(state_hash,browser_binding,provider,action,source_route,nonce,code_verifier,
   portal_account_id,account_version,return_context,expires_at)
   VALUES(?,?,?,?,?,?,?,?,?,CAST(? AS jsonb),to_timestamp(?))',
   [hash('sha256',$authorization['state']),$binding,$provider,$action,$source,$authorization['nonce'],
    $authorization['code_verifier'],$account['id']??null,$account['password_version']??null,
    json_encode($context,JSON_THROW_ON_ERROR),$attemptExpires]);
 });
 header('Location: '.$authorization['url'],true,302);
 exit;
}

function participantOidcConsumeAttempt(string $state,string $provider): ?array {
 $binding=$_SESSION['participant_oidc_binding']??null;
 $attempt=atomic(fn()=>one('DELETE FROM portal_oidc_attempts WHERE state_hash=? RETURNING *',
  [hash('sha256',$state)]));
 if(!$attempt||!is_string($binding)||!hash_equals($attempt['browser_binding'],$binding)||
  $attempt['provider']!==$provider||strtotime($attempt['expires_at'])<=time())return null;
 if(!hash_equals(hash('sha256',$state),$attempt['state_hash']))return null;
 $attempt['return_context']=participantOidcAttemptContext($attempt);
 return $attempt;
}

function participantOidcCallback(string $provider,bool $isPost): never {
 if($isPost)error(405,'Operazione non disponibile.');
 $state=$_GET['state']??null;
 if(!is_string($state)||strlen($state)<32||strlen($state)>256){
  flash('Accesso non completato. Continua con email.');
  amvRedirect('participant-login');
 }
 $attempt=participantOidcConsumeAttempt($state,$provider);
 if(!$attempt){
  flash('Accesso scaduto o non valido. Continua con email.');
  amvRedirect('participant-login');
 }
 $source=$attempt['source_route'];
 if(isset($_GET['error'])){
  flash('Accesso annullato. Il tuo account non è stato modificato.');
  amvRedirect($source==='participant-profile'?'participant-profile':'participant-login');
 }
 $code=$_GET['code']??null;
 if(!is_string($code)||$code===''||strlen($code)>4096){
  flash('Accesso non completato. Continua con email.');
  amvRedirect($source==='participant-profile'?'participant-profile':'participant-login');
 }
 if(!participantOidcFeatureEnabled($provider)||!participantOidcProviderReady($provider)){
  flash('Questo accesso non è più disponibile. Continua con email.');
  amvRedirect($source==='participant-profile'?'participant-profile':'participant-login');
 }
 $account=null;
 if($attempt['action']==='link'){
  $account=participantOidcCurrentAccount();
  if(!$account||(int)$account['id']!==(int)$attempt['portal_account_id']||
   (int)$account['password_version']!==(int)$attempt['account_version']||
   !participantOidcRecentlyAuthenticated($account)){
   flash('La sessione è cambiata. Accedi con email e riprova il collegamento.');
   amvRedirect('participant-profile');
  }
 }
 $client=null;
 try{
  $config=participantOidcProviderConfiguration($provider);
  if(!$config)throw new DomainException('Provider non disponibile.');
  $client=participantOidcClient($provider,$config);
  $claims=$client->exchangeAuthorizationCode($attempt,$code,$state);
 }catch(Throwable $exception){
  error_log('AMV OIDC callback rejected: '.$provider.' '.$exception::class.' '.
   ($client?->safeDiagnostic()??'phase=configuration'));
  flash('Accesso con il provider non riuscito. Continua con email.');
  amvRedirect($source==='participant-profile'?'participant-profile':'participant-login');
 }
 $issuer=$claims->iss;
 $subject=$claims->sub;
 if($attempt['action']==='link'){
  $existing=participantOidcIdentityAccount($provider,$issuer,$subject);
  if($existing){
   if((int)$existing['id']===(int)$account['id'])flash('Questo metodo è già collegato al profilo.');
   else flash('Questo metodo di accesso non è disponibile per il profilo corrente.');
   amvRedirect('participant-profile');
  }
  participantOidcStorePendingLink($provider,$issuer,$subject,$account,participantOidcAttemptContext($attempt));
  amvRedirect('participant-profile');
 }
 $sessionParticipant=$_SESSION['participant']??null;
 if(is_array($sessionParticipant)){
  if(($sessionParticipant['operator']??null)!==null){
   flash('Per usare un provider come partecipante, esci dall’area operativa e accedi con email.');
   amvRedirect('participant-login');
  }
  $sessionAccount=one('SELECT * FROM portal_accounts WHERE id=? AND identity_email=? AND password_version=?
   AND NOT test_only',
   [(int)($sessionParticipant['account_id']??0),$sessionParticipant['email']??'',
    (int)($sessionParticipant['password_version']??-1)]);
  if($sessionAccount){
   $linkedAccount=participantOidcIdentityAccount($provider,$issuer,$subject);
   if(!$linkedAccount||(int)$linkedAccount['id']!==(int)$sessionAccount['id']){
    flash('Per collegare questo provider al profilo corrente, usa Metodi di accesso nel profilo.');
    amvRedirect('participant-profile');
   }
  }
 }
 if($identity=participantOidcSignIn($provider,$issuer,$subject)){
  participantOidcRestoreReturnContext(participantOidcAttemptContext($attempt));
  completeParticipantSignIn($identity,null,'oidc-'.$provider);
 }
 if(participantOidcIdentityAccount($provider,$issuer,$subject)){
  flash('Questo metodo di accesso non è disponibile. Continua con email Eventizer.');
  amvRedirect('participant-login');
 }
 $providerEmail=participantOidcNormalizeEmail($claims->email??null);
 $candidate=$providerEmail===null?null:portalAccount($providerEmail,false);
 if($candidate&&!flag($candidate['test_only'])&&
  !one('SELECT 1 FROM users WHERE identity_email=? LIMIT 1',[$providerEmail])&&
  !one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=? AND provider=?',
   [$candidate['id'],$provider])){
  $reference=bin2hex(random_bytes(24));
  $proposals=$_SESSION['participant_oidc_merge_proposals']??[];
  if(!is_array($proposals))$proposals=[];
  foreach($proposals as $key=>$proposal){
   if(!is_array($proposal)||(int)($proposal['expires_at']??0)<=time())unset($proposals[$key]);
  }
  if(count($proposals)<5){
   $proposals[$reference]=[
    'provider'=>$provider,'issuer'=>$issuer,'subject'=>$subject,'email'=>$providerEmail,
    'context'=>participantOidcAttemptContext($attempt),'expires_at'=>time()+PARTICIPANT_OIDC_ATTEMPT_SECONDS,
   ];
   $_SESSION['participant_oidc_merge_proposals']=$proposals;
   participantOidcRestoreReturnContext(participantOidcAttemptContext($attempt));
   amvRedirect('participant-oidc-merge',['ref'=>$reference]);
  }
  flash('Completa o chiudi una richiesta di collegamento già avviata.');
  amvRedirect('participant-login');
 }
 if(!participantOidcRegistrationEnabled()){
  flash('Questo provider è disponibile solo per profili già collegati. Continua con email Eventizer.');
  amvRedirect('participant-login');
 }
 $reference=bin2hex(random_bytes(24));
 $registrations=$_SESSION['participant_oidc_registrations']??[];
 if(!is_array($registrations))$registrations=[];
 foreach($registrations as $key=>$pending){
  if(!is_array($pending)||(int)($pending['expires_at']??0)<=time())unset($registrations[$key]);
 }
 if(count($registrations)>=5){
  flash('Hai troppe registrazioni in sospeso. Continua con email.');
  amvRedirect('participant-login');
 }
 $registrations[$reference]=[
  'provider'=>$provider,'issuer'=>$issuer,'subject'=>$subject,
  'provider_email'=>participantOidcNormalizeEmail($claims->email??null),
  'first_name'=>participantOidcNameClaim($claims->given_name??null),
  'last_name'=>participantOidcNameClaim($claims->family_name??null),
  'context'=>participantOidcAttemptContext($attempt),'source_route'=>$source,
  'expires_at'=>time()+PARTICIPANT_OIDC_ATTEMPT_SECONDS,
 ];
 $_SESSION['participant_oidc_registrations']=$registrations;
 amvRedirect('participant-oidc-register',['ref'=>$reference]);
}

function participantOidcStorePendingLink(string $provider,string $issuer,string $subject,array $account,array $context): string {
 $item=participantOidcPendingLinkRecord($provider,$issuer,$subject,$account,$context);
 $pending=$_SESSION['participant_oidc_pending_links']??[];
 if(!is_array($pending))$pending=[];
 foreach($pending as $key=>$item){
  if(!is_array($item)||(int)($item['expires_at']??0)<=time())unset($pending[$key]);
 }
 if(count($pending)>=5)throw new DomainException('Hai troppi collegamenti in sospeso. Riprova più tardi.');
 $pending[$item['reference']]=$item;
 $_SESSION['participant_oidc_pending_links']=$pending;
 return $item['reference'];
}

function participantOidcPendingLinkRecord(string $provider,string $issuer,string $subject,array $account,array $context,
 bool $returnToLogin=false): array {
 return [
  'reference'=>bin2hex(random_bytes(24)),'provider'=>$provider,'issuer'=>$issuer,'subject'=>$subject,
  'account_id'=>(int)$account['id'],'account_version'=>(int)$account['password_version'],
  'context'=>$context,'return_to_login'=>$returnToLogin,
  'expires_at'=>time()+PARTICIPANT_OIDC_ATTEMPT_SECONDS,
 ];
}

function participantOidcRegistration(string $reference,bool $isPost): void {
 $pending=$_SESSION['participant_oidc_registrations'][$reference]??null;
 if(!preg_match('/\A[a-f0-9]{48}\z/',$reference)||!is_array($pending)||
  (int)($pending['expires_at']??0)<=time()){
  unset($_SESSION['participant_oidc_registrations'][$reference]);
  flash('La richiesta di registrazione è scaduta. Riprova con il provider o continua con email.');
  amvRedirect('participant-login');
 }

 if(!participantOidcRegistrationEnabled()){
  unset($_SESSION['participant_oidc_registrations'][$reference]);
  flash('La registrazione con questo provider non è disponibile. Continua con email Eventizer.');
  amvRedirect('participant-login');
 }
 participantOidcRestoreReturnContext($pending['context']);
 $provider=$pending['provider'];
 $label=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['label'];
 if($isPost){
  if(!hash_equals($reference,field('pending_id',48)))throw new DomainException('La richiesta di registrazione non è più valida.');
  $email=email();
  $profile=[
   'first_name'=>nameField('first_name'),
   'last_name'=>nameField('last_name'),
   'company'=>field('company',160),
   'job'=>field('job',160),
   'linkedin'=>linkedinProfileUrl(field('linkedin',512)),
  ];
  if($profile['first_name']===''||$profile['last_name']==='')
   throw new DomainException('Inserisci nome e cognome.');
  if(participantOidcEmailNeedsCode($pending['provider_email'],$email)){
   $settings=participantMailSettings();
   requireLoginMail($settings);
   unset($_SESSION['participant_oidc_registrations'][$reference]);
   sendParticipantCode($settings,$email,$profile+[
    'registration'=>null,
    'oidc_registration'=>['provider'=>$provider,'issuer'=>$pending['issuer'],'subject'=>$pending['subject']],
    'oidc_context'=>$pending['context'],
   ]);
  }
  try{
   $account=participantOidcCreateAccount($provider,$pending['issuer'],$pending['subject'],$email,
    $profile['first_name'],$profile['last_name'],$profile);
  }catch(DomainException $exception){
   flash($exception->getMessage());
   amvRedirect('participant-login');
  }
  unset($_SESSION['participant_oidc_registrations'][$reference]);
  completeParticipantSignIn($account,null,'oidc-'.$provider,null,true);
 }
 $event=participantReturnEvent();
 $body=heading('Completa il profilo',participantEventContext($event)).
  '<section class="surface setup"><p>Continua creando un profilo Eventizer. Il login non ti iscrive a un evento.</p>'.
  post('participant-oidc-register',['ref'=>$reference]).'<input type=hidden name=pending_id value="'.h($reference).'">'.
  '<div class=split>'.in('Nome','first_name',$pending['first_name'],'text',true,'autocomplete=given-name maxlength=100').
  in('Cognome','last_name',$pending['last_name'],'text',true,'autocomplete=family-name maxlength=100').'</div>'.
  in('Email principale','email',$pending['provider_email']??'','email',true,'autocomplete=email').
  '<p class=muted>'.h($label).' ha fornito l’indirizzo solo come suggerimento. Se lo modifichi o manca, riceverai un codice Eventizer prima della creazione.</p>'.
  '<div class=split>'.in('Azienda, associazione o community (facoltativo)','company','','text',false,'autocomplete=organization maxlength=160').
  in('Ruolo (facoltativo)','job','','text',false,'autocomplete=organization-title maxlength=160').'</div>'.
  linkedinProfileField('').
  button('Crea il mio profilo','participant-form-submit').'</form>'.
  '<p class=participant-form-alternative>Hai già un account? '.a('participant-login','Continua con email').'</p></section>';
 page('Completa il profilo',$body,['noindex'=>true]);
}

function participantOidcLinkConfirmation(array $pending): string {
 $label=PARTICIPANT_OIDC_PROVIDER_DETAILS[$pending['provider']]['label'];
 return '<section class="surface setup"><h2>Collegare '.$label.'?</h2>'.
  '<p>Vuoi collegare '.$label.' al tuo account Eventizer? Manterrai le iscrizioni, i biglietti e le preferenze.</p>'.
  post('participant-oidc-link-confirm').'<input type=hidden name=reference value="'.h($pending['reference']).'">'.
  '<div class=row><button name=action value=confirm>Collega account</button>'.
  '<button class=secondary name=action value=cancel>Continua con email</button></div></form></section>';
}

function participantOidcProfileMethods(array $account): string {
 $methods=participantOidcLinkedMethods((int)$account['id']);
 $linked=array_column($methods,'provider');
 $recent=participantOidcRecentlyAuthenticated($account);
 $body='<section class=surface><h2>Metodi di accesso</h2>'.
  '<p class=muted>L’email principale resta il recapito per comunicazioni e biglietti.</p>';
 $body.=$methods?'<ul class=list>':'';
 foreach($methods as $method){
  $provider=$method['provider'];$label=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['label'];
  $body.='<li><div><strong>'.h($label).'</strong><small>Collegato '.h(formatEventTime($method['linked_at'])).'</small></div>'.
   post('participant-oidc-unlink').'<input type=hidden name=provider value="'.h($provider).'">'.
   '<button class=secondary'.($recent?'':' disabled').'>Scollega</button></form></li>';
 }
 if($methods)$body.='</ul>';
 $available=false;
 foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
  if(in_array($provider,$linked,true)||!participantOidcProviderAvailable($provider))continue;
  $available=true;
  $label=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['label'];
  $body.='<form method=post action="'.h(url('participant-oidc-link-start')).'">'.csrf().
   '<input type=hidden name=provider value="'.h($provider).'">'.
   '<button class=secondary'.($recent?'':' disabled').'>Collega '.$label.'</button></form>';
 }
 if(!$methods&&!$available)$body.='<p class=muted>Nessun metodo esterno è configurato.</p>';
 if(!$recent&&($methods||$available))
  $body.='<p class=muted>Per collegare o scollegare un metodo, accedi di nuovo con email Eventizer.</p>';
 $pending=$_SESSION['participant_oidc_pending_links']??[];
 foreach(is_array($pending)?$pending:[] as $reference=>$item){
  if(!is_array($item)||(int)($item['expires_at']??0)<=time()||
   (int)($item['account_id']??0)!==(int)$account['id']||
   (int)($item['account_version']??-1)!==(int)$account['password_version'])continue;
  $body.=participantOidcLinkConfirmation($item);
 }
 return $body.'</section>';
}

function participantOidcConfirmLink(bool $isPost): never {
 if(!$isPost)error(405,'Operazione non disponibile.');
 $reference=field('reference',48);
 if(!preg_match('/\A[a-f0-9]{48}\z/',$reference))throw new DomainException('Richiesta di collegamento non valida.');
 $pending=$_SESSION['participant_oidc_pending_links'][$reference]??null;
 if(!is_array($pending)||(int)($pending['expires_at']??0)<=time())
  throw new DomainException('La richiesta di collegamento è scaduta.');
 $account=participantOidcCurrentAccount();
 if(!$account||!participantOidcRecentlyAuthenticated($account)||
  (int)$account['id']!==(int)$pending['account_id']||
  (int)$account['password_version']!==(int)$pending['account_version'])
  throw new DomainException('Per collegare un metodo, accedi di nuovo con il tuo account Eventizer.');
 $action=field('action',16);
 if($action==='cancel'){
  unset($_SESSION['participant_oidc_pending_links'][$reference]);
  if(!empty($pending['return_to_login'])){
   clearParticipantSession();
   participantOidcRestoreReturnContext($pending['context']);
   flash('Il tuo account non è stato collegato a '.PARTICIPANT_OIDC_PROVIDER_DETAILS[$pending['provider']]['label'].
    '. Per continuare, accedi con la tua email e il codice Eventizer.');
   amvRedirect('participant-login');
  }
  participantOidcRestoreReturnContext($pending['context']);
  flash('Il tuo account non è stato collegato a '.PARTICIPANT_OIDC_PROVIDER_DETAILS[$pending['provider']]['label'].
   '. Per continuare, accedi con la tua email e il codice Eventizer.');
  amvRedirect('participant-profile');
 }
 if($action!=='confirm')throw new DomainException('Operazione non disponibile.');
 $linked=atomic(fn()=>participantOidcAttachIdentity($account,$pending['provider'],$pending['issuer'],$pending['subject']));
 unset($_SESSION['participant_oidc_pending_links'][$reference]);
 participantOidcRestoreReturnContext($pending['context']);
 flash($linked?'Metodo di accesso collegato. L’avviso è stato accodato al recapito principale.':'Questo metodo era già collegato.');
 $context=$pending['context'];
 continueParticipantSignIn((int)$context['event_id'],$context['route'],$context['invite'],$context['room']);
}

function participantOidcUnlink(bool $isPost): never {
 if(!$isPost)error(405,'Operazione non disponibile.');
 $provider=field('provider',16);
 if(!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true))throw new DomainException('Provider non disponibile.');
 $account=participantOidcCurrentAccount();
 if(!$account||!participantOidcRecentlyAuthenticated($account))
  error(403,'Per scollegare un metodo, accedi di nuovo con il tuo account Eventizer.');
 $authMethod=$_SESSION['participant']['auth_method']??'';
 $removed=atomic(fn()=>participantOidcUnlinkIdentity($account,$provider,is_string($authMethod)?$authMethod:''));
 flash($removed?'Metodo di accesso rimosso. L’avviso è stato accodato al recapito principale.':'Questo metodo non era collegato.');
 amvRedirect('participant-profile');
}

function participantOidcClearAttempts(): void {
 $binding=$_SESSION['participant_oidc_binding']??null;
 if(is_string($binding)&&preg_match('/\A[a-f0-9]{64}\z/',$binding))
  query('DELETE FROM portal_oidc_attempts WHERE browser_binding=?',[$binding]);
 unset($_SESSION['participant_oidc_binding'],$_SESSION['participant_oidc_registrations'],
  $_SESSION['participant_oidc_pending_links']);
}

function participantOidcRoute(string $route,bool $isPost): void {
 if($route==='participant-oidc-start'){participantOidcStart($isPost);return;}
 if($route==='participant-oidc-link-start'){participantOidcStart($isPost,true);return;}
 if($route==='participant-oidc-merge'){
  participantOidcMergeProposal(is_string($_GET['ref']??null)?$_GET['ref']:'',$isPost);return;
 }
 if($route==='participant-oidc-register'){
  participantOidcRegistration(is_string($_GET['ref']??null)?$_GET['ref']:'',$isPost);return;
 }
 if($route==='participant-oidc-link-confirm'){participantOidcConfirmLink($isPost);return;}
 if($route==='participant-oidc-unlink'){participantOidcUnlink($isPost);return;}
 foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
  if($route==='participant-oidc-'.$provider.'-callback'){
   participantOidcCallback($provider,$isPost);return;
  }
 }
 error(404,'Pagina non disponibile.');
}

function participantOidcButtons(string $action,string $source): string {
 if($action==='register'&&!participantOidcRegistrationEnabled())return '';
 $buttons='';
 foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
  if(!participantOidcProviderAvailable($provider))continue;
  $label=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['label'];
  $buttons.=post('participant-oidc-start').'<input type=hidden name=provider value="'.h($provider).'">'.
   '<input type=hidden name=action value="'.h($action).'">'.
   '<input type=hidden name=source value="'.h($source).'">'.
   '<button class="secondary oidc-provider-button"><img src="'.h(asset('oidc-'.$provider.'.svg')).
   '" alt="" aria-hidden=true width=24 height=24><span>Continua con '.h($label).'</span></button></form>';
 }
 return $buttons===''?'':'<div class=oidc-options><p class=oidc-divider>oppure</p><div class=oidc-providers>'.$buttons.'</div></div>';
}

function participantOidcAdminPage(bool $isPost): void {
 if($isPost){
  $action=field('action',32);
  if($action==='global'){
   $enabled=field('enabled',1)==='1';
   if($enabled&&participantOidcEmergencyDisabled())
    throw new DomainException('L’interruttore di blocco del server impedisce di attivare OIDC.');
   query('UPDATE portal_oidc_settings SET enabled=?,updated_at=clock_timestamp() WHERE singleton',
    [$enabled?'true':'false']);
   audit($enabled?'accesso OIDC globale attivato':'accesso OIDC globale disattivato');
  }elseif($action==='registration'){
   $enabled=field('enabled',1)==='1';
   if($enabled&&participantOidcEmergencyDisabled())
    throw new DomainException('L’interruttore di blocco del server impedisce di attivare OIDC.');
   query('UPDATE portal_oidc_settings SET allow_registration=?,updated_at=clock_timestamp() WHERE singleton',
    [$enabled?'true':'false']);
   audit($enabled?'registrazioni OIDC attivate':'registrazioni OIDC disattivate');
  }elseif($action==='provider'){
   $provider=field('provider',16);
   if(!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true))throw new DomainException('Provider non disponibile.');
   $enabled=field('enabled',1)==='1';
   if($enabled&&(participantOidcEmergencyDisabled()||!participantOidcProviderReady($provider)))
    throw new DomainException('Configurazione o dipendenza del provider non disponibile.');
   query('UPDATE portal_oidc_provider_settings SET enabled=?,updated_at=clock_timestamp() WHERE provider=?',
    [$enabled?'true':'false',$provider]);
   audit('stato accesso OIDC aggiornato');
  }else error(405,'Operazione non disponibile.');
  flash('Impostazioni OIDC aggiornate.');
  amvRedirect('admin-authentication');
 }
 $global=one('SELECT enabled,allow_registration FROM portal_oidc_settings WHERE singleton');
 $globalEnabled=$global&&flag($global['enabled']);
 $registrationEnabled=$global&&flag($global['allow_registration']);
 $body=heading('Autenticazione').
  '<section class=surface><h2>Accesso partecipanti</h2>'.
  '<p>Il login email resta sempre disponibile. Le modifiche qui non cambiano OTP, MFA o ruoli operativi.</p>'.
  (participantOidcEmergencyDisabled()?'<p class=alert role=alert>Blocco di emergenza server attivo: tutti i provider sono disabilitati.</p>':'').
  post('admin-authentication').'<input type=hidden name=action value=global>'.
  '<input type=hidden name=enabled value="'.($globalEnabled?'0':'1').'">'.
  '<button class=secondary>'.($globalEnabled?'Disattiva tutti i provider':'Attiva accesso OIDC globale').'</button></form>';
 $body.=post('admin-authentication').'<input type=hidden name=action value=registration>'.
  '<input type=hidden name=enabled value="'.($registrationEnabled?'0':'1').'">'.
  '<p>Nuove registrazioni: '.($registrationEnabled?'attive':'disattivate').
  '. Disattivate, i provider funzionano solo per identità già collegate; questo consente un collaudo con partecipanti autenticati.</p>'.
  '<button class=secondary'.(!$registrationEnabled&&participantOidcEmergencyDisabled()?' disabled':'').'>'.
  ($registrationEnabled?'Disattiva nuove registrazioni':'Attiva nuove registrazioni').'</button></form>';
 foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
  $setting=one('SELECT enabled FROM portal_oidc_provider_settings WHERE provider=?',[$provider]);
  $enabled=$setting&&flag($setting['enabled']);
  $ready=participantOidcProviderReady($provider);
  $credentials=participantOidcProviderConfiguration($provider);
  $providerConfig=participantOidcProtectedConfig();
  $callback='';
  if($providerConfig)$callback=$providerConfig['public_base_url'].AMV_ROUTES['participant-oidc-'.$provider.'-callback'];
  $body.='<section class=surface><h3>'.h(PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['label']).'</h3>'.
   '<p>Stato: '.($enabled?'Attivato':'Disattivato').'</p>'.
   '<p>Callback: <code>'.h($callback===''?'Configurazione non disponibile':$callback).'</code></p>'.
   '<p>'.($ready?'Configurazione locale e dipendenza disponibili.':
    ($provider==='linkedin'&&$credentials&&!$credentials['pkce_s256_enabled']?
     'Disattivato: conferma prima il supporto PKCE S256 in staging.':
     'Configurazione locale o dipendenza non disponibile.')).'</p>'.
   post('admin-authentication').'<input type=hidden name=action value=provider>'.
   '<input type=hidden name=provider value="'.h($provider).'">'.
   '<input type=hidden name=enabled value="'.($enabled?'0':'1').'">'.
   '<button class=secondary'.(!$ready&&!$enabled?' disabled':'').'>'.($enabled?'Disattiva':($ready?'Attiva':'Configura prima')).'</button></form></section>';
 }
 page('Autenticazione',$body);
}
