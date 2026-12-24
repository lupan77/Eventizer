<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','access','account-schema','migrations','event-registration','events','event-operations','event-services',
 'mail-transport','mail-queue','tickets','participants','participant-profile','participant-booking','participant-activation','manage','admin-roster',
 'sponsor','navigation','appearance','public','pwa','seo'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkRoles(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkRoles(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$cfg=['secret'=>str_repeat('a',64)];
$area='admin';$route='admin-user';
if(isset($argv[1])){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $actor=in_array($argv[1],['areas','areas-retry'],true)?
  one('SELECT id,version FROM users WHERE id=?',[$argv[2]]):
  one('SELECT id,version FROM users WHERE email=?',[$argv[1]==='category'?'operator@example.test':'admin@example.test']);
 $_SESSION=['uid'=>$actor['id'],'version'=>$actor['version'],'admin_mfa_verified'=>true];
 if(in_array($argv[1],['areas','areas-retry'],true)){
  $_POST=['action'=>'retry-admin-enrollments'];
  staffAreas($argv[1]==='areas-retry');
 }elseif(in_array($argv[1],['category','category-admin'],true)){
  $_POST=['registration_kind'=>'speaker'];
  updateEventPersonCategory((int)$argv[2],(int)$argv[3]);
 }elseif($argv[1]==='directory'){
  $route='admin-users';
  $_GET=['q'=>$argv[2]];
  if(isset($argv[3]))$_GET['partial']='1';
  management($route,false);
 }elseif($argv[1]==='directory-all'){
  $route='admin-users-all';
  $_GET=['pagina'=>$argv[2]];
  if(isset($argv[3]))$_GET['elimina']=$argv[3];
  if(isset($argv[4]))$_POST=['action'=>'delete-user','confirm_email'=>$argv[4]];
  try{management($route,isset($argv[4]));}
  catch(DomainException $ex){error(400,$ex->getMessage());}
 }elseif($argv[1]==='manage'){
  $_GET=['i'=>$argv[2]];
  management($route,false);
 }elseif($argv[1]==='create-operator'){
  $_POST=['email'=>$argv[2],'first_name'=>$argv[3],'last_name'=>$argv[4],'active'=>'1'];
  management($route,true);
 }elseif($argv[1]==='local-operator'){
  $_GET=['u'=>$argv[2]];
  $_POST=['active'=>'1','desks'=>[$argv[3]]];
  try{management($route,true);}
  catch(DomainException $ex){error(400,$ex->getMessage());}
 }elseif($argv[1]==='local-admin'){
  $_GET=['u'=>$argv[2]];
  $_POST=['active'=>'1','admin'=>'1'];
  try{management($route,true);}
  catch(DomainException $ex){error(400,$ex->getMessage());}
 }elseif($argv[1]==='local-profile'){
  $_GET=['u'=>$argv[2]];
  $_POST=['action'=>'save-operator-profile','operator_name'=>$argv[3],'email'=>$argv[4],'operator_version'=>$argv[5]];
  try{management($route,true);}
  catch(DomainException $ex){error(400,$ex->getMessage());}
 }elseif($argv[1]==='ambiguous-operator'){
  $_GET=['a'=>$argv[2]];
  $_POST=['active'=>'1','organizer_events'=>[$argv[3]],'role_account_id'=>$argv[2]];
  try{management($route,true);}
  catch(DomainException $ex){error(400,$ex->getMessage());}
 }elseif($argv[1]==='legacy-save'){
  $_GET=['i'=>$argv[2],'a'=>$argv[3],'u'=>$argv[4]];
  $_POST=['active'=>'1','organizer_events'=>[$argv[5]],'role_account_id'=>$argv[3]];
  if(($argv[6]??'')==='invalid')$_POST+=['desks'=>[$argv[5]],'pins'=>[$argv[5]=>'invalid']];
  try{management($route,true);}
  catch(DomainException $ex){error(400,$ex->getMessage());}
 }elseif($argv[1]==='stand-unlinked'){
  $route='admin-sponsors';
  $_GET=['e'=>$argv[2],'s'=>$argv[3]];
  $_POST=['action'=>'add-user','member'=>'user:'.$argv[4]];
  try{management($route,true);}
  catch(DomainException $ex){error(400,$ex->getMessage());}
 }elseif($argv[1]==='save-profile'){
  if(($argv[7]??'')!=='')$_SESSION=['uid'=>$argv[7],'version'=>$argv[8]];
  $_GET=['i'=>$argv[2]];
  if(($argv[9]??'')!=='')$_GET['a']=$argv[9];
  $account=one('SELECT a.* FROM portal_accounts a JOIN portal_identities i ON i.email=a.identity_email
   WHERE i.id=? AND NOT a.test_only',[$argv[2]]);
  $_POST=['action'=>'save-profile','email'=>$argv[3],'first_name'=>$argv[4],'last_name'=>$argv[5],
   'profile_version'=>($argv[6]??'')==='stale'?str_repeat('0',64):managedProfileVersion($account)];
  if(($argv[6]??'')==='update')$_POST['update_future_registrations']='1';
  try{management($route,true);}
  catch(DomainException $ex){error(400,$ex->getMessage());}
 }elseif(in_array($argv[1],['stand-admin','stand-admin-view'],true)){
  $route='admin-sponsors';
  $_GET=['e'=>$argv[2],'s'=>$argv[3]];
  if($argv[1]==='stand-admin'){
   register_shutdown_function(static function(){echo $_SESSION['version'];});
   $_POST=['action'=>$argv[5]??'add-user','member'=>'user:'.$argv[4]];
   management($route,true);
  }else{
   $_SESSION['version']=(int)$argv[4];
   $GLOBALS['portalSchemaReady']=true;
   management($route,false);
  }
 }else{
  $_GET=['a'=>$argv[2]];
  $_POST=['role_account_id'=>$argv[2],'staff_events'=>$argv[1]==='staff'||$argv[1]==='combined'?array_slice($argv,3,1):[]];
  if($argv[1]==='combined')$_POST+=['active'=>'1','organizer_events'=>[$argv[4]]];
  if($argv[1]==='desk-sponsor')$_POST+=['active'=>'1','desks'=>[$argv[3]],'stands'=>[$argv[4]]];
  if($argv[1]==='sponsor')$_POST+=['active'=>'1','stands'=>[$argv[3]]];
  management($route,true);
 }
 exit;
}

function rolesRequest(string ...$args): string {
 $process=proc_open([PHP_BINARY,'-d','display_errors=stderr',__FILE__,...$args],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkRoles(is_resource($process),'Starting the role request failed.');
 $output=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $errors=stream_get_contents($pipes[2]);fclose($pipes[2]);
 checkRoles(proc_close($process)===0&&$errors==='', 'Role request failed: '.$errors);
 return $output;
}

function rolesLinkFixture(int $accountId,int $userId,string $subject): void {
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://roles.example.test',?)",[$accountId,$subject]);
 atomic(fn()=>staffOidcBind($accountId,$userId));
}

checkRoles(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
$admin=(int)one("INSERT INTO users(name,email,password_hash,admin) VALUES('Admin Event','admin@example.test','unused',true) RETURNING id")['id'];
$existing=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
 VALUES('Existing event','existing','Venue','',now()+interval '1 day',now()+interval '2 days') RETURNING id")['id'];
query("INSERT INTO events(title,slug,venue,description,start_at,end_at,archived)
 VALUES('Archived','archived','Venue','',now(),now()+interval '1 day',true),
 ('Ended','ended','Venue','',now()-interval '2 days',now()-interval '1 day',false)");
query("INSERT INTO people(event_id,first_name,last_name,email,badge,eligible)
 SELECT id,'Former','Admin','admin@example.test',?,false FROM events WHERE slug='ended'",[bin2hex(random_bytes(16))]);
migratePortalSchema();
checkRoles(!one("SELECT 1 FROM portal_accounts WHERE identity_email='admin@example.test'")&&
 !one("SELECT 1 FROM people WHERE event_id=? AND email='admin@example.test'",[$existing]),
 'Migration must not infer an administrator profile or create registrations from an email match.');
$historical=one("SELECT id,badge,registered,eligible,badge_kind FROM people WHERE email='admin@example.test'");
query('DROP TABLE staff_portal_links');
foreach([false,true] as $linkTableAlreadyExists){
 query('UPDATE portal_schema_version SET version=8');
 checkRoles(migratePortalSchema()&&!migratePortalSchema()&&
  one('SELECT id,badge,registered,eligible,badge_kind FROM people WHERE id=?',[$historical['id']])===$historical&&
  !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$admin])&&
  !one("SELECT 1 FROM portal_accounts WHERE identity_email='admin@example.test'")&&
  !one("SELECT 1 FROM people WHERE event_id=? AND email='admin@example.test'",[$existing]),
  'A v8 migration '.($linkTableAlreadyExists?'with':'without').' the link table must preserve historical badges without inferring an account.');
}
$adminAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('admin@example.test','Admin','Event') RETURNING id")['id'];
rolesLinkFixture($adminAccount,$admin,'admin-fixture');
atomic(fn()=>syncAdminEventRegistrations($existing,$admin));
$adminBooking=one("SELECT id,badge_kind,registered,eligible,checked_in,sharing,sharing_registrants
 FROM people WHERE event_id=? AND email='admin@example.test'",[$existing]);
checkRoles($adminBooking['badge_kind']==='staff'&&flag($adminBooking['registered'])&&flag($adminBooking['eligible'])&&
 $adminBooking['checked_in']===null,'A linked administrator must receive a Staff badge without being checked in.');
checkRoles(one("SELECT 1 FROM people p JOIN portal_accounts a ON a.id=p.portal_account_id
 WHERE p.id=? AND a.id=?",[$adminBooking['id'],$adminAccount])!==null,
 'Automatic administrator registrations must use the explicitly linked profile.');
checkRoles(flag($adminBooking['sharing'])&&!flag($adminBooking['sharing_registrants']),
 'An automatic admin registration must default to sharing after check-in only.');
query('UPDATE people SET sharing=false WHERE id=?',[$adminBooking['id']]);
atomic(fn()=>syncAdminEventRegistrations($existing,$admin));
checkRoles(!flag(one('SELECT sharing FROM people WHERE id=?',[$adminBooking['id']])['sharing']),
 'Repeated provisioning must preserve the sponsor preference on an active registration.');
checkRoles(rows("SELECT e.slug,p.eligible,p.registered,p.admin_staff FROM people p JOIN events e ON e.id=p.event_id
 WHERE e.slug IN ('archived','ended')")=== [['slug'=>'ended','eligible'=>false,'registered'=>false,'admin_staff'=>false]],
 'Migration must neither add a historical Staff booking nor reactivate a historical registration.');
$restored=(int)one("SELECT id FROM events WHERE slug='archived'")['id'];
query('UPDATE events SET manually_completed=true WHERE id=?',[$restored]);
checkRoles(changeEventArchive($restored,false),'A completed event can be restored.');
atomic(fn()=>syncAdminEventRegistrations(userId:$admin));
checkRoles(!one("SELECT 1 FROM people WHERE admin_staff AND event_id IN (SELECT id FROM events WHERE slug IN ('archived','ended'))"),
 'Saving an active administrator must skip manually completed and ended events.');
query("UPDATE events SET manually_completed=false,start_at=now()+interval '1 day',end_at=now()+interval '2 days' WHERE id=?",[$restored]);
checkRoles(changeEventArchive($restored,true)&&changeEventArchive($restored,false)&&!changeEventArchive($restored,false)&&
 (int)one('SELECT count(*) AS total FROM people WHERE event_id=? AND admin_staff AND registered AND eligible',[$restored])['total']===1&&
 !flag(one('SELECT desk_open FROM events WHERE id=?',[$restored])['desk_open']),
 'Restoring a future event must enroll each active admin once and leave the Desk closed.');
$other=one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,registration_fields)
 VALUES('Second event','second','Venue','',now()+interval '2 days',now()+interval '3 days',true,
 '{\"field_1\":{\"enabled\":true,\"label\":\"Optional question\",\"kinds\":[\"staff\"]},
   \"field_2\":{\"enabled\":true,\"label\":\"Speaker question\",\"kinds\":[\"speaker\"]}}') RETURNING *");
$otherId=(int)$other['id'];
atomic(fn()=>syncAdminEventRegistrations($otherId));
checkRoles(one("SELECT badge_kind FROM people WHERE event_id=? AND email='admin@example.test' AND registered AND eligible",[$otherId])['badge_kind']==='staff',
 'Provisioning a new event must give existing administrators a Staff registration.');
try{cancelEventBookings($existing,[(int)$adminBooking['id']]);throw new RuntimeException('An automatic admin registration was cancelled.');}
catch(DomainException){}

$profile=one("INSERT INTO portal_accounts(email,first_name,last_name) VALUES('staff@example.test','New','Member') RETURNING *");
$longName=str_repeat('è',100);
$_POST=['first_name'=>$longName,'last_name'=>'De Rossi','company'=>'','job'=>''];
checkRoles(participantDetailInput()['first_name']===$longName,'One hundred Unicode characters must be accepted in a name.');
$_POST['first_name'].='è';
try{participantDetailInput();throw new RuntimeException('An overlong name was accepted.');}catch(DomainException){}
rolesRequest('create-operator','new-operator@example.test','Maria Luisa','De Rossi');
$created=portalAccount('new-operator@example.test',false);
checkRoles($created&&$created['first_name']==='Maria Luisa'&&$created['last_name']==='De Rossi'&&flag($created['email_unverified'])&&
 one("SELECT name FROM users WHERE identity_email='new-operator@example.test'")['name']==='Maria Luisa De Rossi',
 'New operators must have distinct names without claiming that their email is verified.');
$unrelated=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,assigned_staff)
 VALUES(?,'Unrelated','Legacy',?,?,true,true) RETURNING id",[$existing,$created['email'],bin2hex(random_bytes(16))]);
$existingEvent=one('SELECT * FROM events WHERE id=?',[$existing]);
try{
 atomic(fn()=>registerEventStaff($existingEvent,['name'=>'Maria Luisa De Rossi','identity_email'=>$created['identity_email']],false));
 throw new RuntimeException('An unverified operator created a duplicate legacy registration.');
}catch(DomainException $ex){
 checkRoles(str_contains(mb_strtolower($ex->getMessage()),'verific')&&
  (int)one('SELECT count(*) AS n FROM people WHERE event_id=? AND lower(btrim(email))=?',[$existing,$created['identity_email']])['n']===1&&
  flag(one('SELECT assigned_staff FROM people WHERE id=?',[$unrelated['id']])['assigned_staff']),
  'An unverified operator must not duplicate or change a legacy registration before verification.');
}
try{
 bookEvent($existing,$created,['first_name'=>'Maria Luisa','last_name'=>'De Rossi','company'=>'','job'=>''],false);
 throw new RuntimeException('An unverified profile created a duplicate legacy booking.');
}catch(DomainException $ex){
 checkRoles(str_contains(mb_strtolower($ex->getMessage()),'verific')&&
  (int)one('SELECT count(*) AS n FROM people WHERE event_id=? AND lower(btrim(email))=?',[$existing,$created['identity_email']])['n']===1,
  'An unverified profile must not create another booking when an unlinked registration exists.');
}
atomic(fn()=>registerEventStaff($other,['name'=>'Maria Luisa De Rossi','identity_email'=>$created['identity_email']],false));
$newRegistration=one('SELECT id,portal_account_id FROM people WHERE event_id=? AND portal_account_id=?',[$otherId,$created['id']]);
[$owner,$ownerArgs]=participantBookingOwner($created['identity_email']);
$pendingMail=one("SELECT id FROM mail_outbox WHERE recipient=? AND kind='registration' ORDER BY id DESC LIMIT 1",[$created['email']]);
$deliveries=[];
$deliver=static function(string $to)use(&$deliveries){$deliveries[]=$to;};
checkRoles($newRegistration&&one('SELECT 1 FROM people p WHERE p.id=? AND '.$owner,[$newRegistration['id'],...$ownerArgs])&&
 flag(one('SELECT assigned_staff FROM people WHERE id=?',[$unrelated['id']])['assigned_staff'])&&
 processOneMail(['mode'=>'graph'],(int)$pendingMail['id'],$deliver)===null&&!$deliveries,
 'A new operator registration must be linked without claiming legacy records, and its ticket must wait for email verification.');
atomic(fn()=>saveStaffEventAssignments(['identity_email'=>$created['identity_email']],[],[$otherId=>$otherId]));
checkRoles(flag(one('SELECT assigned_staff FROM people WHERE id=?',[$unrelated['id']])['assigned_staff'])&&
 !flag(one('SELECT assigned_staff FROM people WHERE id=?',[$newRegistration['id']])['assigned_staff']),
 'Removing an unverified operator assignment must not modify a legacy registration.');
atomic(fn()=>registerEventStaff($other,['name'=>'Maria Luisa De Rossi','identity_email'=>$created['identity_email']],false));
$codeMail=enqueuePortalMail('live','code',$created['email'],'Code','Verification code',time()+300);
checkRoles(processOneMail(['mode'=>'graph'],$codeMail,$deliver)['state']==='accepted'&&$deliveries===[$created['email']],
 'A held ticket must not prevent verification codes from being sent.');
$deliveries=[];
atomic(fn()=>verifiedParticipantAccount($created['identity_email'],[]));
checkRoles(processOneMail(['mode'=>'graph'],(int)$pendingMail['id'],$deliver)['state']==='accepted'&&
 $deliveries===[$created['email']],
 'The pending operator ticket must be delivered once the address is verified.');
atomic(fn()=>registerEventStaff($existingEvent,['name'=>'Maria Luisa De Rossi','identity_email'=>$created['identity_email']],false));
checkRoles(bookEvent($existing,portalAccount($created['identity_email'],false),
 ['first_name'=>'Maria Luisa','last_name'=>'De Rossi','company'=>'','job'=>''],false),
 'A verified profile must be able to claim its existing registration.');
checkRoles((int)one('SELECT count(*) AS n FROM people WHERE event_id=? AND lower(btrim(email))=?',
 [$existing,$created['identity_email']])['n']===1&&
 (int)one('SELECT portal_account_id FROM people WHERE id=?',[$unrelated['id']])['portal_account_id']===(int)$created['id'],
 'After verification an existing registration must be reused without creating a duplicate.');
rolesRequest('category-admin',(string)$existing,(string)$unrelated['id']);
checkRoles(one('SELECT registration_kind FROM people WHERE id=?',[$unrelated['id']])['registration_kind']==='speaker'&&
 one('SELECT registration_kind FROM people WHERE id=?',[$newRegistration['id']])['registration_kind']==='participant',
 'Changing the reused registration category must not change another event.');
$selected=rows('SELECT p.id FROM people p WHERE p.eligible AND p.registered AND '.eventPersonPredicate(),
 [$existing,$existing,$existing,$unrelated['id']]);
checkRoles(count($selected)===1&&(int)$selected[0]['id']===(int)$unrelated['id'],
 'Administrative cancellation must select only the reused registration in the chosen event.');
$db->beginTransaction();
try{
 cancelEventBookings($existing,array_column($selected,'id'));
 checkRoles(flag(one('SELECT eligible FROM people WHERE id=?',[$newRegistration['id']])['eligible']),
  'Cancelling the reused registration must leave the other event unchanged.');
}finally{$db->rollBack();}
$legacyOperator=['name'=>'Gian Marco Bianchi','identity_email'=>'old-operator@example.test'];
atomic(fn()=>registerEventStaff($other,$legacyOperator,false));
$legacyBooking=one("SELECT first_name,last_name,portal_account_id FROM people WHERE event_id=? AND email=?",[$otherId,$legacyOperator['identity_email']]);
checkRoles($legacyBooking['first_name']==='Gian Marco Bianchi'&&$legacyBooking['last_name']===''&&
 $legacyBooking['portal_account_id']!==null&&flag(portalAccount($legacyOperator['identity_email'],false)['email_unverified']),
 'Operators without a profile must receive an unverified profile and linked registration without guessing name parts.');
$identity=one('SELECT id FROM portal_identities WHERE email=?',[$profile['email']])['id'];
$directory=rolesRequest('directory','');
checkRoles(str_contains($directory,'Cerca per nome, cognome o email')&&!str_contains($directory,'staff@example.test'),
 'The user directory must show the search field and no accounts until the user types.');
checkRoles((bool)preg_match('/>Aggiungi utente<\/a><a[^>]*>Tutti gli utenti<\/a><a[^>]*>Torna agli eventi<\/a>/',$directory),
 'The complete directory link must sit between Add user and Back to events.');
$result=rolesRequest('directory','MEMBER NEW','partial');
checkRoles(str_starts_with($result,'<div id=admin-user-results>')&&str_contains($result,'staff@example.test')&&
 !str_contains($result,'admin@example.test')&&!str_contains($result,'Iscrizioni e presenze per evento'),
 'Searching by name must be case-insensitive, return only matching accounts and omit non-result sections in the fragment.');
checkRoles(str_contains(rolesRequest('directory','staff@example.test'),'staff@example.test')&&
 str_contains(rolesRequest('directory','not-found@example.test','partial'),'Nessun account'),
 'Email search must work with and without JavaScript and report unmatched queries.');
$editor=rolesRequest('manage',(string)$identity);
checkRoles(str_contains($editor,'Ruolo staff per evento')&&str_contains($editor,'Second event · '.formatEventTime($other['start_at']))&&
 str_contains($editor,'name="staff_events[]"')&&substr_count($editor,'>Salva ruoli<')===1&&
 !str_contains($editor,'Salva assegnazioni Staff')&&!str_contains($editor,'staff-event-assignments'),
 'The Manage form must show the Staff options under the same save button as the operational roles.');
$sponsorPerson=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered,registration_kind)
 VALUES(?,'New','Member',?,?,?,true,'sponsor') RETURNING id",[$existing,$profile['email'],bin2hex(random_bytes(16)),$profile['id']])['id'];
$db->beginTransaction();
$process=null;
try{
 query("SET LOCAL lock_timeout='2s'");
 query('SELECT id FROM events WHERE id=? FOR UPDATE',[$existing]);
 $process=proc_open([PHP_BINARY,'-d','display_errors=stderr',__FILE__,'save-profile',(string)$identity,
  $profile['email'],'New','Member','update'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkRoles(is_resource($process),'Starting the concurrent profile save failed.');
 $waiting=false;
 for($attempt=0;$attempt<100;$attempt++){
  query('SELECT pg_stat_clear_snapshot()');
  if(one("SELECT 1 FROM pg_stat_activity WHERE datname=current_database() AND wait_event_type='Lock'
   AND query LIKE 'SELECT e.id FROM events e WHERE%'")){$waiting=true;break;}
  usleep(50000);
 }
 checkRoles($waiting,'The profile save must wait for the locked event.');
 query('UPDATE portal_accounts SET first_name=first_name WHERE id=?',[$profile['id']]);
}finally{
 $db->rollBack();
 if(is_resource($process)){
  $output=stream_get_contents($pipes[1]);fclose($pipes[1]);
  $errors=stream_get_contents($pipes[2]);fclose($pipes[2]);
  checkRoles(proc_close($process)===0&&$errors==='', 'Concurrent profile save failed: '.$errors);
 }
}
query("INSERT INTO users(name,email) VALUES('Operator','operator@example.test')");
checkRoles(str_contains(rolesRequest('category',(string)$existing,(string)$sponsorPerson),'Solo un amministratore'),
 'Desk and Organizer users must not be able to change badge categories.');
rolesRequest('staff',(string)$profile['id'],(string)$otherId);
rolesRequest('staff',(string)$profile['id'],(string)$otherId);
$staff=one('SELECT id,registered,badge_kind,staff_questions_pending FROM people WHERE event_id=? AND portal_account_id=?',[$otherId,$profile['id']]);
checkRoles(flag($staff['registered'])&&$staff['badge_kind']==='staff'&&flag($staff['staff_questions_pending'])&&
 !one('SELECT 1 FROM users WHERE identity_email=?',[$profile['email']])&&
 (int)one("SELECT count(*) AS n FROM mail_outbox WHERE kind='registration' AND recipient=?",[$profile['email']])['n']===1,
 'Staff assignment must register without granting operational access and enqueue exactly one standard confirmation.');
checkRoles(one('SELECT badge_kind FROM people WHERE id=?',[$sponsorPerson])['badge_kind']==='sponsor'&&
 (int)pendingStaffEvent($profile['email'])['id']===$otherId&&pendingStaffEvent('operator@example.test')===null&&
 !str_contains(eventRegistrationExtraFields($other,'staff'),'Speaker question'),
 'Staff is per-event and only the invited user should be prompted with category-appropriate questions.');
query("UPDATE people SET registration_answers='{\"field_2\":\"Previous answer\"}' WHERE id=?",[$staff['id']]);
$_POST=['registration_fields_version'=>eventRegistrationFieldVersion('staff',visibleRegistrationFields($other,'staff')),
 'registration_field_1'=>'A response'];
saveStaffRegistrationAnswers($otherId,$profile['email']);
checkRoles(pendingStaffEvent($profile['email'])===null&&
 json_decode(one('SELECT registration_answers FROM people WHERE id=?',[$staff['id']])['registration_answers'],true)===
 ['field_1'=>'A response','field_2'=>'Previous answer'],
 'Saving optional Staff questions must preserve answers to questions not shown on the form and stop the prompt.');
rolesRequest('staff',(string)$profile['id']);
checkRoles(one('SELECT badge_kind FROM people WHERE id=? AND registered AND eligible',[$staff['id']])['badge_kind']==='participant'&&
 one('SELECT badge_kind FROM people WHERE id=?',[$sponsorPerson])['badge_kind']==='sponsor',
 'Revoking the Staff category must not cancel registration or affect the category at a different event.');
$combinedProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('combined@example.test','Combined','Profile') RETURNING id")['id'];
$combinedOperator=(int)one("INSERT INTO users(name,email,password_hash) VALUES('Combined Profile','combined@example.test','unused') RETURNING id")['id'];
checkRoles(str_contains(rolesRequest('ambiguous-operator',(string)$combinedProfile,(string)$existing),'verifica assistita')&&
 !one('SELECT id FROM staff_portal_links WHERE portal_account_id=? OR user_id=?',[$combinedProfile,$combinedOperator])&&
 !one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$combinedOperator,$existing]),
 'An email match alone must not grant an existing operator privileges or create a link.');
rolesLinkFixture($combinedProfile,$combinedOperator,'combined-fixture');
rolesRequest('combined',(string)$combinedProfile,(string)$otherId,(string)$existing);
checkRoles(one("SELECT 1 FROM people WHERE portal_account_id=? AND event_id=? AND registered AND badge_kind='staff'",
 [$combinedProfile,$otherId])!==null&&
 one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$combinedOperator,$existing])!==null&&
 one("SELECT 1 FROM people WHERE portal_account_id=? AND event_id=? AND registered AND badge_kind='staff'",
 [$combinedProfile,$existing])!==null,
 'A single save must persist both the explicit Staff registration and the automatic Staff registration from Organizer.');

$stand=(int)one("INSERT INTO sponsors(event_id,name) VALUES(?,'Stand') RETURNING id",[$otherId])['id'];
$roleProfile=(int)one("INSERT INTO portal_accounts(email) VALUES('roles@example.test') RETURNING id")['id'];
$roleOperator=(int)one("INSERT INTO users(name,email,password_hash) VALUES('Role Profile','roles@example.test','unused') RETURNING id")['id'];
rolesLinkFixture($roleProfile,$roleOperator,'roles-fixture');
rolesRequest('desk-sponsor',(string)$roleProfile,(string)$otherId,(string)$stand);
$rolePerson=one('SELECT id,registered,badge_kind,assigned_sponsor,staff_questions_pending FROM people WHERE portal_account_id=? AND event_id=?',
 [$roleProfile,$otherId]);
checkRoles(flag($rolePerson['registered'])&&$rolePerson['badge_kind']==='staff'&&flag($rolePerson['assigned_sponsor'])&&
 flag($rolePerson['staff_questions_pending'])&&
 (int)one("SELECT count(*) AS n FROM mail_outbox WHERE kind='registration' AND recipient='roles@example.test'")['n']===1,
 'Desk alone must assign Staff and a questionnaire; overlapping Sponsor must not send a second confirmation or take precedence.');
query("UPDATE people SET registration_kind='speaker' WHERE id=?",[$rolePerson['id']]);
checkRoles(one('SELECT badge_kind FROM people WHERE id=?',[$rolePerson['id']])['badge_kind']==='speaker',
 'Speaker must take precedence over Staff and Sponsor.');
query("UPDATE people SET registration_kind='participant' WHERE id=?",[$rolePerson['id']]);
rolesRequest('staff',(string)$roleProfile);
checkRoles(one('SELECT badge_kind FROM people WHERE id=?',[$rolePerson['id']])['badge_kind']==='sponsor',
 'Removing both operational assignments and the stand must leave the Sponsor category.');

$sponsorProfile=(int)one("INSERT INTO portal_accounts(email) VALUES('sponsor-only@example.test') RETURNING id")['id'];
$sponsorOperator=(int)one("INSERT INTO users(name,email,password_hash) VALUES('Sponsor Profile','sponsor-only@example.test','unused') RETURNING id")['id'];
rolesLinkFixture($sponsorProfile,$sponsorOperator,'sponsor-fixture');
rolesRequest('sponsor',(string)$sponsorProfile,(string)$stand);
checkRoles(one("SELECT 1 FROM people WHERE portal_account_id=? AND event_id=? AND registered AND badge_kind='sponsor'",
 [$sponsorProfile,$otherId])!==null&&
 one("SELECT 1 FROM mail_outbox WHERE kind='registration' AND recipient='sponsor-only@example.test'")!==null,
 'Assigning a stand alone must register the user as Sponsor and enqueue a confirmation.');
$localProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('local-role@example.test','Profilo','Partecipante',true) RETURNING id")['id'];
$localUser=(int)one("INSERT INTO users(name,email,password_hash) VALUES('Operatore Storico','local-role@example.test','local-hash') RETURNING id")['id'];
$localBooking=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'Profilo','Partecipante','local-role@example.test',?,?,true)
 RETURNING id,first_name,last_name,email,registered,eligible,badge_kind",[$existing,bin2hex(random_bytes(16)),$localProfile]);
$localIdentity=(int)one("SELECT id FROM portal_identities WHERE email='local-role@example.test'")['id'];
$localChooser=rolesRequest('manage',(string)$localIdentity);
checkRoles(str_contains($localChooser,'Profilo #'.$localProfile)&&str_contains($localChooser,'Operatore #'.$localUser)&&
 str_contains($localChooser,'Provider: nessuno')&&str_contains($localChooser,'Profilo non verificato')&&
 str_contains($localChooser,'MFA non configurata')&&str_contains($localChooser,'Nessun operatore associato'),
 'An identity with unlinked profile and operator must show explicit choices and verification status.');
$socialOnly=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('social-only@example.test','Social','Participant',false) RETURNING id")['id'];
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://roles.example.test','social-only')",[$socialOnly]);
$socialDirectory=(int)one("SELECT id FROM portal_identities WHERE email='social-only@example.test'")['id'];
$socialCard=rolesRequest('manage',(string)$socialDirectory);
checkRoles(str_contains($socialCard,'Ruoli operativi')&&!str_contains($socialCard,'Seleziona account')&&
 !str_contains($socialCard,'Collegamento non verificato'),
 'A social participant without an operator must open its single user card directly.');
$legacyProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('legacy-unified@example.test','Legacy','Unified',false) RETURNING id")['id'];
$legacyOperator=(int)one("INSERT INTO users(name,email,active) VALUES('Legacy Unified','legacy-unified@example.test',true) RETURNING id")['id'];
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://roles.example.test','legacy-unified')",[$legacyProfile]);
$legacyExternal=(int)one('SELECT id FROM portal_external_identities WHERE portal_account_id=?',[$legacyProfile])['id'];
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$legacyOperator,$existing]);
query("INSERT INTO staff_reconciliation_proposals
 (account_id,identity_id,user_id,approver_id,approver_version,user_version,account_version,
  provider,issuer,subject,user_factor_hash,approver_factor_hash,roles,verification_reference,expires_at)
 VALUES(?,?,?,?,1,1,1,'google','https://roles.example.test','legacy-unified',
  'factor','approver-factor','{}','reference',now()+interval '1 day')",
 [$legacyProfile,$legacyExternal,$legacyOperator,$admin]);
$legacyDirectory=(int)one("SELECT id FROM portal_identities WHERE email='legacy-unified@example.test'")['id'];
$legacyCard=rolesRequest('manage',(string)$legacyDirectory);
checkRoles(str_contains($legacyCard,'Ruoli operativi')&&!str_contains($legacyCard,'Seleziona account')&&
 !one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=?',[$legacyProfile]),
 'A trusted historical social account must show one card without changing state on GET.');
rolesRequest('legacy-save',(string)$legacyDirectory,(string)$legacyProfile,(string)$legacyOperator,(string)$existing,'invalid');
checkRoles(!one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=?',[$legacyProfile])&&
 one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$legacyOperator,$existing])&&
 one("SELECT 1 FROM staff_reconciliation_proposals WHERE account_id=? AND status='pending'",[$legacyProfile]),
 'An invalid role update must roll back the automatic link as well as role changes.');
rolesRequest('legacy-save',(string)$legacyDirectory,(string)$legacyProfile,(string)$legacyOperator,(string)$existing);
checkRoles(one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=? AND user_id=?',[$legacyProfile,$legacyOperator])&&
 one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$legacyOperator,$existing])&&
 one("SELECT 1 FROM staff_reconciliation_proposals WHERE account_id=? AND status='completed' AND status_reason='automatic_trusted'",[$legacyProfile]),
 'Saving the trusted historical card must atomically link the selected operator and retain its role.');
$legacyDeleteProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('legacy-delete@example.test','Legacy','Delete',false) RETURNING id")['id'];
$legacyDeleteUser=(int)one("INSERT INTO users(name,email,active) VALUES('Legacy Delete','legacy-delete@example.test',true) RETURNING id")['id'];
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://roles.example.test','legacy-delete')",[$legacyDeleteProfile]);
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$legacyDeleteUser,$existing]);
$legacyDeleteIdentity=(int)one("SELECT id FROM portal_identities WHERE email='legacy-delete@example.test'")['id'];
rolesRequest('directory-all','1',(string)$legacyDeleteIdentity,'legacy-delete@example.test');
checkRoles(!one('SELECT 1 FROM portal_accounts WHERE id=?',[$legacyDeleteProfile])&&
 !one('SELECT 1 FROM users WHERE id=?',[$legacyDeleteUser]),
 'Deleting an automatically trusted historical pair must remove both records without a prior login.');
$blockedProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('legacy-blocked@example.test','Legacy','Blocked',false) RETURNING id")['id'];
$blockedUser=(int)one("INSERT INTO users(name,email,active) VALUES('Legacy Blocked','legacy-blocked@example.test',true) RETURNING id")['id'];
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://roles.example.test','legacy-blocked')",[$blockedProfile]);
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$blockedUser,$existing]);
query('INSERT INTO audit(action) VALUES(?)',['blocco associazione automatica operatore #'.$blockedUser]);
$blockedDirectory=(int)one("SELECT id FROM portal_identities WHERE email='legacy-blocked@example.test'")['id'];
checkRoles(str_contains(rolesRequest('manage',(string)$blockedDirectory),'Seleziona account')&&
 str_contains(rolesRequest('directory-all','1',(string)$blockedDirectory,'legacy-blocked@example.test'),'verifica assistita')&&
 one('SELECT 1 FROM portal_accounts WHERE id=?',[$blockedProfile])&&one('SELECT 1 FROM users WHERE id=?',[$blockedUser]),
 'A revoked automatic association must remain separate and protected against deletion by email alone.');
rolesRequest('local-operator',(string)$localUser,(string)$otherId);
$localAfter=one('SELECT name,email,password_hash,version FROM users WHERE id=?',[$localUser]);
checkRoles($localAfter['name']==='Operatore Storico'&&$localAfter['password_hash']==='local-hash'&&
 one('SELECT 1 FROM desks WHERE user_id=? AND event_id=?',[$localUser,$otherId])&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$localUser])&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$localBooking['id']])===$localBooking,
 'An explicitly selected local operator must retain credentials and unrelated unverified registrations.');
rolesRequest('local-profile',(string)$localUser,'Nome Modificato','local-updated@example.test',(string)$localAfter['version']);
checkRoles(one('SELECT name,email,password_hash FROM users WHERE id=?',[$localUser])===
 ['name'=>'Nome Modificato','email'=>'local-updated@example.test','password_hash'=>'local-hash']&&
 one('SELECT email FROM portal_accounts WHERE id=?',[$localProfile])['email']==='local-role@example.test'&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$localBooking['id']])===$localBooking&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$localUser]),
 'Editing a local operator profile by ID must not alter an unrelated profile or its registration.');
$unverifiedRole=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('pending-role@example.test','Pending','Profile',true) RETURNING id")['id'];
checkRoles(str_contains(rolesRequest('ambiguous-operator',(string)$unverifiedRole,(string)$existing),'verificat')&&
 !one("SELECT id FROM users WHERE identity_email='pending-role@example.test'")&&
 !one('SELECT id FROM staff_portal_links WHERE portal_account_id=?',[$unverifiedRole]),
 'An unverified profile must not be promoted or linked.');
$directOperator=(int)one("INSERT INTO users(name,email,password_hash) VALUES('Direct Sponsor','direct@example.test','unused') RETURNING id")['id'];
$directAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('direct@example.test','Direct','Sponsor') RETURNING id")['id'];
rolesLinkFixture($directAccount,$directOperator,'direct-sponsor-fixture');
$eventArg=(string)$otherId;$standArg=(string)$stand;
checkRoles(str_contains(rolesRequest('stand-unlinked',$eventArg,$standArg,(string)$localUser),'verifica assistita')&&
 !one('SELECT 1 FROM sponsor_users WHERE user_id=? AND sponsor_id=?',[$localUser,$stand])&&
 !one("SELECT 1 FROM portal_accounts WHERE identity_email='local-updated@example.test'"),
 'A sponsor assignment without an explicit profile link must fail atomically without creating a profile by email.');
$adminVersion=(string)one('SELECT version FROM users WHERE id=?',[$admin])['version'];
checkRoles(rolesRequest('stand-admin',$eventArg,$standArg,(string)$directOperator)===$adminVersion,
 'Assigning another operator must not change the administrator session version.');
checkRoles(one("SELECT 1 FROM people WHERE event_id=? AND email='direct@example.test' AND registered AND badge_kind='sponsor'",
 [$otherId])!==null&&one("SELECT 1 FROM mail_outbox WHERE kind='registration' AND recipient='direct@example.test'")!==null,
 'Adding an operator from administrative stand membership must also register Sponsor and enqueue confirmation.');
$sessionVersion=rolesRequest('stand-admin',$eventArg,$standArg,(string)$admin);
checkRoles($sessionVersion===(string)((int)$adminVersion+1)&&activeStaff($admin,(int)$adminVersion)===null,
 'Self-assignment must refresh the current admin session while invalidating older sessions.');
$standView=fn(string $version)=>rolesRequest('stand-admin-view',$eventArg,$standArg,$version);
$closedView=$standView($sessionVersion);
$sponsorLink='href="'.h(url('sponsor-index')).'">Sponsor</a>';
checkRoles(str_contains($closedView,'Abilita Area Sponsor')&&!str_contains($closedView,$sponsorLink),
 'A closed sponsor area must explain how to enable it rather than show the operational menu.');
query('UPDATE events SET sponsors_open=true WHERE id=?',[$otherId]);
query('UPDATE sponsors SET active=false WHERE id=?',[$stand]);
$inactiveView=$standView($sessionVersion);
checkRoles(str_contains($inactiveView,'Stand abilitato')&&!str_contains($inactiveView,$sponsorLink),
 'An inactive stand must explain how to enable it without showing the operational menu.');
query('UPDATE sponsors SET active=true WHERE id=?',[$stand]);
checkRoles(str_contains($standView($sessionVersion),$sponsorLink),
 'The existing admin session must show the Sponsor menu once the assigned stand and area are enabled.');
$removedVersion=rolesRequest('stand-admin',$eventArg,$standArg,(string)$admin,'remove-user');
$removedView=$standView($removedVersion);
checkRoles(str_contains($removedView,'Utenti associati')&&!str_contains($removedView,$sponsorLink),
 'Self-removal must remove the Sponsor menu without logging out the administrator.');

query("INSERT INTO event_registration_links(event_id,kind,token) VALUES(?,'speaker','QU5AB')",[$otherId]);
$invitee=one("INSERT INTO portal_accounts(email) VALUES('speaker@example.test') RETURNING *");
$_POST=['registration_fields_version'=>eventRegistrationFieldVersion('speaker',visibleRegistrationFields($other,'speaker'))];
checkRoles(bookEvent($otherId,$invitee,['first_name'=>'Guest','last_name'=>'Speaker','company'=>'','job'=>''],true,'QU5AB')&&
 one('SELECT badge_kind FROM people WHERE event_id=? AND portal_account_id=?',[$otherId,$invitee['id']])['badge_kind']==='speaker',
 'Registration through a category link must continue to assign that category automatically.');

$promoted=(int)one("INSERT INTO users(name,email,admin) VALUES('New Member','staff@example.test',true) RETURNING id")['id'];
rolesLinkFixture((int)$profile['id'],$promoted,'profile-fixture');
atomic(fn()=>syncAdminEventRegistrations(userId:$promoted));
checkRoles(one('SELECT registration_kind,badge_kind FROM people WHERE id=?',[$sponsorPerson])===
 ['registration_kind'=>'sponsor','badge_kind'=>'staff'],
 'An admin must print Staff even on an existing registration without destroying its original category.');
atomic(function()use($promoted,$profile){
 query('UPDATE users SET admin=false WHERE id=?',[$promoted]);
 revokeAdminEventRegistrations($profile['email']);
});
checkRoles(one('SELECT badge_kind FROM people WHERE id=? AND registered AND eligible',[$sponsorPerson])['badge_kind']==='sponsor',
 'Removing admin status must restore the original badge for an independent registration.');

$existingUsers=(int)one('SELECT count(*) AS total FROM portal_identities')['total'];
query("INSERT INTO portal_accounts(email,first_name,last_name)
 SELECT 'zz'||lpad(n::text,2,'0')||'@example.test','Elena','Rossi' FROM generate_series(1,CAST(? AS integer)) n",[50-$existingUsers]);
$lastEmail='zzz@example.test';
query("INSERT INTO users(name,email) VALUES('Ada De Luca',?)",[$lastEmail]);
$lastId=(string)one('SELECT id FROM portal_identities WHERE email=?',[$lastEmail])['id'];
$firstPage=rolesRequest('directory-all','1');
$lastPage=rolesRequest('directory-all','2');
checkRoles(substr_count($firstPage,'<tr>')===51&&substr_count($lastPage,'<tr>')===2&&
 str_contains($firstPage,'Pagina 1 di 2')&&str_contains($lastPage,'Pagina 2 di 2')&&!str_contains($firstPage,$lastEmail),
 'The complete directory must paginate 51 identities into 50 rows and one row, without duplicates.');
checkRoles(str_contains($firstPage,'<td>Elena</td><td>Rossi</td>')&&
 str_contains($lastPage,'<td>Ada De Luca</td><td>—</td><td>'.$lastEmail.'</td>')&&
 str_contains($lastPage,'aria-label="Modifica '.$lastEmail.'"')&&str_contains($lastPage,'aria-label="Elimina '.$lastEmail.'"')&&
 !str_contains($firstPage,'aria-label="Elimina admin@example.test"'),
 'The directory must preserve unsplit operator names, show labeled actions, and prevent administrators from deleting themselves.');
$confirm=rolesRequest('directory-all','2',$lastId);
checkRoles(str_contains($confirm,'Per confermare digita '.$lastEmail)&&str_contains($confirm,'name=csrf')&&
 str_contains(rolesRequest('directory-all','2',$lastId,'wrong@example.test'),'Digita l’indirizzo esatto')&&
 one('SELECT 1 FROM users WHERE identity_email=?',[$lastEmail])!==null,
 'Opening the confirmation or submitting the wrong address must not delete the user.');
rolesRequest('directory-all','2',$lastId,$lastEmail);
checkRoles(!one('SELECT 1 FROM portal_identities WHERE id=?',[$lastId])&&
 substr_count(rolesRequest('directory-all','2'),'<tr>')===51,
 'Confirming with the exact email must remove the user and make the last available page accessible.');

$ambiguousAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('ambiguous-delete@example.test','Profilo','Distinto') RETURNING id")['id'];
$ambiguousUser=(int)one("INSERT INTO users(name,email,password_hash)
 VALUES('Operatore Distinto','ambiguous-delete@example.test','local-hash') RETURNING id")['id'];
$ambiguousBooking=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'Profilo','Distinto','ambiguous-delete@example.test',?,?,true) RETURNING id",
 [$existing,bin2hex(random_bytes(16)),$ambiguousAccount])['id'];
$ambiguousId=(int)one("SELECT id FROM portal_identities WHERE email='ambiguous-delete@example.test'")['id'];
checkRoles(str_contains(rolesRequest('directory-all','1',(string)$ambiguousId,'ambiguous-delete@example.test'),'verifica assistita')&&
 one('SELECT 1 FROM portal_accounts WHERE id=?',[$ambiguousAccount])&&
 one('SELECT 1 FROM users WHERE id=?',[$ambiguousUser])&&one('SELECT 1 FROM people WHERE id=?',[$ambiguousBooking]),
 'Deleting by email must reject an unlinked operator and profile without deleting either or their registration.');
query("INSERT INTO portal_accounts(email) VALUES('duplicate-delete@example.test'),('DUPLICATE-delete@example.test')");
$duplicateDeleteId=(int)one("SELECT id FROM portal_identities WHERE email='duplicate-delete@example.test'")['id'];
checkRoles(str_contains(rolesRequest('directory-all','1',(string)$duplicateDeleteId,'duplicate-delete@example.test'),'verifica assistita')&&
 (int)one("SELECT count(*) AS n FROM portal_accounts WHERE identity_email='duplicate-delete@example.test'")['n']===2,
 'Deleting by email must preserve distinct profiles with the same normalized email.');
query("INSERT INTO users(name,email,password_hash) VALUES
 ('First','duplicate-user-delete@example.test','one'),('Second','DUPLICATE-user-delete@example.test','two')");
$duplicateUserId=(int)one("SELECT id FROM portal_identities WHERE email='duplicate-user-delete@example.test'")['id'];
checkRoles(str_contains(rolesRequest('directory-all','1',(string)$duplicateUserId,'duplicate-user-delete@example.test'),'verifica assistita')&&
 (int)one("SELECT count(*) AS n FROM users WHERE identity_email='duplicate-user-delete@example.test'")['n']===2,
 'Deleting by email must preserve distinct operators with the same normalized email.');
$orphanAccount=(int)one("INSERT INTO portal_accounts(email) VALUES('orphan-delete@example.test') RETURNING id")['id'];
$orphanBooking=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
 VALUES(?,'Altro','Partecipante','orphan-delete@example.test',?,true) RETURNING id",
 [$existing,bin2hex(random_bytes(16))])['id'];
$orphanIdentity=(int)one("SELECT id FROM portal_identities WHERE email='orphan-delete@example.test'")['id'];
checkRoles(str_contains(rolesRequest('directory-all','1',(string)$orphanIdentity,'orphan-delete@example.test'),'verifica assistita')&&
 one('SELECT 1 FROM portal_accounts WHERE id=?',[$orphanAccount])&&one('SELECT 1 FROM people WHERE id=?',[$orphanBooking]),
 'Deleting by email must not erase a registration without a verified owner.');
$unlinkedAdmin=(int)one("INSERT INTO users(name,email,password_hash,admin)
 VALUES('Local Admin','unlinked-admin@example.test','local-hash',false) RETURNING id")['id'];
$unlinkedAdminProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('unlinked-admin@example.test','Different','Person') RETURNING id")['id'];
rolesRequest('local-admin',(string)$unlinkedAdmin);
checkRoles(flag(one('SELECT admin FROM users WHERE id=?',[$unlinkedAdmin])['admin'])&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$unlinkedAdmin])&&
 !one('SELECT 1 FROM people WHERE portal_account_id=?',[$unlinkedAdminProfile]),
 'Promoting a local operator must preserve unrelated profiles without requiring a link.');
$noLinkEvent=atomic(function(){
 $event=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
  VALUES('No link','no-admin-link','Venue','',now()+interval '3 days',now()+interval '4 days') RETURNING id")['id'];
 syncAdminEventRegistrations($event);
 return $event;
});
checkRoles(one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff',[$noLinkEvent,$adminAccount])&&
 !one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$noLinkEvent,$unlinkedAdminProfile])&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$unlinkedAdmin])&&
 str_contains(rolesRequest('areas',(string)$unlinkedAdmin),'in attesa di un profilo'),
 'An unlinked local admin must not block event creation, claim another profile, or hide the pending status.');
checkRoles(changeEventArchive($noLinkEvent,true)&&changeEventArchive($noLinkEvent,false)&&
 (int)one('SELECT count(*) AS n FROM people WHERE event_id=? AND portal_account_id=?',[$noLinkEvent,$adminAccount])['n']===1&&
 !one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$noLinkEvent,$unlinkedAdminProfile]),
 'Restoring an event must enroll linked admins but skip unlinked admins.');
$recoveryAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('recover@example.test','Linked','Admin') RETURNING id")['id'];
$pendingAccount=(int)one("INSERT INTO portal_accounts(email,email_unverified)
 VALUES('RECOVER@example.test',true) RETURNING id")['id'];
$verifiedAccount=(int)one("INSERT INTO portal_accounts(email)
 VALUES('Recover@example.test') RETURNING id")['id'];
$recoveryEvents=[];
foreach(['Archived conflict','Unverified conflict','Verified separate'] as $i=>$title)
 $recoveryEvents[]=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,archived)
  VALUES(?,?,'Venue','',now()+interval '3 days',now()+interval '4 days',?) RETURNING id",
  [$title,'recovery-'.$i,(int)($i===0)])['id'];
[$archivedConflict,$unverifiedConflict,$verifiedSeparate]=$recoveryEvents;
$orphan=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
 VALUES(?,'Unknown','Owner','recover@example.test',?,true) RETURNING id",[$archivedConflict,bin2hex(random_bytes(16))])['id'];
$pendingPerson=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'Pending','Person','RECOVER@example.test',?,?,true)
 RETURNING id,badge,portal_account_id,registered,eligible,badge_kind",
 [$unverifiedConflict,bin2hex(random_bytes(16)),$pendingAccount]);
$separatePerson=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'Verified','Person','Recover@example.test',?,?,true)
 RETURNING id,badge,portal_account_id,registered,eligible,badge_kind",
 [$verifiedSeparate,bin2hex(random_bytes(16)),$verifiedAccount]);
rolesLinkFixture($recoveryAccount,$unlinkedAdmin,'local-recovery');
checkRoles(one('SELECT 1 FROM staff_portal_links WHERE user_id=? AND portal_account_id=?',[$unlinkedAdmin,$recoveryAccount])&&
 one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff',[$noLinkEvent,$recoveryAccount])&&
 one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff',[$verifiedSeparate,$recoveryAccount])&&
 !one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$unverifiedConflict,$recoveryAccount])&&
 one('SELECT id,badge,portal_account_id,registered,eligible,badge_kind FROM people WHERE id=?',[$pendingPerson['id']])===$pendingPerson&&
 one('SELECT id,badge,portal_account_id,registered,eligible,badge_kind FROM people WHERE id=?',[$separatePerson['id']])===$separatePerson&&
 one('SELECT password_hash FROM users WHERE id=?',[$unlinkedAdmin])['password_hash']==='local-hash',
 'Linking must recover non-conflicting events and preserve distinct verified and unverified profiles and local credentials.');
checkRoles(changeEventArchive($archivedConflict,false)&&
 !one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$archivedConflict,$recoveryAccount])&&
 one('SELECT 1 FROM people WHERE id=? AND portal_account_id IS NULL',[$orphan]),
 'Restoration must succeed without claiming an orphaned registration.');
$recoveryMarkup=rolesRequest('areas',(string)$unlinkedAdmin);
checkRoles(str_contains($recoveryMarkup,'verifica assistita')&&str_contains($recoveryMarkup,'Archived conflict')&&
 str_contains($recoveryMarkup,'Unverified conflict')&&str_contains($recoveryMarkup,'Riprova iscrizioni automatiche'),
 'The operator must see each conflicting event and a reachable retry action.');
rolesRequest('areas-retry',(string)$unlinkedAdmin);
checkRoles(!one('SELECT 1 FROM people WHERE event_id IN (?,?) AND portal_account_id=?',
 [$archivedConflict,$unverifiedConflict,$recoveryAccount])&&
 one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$unlinkedAdmin]),
 'Retrying unresolved conflicts must preserve the link and existing registrations.');
query('DELETE FROM people WHERE id IN (?,?)',[$orphan,$pendingPerson['id']]);
rolesRequest('areas-retry',(string)$unlinkedAdmin);
rolesRequest('areas-retry',(string)$unlinkedAdmin);
foreach([$archivedConflict,$unverifiedConflict,$verifiedSeparate,$noLinkEvent] as $event)
 checkRoles((int)one('SELECT count(*) AS n FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff',
  [$event,$recoveryAccount])['n']===1,'Resolved enrollments must be retried idempotently.');
query('UPDATE portal_accounts SET email_unverified=true WHERE id=?',[$recoveryAccount]);
$temporarilyUnverified=atomic(function(){
 $event=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
  VALUES('Pending verification','pending-verification','Venue','',now()+interval '3 days',now()+interval '4 days') RETURNING id")['id'];
 syncAdminEventRegistrations($event);
 return $event;
});
checkRoles(!one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$temporarilyUnverified,$recoveryAccount])&&
 !adminEnrollmentStatus($unlinkedAdmin)['linked'],
 'A currently unverified linked profile must also be skipped without blocking the event.');
query('UPDATE portal_accounts SET email_unverified=false WHERE id=?',[$recoveryAccount]);
rolesRequest('areas-retry',(string)$unlinkedAdmin);
checkRoles(one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff',
 [$temporarilyUnverified,$recoveryAccount])!==null,'An enrollment can be recovered after profile verification.');
$dbFailureEvent=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,archived)
 VALUES('Database failure','db-failure','Venue','',now()+interval '3 days',now()+interval '4 days',true) RETURNING id")['id'];
query('ALTER TABLE people RENAME COLUMN admin_staff TO unavailable_admin_staff');
try{
 changeEventArchive($dbFailureEvent,false);
 throw new RuntimeException('An unexpected database error was treated as a restoration conflict.');
}catch(PDOException $ex){
 checkRoles($ex->getCode()==='42703','Unexpected restoration errors must propagate.');
}finally{query('ALTER TABLE people RENAME COLUMN unavailable_admin_staff TO admin_staff');}
checkRoles(flag(one('SELECT archived FROM events WHERE id=?',[$dbFailureEvent])['archived']),
 'An unexpected restoration error must roll back the event change.');
$db->beginTransaction();
try{
 query('DROP TABLE staff_portal_links');
 syncAdminEventRegistrations($noLinkEvent);
 throw new RuntimeException('A missing link table was treated as an unlinked administrator.');
}catch(LogicException $ex){
 checkRoles(str_contains($ex->getMessage(),'Tabella'),'A missing schema must remain an unexpected error.');
}finally{$db->rollBack();}
query('DELETE FROM users WHERE id=?',[$unlinkedAdmin]);
$failedAccount=(int)one("INSERT INTO portal_accounts(email) VALUES('failure-profile@example.test') RETURNING id")['id'];
$failedAdmin=(int)one("INSERT INTO users(name,email,admin) VALUES('Failure','failure-admin@example.test',true) RETURNING id")['id'];
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://roles.example.test','failure')",[$failedAccount]);
$db->beginTransaction();
try{
 query('ALTER TABLE people RENAME COLUMN admin_staff TO unavailable_admin_staff');
 staffOidcBind($failedAccount,$failedAdmin);
 throw new RuntimeException('An unexpected database error was treated as a recoverable conflict.');
}catch(PDOException $ex){
 checkRoles($ex->getCode()==='42703','The database error must propagate rather than being classified as a conflict.');
}finally{$db->rollBack();}
checkRoles(!one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$failedAdmin]),
 'Unexpected recovery errors must roll back the entire link transaction.');
query('DELETE FROM users WHERE id=?',[$failedAdmin]);

$crossAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('cross-profile@example.test','Cross','Profile') RETURNING id")['id'];
$crossUser=(int)one("INSERT INTO users(name,email,password_hash)
 VALUES('Cross Operator','cross-operator@example.test','cross-hash') RETURNING id")['id'];
rolesLinkFixture($crossAccount,$crossUser,'cross-email-fixture');
$unrelatedCrossAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('cross-operator@example.test','Different','Person') RETURNING id")['id'];
$unrelatedCrossBooking=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'Different','Person','cross-operator@example.test',?,?,true)
 RETURNING id,first_name,last_name,email,registered,eligible,badge_kind",
 [$otherId,bin2hex(random_bytes(16)),$unrelatedCrossAccount]);
$crossBooking=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'Cross','Profile','cross-profile@example.test',?,?,true)
 RETURNING id,first_name,last_name,email,registered,eligible,badge_kind",
 [$existing,bin2hex(random_bytes(16)),$crossAccount]);
foreach([['role_account_id'=>$unrelatedCrossAccount],['role_account_id'=>$crossAccount,'role_link_id'=>-1]] as $wrongBinding){
 try{
  atomic(fn()=>registerEventRole($other,['id'=>$crossUser,'name'=>'Cross Operator',
   'identity_email'=>'cross-operator@example.test']+$wrongBinding,'sponsor'));
  throw new RuntimeException('An invalid explicit link was accepted.');
 }catch(DomainException $ex){
  checkRoles(str_contains($ex->getMessage(),'verifica assistita')&&
   one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$unrelatedCrossBooking['id']])===$unrelatedCrossBooking,
   'A mismatched or stale link must not fall back to the operator email.');
 }
}
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$crossUser,$existing]);
$crossId=(int)one("SELECT id FROM portal_identities WHERE email='cross-profile@example.test'")['id'];
$crossUserId=(int)one("SELECT id FROM portal_identities WHERE email='cross-operator@example.test'")['id'];
query('UPDATE users SET admin=true WHERE id=?',[$crossUser]);
[$conflictEvent,$conflicts]=atomic(function(){
  $event=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
   VALUES('Conflict','cross-conflict','Venue','',now()+interval '3 days',now()+interval '4 days') RETURNING id")['id'];
  query("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
   VALUES(?,'Unknown','Owner','cross-profile@example.test',?,true)",[$event,bin2hex(random_bytes(16))]);
  return [$event,syncAdminEventRegistrations($event)];
 });
checkRoles(in_array(['event_id'=>$conflictEvent,'user_id'=>$crossUser],$conflicts,true)&&
 !one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$conflictEvent,$crossAccount])&&
 one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id IS NULL',[$conflictEvent]),
 'A conflicting legacy registration must remain untouched while event creation succeeds.');
$createdEvent=atomic(function(){
 $event=one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
  VALUES('Cross email','cross-email','Venue','',now()+interval '3 days',now()+interval '4 days') RETURNING id");
 syncAdminEventRegistrations((int)$event['id']);
 return (int)$event['id'];
});
checkRoles(one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff AND registered',
 [$createdEvent,$crossAccount])&&!one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',
 [$createdEvent,$unrelatedCrossAccount])&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$unrelatedCrossBooking['id']])===$unrelatedCrossBooking,
 'Creating an event must enroll the linked profile by ID, never the operator email’s unrelated profile.');
checkRoles(changeEventArchive($createdEvent,true)&&changeEventArchive($createdEvent,false)&&
 (int)one('SELECT count(*) AS n FROM people WHERE event_id=? AND portal_account_id=?',[$createdEvent,$crossAccount])['n']===1,
 'Restoring an event must preserve one registration for the explicitly linked profile.');
$db->beginTransaction();
try{
 $duplicateProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
  VALUES('CROSS-profile@example.test','Different','Account') RETURNING id")['id'];
 $separateEvent=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
  VALUES('Separate','cross-separate','Venue','',now()+interval '3 days',now()+interval '4 days') RETURNING id")['id'];
 $different=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
  VALUES(?,'Different','Account','CROSS-profile@example.test',?,?,true)
  RETURNING id,first_name,last_name,registered,eligible,badge_kind",
  [$separateEvent,bin2hex(random_bytes(16)),$duplicateProfile]);
 query('INSERT INTO event_waitlist(event_id,account_id) VALUES(?,?),(?,?)',
  [$separateEvent,$crossAccount,$separateEvent,$duplicateProfile]);
 syncAdminEventRegistrations($separateEvent,$crossUser);
 checkRoles(one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff',
  [$separateEvent,$crossAccount])&&
  one('SELECT id,first_name,last_name,registered,eligible,badge_kind FROM people WHERE id=?',[$different['id']])===$different&&
  !one('SELECT 1 FROM event_waitlist WHERE event_id=? AND account_id=?',[$separateEvent,$crossAccount])&&
  one('SELECT 1 FROM event_waitlist WHERE event_id=? AND account_id=?',[$separateEvent,$duplicateProfile]),
  'Equal email addresses on separate profiles must not merge registrations or remove another profile’s waitlist entry.');
}finally{$db->rollBack();}
$crossOrphan=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
 VALUES(?,'Unknown','Owner','cross-profile@example.test',?,true) RETURNING id",
 [$otherId,bin2hex(random_bytes(16))])['id'];
$crossBeforeConflict=one('SELECT admin,active,version,email FROM users WHERE id=?',[$crossUser]);
checkRoles(str_contains(rolesRequest('ambiguous-operator',(string)$crossAccount,(string)$otherId),'verifica assistita')&&
 one('SELECT admin,active,version,email FROM users WHERE id=?',[$crossUser])===$crossBeforeConflict&&
 one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$crossUser,$existing])&&
 !one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$crossUser,$otherId])&&
 one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff AND registered',[$createdEvent,$crossAccount])&&
 one('SELECT 1 FROM people WHERE id=?',[$crossOrphan]),
 'An ambiguous registration must roll back both role changes and admin-registration revocation.');
query('DELETE FROM people WHERE id=?',[$crossOrphan]);
rolesRequest('ambiguous-operator',(string)$crossAccount,(string)$otherId);
checkRoles(!one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$crossUser,$existing])&&
 one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$crossUser,$otherId])&&
 one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND operational_staff',[$otherId,$crossAccount])&&
 !flag(one('SELECT registered FROM people WHERE event_id=? AND portal_account_id=?',[$createdEvent,$crossAccount])['registered'])&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$crossBooking['id']])===$crossBooking&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$unrelatedCrossBooking['id']])===$unrelatedCrossBooking&&
 one('SELECT email,password_hash FROM users WHERE id=?',[$crossUser])===
  ['email'=>'cross-operator@example.test','password_hash'=>'cross-hash'],
 'Changing roles and revoking admin must affect only the explicitly linked profile and preserve the operator email.');
rolesRequest('stand-admin',(string)$otherId,(string)$stand,(string)$crossUser);
checkRoles(one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND assigned_sponsor',[$otherId,$crossAccount])&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$unrelatedCrossBooking['id']])===$unrelatedCrossBooking,
 'Sponsor assignment by user ID must update only its explicitly linked profile.');
rolesRequest('staff',(string)$crossAccount);
checkRoles(!one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$crossUser,$otherId])&&
 !flag(one('SELECT operational_staff FROM people WHERE event_id=? AND portal_account_id=?',[$otherId,$crossAccount])['operational_staff'])&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$unrelatedCrossBooking['id']])===$unrelatedCrossBooking,
 'Revoking an operational role must not change registrations of a different profile.');
foreach([[$crossId,'cross-profile@example.test'],[$crossUserId,'cross-operator@example.test']] as [$crossIdentity,$crossEmail])
 checkRoles(str_contains(rolesRequest('directory-all','1',(string)$crossIdentity,$crossEmail),'verifica assistita')&&
  one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=? AND user_id=?',[$crossAccount,$crossUser])&&
  one('SELECT 1 FROM people WHERE id=?',[$crossBooking['id']])&&
  one('SELECT 1 FROM portal_accounts WHERE id=?',[$unrelatedCrossAccount])&&
  one('SELECT 1 FROM people WHERE id=?',[$unrelatedCrossBooking['id']])&&
  !one('SELECT 1 FROM event_organizers WHERE user_id=?',[$crossUser]),
  'Deleting either side of a cross-email link must preserve both identities and their data.');
rolesRequest('save-profile',(string)$crossId,'cross-profile@example.test','Updated','Profile');
checkRoles(one('SELECT first_name,last_name,email FROM portal_accounts WHERE id=?',[$crossAccount])===
 ['first_name'=>'Updated','last_name'=>'Profile','email'=>'cross-profile@example.test']&&
 one('SELECT name,email,password_hash FROM users WHERE id=?',[$crossUser])===
 ['name'=>'Updated Profile','email'=>'cross-operator@example.test','password_hash'=>'cross-hash']&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$crossBooking['id']])===$crossBooking&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$unrelatedCrossBooking['id']])===$unrelatedCrossBooking&&
 !one('SELECT 1 FROM event_organizers WHERE user_id=?',[$crossUser]),
 'Updating an explicitly linked profile must update the operator name by ID without changing emails or registrations.');
$unrelatedCrossUser=(int)one("INSERT INTO users(name,email,password_hash)
 VALUES('Unrelated Operator','cross-profile@example.test','other-hash') RETURNING id")['id'];
rolesRequest('save-profile',(string)$crossId,'cross-profile@example.test','Only','Linked','','','',(string)$crossAccount);
checkRoles(one('SELECT name,email FROM users WHERE id=?',[$crossUser])===
 ['name'=>'Only Linked','email'=>'cross-operator@example.test']&&
 one('SELECT name,email,password_hash FROM users WHERE id=?',[$unrelatedCrossUser])===
 ['name'=>'Unrelated Operator','email'=>'cross-profile@example.test','password_hash'=>'other-hash']&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$crossBooking['id']])===$crossBooking&&
 one('SELECT id,first_name,last_name,email,registered,eligible,badge_kind FROM people WHERE id=?',[$unrelatedCrossBooking['id']])===$unrelatedCrossBooking,
 'A profile name change must update only its explicitly linked operator, not an email-matched operator or registrations.');

$deleteAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('linked-delete@example.test','Linked','User') RETURNING id")['id'];
$deleteUser=(int)one("INSERT INTO users(name,email,password_hash)
 VALUES('Linked User','linked-delete@example.test','local-hash') RETURNING id")['id'];
rolesLinkFixture($deleteAccount,$deleteUser,'delete-fixture');
$linkedDirectory=(int)one("SELECT id FROM portal_identities WHERE email='linked-delete@example.test'")['id'];
$linkedCard=rolesRequest('manage',(string)$linkedDirectory);
checkRoles(str_contains($linkedCard,'Ruoli operativi')&&!str_contains($linkedCard,'Seleziona account'),
 'A linked profile and operator must open one user card.');
$deleteExternal=(int)one('SELECT id FROM portal_external_identities WHERE portal_account_id=?',[$deleteAccount])['id'];
$otherAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('other-proposal@example.test','Other','Person') RETURNING id")['id'];
$otherUser=(int)one("INSERT INTO users(name,email) VALUES('Other Person','other-proposal@example.test') RETURNING id")['id'];
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://roles.example.test','other-proposal')",[$otherAccount]);
$otherExternal=(int)one('SELECT id FROM portal_external_identities WHERE portal_account_id=?',[$otherAccount])['id'];
$proposalSql="INSERT INTO staff_reconciliation_proposals
 (account_id,identity_id,user_id,approver_id,approver_version,user_version,account_version,
  provider,issuer,subject,user_factor_hash,approver_factor_hash,roles,verification_reference,status,expires_at)
 VALUES(?,?,?,?,1,1,1,'google','https://roles.example.test',?,'factor','approver-factor','{}','reference',?,now()+interval '1 day') RETURNING id";
$deletedProposal=(int)one($proposalSql,[$deleteAccount,$deleteExternal,$deleteUser,$admin,'delete-fixture','revoked'])['id'];
$otherProposal=(int)one($proposalSql,[$otherAccount,$otherExternal,$otherUser,$deleteUser,'other-proposal','pending'])['id'];
query("INSERT INTO portal_external_identity_audit(portal_account_id,provider,action) VALUES(?,'google','login')",[$deleteAccount]);
query('INSERT INTO audit(action) VALUES(?)',['blocco associazione automatica profilo #'.$deleteAccount]);
query('INSERT INTO audit(action) VALUES(?)',['blocco associazione automatica operatore #'.$deleteUser]);
$deleteBooking=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'Linked','User','linked-delete@example.test',?,?,true) RETURNING id",
 [$existing,bin2hex(random_bytes(16)),$deleteAccount])['id'];
$deleteIdentity=(int)one("SELECT id FROM portal_identities WHERE email='linked-delete@example.test'")['id'];
rolesRequest('directory-all','1',(string)$deleteIdentity,'linked-delete@example.test');
checkRoles(!one('SELECT 1 FROM portal_identities WHERE id=?',[$deleteIdentity])&&
 !one('SELECT 1 FROM users WHERE id=?',[$deleteUser])&&!one('SELECT 1 FROM portal_accounts WHERE id=?',[$deleteAccount])&&
 !one('SELECT 1 FROM people WHERE id=?',[$deleteBooking])&&
 !one('SELECT 1 FROM staff_reconciliation_proposals WHERE id=?',[$deletedProposal])&&
 !one('SELECT 1 FROM portal_external_identity_audit WHERE portal_account_id=?',[$deleteAccount])&&
 !one('SELECT 1 FROM audit WHERE action IN (?,?)',['blocco associazione automatica profilo #'.$deleteAccount,
  'blocco associazione automatica operatore #'.$deleteUser]),
 'An unambiguous linked identity must remain deletable with its registration.');
$recreated=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('linked-delete@example.test','Linked','User',false) RETURNING id")['id'];
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://roles.example.test','delete-fixture')",[$recreated]);
checkRoles($recreated!==$deleteAccount&&!one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=?',[$recreated])&&
 !one('SELECT 1 FROM people WHERE portal_account_id=?',[$recreated]),
 'Re-registering a deleted social identity must start without the previous roles or bookings.');
$otherProposalRow=one('SELECT * FROM staff_reconciliation_proposals WHERE id=?',[$otherProposal]);
checkRoles($otherProposalRow&&$otherProposalRow['status']==='cancelled'&&(int)$otherProposalRow['approver_id']===0&&
 (int)$otherProposalRow['approver_version']===0&&$otherProposalRow['approver_factor_hash']===''&&
 $otherProposalRow['verification_reference']===''&&one('SELECT 1 FROM users WHERE id=?',[$otherUser])&&
 one('SELECT 1 FROM portal_accounts WHERE id=?',[$otherAccount]),
 'Deleting an approver must anonymize their evidence without deleting the other person.');
$revokedAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('deleted-revoked@example.test','Deleted','Profile') RETURNING id")['id'];
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://roles.example.test','deleted-revoked')",[$revokedAccount]);
$revokedExternal=(int)one('SELECT id FROM portal_external_identities WHERE portal_account_id=?',[$revokedAccount])['id'];
$revokedProposal=(int)one($proposalSql,[$revokedAccount,$revokedExternal,$otherUser,$admin,'deleted-revoked','revoked'])['id'];
$revokedDirectory=(int)one("SELECT id FROM portal_identities WHERE email='deleted-revoked@example.test'")['id'];
rolesRequest('directory-all','1',(string)$revokedDirectory,'deleted-revoked@example.test');
checkRoles(!one('SELECT 1 FROM staff_reconciliation_proposals WHERE id=?',[$revokedProposal])&&
 one('SELECT 1 FROM audit WHERE action=?',['blocco associazione automatica operatore #'.$otherUser])&&
 staffAutomaticRevocationBlocks($otherAccount,$otherUser)&&
 one('SELECT 1 FROM users WHERE id=?',[$otherUser]),
 'Deleting a profile must preserve the surviving operator’s automatic-link block.');
foreach(['profile','operator'] as $side){
 $profileEmail='aaa-'.$side.'-profile@example.test';
 $operatorEmail='aaa-'.$side.'-operator@example.test';
 $unifiedProfile=(int)one('INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES(?,?,?,false) RETURNING id',[$profileEmail,'Unified',$side])['id'];
 $operator=(int)one('INSERT INTO users(name,email) VALUES(?,?) RETURNING id',
  ['Unified '.$side,$operatorEmail])['id'];
 rolesLinkFixture($unifiedProfile,$operator,'different-address-'.$side);
 query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$operator,$existing]);
 $booking=(int)one('INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
  VALUES(?,?,?,?,?,?,true) RETURNING id',[$existing,'Unified',$side,$profileEmail,bin2hex(random_bytes(16)),$unifiedProfile])['id'];
 foreach([$profileEmail,$operatorEmail] as $email)
  query("INSERT INTO participant_applications(email,first_name,last_name,company,job,linkedin)
   VALUES(?,'Unified','User','','','')",[$email]);
 $profileIdentity=(int)one('SELECT id FROM portal_identities WHERE email=?',[$profileEmail])['id'];
 $operatorIdentity=(int)one('SELECT id FROM portal_identities WHERE email=?',[$operatorEmail])['id'];
 $directory=rolesRequest('directory-all','1');
 $search=rolesRequest('directory',$operatorEmail,'partial');
 checkRoles(str_contains($directory,$profileEmail)&&!str_contains($directory,$operatorEmail),
  'The complete directory must show only the linked profile address.');
 checkRoles(str_contains($search,$profileEmail)&&!str_contains($search,$operatorEmail)&&str_contains($search,'Organizer'),
  'Searching the operator address must show the linked profile and its role.');
 checkRoles(!str_contains(rolesRequest('manage',(string)$profileIdentity),'Seleziona account')&&
  !str_contains(rolesRequest('manage',(string)$operatorIdentity),'Seleziona account'),
  'A verified cross-email link must open one manageable user from either address.');
 $selected=$side==='profile'?$profileIdentity:$operatorIdentity;
 $selectedEmail=$side==='profile'?$profileEmail:$operatorEmail;
 rolesRequest('directory-all','1',(string)$selected,$selectedEmail);
 checkRoles(!one('SELECT 1 FROM portal_accounts WHERE id=?',[$unifiedProfile])&&
  !one('SELECT 1 FROM users WHERE id=?',[$operator])&&!one('SELECT 1 FROM people WHERE id=?',[$booking])&&
  !one('SELECT 1 FROM portal_identities WHERE id IN (?,?)',[$profileIdentity,$operatorIdentity])&&
  !one('SELECT 1 FROM participant_applications WHERE email IN (?,?)',[$profileEmail,$operatorEmail]),
  'Deleting either side of an unambiguous cross-email link must remove both identities and their data.');
}

$previous='staff@example.test';
$newAddress='corrected@example.test';
$staffVersion=(int)one('SELECT version FROM users WHERE id=?',[$promoted])['version'];
$registration=one('SELECT badge,registration_kind,registered,eligible FROM people WHERE id=?',[$sponsorPerson]);
$legacy=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
 VALUES(?,'New','Member',?,?,true) RETURNING id",[$otherId,$previous,bin2hex(random_bytes(16))]);
query("INSERT INTO mail_outbox(transport,kind,recipient,state,expires_at)
 VALUES('graph','code',?,'accepted',clock_timestamp()+interval '5 minutes')",[$previous]);
$page=rolesRequest('manage',(string)$identity);
$document=new DOMDocument();
$document->loadHTML($page,LIBXML_NOERROR|LIBXML_NOWARNING);
$profileLayout=new DOMXPath($document);
$profileBox='//div[contains(@class,"managed-profile")]/section[1]';
checkRoles($profileLayout->evaluate('count('.$profileBox.'/form/div[@class="split"][label/input[@name="first_name"]][label/input[@name="last_name"]])')===1.0&&
 $profileLayout->evaluate('count('.$profileBox.'/form/label/input[@name="email"])')===1.0&&
 $profileLayout->evaluate('count('.$profileBox.'/form//input[@name="update_future_registrations" and not(@checked)])')===1.0&&
 $profileLayout->evaluate('count('.$profileBox.'/form/button[text()="Salva"])')===1.0&&
 $profileLayout->evaluate('count('.$profileBox.'/following-sibling::section/h2)')===1.0&&
 $profileLayout->evaluate('count('.$profileBox.'/../following-sibling::section/form[not(.//input[@name="first_name" or @name="last_name" or @name="email"])][button="Salva ruoli"])')===1.0&&
 !str_contains(rolesRequest('manage',(string)one('SELECT id FROM portal_identities WHERE email=?',['operator@example.test'])['id']),'value=save-profile'),
 'Only a portal profile must group name and email under one save, next to participation and separate from roles.');
foreach(['incorrect'=>'indirizzo email valido','admin@example.test'=>'già associato'] as $address=>$message){
 checkRoles(str_contains(rolesRequest('save-profile',(string)$identity,$address,'Ada','Corrected'),$message)&&
  portalAccount($previous,false)['first_name']===$profile['first_name']&&
  one('SELECT name FROM users WHERE id=?',[$promoted])['name']==='New Member',
  'An invalid or duplicate address must not change the email or name.');
}
checkRoles(str_contains(rolesRequest('save-profile',(string)$identity,$newAddress,'Ada','Corrected','',(string)$promoted,(string)$staffVersion),
 'riservata agli amministratori')&&portalAccount($previous,false)!==null,'A non-admin must not be able to change the email.');
checkRoles(str_contains(rolesRequest('save-profile',(string)$identity,$previous,'Ada',''),'Inserisci nome e cognome')&&
 portalAccount($previous,false)['first_name']===$profile['first_name'],'Both profile name fields must be required on the server.');
checkRoles(str_contains(rolesRequest('save-profile',(string)$identity,$previous,'Ada','Corrected','stale'),'Il profilo è cambiato')&&
 portalAccount($previous,false)['first_name']===$profile['first_name'],'Stale forms must not overwrite newer names.');
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$promoted,$otherId]);
rolesRequest('save-profile',(string)$identity,' Corrected@Example.Test ','Ada','Corrected');
$updated=portalAccount($newAddress,false);
checkRoles($updated&&$updated['id']===$profile['id']&&flag($updated['email_unverified'])&&
 $updated['first_name']==='Ada'&&$updated['last_name']==='Corrected'&&
 (int)$updated['password_version']>(int)$profile['password_version']&&portalAccount($previous,false)===null&&
 one('SELECT email FROM portal_identities WHERE id=?',[$identity])['email']===$newAddress&&
 !one('SELECT 1 FROM portal_identities WHERE email=?',[$previous]),
 'One save must update the name and normalized email without changing the account or directory ID.');
checkRoles(one('SELECT badge,registration_kind,registered,eligible,email FROM people WHERE id=?',[$sponsorPerson])===
 ($registration+['email'=>$newAddress])&&one('SELECT email FROM people WHERE id=?',[$legacy['id']])['email']===$newAddress&&
 one('SELECT first_name,last_name FROM people WHERE id=?',[$sponsorPerson])===['first_name'=>'New','last_name'=>'Member']&&
 one('SELECT email,name,version FROM users WHERE id=?',[$promoted])===['email'=>$newAddress,'name'=>'Ada Corrected','version'=>$staffVersion+1]&&
 one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$promoted,$otherId])!==null&&
 !one("SELECT 1 FROM mail_outbox WHERE kind='code' AND recipient=?",[$previous]),
 'Bookings and roles must be preserved while old operational sessions and codes expire.');

$portalOnly='zz01@example.test';
$portalOnlyId=one('SELECT id FROM portal_identities WHERE email=?',[$portalOnly])['id'];
rolesRequest('save-profile',(string)$portalOnlyId,$portalOnly,'Maria Luisa','De Rossi');
$portalOnlyProfile=portalAccount($portalOnly,false);
checkRoles($portalOnlyProfile['first_name']==='Maria Luisa'&&$portalOnlyProfile['last_name']==='De Rossi'&&!flag($portalOnlyProfile['email_unverified'])&&
 !one('SELECT id FROM users WHERE identity_email=?',[$portalOnly]),
 'A name-only save must persist for a portal-only profile without changing email verification or creating an operator.');
$oldVersion=managedProfileVersion($portalOnlyProfile);
query("UPDATE portal_accounts SET first_name='Giulia' WHERE id=?",[$portalOnlyProfile['id']]);
$_SESSION=['uid'=>$admin,'version'=>one('SELECT version FROM users WHERE id=?',[$admin])['version']];
try{
 saveManagedPortalProfile($portalOnlyProfile,['id'=>$portalOnlyId,'email'=>$portalOnly],'new-portal@example.test',
  'Maria Luisa','De Rossi',0,$admin,false,$oldVersion);
 throw new RuntimeException('A stale profile was saved.');
}catch(DomainException $ex){
 checkRoles(str_contains($ex->getMessage(),'Il profilo è cambiato')&&
  portalAccount($portalOnly,false)['first_name']==='Giulia'&&!portalAccount('new-portal@example.test',false),
  'A stale form must not overwrite a newer name or change its email.');
}

$historyEvents=rows("INSERT INTO events(title,slug,venue,description,start_at,end_at,archived,manually_completed,test_only)
 VALUES('Past','name-past','Venue','',now()-interval '2 days',now()-interval '1 day',false,false,false),
 ('Ongoing','name-ongoing','Venue','',now()-interval '1 day',now()+interval '1 day',false,false,false),
 ('Completed','name-completed','Venue','',now()+interval '1 day',now()+interval '2 days',false,true,false),
 ('Archived','name-archived','Venue','',now()+interval '1 day',now()+interval '2 days',true,false,false),
 ('Test','name-test','Venue','',now()+interval '1 day',now()+interval '2 days',false,false,true)
 RETURNING id");
foreach($historyEvents as $event)
 query("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
  VALUES(?,'Old','Name',?,?,?,true)",[$event['id'],$newAddress,bin2hex(random_bytes(16)),$profile['id']]);
$otherProfile=one("INSERT INTO portal_accounts(email,first_name,last_name) VALUES('other-name@example.test','Other','Person') RETURNING id");
$otherPerson=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'Other','Person',?,?,?,true) RETURNING id",[$existing,$newAddress,bin2hex(random_bytes(16)),$otherProfile['id']]);
rolesRequest('save-profile',(string)$identity,$newAddress,'Ada','Corrected','update');
checkRoles(one('SELECT first_name,last_name FROM people WHERE id=?',[$legacy['id']])===['first_name'=>'New','last_name'=>'Member'],
 'Unverified accounts must not change unlinked legacy bookings.');
query('UPDATE portal_accounts SET email_unverified=false WHERE id=?',[$profile['id']]);
rolesRequest('save-profile',(string)$identity,$newAddress,'Ada','Corrected','update');
checkRoles(one('SELECT first_name,last_name FROM people WHERE id=?',[$sponsorPerson])===['first_name'=>'Ada','last_name'=>'Corrected']&&
 one('SELECT first_name,last_name FROM people WHERE id=?',[$legacy['id']])===['first_name'=>'Ada','last_name'=>'Corrected']&&
 one('SELECT first_name,last_name FROM people WHERE id=?',[$otherPerson['id']])===['first_name'=>'Other','last_name'=>'Person']&&
 (int)one("SELECT count(*) AS total FROM people p JOIN events e ON e.id=p.event_id
  WHERE e.slug LIKE 'name-%' AND p.first_name='Old' AND p.last_name='Name'")['total']===5,
 'Opting in must update linked and legacy future bookings even with an unchanged profile, without touching other accounts or historical events.');
rolesRequest('save-profile',(string)$identity,$newAddress,'Ada Corrected','De Rossi');
rolesRequest('save-profile',(string)$identity,$newAddress,'Ada','Corrected De Rossi');
checkRoles(portalAccount($newAddress,false)['first_name']==='Ada'&&
 portalAccount($newAddress,false)['last_name']==='Corrected De Rossi',
 'Changing the boundary between names must be saved even when the combined name is unchanged.');
rolesRequest('save-profile',(string)$identity,'final@example.test','Gian Marco','Bianchi','update');
checkRoles(one('SELECT first_name,last_name,email FROM people WHERE id=?',[$legacy['id']])===
 ['first_name'=>'Ada','last_name'=>'Corrected','email'=>'final@example.test']&&
 one('SELECT first_name,last_name FROM people WHERE id=?',[$sponsorPerson])===
 ['first_name'=>'Gian Marco','last_name'=>'Bianchi']&&
 one('SELECT name FROM users WHERE id=?',[$promoted])['name']==='Gian Marco Bianchi',
 'Changing email and opting in must update linked bookings and the operator, but not unverified legacy names.');

$unverified=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('unverified-legacy@example.test','New','Owner',true) RETURNING *");
$unverifiedIdentity=one('SELECT id,email FROM portal_identities WHERE email=?',[$unverified['identity_email']]);
$unverifiedLegacy=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
 VALUES(?,'Legacy','Owner',?,?,true) RETURNING id",[$otherId,$unverified['email'],bin2hex(random_bytes(16))]);
$linked=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered)
 VALUES(?,'New','Owner',?,?,?,true) RETURNING id",[$otherId,$unverified['email'],bin2hex(random_bytes(16)),$unverified['id']]);
saveManagedPortalProfile($unverified,$unverifiedIdentity,'renamed-unverified@example.test','New','Owner',0,$admin,true,managedProfileVersion($unverified));
atomic(fn()=>verifiedParticipantAccount('renamed-unverified@example.test',[]));
[$owner,$ownerArgs]=participantBookingOwner('renamed-unverified@example.test');
checkRoles(one('SELECT email FROM people WHERE id=?',[$unverifiedLegacy['id']])['email']===$unverified['email']&&
 one('SELECT email FROM people WHERE id=?',[$linked['id']])['email']==='renamed-unverified@example.test'&&
 !one('SELECT 1 FROM people p WHERE p.id=? AND '.$owner,[$unverifiedLegacy['id'],...$ownerArgs]),
 'Changing an unverified email must never transfer unrelated legacy registrations, even after verification.');

$staleAccount=one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('stale-booking@example.test','Old','Name') RETURNING *");
$staleIdentity=one('SELECT id,email FROM portal_identities WHERE email=?',[$staleAccount['identity_email']]);
saveManagedPortalProfile($staleAccount,$staleIdentity,$staleAccount['email'],'Corrected','Name',0,$admin,true,managedProfileVersion($staleAccount));
$_POST=['registration_fields_version'=>eventRegistrationFieldVersion('participant',visibleRegistrationFields($other,'participant'))];
try{
 bookEvent($otherId,$staleAccount,$staleAccount,true);
 throw new RuntimeException('An enrollment with stale profile data was accepted.');
}catch(DomainException $ex){
 checkRoles(str_contains($ex->getMessage(),'Il profilo è cambiato')&&
  one('SELECT first_name FROM portal_accounts WHERE id=?',[$staleAccount['id']])['first_name']==='Corrected'&&
  !one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$otherId,$staleAccount['id']]),
  'A stale enrollment must not overwrite an administrator correction or create a booking.');
}

query('DROP TABLE staff_portal_links');
query('ALTER TABLE people DROP COLUMN badge_kind,DROP COLUMN assigned_staff,DROP COLUMN operational_staff,DROP COLUMN assigned_sponsor');
query("ALTER TABLE people ADD COLUMN badge_kind text NOT NULL DEFAULT 'participant'");
query("UPDATE people SET badge_kind='staff' WHERE id=?",[$historical['id']]);
query('UPDATE portal_schema_version SET version=8');
$beforeUnsafeMigration=one('SELECT id,badge,registered,eligible FROM people WHERE id=?',[$historical['id']]);
checkRoles(migratePortalSchema()&&!migratePortalSchema()&&
 one('SELECT id,badge,registered,eligible FROM people WHERE id=?',[$historical['id']])===$beforeUnsafeMigration&&
 one('SELECT badge_kind FROM people WHERE id=?',[$historical['id']])['badge_kind']==='staff'&&
 !one('SELECT 1 FROM staff_portal_links'),
 'A v8 migration must preserve existing badge categories without inferring role ownership by email.');

echo "Event registration role integration checks passed.\n";
