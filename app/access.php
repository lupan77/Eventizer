<?php
declare(strict_types=1);
defined('AMV') || exit;

function rateAttempt(string $scope,string $value,int $limit): bool {
 $key=hash('sha256',$scope.'|'.$value);
 $hit=one("INSERT INTO login_limits VALUES(?,1,clock_timestamp()) ON CONFLICT(key) DO UPDATE SET
   attempts=CASE WHEN login_limits.started<clock_timestamp()-interval '10 minutes' THEN 1 ELSE login_limits.attempts+1 END,
   started=CASE WHEN login_limits.started<clock_timestamp()-interval '10 minutes' THEN clock_timestamp() ELSE login_limits.started END RETURNING attempts",[$key]);
 return (int)$hit['attempts']<=$limit;
}

function desksFor(int $uid): array {
 return rows('SELECT e.id,e.slug,e.title,e.venue,e.archived,e.desk_open FROM events e JOIN users u ON u.id=?
  WHERE (e.desk_open OR e.archived OR EXISTS(SELECT 1 FROM desk_stations st WHERE st.event_id=e.id AND st.user_id=u.id))
  AND NOT e.test_only AND NOT u.test_only
  AND (EXISTS(SELECT 1 FROM desks d WHERE d.event_id=e.id AND d.user_id=u.id)
   OR EXISTS(SELECT 1 FROM event_organizers o WHERE o.event_id=e.id AND o.user_id=u.id)) ORDER BY e.start_at',[$uid]);
}

function organizesEvent(int $uid,int $eventId): bool {
 return one('SELECT 1 FROM event_organizers o JOIN events e ON e.id=o.event_id
  WHERE o.user_id=? AND o.event_id=? AND NOT e.test_only',[$uid,$eventId])!==null;
}

function canManageEvent(array $user,int $eventId): bool {
 return standard()&&(flag($user['admin'])||organizesEvent((int)$user['id'],$eventId));
}

function assignedStands(int $uid,int $eventId=0): array {
 $where=$eventId?' AND e.id=?':'';
 return rows('SELECT s.id,s.name,s.event_id,s.logo IS NOT NULL AS has_logo,e.slug,e.title,e.archived FROM sponsors s JOIN events e ON e.id=s.event_id
  JOIN sponsor_users m ON m.sponsor_id=s.id AND m.user_id=? JOIN users u ON u.id=m.user_id
  WHERE s.active AND (e.sponsors_open OR e.archived) AND NOT e.test_only
   AND NOT u.test_only'.$where.' ORDER BY e.start_at,s.name',$eventId?[$uid,$eventId]:[$uid]);
}

function staffAccounts(string $mail): array {
 return rows('SELECT id,name,email,version,admin,password_hash,test_only FROM users
  WHERE identity_email=? AND active AND NOT test_only ORDER BY id',[$mail]);
}

function staffPasswordMatches(string $mail,string $password): array {
 $key=($_SERVER['REMOTE_ADDR']??'').'|'.$mail;
 if(!rateAttempt('staff',$key,8))error(429,'Troppi tentativi. Riprova tra dieci minuti.');
 $users=array_filter(staffAccounts($mail),fn($user)=>$user['password_hash']!==null&&staffRequiresMfa($user));
 if(!$users)password_verify($password,'$2y$10$RWcN6U8xQ7uk5Qmu11lRuuf9RvetpV4/vpiZn3fGl/7mrrWrXzdFu');
 return array_filter($users,fn($user)=>password_verify($password,$user['password_hash']));
}

function resetStaffAttempts(string $mail): void {
 query('DELETE FROM login_limits WHERE key=?',[hash('sha256','staff|'.($_SERVER['REMOTE_ADDR']??'').'|'.$mail)]);
}

function staffRouteAllowed(array $user,string $route,?array $event,string $destination=''): bool {
 return match($route){
  'admin-login'=>flag($user['admin']),
  'desk-account'=>$event&&!flag($event['test_only'])&&
   (!deskRecoveryMode($event)||$destination==='desk-fast')&&deskAssignmentAllows($user,$event,[]),
  'sponsor-event'=>$event&&flag($event['sponsors_open'])&&!flag($event['archived'])&&
   assignedStands((int)$user['id'],(int)$event['id'])!==[],
  'login'=>true,
  default=>false,
 };
}

function staffLoginReturn(array $context): array {
 return match($context['route']){
  'participant-staff'=>['participant-login'],
  'desk-account'=>['desk-account',deskLoginParams($context['event'],$context['destination'])],
  'sponsor-event'=>['sponsor-event',['e'=>$context['event'],'torna-stand'=>$context['stand'],'scaduta'=>1]],
  default=>[$context['route']],
 };
}

function staffLoginAllowed(array $user,array $context): bool {
 if($context['route']==='participant-staff')return true;
 $event=$context['event']?one('SELECT * FROM events WHERE id=?',[$context['event']]):null;
 if($context['event']&&!$event)return false;
 return staffRouteAllowed($user,$context['route'],$event,$context['destination']);
}

function finishStaffLogin(array $user,array $context,bool $adminMfaVerified=false): never {
 ['route'=>$route,'event'=>$eventId,'destination'=>$destination,'stand'=>$standId]=$context;
 $params=$eventId?['e'=>$eventId]:[];
 if(in_array($route,['desk-account','sponsor-event'],true)){
  startOperatorSession($user,$route==='desk-account'?'desk':'sponsor',$eventId,adminMfaVerified:$adminMfaVerified);
  if($standId&&(int)(sponsorAssignment((int)$user['id'],$standId)['event_id']??0)===$eventId)
   amvRedirect('stand',$params+['s'=>$standId]);
 }else{
  signInPortalOperator($user,$adminMfaVerified);
  revokeOperatorToken();
 }
 amvRedirect($destination,$params);
}

function staffLogin(string $route,bool $isPost,int $eventId=0): void {
 $event=$eventId?event($eventId):null;
 if($route==='sponsor-event'&&(!$event||!flag($event['sponsors_open'])||flag($event['archived'])))error(404,'Area sponsor non disponibile.');
 $destination=match($route){'admin-login'=>'admin','desk-account'=>deskLoginDestination(),'sponsor-event'=>'sponsor-event',default=>'areas'};
 $recover=$route==='desk-account'&&$event&&deskRecoveryMode($event)&&$destination==='desk-fast';
 if($route==='desk-account'&&(!$event||(deskRecoveryMode($event)&&!$recover)))error(404,'Desk non disponibile.');
 $params=$eventId?['e'=>$eventId]:[];
 $standId=$route==='sponsor-event'?id('torna-stand'):0;
 $formParams=$params+match($route){
  'desk-account'=>deskLoginParams($eventId,$destination),
  'sponsor-event'=>$standId?['torna-stand'=>$standId]:[],
  default=>[],
 };
 $message=operatorExpiredNotice();
 if($isPost){
  $mail=email();
  $context=['route'=>$route,'event'=>$eventId,'destination'=>$destination,'stand'=>$standId];
  if($route==='admin-login'){
   foreach(staffPasswordMatches($mail,inputPassword('password')) as $user){
    if(!flag($user['admin']))continue;
    resetStaffAttempts($mail);
    beginAdminMfa($user,$context);
   }
  }else{
   limitLoginCodeRequests($mail);
   $users=staffAccounts($mail);
   if(count($users)===1&&staffRouteAllowed($users[0],$route,$event,$destination))
    startStaffSignIn($mail,$users[0],$context);
  }
  http_response_code(403);
  $message='<p class=alert role=alert>Credenziali non valide o accesso non abilitato.</p>';
 }
 $title=match($route){'admin-login'=>'Accesso amministrazione','desk-account'=>'Accesso desk','sponsor-event'=>'Accesso sponsor',default=>'Accesso operatori'};
 $alternate=$route==='desk-account'&&!$recover?'<p>'.a('desk-login','Usa il PIN della postazione',$formParams).'</p>':'';
 page($title,heading($title).'<section class="surface setup">'.$message.post($route,$formParams).
  in('Email','email','','email',true,'autocomplete=username').
  ($route==='admin-login'?in('Password','password','','password',true,'autocomplete=current-password'):'').
  button($route==='admin-login'?'Accedi':'Continua').'</form>'.
  ($route==='admin-login'?'<p>'.a('participant-operating-password','Imposta la prima password operativa').'</p>'.passwordResetLink():'').
  $alternate.'</section>');
}

function retryAdminEnrollments(int $userId,int $version): array {
 return atomic(function()use($userId,$version){
  query('SELECT pg_advisory_xact_lock(68170425)');
  if(!one('SELECT id FROM users WHERE id=? AND version=? AND admin AND active AND NOT test_only FOR UPDATE',[$userId,$version]))
   throw new DomainException('Sessione amministratore non più autorizzata.');
  if(!one('SELECT l.id FROM staff_portal_links l JOIN portal_accounts a ON a.id=l.portal_account_id
   WHERE l.user_id=? AND NOT a.test_only AND NOT a.email_unverified FOR SHARE OF l,a',[$userId]))
   throw new DomainException('Collega prima un profilo partecipante verificato.');
  return syncAdminEventRegistrations(userId:$userId);
 });
}

function staffAreas(bool $isPost=false): void {
 $u=me();
 if(!$u||!standard())amvRedirect('login');
 if($isPost){
  if(field('action')!=='retry-admin-enrollments'||!flag($u['admin'])||flag($u['test_only']))error(403,'Operazione non disponibile.');
  $conflicts=retryAdminEnrollments((int)$u['id'],(int)($_SESSION['version']??-1));
  flash($conflicts?'Alcune iscrizioni richiedono una verifica assistita. Controlla gli eventi indicati.':
   'Iscrizioni automatiche aggiornate.');
  amvRedirect('areas');
 }
 $html=heading('Aree operative',$u['name']).'<div class=cards>'.(flag($u['admin'])?'<article class=surface><h2>Amministrazione</h2>'.a('admin','Gestisci eventi e utenti',[],'button').'</article>':'');
 if(flag($u['admin'])&&!flag($u['test_only'])){
  $status=adminEnrollmentStatus((int)$u['id']);
  $html.='<article class=surface><h2>Iscrizioni automatiche Staff</h2>';
  if(!$status['linked'])$html.='<p>Le iscrizioni automatiche sono in attesa di un profilo partecipante verificato e collegato. Gli eventi restano gestibili.</p>';
  else{
   if($status['conflicts']){
    $html.='<p role=alert>Questi eventi richiedono una verifica assistita prima dell’iscrizione automatica:</p><ul>';
    foreach($status['conflicts'] as $event)$html.='<li>'.h($event['title']).'</li>';
    $html.='</ul>';
   }
   if($status['pending']){
    $html.='<p>Iscrizioni da recuperare:</p><ul>';
    foreach($status['pending'] as $event)$html.='<li>'.h($event['title']).'</li>';
    $html.='</ul>';
   }
   if(!$status['pending']&&!$status['conflicts'])$html.='<p>Le iscrizioni automatiche sono aggiornate.</p>';
   else $html.=post('areas').'<input type=hidden name=action value=retry-admin-enrollments>'.
    button('Riprova iscrizioni automatiche').'</form>';
  }
  $html.='</article>';
 }
 if(!flag($u['admin'])&&hasOrganizerEvents((int)$u['id']))
  $html.='<article class=surface><h2>Organizer</h2>'.a('admin-assigned-events','Eventi assegnati',[],'button').'</article>';
 foreach(desksFor((int)$u['id']) as $event){
  routeEvent($event);
  $html.='<article class=surface><h2>'.h($event['title']).'</h2>'.
   deskAreaLink($event).'</article>';
 }
 foreach(assignedStands((int)$u['id']) as $stand){
  routeEvent(['id'=>$stand['event_id'],'slug'=>$stand['slug']]);
  $html.='<article class=surface>'.sponsorMark($stand,'stand-logo',(int)$stand['event_id']).'<p>'.h($stand['title']).'</p>'.a('stand','Apri area sponsor',['s'=>$stand['id'],'e'=>$stand['event_id']],'button').'</article>';
 }
 if(staffHasOperationalRole($u)&&!isset($_SESSION['staff_oidc']))
  $html.='<article class=surface><h2>Accesso social operativo</h2>'.
   '<p>Collega un profilo partecipante già associato a un provider.</p>'.
   a('participant-oidc-staff-link','Collega profilo',[],'button secondary').'</article>';
 page('Aree operative',$html.'</div>');
}

function staffNavigation(string $identity): string {
 if(!isset($GLOBALS['db']))return '';
 $staff=standard()?me():null;
 if(!$staff)return '';
 if(strtolower(trim($staff['email']))!==$identity){
  $participant=$_SESSION['participant']??null;
  if(!isset($_SESSION['staff_oidc'])||!is_array($participant)||($participant['email']??null)!==$identity||
   ($participant['operator']??null)!==['id'=>(int)$staff['id'],'version'=>(int)$_SESSION['version']])return '';
 }
 $uid=(int)$staff['id'];
 $deskLink=desksFor($uid)?primaryNavLink('desk-index','Desk','desk'):'';
 if($deskLink===''&&$GLOBALS['area']==='desk'&&id('e')&&flag($staff['admin']))
  $deskLink=primaryNavLink('desk','Desk','desk',['e'=>id('e')]);
 return $deskLink.
  (assignedStands($uid)?primaryNavLink('sponsor-index','Sponsor','sponsor'):'').
  (flag($staff['admin'])?primaryNavLink('admin','Admin','admin'):
   (hasOrganizerEvents($uid)?primaryNavLink('admin-assigned-events','Eventi assegnati','admin'):''));
}

function sponsorArea(string $route,bool $isPost): void {
 $user=me();$eventId=id('e');
 if($route==='sponsor-index'){
  if($isPost)error(405,'Apri il collegamento sponsor del tuo evento.');
  if(!$user||!standard()){
   page('Area sponsor',heading('Area sponsor').'<section class=surface><p>Apri il collegamento sponsor dell’evento ricevuto dall’organizzatore.</p></section>');
   return;
  }
  $events=[];
  foreach(assignedStands((int)$user['id'],(int)($_SESSION['operator_scope'][1]??0)) as $stand)
   $events[$stand['event_id']]=$stand;
  $html=heading('Area sponsor').'<div class=cards>';
  foreach($events as $stand){
   routeEvent(['id'=>$stand['event_id'],'slug'=>$stand['slug']]);
   $html.='<section class=surface><h2>'.h($stand['title']).'</h2>'.
    a('sponsor-event',flag($stand['archived'])?'Consulta archivio':'Apri evento',['e'=>$stand['event_id']],'button').'</section>';
  }
  if(!$events)$html.='<p>Nessun evento assegnato.</p>';
  page('Area sponsor',$html.'</div>');return;
 }
 $event=event($eventId);
 $archived=flag($event['archived']);
 if($archived?($isPost||!$user||!standard()):!flag($event['sponsors_open']))error(404,'Area sponsor non disponibile.');
 if($isPost||!$user||!standard()||(!$archived&&($_GET['scaduta']??null)==='1')){
  if(!$isPost&&!$user&&(isset($_SESSION['operator_scope'])||operatorCookieHash()!==null))$_GET['scaduta']='1';
  staffLogin('sponsor-event',$isPost,$eventId);return;
 }
 $stands=assignedStands((int)$user['id'],$eventId);
 if($archived&&!$stands)error(404,'Area sponsor non disponibile.');
 if(count($stands)===1){
  $id=(int)$stands[0]['id'];
  $_GET['s']=(string)$id;
  $GLOBALS['stand_events'][$id]=$eventId;
  stand('stand',false);return;
 }
 $html=heading('Area sponsor',$stands?$event['title']:'').'<div class="cards sponsor-area">';
 foreach($stands as $stand){
  $html.='<section class=surface>'.sponsorMark($stand,'stand-logo',$eventId).a('stand','Apri stand',['s'=>$stand['id'],'e'=>$eventId],'button').'</section>';
 }
 if(!$stands)$html.='<section class=surface><p>Questo account non ha stand assegnati per l’evento.</p>'.
  post('logout',['area'=>'sponsor','e'=>$eventId]).button('Accedi con un altro account').'</form></section>';
 page('Area sponsor',$html.'</div>');
}
