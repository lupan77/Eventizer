<?php
declare(strict_types=1);
defined('AMV') || exit;
const STORAGE = __DIR__.'/../storage';
const STATE = STORAGE.'/config.php';
const PRODUCT_NAME = 'Eventizer';
const PRODUCT_URL = 'https://eventizer.it';
const EVENT_FEEDBACK_DEFAULT_DELAY_MINUTES=120;
const PASSWORD_RULES = 'Almeno 10 caratteri, con una maiuscola, un numero e un carattere speciale tra . , - _ ! @ # ? $ % & * + ; : =';
date_default_timezone_set('Europe/Rome');

function h(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function amvRedirect(string $route, array $params=[]): never {header('Location: '.url($route,$params),true,303);exit;}
function field(string $name,int $limit=500): string {
 $v=$_POST[$name]??''; if(!is_string($v) || strlen($v)>$limit) throw new DomainException('Controlla la lunghezza dei campi.');
 return trim($v);
}
function nameField(string $name): string {
 $value=field($name,400);
 if(!mb_check_encoding($value,'UTF-8')||str_contains($value,"\0")||mb_strlen($value,'UTF-8')>100)
  throw new DomainException('Controlla la lunghezza e il contenuto di nome e cognome.');
 return $value;
}
function inputPassword(string $name,int $limit=72): string {
 $v=$_POST[$name]??''; if(!is_string($v) || strlen($v)>$limit || str_contains($v,"\0")) throw new DomainException('Password non valida.');
 return $v;
}
function makePassword(string $name): string {
 $v=inputPassword($name);
 if(!preg_match('/\A.{10,}\z/us',$v)||!preg_match('/\p{Lu}/u',$v)||!preg_match('/[0-9]/',$v)||
  !strpbrk($v,'.,-_!@#?$%&*+;:='))throw new DomainException(PASSWORD_RULES);
 return password_hash($v,PASSWORD_DEFAULT);
}
function newPasswordInput(string $label='Nuova password',bool $required=true): string {
 return in($label,'password','','password',$required,'autocomplete=new-password minlength=10').
  '<p class=muted>'.h(PASSWORD_RULES).'</p>';
}
function email(): string {
 $v=strtolower(field('email',254));if(!filter_var($v,FILTER_VALIDATE_EMAIL)) throw new DomainException('Inserisci un indirizzo email valido.');return $v;
}
function db(array $c,?string $dbName=null,?string $user=null,?string $password=null): PDO {
 return new PDO('pgsql:host='.$c['host'].';port='.$c['port'].';dbname='.($dbName??$c['name']).
  ';sslmode='.$c['tls'].(!empty($c['ca'])?";sslrootcert='".$c['ca']."'":''),
  $user??$c['user'],$password??$c['password'],[
   PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
   PDO::ATTR_EMULATE_PREPARES=>false,
   PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
   PDO::ATTR_TIMEOUT=>6,
  ]);
}
function query(string $sql,array $args=[]): PDOStatement {
 global $db;
 $st=$db->prepare($sql);$st->execute($args);return $st;
}
function one(string $sql,array $args=[]): ?array {return query($sql,$args)->fetch()?:null;}
function rows(string $sql,array $args=[]): array {return query($sql,$args)->fetchAll();}
function eventPersonKey(): string {
 return "coalesce('email:'||nullif(a.identity_email,''),'email:'||nullif(lower(btrim(p.email)),''),'persona:'||p.id)";
}
function flag(mixed $v): bool {return $v===true || $v===1 || $v==='1' || $v==='t';}
function requireVerifiedLegacyBooking(int $eventId,array $account): void {
 if(flag($account['email_unverified'])&&one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id IS NULL
  AND lower(btrim(email))=? LIMIT 1',[$eventId,$account['identity_email']]))
  throw new DomainException('Esiste già un’iscrizione con questa email. Verifica l’indirizzo e riprova.');
}
function eventCompleted(array $event): bool {
 return flag($event['manually_completed']??false)||strtotime($event['end_at'])<=time();
}
function atomic(callable $fn): mixed {
 global $db;$db->beginTransaction();
 try{$result=$fn();$db->commit();return $result;}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function event(int $id): array {
 global $area;
 $event=one('SELECT * FROM events WHERE id=?',[$id])??error(404,'Evento non trovato.');
 if(in_array($area??null,['desk','sponsor'],true)&&flag($event['test_only']))
  error(404,'Evento storico non disponibile.');
 routeEvent($event);
 return $event;
}
function me(): ?array {
 static $resolved=false,$user=null;
 if($resolved)return $user;
 $resolved=true;
 if(!isset($_SESSION['uid'])||(isset($_SESSION['operator_scope'])&&empty($GLOBALS['operatorScopeValid'])))return null;
 $user=activeStaff((int)$_SESSION['uid'],(int)$_SESSION['version']);
 if(!$user&&isset($_SESSION['staff_oidc']))clearStaffSession();
 if($user){
  if(isset($_SESSION['staff_oidc'])&&
   (isset($_SESSION['pin_event'])||isset($_SESSION['operator_scope'])||!staffHasOperationalRole($user)||
    !staffOidcBindingValid((int)$user['id'],$_SESSION['staff_oidc']))){
   $user=null;
   clearStaffSession();
  }elseif(isset($_SESSION['pin_event']))$user['admin']=false;
  elseif(!isset($_SESSION['staff_oidc'])&&staffRequiresMfa($user)&&
   ($_SESSION['admin_mfa_verified']??false)!==true)$user=null;
 }
 return $user;
}
function staffOidcBindingValid(int $userId,mixed $binding): bool {
 if(!is_array($binding)||!isset($binding['link_id'],$binding['account_id'],$binding['identity_id'],$binding['account_version']))
  return false;
 return one('SELECT 1 FROM staff_portal_links l JOIN portal_accounts a ON a.id=l.portal_account_id
  JOIN portal_external_identities i ON i.portal_account_id=a.id
  WHERE l.id=? AND l.user_id=? AND a.id=? AND a.password_version=? AND NOT a.test_only
   AND NOT a.email_unverified AND i.id=?',
  [(int)$binding['link_id'],$userId,(int)$binding['account_id'],
   (int)$binding['account_version'],(int)$binding['identity_id']])!==null;
}
function activeStaff(int $uid,int $version): ?array {
 return one('SELECT id,name,email,admin,test_only FROM users WHERE id=? AND active AND version=? AND NOT test_only',[$uid,$version]);
}
function hasOrganizerEvents(int $uid): bool {
 return one('SELECT 1 FROM event_organizers o JOIN events e ON e.id=o.event_id
  WHERE o.user_id=? AND NOT e.test_only LIMIT 1',[$uid])!==null;
}
function staffRequiresMfa(array $user): bool {
 return flag($user['admin'])||hasOrganizerEvents((int)$user['id']);
}
function staffHasOperationalRole(array $user): bool {
 if(staffRequiresMfa($user))return true;
 return one('SELECT 1 FROM desks d JOIN events e ON e.id=d.event_id
  WHERE d.user_id=? AND NOT e.test_only
  UNION ALL SELECT 1 FROM sponsor_users su JOIN sponsors s ON s.id=su.sponsor_id
   JOIN events e ON e.id=s.event_id WHERE su.user_id=? AND s.active AND NOT e.test_only LIMIT 1',
  [(int)$user['id'],(int)$user['id']])!==null;
}
function standard(): bool {return !isset($_SESSION['pin_event']);}
function admin(): array {
 $u=me();
 if(!$u)amvRedirect('admin-login');
 if(!standard()||!flag($u['admin']))error(403,'Questa pagina è riservata agli amministratori.');
 return $u;
}
function desk(int $e,bool $readArchive=false): array {
 $u=me(); if(!$u) amvRedirect('desk-login',['e'=>$e]);
 $event=event($e);
 if(flag($event['archived'])?(!$readArchive||!standard()):!flag($event['desk_open']))
  error(403,'Il desk di questo evento è disabilitato.');
 if(!deskAssignmentAllows($u,$event,$_SESSION))
  error(403,'Accesso alla postazione revocato. Accedi di nuovo.');
 return $event;
}
function deskAssignmentAllows(array $u,array $event,array $session): bool {
 $e=(int)$event['id'];
 if(flag($u['test_only'])&&!flag($event['test_only']))return false;
 if(!isset($session['pin_event'])&&(flag($u['admin'])||organizesEvent((int)$u['id'],$e)))return true;
 $permit=one('SELECT version FROM desks WHERE user_id=? AND event_id=?',[$u['id'],$e]);
 return $permit!==null&&(!isset($session['pin_event'])||
  [$session['pin_event'],$session['pin_epoch'],$session['pin_version']]===[$e,(int)$event['pin_epoch'],(int)$permit['version']]);
}
function sponsor(int $id): array {
 $u=me();
 if(!$u){
  $e=id('e')?:((int)(one('SELECT event_id FROM sponsors WHERE id=?',[$id])['event_id']??0));
  amvRedirect($e?'sponsor-event':'sponsor-index',$e?['e'=>$e,'torna-stand'=>$id,'scaduta'=>1]:[]);
 }
 if(!standard())error(403,'Entra con il tuo account per usare l’area sponsor.');
 $stand=sponsorAssignment((int)$u['id'],$id);
 if(!$stand||(isset($_SESSION['operator_scope'])&&(int)$stand['event_id']!==$_SESSION['operator_scope'][1]))
  error(403,'Accesso a questo stand non abilitato.');
 return $stand;
}
function sponsorAssignment(int $uid,int $id): ?array {
 return one('SELECT s.id,s.event_id,s.name,s.website,s.full_export,s.registrants_export,s.export_until,s.logo IS NOT NULL AS has_logo,
  e.title,e.end_at,e.manually_completed,e.archived FROM sponsors s JOIN events e ON e.id=s.event_id
  JOIN sponsor_users m ON m.sponsor_id=s.id AND m.user_id=?
  WHERE s.id=? AND s.active AND (e.sponsors_open OR e.archived) AND NOT e.test_only',[$uid,$id]);
}
function audit(string $action,?int $e=null,?int $s=null): void {
 global $area;
 query('INSERT INTO audit(user_id,event_id,sponsor_id,action) VALUES(?,?,?,?)',[($area??null)==='public'?null:($_SESSION['uid']??null),$e,$s,$action]);
}
function clearStaffSession(): void {
 unset($_SESSION['uid'],$_SESSION['version'],$_SESSION['staff_test'],$_SESSION['staff_test_revision'],
  $_SESSION['pin_event'],$_SESSION['pin_epoch'],$_SESSION['pin_version'],$_SESSION['csrf'],$_SESSION['operator_scope'],
  $_SESSION['admin_mfa_pending'],$_SESSION['admin_mfa_verified'],$_SESSION['staff_oidc'],$_SESSION['staff_oidc_link'],
  $_SESSION['staff_authenticated_at']);
}
function signIn(array $u,array $extra=[]): void {
 $federated=array_key_exists('staff_oidc',$extra);
 if($federated&&(isset($extra['pin_event'])||isset($extra['operator_scope'])||
  !staffHasOperationalRole($u)||!staffOidcBindingValid((int)$u['id'],$extra['staff_oidc'])))
  throw new LogicException('A federated session requires a valid operational link.');
 if(!$federated&&!isset($extra['pin_event'])&&staffRequiresMfa($u)&&($extra['admin_mfa_verified']??false)!==true)
  throw new LogicException('Privileged sessions require a verified second factor.');
 clearStaffSession();
 if(!session_regenerate_id(true))throw new RuntimeException('Cannot regenerate session ID.');
 $_SESSION=['uid'=>(int)$u['id'],'version'=>(int)$u['version']]+$extra+$_SESSION;
 if(!isset($extra['operator_scope'])&&!isset($extra['staff_oidc'])&&!isset($extra['pin_event']))
  $_SESSION['staff_authenticated_at']=time();
}
function csrfSessionKey(): string {return ($GLOBALS['area']??null)==='public'?'participant_csrf':'csrf';}
function csrfToken(): string {return $_SESSION[csrfSessionKey()]??=bin2hex(random_bytes(24));}
function csrf(): string {return '<input type=hidden name=csrf value="'.h(csrfToken()).'">';}
function post(string $r,array $p=[]): string {return '<form method=post action="'.h(url($r,$p)).'">'.csrf();}
function a(string $r,string $label,array $params=[],string $class=''): string {return '<a class="'.h($class).'" href="'.h(url($r,$params)).'">'.h($label).'</a>';}
function in(string $label,string $name,string $value='',string $type='text',bool $required=true,string $attrs=''): string {
 return '<label>'.h($label).'<input type="'.h($type).'" name="'.h($name).'" value="'.h($value).'" '.($required?'required ':'').$attrs.'></label>';
}
function check(string $label,string $name,bool $on=false): string {
 return '<label class=toggle><input type=checkbox name="'.h($name).'" value=1 '.($on?'checked':'').'>'.h($label).'</label>';
}
function button(string $s,string $class=''): string {return '<button class="'.h($class).'">'.h($s).'</button>';}
function formatEventTime(string $value,?string $endValue=null): string {
 $zone=new DateTimeZone('Europe/Rome');
 $start=(new DateTimeImmutable($value))->setTimezone($zone);
 $formatted=$start->format('d/m/Y · H:i');
 if($endValue===null)return $formatted;
 $end=(new DateTimeImmutable($endValue))->setTimezone($zone);
 return $formatted.' – '.$end->format($start->format('Y-m-d')===$end->format('Y-m-d')?'H:i':'d/m/Y · H:i');
}
function flash(string $m,?array $link=null): void {
 $_SESSION['notice']=$m;
 $_SESSION['notice_link']=$link;
}
function areaHome(): array {
 global $area;
 $eventId=id('e');
 $knownEvent=isset($GLOBALS['event_slugs'][$eventId]);
 $staff=$area==='admin'&&isset($GLOBALS['db'])?me():null;
 return match($area??'public'){
  'setup'=>['setup','Installazione',[]],
  'admin'=>$staff&&standard()&&!flag($staff['admin'])?
   ['admin-assigned-events','Eventi assegnati',[]]:['admin','Amministrazione',[]],
  'desk'=>$knownEvent?['desk','Desk',['e'=>$eventId]]:['desk-index','Desk',[]],
  'sponsor'=>$knownEvent?['sponsor-event','Sponsor',['e'=>$eventId]]:['sponsor-index','Sponsor',[]],
  'staff'=>['areas','Aree operative',[]],
  default=>['home','Eventi',[]],
 };
}
function error(int $code,string $m): never {
 http_response_code($code);
 [$home,$section,$params]=areaHome();
 $body='<div class=operation-error><div class="surface alert" role=alert>'.h($m).'</div>'.
  a($home,$section,$params).'</div>';
 page('Operazione non completata',$body);exit;
}
function portalStylesheet(): string {
 return '<link rel=stylesheet href="'.h(asset('portal-v2.css').'?v=73').'">';
}
function portalEditorAssets(): string {
 $extra=!empty($GLOBALS['campaign_assets'])?
  '<link rel=stylesheet href="'.h(asset('campaigns.css').'?v=6').'"><script defer src="'.h(asset('campaigns.js').'?v=7').'"></script>':'';
 if(!empty($GLOBALS['event_assets']))$extra.='<link rel=stylesheet href="'.h(asset('events.css').'?v=22').'"><script defer src="'.h(asset('events.js').'?v=3').'"></script>';
 return $extra;
}
function page(string $title,string $body,array $meta=[]): void {
 global $area,$route;
 $site=h(siteTitle());
 [$sectionRoute,$sectionTitle]=areaHome();
 $portal=$area!=='setup';
 $schemaReady=$portal&&($GLOBALS['portalSchemaReady']??false);
 $staff=$schemaReady?me():null;
 $identity=$schemaReady&&standard()?activeParticipant(renew:$area==='public'&&http_response_code()<400):null;
 $nav=$portal?portalNavigation($identity,$staff):'';
 $search=$portal?publicSearchBar($route==='catalog'?publicSearchTerm():''):'';
 $subnav=$portal?portalAreaNavigation($staff):'';
 $notice=$_SESSION['notice']??null;
 $noticeLink=$_SESSION['notice_link']??null;
 unset($_SESSION['notice'],$_SESSION['notice_link']);
 $js=h(asset('portal-v2.js').'?v=27');
 $mainClass=in_array($route,['participant-login','participant-register','participant-oidc-register','participant-oidc-verify-link','participant-code','participant-activate','participant-staff','participant-password-reset','participant-password-code','participant-unsubscribe','participant-enrol','participant-staff-questions',
  'participant-operating-password','participant-operating-password-code',
  'participant-cancel','participant-email-preference','participant-sponsor-preferences','participant-sharing','participant-real-access'],true)?
  'wrap account-entry':'wrap';
 $extra=portalEditorAssets();
 $title=($meta['title']??'')?:$title;
 $browserTitle=$meta['browser_title']??$title.' | '.siteBrowserTitle();
 $showHeading=!$portal||siteShowHeading();
 $extra.='<link rel=manifest href="'.h(url('app-manifest')).'">'.
  '<link rel=icon type="image/png" sizes="192x192" href="'.h(appIconUrl(192)).'">'.
  '<link rel=apple-touch-icon sizes=180x180 href="'.h(appIconUrl(180)).'"><meta name=theme-color content="#091522">';
 $extra.=seoHead($title,$meta);
 $operatorSession=$staff&&http_response_code()<400&&function_exists('operatorSessionAssets')?operatorSessionAssets($staff):'';
 if($operatorSession!=='')$extra.='<script defer src="'.h(asset('operator-session.js?v=2')).'"></script>';
 $footer=portalFooter($meta);
 $cookieText='<div><strong><span aria-hidden=true>🍪</span> Informativa cookie</strong>'.
  '<p>Eventizer usa cookie per la sessione e la sicurezza. Se apri un link Referral, un cookie della durata di un anno '.
  'aiuta a evitare clic duplicati e ad attribuire un’eventuale iscrizione al contest. Non usa cookie propri di profilazione. '.
  'Le mappe incorporate nelle schede evento sono fornite da Google Maps e possono usare cookie propri.</p></div>';
 $cookieNotice=empty($meta['desk_camera'])?
  '<aside class="cookie-notice no-print" aria-label="Informativa cookie" data-cookie-notice hidden><div class=wrap>'.
  $cookieText.'<button type=button>Accetto</button></div></aside>'.
  '<noscript><aside class="cookie-notice no-print" aria-label="Informativa cookie"><div class=wrap>'.
  $cookieText.'</div></aside></noscript>':'';
 echo '<!doctype html><html lang=it><head><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><title>'.h($browserTitle).
  '</title>'.portalStylesheet().'<script defer src="'.$js.'"></script>'.$extra.'</head><body class="area-'.h($area).
  ($staff&&standard()?' has-role-nav':'').(!empty($meta['desk_camera'])?' desk-camera-page':'').'">'.
  '<a class=skip href=#content>Vai al contenuto</a><header'.($portal?' class=portal-header':'').'><div class="wrap top"><a class=brand href="'.
  h(url($portal?'home':$sectionRoute)).'"'.($showHeading?'':' aria-label="'.$site.'"').'>'.siteMark().
  ($showHeading?'<strong>'.$site.'<small>'.h($portal?'Portale eventi':$sectionTitle).'</small></strong>':'').'</a>'.
  ($portal?'<button type=button class=nav-toggle aria-controls=portal-navigation aria-expanded=false hidden>'.
   '<svg aria-hidden=true width=20 height=20 viewBox="0 0 20 20" fill=none stroke=currentColor stroke-width=1.6 stroke-linecap=round>'.
   '<path class=nav-menu-icon d="M3 5h14M3 10h14M3 15h14"/><path class=nav-close-icon d="m5 5 10 10M15 5 5 15"/></svg> Menu</button>'.
   $search.'<nav id=portal-navigation aria-label="Navigazione principale">'.$nav.'</nav>':'').
  '</div>'.$subnav.'</header>'.
  '<main id=content class="'.$mainClass.'">'.adminEventNavigation($staff).($area==='public'&&http_response_code()<400?installAppInvitation():'').
  ($notice?'<p role=status class=notice>'.h($notice).($noticeLink?' '.a(...$noticeLink):'').'</p>':'').$operatorSession.$body.'</main>'.
  $footer.$cookieNotice.'</body></html>';
}
function heading(string $title,string $context=''): string {return '<div class=page-head>'.($context?'<p>'.h($context).'</p>':'').'<h1>'.h($title).'</h1></div>';}
function id(string $key): int {
 $v=filter_var($_GET[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 return $v?:0;
}
function csv(string $filename,array $columns,iterable $data): never {
 header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="'.$filename.'"');
 $f=fopen('php://output','wb');fwrite($f,"\xEF\xBB\xBF");fputcsv($f,$columns,',','"','');
 foreach($data as $row){
  $safe=array_map(function($v){$v=(string)$v;return preg_match('/^\s*[=+\-@＝＋－＠]|^[\t\r\n]/u',$v)?"'".$v:$v;},array_values($row));
  fputcsv($f,$safe,',','"','');
 }
 fclose($f);exit;
}
