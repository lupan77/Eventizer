<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/staff-reconciliation.php';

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

function participantOidcResumeStaffSession(): void {
 $session=$_SESSION['participant']??null;
 if(isset($_SESSION['uid'])||!is_array($session)||($session['operator']??null)!==null||
  !str_starts_with((string)($session['auth_method']??''),'oidc-')||activeParticipant()===null)return;
 $identity=one("SELECT i.provider,i.issuer,i.subject FROM portal_external_identities i
  JOIN portal_accounts a ON a.id=i.portal_account_id
  WHERE i.id=? AND i.portal_account_id=? AND i.provider=? AND (
   EXISTS(SELECT 1 FROM staff_portal_links l WHERE l.portal_account_id=a.id) OR
   EXISTS(SELECT 1 FROM users u WHERE u.identity_email=a.identity_email AND u.active AND NOT u.test_only) OR
   EXISTS(SELECT 1 FROM staff_reconciliation_proposals p WHERE p.account_id=a.id AND p.identity_id=i.id
    AND p.status IN ('pending','expired')))",
  [(int)($session['oidc_identity_id']??0),(int)$session['account_id'],substr($session['auth_method'],5)]);
 if(!$identity)return;
 ['provider'=>$provider,'issuer'=>$issuer,'subject'=>$subject]=$identity;
 $staff=participantOidcStaffAccount($provider,$issuer,$subject);
 if(!$staff&&staffTrustLegacyIdentity($provider,$issuer,$subject))
  $staff=participantOidcStaffAccount($provider,$issuer,$subject);
 if(!$staff)return;
 $binding=['link_id'=>(int)$staff['link_id'],'account_id'=>(int)$staff['account_id'],
  'account_version'=>(int)$staff['account_version'],'identity_id'=>(int)$staff['identity_id']];
 revokeOperatorToken();
 signIn($staff,['staff_oidc'=>$binding]);
 $_SESSION['participant']['operator']=['id'=>(int)$staff['id'],'version'=>(int)$staff['version']];
 $_SESSION['participant']['auth_method']='operator';
 $_SESSION['participant']['expires']=time()+8*3600;
 unset($_SESSION['participant']['oidc_identity_id']);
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

function participantOidcStaffLinkPending(): ?array {
 $pending=$_SESSION['staff_oidc_link']??null;
 $user=me();
 if(!is_array($pending)||!$user||!standard()||!staffHasOperationalRole($user)||
  (int)($pending['user_id']??0)!==(int)$user['id']||
  (int)($pending['version']??-1)!==(int)($_SESSION['version']??-2)||
  (int)($pending['expires']??0)<=time()||
  !is_string($pending['reference']??null)||!preg_match('/\A[a-f0-9]{48}\z/',$pending['reference'])){
  unset($_SESSION['staff_oidc_link']);
  return null;
 }
 if(!staffRequiresMfa($user)&&(!is_int($pending['authenticated_at']??null)||
  $pending['authenticated_at']!==($_SESSION['staff_authenticated_at']??null)||
  $pending['authenticated_at']<time()-ADMIN_MFA_LIFETIME)){
  unset($_SESSION['staff_oidc_link']);
  return null;
 }
 return $pending;
}

function participantOidcStaffLinkPage(bool $isPost): void {
 $user=me();
 if(!$user||!standard()||!staffHasOperationalRole($user))error(403,'Accesso operativo non disponibile.');
 $pending=participantOidcStaffLinkPending();
 if($pending===null&&!staffRequiresMfa($user)){
  $authenticated=$_SESSION['staff_authenticated_at']??null;
  if(isset($_SESSION['staff_oidc'])||!is_int($authenticated)||$authenticated<time()-ADMIN_MFA_LIFETIME)
   error(403,'È necessario un accesso operativo locale recente. Accedi nuovamente e riprova.');
  $pending=['user_id'=>(int)$user['id'],'version'=>(int)$_SESSION['version'],
   'reference'=>bin2hex(random_bytes(24)),'expires'=>min(time()+ADMIN_MFA_LIFETIME,$authenticated+ADMIN_MFA_LIFETIME),
   'authenticated_at'=>$authenticated];
  $_SESSION['staff_oidc_link']=$pending;
 }
 if($isPost){
  if($pending!==null)error(400,'Scegli un provider per continuare.');
  $matches=array_filter(staffPasswordMatches(strtolower(trim($user['email'])),inputPassword('password')),
   static fn(array $candidate): bool=>(int)$candidate['id']===(int)$user['id']);
  if(!$matches){
   http_response_code(403);
   page('Collega profilo',heading('Collega profilo').
    '<section class="surface setup"><p class=alert role=alert>Password non valida.</p>'.
    post('participant-oidc-staff-link').in('Password operativa','password','','password',true,'autocomplete=current-password').
    button('Continua').'</form></section>',['noindex'=>true]);
   return;
  }
  resetStaffAttempts(strtolower(trim($user['email'])));
  beginAdminMfa($user+['version'=>(int)$_SESSION['version']],['route'=>'oidc-link-reauth']);
 }
 if($pending===null){
  page('Collega profilo',heading('Collega profilo').
   '<section class="surface setup"><p>Conferma la password e la verifica in due passaggi, quindi accedi di nuovo al provider già collegato al tuo profilo partecipante.</p>'.
   post('participant-oidc-staff-link').in('Password operativa','password','','password',true,'autocomplete=current-password').
   button('Continua').'</form></section>',['noindex'=>true]);
  return;
 }
 $buttons='';
 foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
  if(!participantOidcProviderAvailable($provider))continue;
  $buttons.=post('participant-oidc-start').'<input type=hidden name=action value=staff-link>'.
   '<input type=hidden name=source value=participant-oidc-staff-link>'.
   '<input type=hidden name=reference value="'.h($pending['reference']).'">'.
   '<input type=hidden name=provider value="'.h($provider).'">'.
   button('Continua con '.PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['label'],'secondary').'</form>';
 }
 page('Collega profilo',heading('Collega profilo').'<section class="surface setup">'.
  '<p>Accedi al provider già associato al profilo partecipante da collegare.</p>'.
  ($buttons!==''?$buttons:'<p>Nessun provider disponibile.</p>').'</section>',['noindex'=>true]);
}

function participantOidcRecentAuthReason(object $claims,mixed $startedAt): ?string {
 if(!is_int($startedAt)||$startedAt<=0)return 'invalid_link_context';
 if(!property_exists($claims,'auth_time'))return 'auth_time_missing';
 if(!is_int($claims->auth_time))return 'auth_time_invalid_type';
 if($claims->auth_time<$startedAt-60)return 'auth_time_stale';
 if($claims->auth_time>time()+60)return 'auth_time_future';
 return null;
}

function participantReconciliationPending(string $stage): ?array {
 $pending=$_SESSION['staff_reconciliation']??null;
 $proposal=staffReconciliationForParticipant();
 if(!is_array($pending)||!$proposal||($pending['stage']??null)!==$stage||
  (int)($pending['expires']??0)<=time()||(int)($pending['proposal_id']??0)!==(int)$proposal['id']||
  (int)($pending['account_id']??0)!==(int)$proposal['account_id']||
  (int)($pending['identity_id']??0)!==(int)$proposal['identity_id']||
  !is_string($pending['reference']??null)||!preg_match('/\A[a-f0-9]{48}\z/',$pending['reference']))return null;
 return $proposal;
}

function participantReconciliationPage(bool $isPost): void {
 if($isPost&&field('action',16)==='continue')participantReconciliationContinue();
 $proposal=staffReconciliationForParticipant();
 if(!$proposal){
  flash('La proposta non è disponibile. Il tuo accesso partecipante rimane attivo.');
  participantReconciliationContinue();
 }
 $pending=$_SESSION['staff_reconciliation']??null;
 $message='';
 if($isPost){
  if(field('action',16)!=='verify'||!participantReconciliationPending('mfa'))
   throw new DomainException('La verifica è scaduta. Riprova dalla richiesta.');
  if(!staffReconciliationVerifyFactor((int)$proposal['user_id'],(int)$proposal['user_version'],field('code',64),true)){
   http_response_code(403);
   $message='<p class=alert role=alert>Codice non valido, scaduto o già utilizzato.</p>';
  }else{
   $_SESSION['staff_reconciliation']['stage']='mfa_verified';
   $result=staffReconciliationComplete((int)$proposal['id'],(int)$proposal['account_id'],(int)$proposal['identity_id']);
   if(!$result){
    flash('La proposta è cambiata o scaduta. Il tuo accesso partecipante rimane attivo.');
    participantReconciliationContinue($pending['return']??null);
   }
   $user=activeStaff($result['user_id'],$result['user_version']);
   $binding=['link_id'=>$result['link_id'],'account_id'=>$result['account_id'],
    'account_version'=>$result['account_version'],'identity_id'=>$result['identity_id']];
   $account=one('SELECT * FROM portal_accounts WHERE id=? AND password_version=? AND NOT test_only AND NOT email_unverified',
    [$result['account_id'],$result['account_version']]);
   if(!$user||!$account||!staffHasOperationalRole($user)||!staffOidcBindingValid($result['user_id'],$binding)){
    flash('Collegamento registrato, ma le abilitazioni sono cambiate. Accedi nuovamente.');
    amvRedirect('participant-home');
   }
   revokeOperatorToken();
   signIn($user+['version'=>$result['user_version']],['staff_oidc'=>$binding,'admin_mfa_verified'=>true]);
   setParticipantSession($account,['id'=>$result['user_id'],'version'=>$result['user_version']]);
   if(!empty($pending['return']['event_id'])){
    $return=$pending['return'];
    continueParticipantSignIn((int)$return['event_id'],$return['route'],$return['invite']??null,$return['room']??null);
   }
   flash('Collegamento operativo verificato.');
   amvRedirect('areas');
  }
 }
 $mfa=participantReconciliationPending('mfa')!==null;
 if(!$mfa){
  $pending=['proposal_id'=>(int)$proposal['id'],'account_id'=>(int)$proposal['account_id'],
   'identity_id'=>(int)$proposal['identity_id'],'reference'=>bin2hex(random_bytes(24)),
   'expires'=>time()+PARTICIPANT_OIDC_ATTEMPT_SECONDS,'stage'=>'start'];
  $_SESSION['staff_reconciliation']=$pending;
 }
 $roles=json_decode($proposal['roles'],true,flags:JSON_THROW_ON_ERROR);
 $content='<p>'.h('Ruoli proposti: '.staffReconciliationRolesText($roles)).'</p>'.
  '<p>La richiesta non modifica le iscrizioni prive di identità verificata.</p>';
 if($mfa){
  $content='<p>Inserisci il codice della tua app di autenticazione per accedere alle aree operative.</p>'.
   post('participant-oidc-reconcile').'<input type=hidden name=action value=verify>'.
   in('Codice MFA operativo','code','','text',true,'autocomplete=one-time-code maxlength=64').
   button('Accedi').'</form>'.post('participant-oidc-reconcile').
   '<input type=hidden name=action value=continue>'.button('Continua come partecipante','secondary').'</form>';
 }else{
  $content.='<p>Per continuare, accedi nuovamente al provider già associato al profilo.</p>'.
   post('participant-oidc-start').'<input type=hidden name=action value=reconcile>'.
   '<input type=hidden name=source value=participant-oidc-reconcile>'.
   '<input type=hidden name=reference value="'.h($pending['reference']).'">'.
   '<input type=hidden name=provider value="'.h($proposal['provider']).'">'.
   button('Continua con '.PARTICIPANT_OIDC_PROVIDER_DETAILS[$proposal['provider']]['label']).'</form>';
 }
 page('Richiesta di accesso operativo',heading('Richiesta di accesso operativo').
  '<section class="surface setup">'.$message.$content.'</section>',['noindex'=>true]);
}

function participantReconciliationCallback(array $attempt,object $claims): never {
 $context=participantOidcAttemptContext($attempt);
 $proposal=participantReconciliationPending('start');
 $pending=$_SESSION['staff_reconciliation']??[];
 $reference=$context['staff_reconciliation']??null;
 $reason=participantOidcRecentAuthReason($claims,$context['started_at']??null);
 if(!$proposal||!is_string($reference)||!hash_equals($pending['reference']??'',$reference))
  $reason='invalid_link_context';
 elseif($attempt['provider']!==$proposal['provider']||$claims->iss!==$proposal['issuer']||$claims->sub!==$proposal['subject'])
  $reason='identity_mismatch';
 if($reason!==null){
  participantOidcStaffLinkDiagnostic($attempt['provider'],'rejected',$reason);
  flash('Non è stato possibile verificare l’identità o un accesso recente al provider. La richiesta resta in attesa; il tuo accesso partecipante rimane attivo.');
  participantReconciliationContinue();
 }
 $_SESSION['staff_reconciliation']['stage']='mfa';
 amvRedirect('participant-oidc-reconcile');
}

function participantOidcStart(bool $isPost): never {
 if(!$isPost)error(405,'Operazione non disponibile.');
 $provider=field('provider',16);
 if(!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true)||!participantOidcProviderAvailable($provider))
  error(503,'Questo accesso non è disponibile.');
 $action=field('action',16);
 if(!in_array($action,['login','register','staff-link','reconcile'],true))error(400,'Operazione non disponibile.');
 if($action==='reconcile')error(403,'Accedi normalmente con il provider per completare un collegamento compatibile.');
 if($action==='register'&&!participantOidcRegistrationEnabled())
  error(503,'La registrazione con questo provider non è disponibile.');
 $source=field('source',32);
 if(($action==='login'&&$source!=='participant-login')||($action==='register'&&$source!=='participant-register')||
  ($action==='staff-link'&&$source!=='participant-oidc-staff-link')||
  ($action==='reconcile'&&$source!=='participant-oidc-reconcile'))
  error(400,'Operazione non disponibile.');
 $linkPending=null;
 if($action==='staff-link'){
  $linkPending=participantOidcStaffLinkPending();
  if(!$linkPending||!hash_equals($linkPending['reference'],field('reference',48)))
   error(403,'Richiesta di collegamento scaduta. Riprova.');
 }
 $reconciliation=null;
 if($action==='reconcile'){
  $reconciliation=participantReconciliationPending('start');
  if(!$reconciliation||$provider!==$reconciliation['provider']||
   !hash_equals($_SESSION['staff_reconciliation']['reference'],field('reference',48)))
   error(403,'Richiesta di riconciliazione scaduta. Riprova.');
 }
 participantOidcAuthorize($provider,$action,$source,$linkPending,$reconciliation);
}

function participantOidcAuthorize(string $provider,string $action,string $source,?array $linkPending,?array $reconciliation): never {
 $binding=participantOidcBrowserBinding();
 $ip=$_SERVER['REMOTE_ADDR']??'';
 if(!rateAttempt('participant-oidc-session',$binding,10)||
  !rateAttempt('participant-oidc-ip',is_string($ip)?$ip:'',60))
  error(429,'Troppi tentativi. Riprova tra dieci minuti.');
 $config=participantOidcProviderConfiguration($provider);
 if(!$config)error(503,'Questo accesso non è configurato.');
 $client=participantOidcClient($provider,$config);
 if($linkPending!==null||$reconciliation!==null){
  $params=['prompt'=>'login','max_age'=>'0'];
  if($provider==='google')$params['claims']='{"id_token":{"auth_time":{"essential":true}}}';
  $client->addAuthParam($params);
 }
 $authorization=$client->captureAuthorizationRequest();
 $context=$linkPending!==null?['staff_link'=>$linkPending['reference'],'started_at'=>time()]:
  ($reconciliation!==null?['staff_reconciliation'=>$_SESSION['staff_reconciliation']['reference'],'started_at'=>time()]:
   participantOidcReturnContext());
 if($linkPending!==null||$reconciliation!==null){$action='login';$source='participant-login';}
 $context['started_at']??=time();
 $attemptExpires=time()+PARTICIPANT_OIDC_ATTEMPT_SECONDS;
 atomic(function()use($binding,$provider,$action,$source,$authorization,$context,$attemptExpires){
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$binding]);
  query('DELETE FROM portal_oidc_attempts WHERE expires_at<=clock_timestamp()');
  if((int)one('SELECT count(*) AS n FROM portal_oidc_attempts WHERE browser_binding=?',[$binding])['n']>=5)
   throw new DomainException('Hai già avviato troppi accessi. Riprova dopo aver completato o chiuso una scheda.');
  if(!participantOidcFeatureEnabled($provider,true))throw new DomainException('Questo accesso non è più disponibile.');
  if($action==='register'&&!participantOidcRegistrationEnabled(true))
   throw new DomainException('La registrazione con questo provider non è disponibile.');
  query('INSERT INTO portal_oidc_attempts(state_hash,browser_binding,provider,action,source_route,nonce,code_verifier,
   portal_account_id,account_version,return_context,expires_at)
   VALUES(?,?,?,?,?,?,?,?,?,CAST(? AS jsonb),to_timestamp(?))',
   [hash('sha256',$authorization['state']),$binding,$provider,$action,$source,$authorization['nonce'],
    $authorization['code_verifier'],null,null,
    json_encode($context,JSON_THROW_ON_ERROR),$attemptExpires]);
 });
 header('Location: '.$authorization['url'],true,302);
 exit;
}

function participantOidcCompleteStaffLink(array $attempt,object $claims): never {
 $context=participantOidcAttemptContext($attempt);
 $pending=participantOidcStaffLinkPending();
 $user=me();
 $reference=$context['staff_link']??null;
 $reason=participantOidcRecentAuthReason($claims,$context['started_at']??null);
 if(!$pending||!$user||!is_string($reference)||!hash_equals($pending['reference'],$reference)||
  !is_int($context['started_at']??null)||$context['started_at']<=0)
  $reason='invalid_link_context';
 if($reason!==null){
  unset($_SESSION['staff_oidc_link']);
  participantOidcStaffLinkDiagnostic($attempt['provider'],'rejected',$reason);
  error(403,'Non è stato possibile verificare un accesso recente al provider. Ripeti il collegamento o richiedi una verifica assistita. Puoi continuare ad accedere con password e verifica in due passaggi.');
 }
 unset($_SESSION['staff_oidc_link']);
 try{atomic(function()use($attempt,$claims,$user){
  if(!participantOidcFeatureEnabled($attempt['provider'],true))
   throw new DomainException('Provider non disponibile. Riprova.');
  participantOidcLockIdentity($attempt['provider'],$claims->iss,$claims->sub);
  $identity=one('SELECT id,portal_account_id FROM portal_external_identities
   WHERE provider=? AND issuer=? AND subject=?',[$attempt['provider'],$claims->iss,$claims->sub]);
  if(!$identity)throw new DomainException('Il provider non è collegato a un profilo partecipante. Richiedi una verifica assistita.');
  query('SELECT pg_advisory_xact_lock(68170425)');
  if(staffAutomaticRevocationBlocks((int)$identity['portal_account_id'],(int)$user['id']))
   throw new DomainException('Collegamento non disponibile. Richiedi una verifica assistita.');
  staffOidcBind((int)$identity['portal_account_id'],(int)$user['id']);
  if(!one('SELECT 1 FROM portal_external_identities WHERE id=? AND portal_account_id=?
   AND provider=? AND issuer=? AND subject=? FOR UPDATE',
   [$identity['id'],$identity['portal_account_id'],$attempt['provider'],$claims->iss,$claims->sub]))
   throw new DomainException('Identità non più disponibile. Richiedi una verifica assistita.');
  $current=one('SELECT id,admin FROM users WHERE id=? AND version=? AND active AND NOT test_only FOR UPDATE',
   [$user['id'],$_SESSION['version']]);
  if(!$current||!staffHasOperationalRole($current)||
   (staffRequiresMfa($current)&&($_SESSION['admin_mfa_verified']??false)!==true))
   throw new DomainException('Abilitazione non più disponibile.');
  audit('collegamento accesso social operativo');
 });}catch(DomainException $exception){
  participantOidcStaffLinkDiagnostic($attempt['provider'],'rejected','link_conflict_or_unavailable');
  throw $exception;
 }
 participantOidcStaffLinkDiagnostic($attempt['provider'],'linked','none');
 $status=flag($user['admin'])?adminEnrollmentStatus((int)$user['id']):null;
 flash($status&&$status['conflicts']?
  'Profilo collegato. Alcune iscrizioni automatiche richiedono una verifica assistita: controlla gli eventi indicati.':
  'Profilo partecipante collegato. Le credenziali operative rimangono disponibili.');
 amvRedirect('areas');
}

function participantOidcStaffLinkDiagnostic(string $provider,string $outcome,string $reason): void {
 $provider=in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true)?$provider:'unknown';
 error_log('AMV OIDC staff link: provider='.$provider.' outcome='.$outcome.' reason='.$reason);
}

function participantReconciliationContinue(?array $return=null): never {
 $return??=$_SESSION['staff_reconciliation']['return']??null;
 unset($_SESSION['staff_reconciliation']);
 if(is_array($return)&&!empty($return['event_id']))
  continueParticipantSignIn((int)$return['event_id'],$return['route']??'participant-enrol',
   $return['invite']??null,$return['room']??null);
 amvRedirect('participant-home');
}

function participantReconciliationFailure(string $provider,string $reason): never {
 participantOidcStaffLinkDiagnostic($provider,'rejected',$reason);
 flash('Verifica del provider non completata. La richiesta resta in attesa e il tuo accesso partecipante rimane attivo.');
 participantReconciliationContinue();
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
 if(!in_array($attempt['action'],['login','register'],true)){
  flash('Questa operazione non è più disponibile. Continua con email.');
  amvRedirect('participant-login');
 }
 $source=$attempt['source_route'];
 $staffLink=array_key_exists('staff_link',participantOidcAttemptContext($attempt));
 $reconciliation=array_key_exists('staff_reconciliation',participantOidcAttemptContext($attempt));
 if(isset($_GET['error'])){
  if($reconciliation)participantReconciliationFailure($provider,'authorization_error');
  if($staffLink){
   unset($_SESSION['staff_oidc_link']);
   $reason=($_GET['error']??null)==='invalid_request'?'authorization_invalid_request':
    (($_GET['error']??null)==='access_denied'?'authorization_denied':'authorization_error');
   participantOidcStaffLinkDiagnostic($provider,'rejected',$reason);
   flash('Accesso al provider non completato. Riprova o richiedi una verifica assistita; l’accesso con password e verifica in due passaggi resta disponibile.');
   amvRedirect('areas');
  }
  flash('Accesso annullato. Il tuo account non è stato modificato.');
  amvRedirect($source==='participant-profile'?'participant-profile':'participant-login');
 }
 $code=$_GET['code']??null;
 if(!is_string($code)||$code===''||strlen($code)>4096){
  if($reconciliation)participantReconciliationFailure($provider,'authorization_code_invalid');
  if($staffLink){
   unset($_SESSION['staff_oidc_link']);
   participantOidcStaffLinkDiagnostic($provider,'rejected','authorization_code_invalid');
   flash('Accesso al provider non completato. Riprova o richiedi una verifica assistita; l’accesso con password e verifica in due passaggi resta disponibile.');
   amvRedirect('areas');
  }
  flash('Accesso non completato. Continua con email.');
  amvRedirect($source==='participant-profile'?'participant-profile':'participant-login');
 }
 if(!participantOidcFeatureEnabled($provider)||!participantOidcProviderReady($provider)){
  if($reconciliation)participantReconciliationFailure($provider,'provider_unavailable');
  if($staffLink){
   unset($_SESSION['staff_oidc_link']);
   participantOidcStaffLinkDiagnostic($provider,'rejected','provider_unavailable');
   flash('Accesso al provider non disponibile. Riprova o richiedi una verifica assistita; l’accesso con password e verifica in due passaggi resta disponibile.');
   amvRedirect('areas');
  }
  flash('Questo accesso non è più disponibile. Continua con email.');
  amvRedirect($source==='participant-profile'?'participant-profile':'participant-login');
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
  if($reconciliation)participantReconciliationFailure($provider,'token_validation_or_exchange');
  if($staffLink){
   unset($_SESSION['staff_oidc_link']);
   participantOidcStaffLinkDiagnostic($provider,'rejected','token_validation_or_exchange');
   flash('Accesso al provider non completato. Riprova o richiedi una verifica assistita; l’accesso con password e verifica in due passaggi resta disponibile.');
   amvRedirect('areas');
  }
  flash('Accesso con il provider non riuscito. Continua con email.');
  amvRedirect($source==='participant-profile'?'participant-profile':'participant-login');
 }
 $issuer=$claims->iss;
 $subject=$claims->sub;
 if($staffLink)
  participantOidcCompleteStaffLink($attempt,$claims);
 if($reconciliation)
  participantReconciliationFailure($provider,'independent_verification_required');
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
    flash('Per usare un altro provider, esci e riparti dalla pagina di accesso.');
    amvRedirect('participant-login');
   }
  }
 }
 $staff=participantOidcStaffAccount($provider,$issuer,$subject);
 if(!$staff&&participantOidcIdentityAccount($provider,$issuer,$subject)&&
  staffTrustLegacyIdentity($provider,$issuer,$subject)){
  $staff=participantOidcStaffAccount($provider,$issuer,$subject);
 }
 if($staff){
  $context=participantOidcAttemptContext($attempt);
  $binding=[
   'link_id'=>(int)$staff['link_id'],'account_id'=>(int)$staff['account_id'],
   'account_version'=>(int)$staff['account_version'],'identity_id'=>(int)$staff['identity_id'],
  ];
  $return=[
   'event_id'=>(int)($context['event_id']??0),'route'=>$context['route']??'participant-enrol',
   'invite'=>$context['invite']??null,'room'=>$context['room']??null,
  ];
  if(!staffOidcBindingValid((int)$staff['id'],$binding)||!staffHasOperationalRole($staff))
   throw new DomainException('Abilitazione non più disponibile.');
  $account=one('SELECT * FROM portal_accounts WHERE id=? AND password_version=? AND NOT test_only AND NOT email_unverified',
   [$binding['account_id'],$binding['account_version']])??throw new DomainException('Profilo non più disponibile.');
  revokeOperatorToken();
  signIn($staff,['staff_oidc'=>$binding]);
  setParticipantSession($account,['id'=>(int)$staff['id'],'version'=>(int)$staff['version']]);
  continueParticipantSignIn($return['event_id'],$return['route'],$return['invite'],$return['room']);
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
  !one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=?',[$candidate['id']])){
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
 if($candidate){
  flash('Questo profilo non è disponibile per il collegamento. Continua con email Eventizer.');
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
 $names=['first_name'=>participantOidcNameClaim($claims->given_name??null),
  'last_name'=>participantOidcNameClaim($claims->family_name??null)];
 if($names['first_name']===''||$names['last_name']===''){
  try{$names=$client->registrationNameClaims($claims);}
  catch(DomainException|\Jumbojett\OpenIDConnectClientException $exception){
   error_log('AMV OIDC optional UserInfo rejected: '.$provider.' '.$exception::class);
  }
 }
 $registrations[$reference]=[
  'provider'=>$provider,'issuer'=>$issuer,'subject'=>$subject,
  'provider_email'=>participantOidcNormalizeEmail($claims->email??null),
  'first_name'=>$names['first_name'],'last_name'=>$names['last_name'],
  'context'=>participantOidcAttemptContext($attempt),'source_route'=>$source,
  'expires_at'=>time()+PARTICIPANT_OIDC_ATTEMPT_SECONDS,
 ];
 $_SESSION['participant_oidc_registrations']=$registrations;
 amvRedirect('participant-oidc-register',['ref'=>$reference]);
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
  post('participant-oidc-verify-link',['ref'=>$pending['reference']]).'<input type=hidden name=reference value="'.h($pending['reference']).'">'.
  '<div class=row><button name=action value=confirm>Collega account</button>'.
  '<button class=secondary name=action value=cancel>Continua con email</button></div></form></section>';
}

function participantOidcConfirmLink(bool $isPost): void {
 $reference=$_GET['ref']??null;
 if(!is_string($reference)||!preg_match('/\A[a-f0-9]{48}\z/',$reference))
  throw new DomainException('Richiesta di collegamento non valida.');
 $pending=$_SESSION['participant_oidc_pending_links'][$reference]??null;
 if(!is_array($pending)||empty($pending['return_to_login'])||(int)($pending['expires_at']??0)<=time())
  throw new DomainException('La richiesta di collegamento è scaduta.');
 $account=participantOidcCurrentAccount();
 if(!$account||!participantOidcRecentlyAuthenticated($account)||
  ($_SESSION['participant']['auth_method']??null)!=='email'||
  (int)$account['id']!==(int)$pending['account_id']||
  (int)$account['password_version']!==(int)$pending['account_version'])
  throw new DomainException('Per collegare un metodo, accedi di nuovo con il tuo account Eventizer.');
 if(!$isPost){
  page('Collega account',heading('Collega account').participantOidcLinkConfirmation($pending),['noindex'=>true]);
  return;
 }
 if(!hash_equals($reference,field('reference',48)))throw new DomainException('Richiesta di collegamento non valida.');
 $action=field('action',16);
 if($action==='cancel'){
  unset($_SESSION['participant_oidc_pending_links'][$reference]);
  clearParticipantSession();
  participantOidcRestoreReturnContext($pending['context']);
  flash('Il tuo account non è stato collegato a '.PARTICIPANT_OIDC_PROVIDER_DETAILS[$pending['provider']]['label'].
   '. Per continuare, accedi con la tua email e il codice Eventizer.');
  amvRedirect('participant-login');
 }
 if($action!=='confirm')throw new DomainException('Operazione non disponibile.');
 $linked=atomic(fn()=>participantOidcAttachIdentity($account,$pending['provider'],$pending['issuer'],$pending['subject']));
 unset($_SESSION['participant_oidc_pending_links'][$reference]);
 participantOidcRestoreReturnContext($pending['context']);
 flash($linked?'Metodo di accesso collegato. L’avviso è stato accodato al recapito principale.':'Questo metodo era già collegato.');
 $context=$pending['context'];
 continueParticipantSignIn((int)$context['event_id'],$context['route'],$context['invite'],$context['room']);
}

function participantOidcClearAttempts(): void {
 $binding=$_SESSION['participant_oidc_binding']??null;
 if(is_string($binding)&&preg_match('/\A[a-f0-9]{64}\z/',$binding))
  query('DELETE FROM portal_oidc_attempts WHERE browser_binding=?',[$binding]);
 unset($_SESSION['participant_oidc_binding'],$_SESSION['participant_oidc_registrations'],
  $_SESSION['participant_oidc_pending_links']);
}

function participantOidcRoute(string $route,bool $isPost): void {
 if($route==='participant-oidc-reconcile'){
  flash('Accedi normalmente con il provider per completare un collegamento compatibile.');
  participantReconciliationContinue();
 }
 if($route==='participant-oidc-start'){participantOidcStart($isPost);return;}
 if($route==='participant-oidc-staff-link'){participantOidcStaffLinkPage($isPost);return;}
 if(in_array($route,['participant-oidc-link-start','participant-oidc-link-confirm','participant-oidc-unlink'],true))
  error(404,'Pagina non disponibile.');
 if($route==='participant-oidc-merge'){
  participantOidcMergeProposal(is_string($_GET['ref']??null)?$_GET['ref']:'',$isPost);return;
 }
 if($route==='participant-oidc-register'){
  participantOidcRegistration(is_string($_GET['ref']??null)?$_GET['ref']:'',$isPost);return;
 }
 if($route==='participant-oidc-verify-link'){participantOidcConfirmLink($isPost);return;}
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

function startAutomaticStaffLogin(array $identity,array $login): void {
 $provider=$login['provider'];
 $context=$login['return'];
 $fresh=$login['fresh'];
 $proposal=staffReconciliationForParticipant();
 $candidate=automaticStaffCandidate((int)$identity['id'],(int)$identity['external_identity_id']);
 if(!$candidate&&$proposal&&one('SELECT 1 FROM users WHERE id=? AND identity_email=?',[$proposal['user_id'],$identity['identity_email']]))
  $candidate=$proposal;
 if($candidate){
  $pending=['proposal_id'=>(int)$candidate['id'],'account_id'=>(int)$identity['id'],
   'identity_id'=>(int)$identity['external_identity_id'],'reference'=>bin2hex(random_bytes(24)),
   'expires'=>time()+ADMIN_MFA_LIFETIME,'stage'=>$fresh?'mfa':'start','return'=>$context];
  if(!$candidate['id'])$pending['automatic']=$candidate;
  $_SESSION['staff_reconciliation']=$pending;
  if(!$fresh)participantOidcAuthorize($provider,'reconcile','participant-oidc-reconcile',null,$candidate);
  amvRedirect('participant-oidc-reconcile');
 }
}
