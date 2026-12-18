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
 $actor=one('SELECT id,version FROM users WHERE email=?',[$argv[1]==='category'?'operator@example.test':'admin@example.test']);
 $_SESSION=['uid'=>$actor['id'],'version'=>$actor['version'],'admin_mfa_verified'=>true];
 if($argv[1]==='category'){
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
 }elseif($argv[1]==='save-profile'){
  if(isset($argv[5]))$_SESSION=['uid'=>$argv[5],'version'=>$argv[6]];
  $_GET=['i'=>$argv[2]];
  $_POST=['action'=>'save-profile','email'=>$argv[3],'fullname'=>$argv[4]];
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
  $_POST=['staff_events'=>$argv[1]==='staff'||$argv[1]==='combined'?array_slice($argv,3,1):[]];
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
$adminBooking=one("SELECT id,badge_kind,registered,eligible,checked_in,sharing,sharing_registrants
 FROM people WHERE event_id=? AND email='admin@example.test'",[$existing]);
checkRoles($adminBooking['badge_kind']==='staff'&&flag($adminBooking['registered'])&&flag($adminBooking['eligible'])&&
 $adminBooking['checked_in']===null,'Migration must register existing admins with a Staff badge but not check them in.');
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
$combinedProfile=(int)one("INSERT INTO portal_accounts(email) VALUES('combined@example.test') RETURNING id")['id'];
$combinedOperator=(int)one("INSERT INTO users(name,email,password_hash) VALUES('Combined Profile','combined@example.test','unused') RETURNING id")['id'];
rolesRequest('combined',(string)$combinedProfile,(string)$otherId,(string)$existing);
checkRoles(one("SELECT 1 FROM people WHERE portal_account_id=? AND event_id=? AND registered AND badge_kind='staff'",
 [$combinedProfile,$otherId])!==null&&
 one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$combinedOperator,$existing])!==null&&
 one("SELECT 1 FROM people WHERE portal_account_id=? AND event_id=? AND registered AND badge_kind='staff'",
 [$combinedProfile,$existing])!==null,
 'A single save must persist both the explicit Staff registration and the automatic Staff registration from Organizer.');

$stand=(int)one("INSERT INTO sponsors(event_id,name) VALUES(?,'Stand') RETURNING id",[$otherId])['id'];
$roleProfile=(int)one("INSERT INTO portal_accounts(email) VALUES('roles@example.test') RETURNING id")['id'];
query("INSERT INTO users(name,email,password_hash) VALUES('Role Profile','roles@example.test','unused')");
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
query("INSERT INTO users(name,email,password_hash) VALUES('Sponsor Profile','sponsor-only@example.test','unused')");
rolesRequest('sponsor',(string)$sponsorProfile,(string)$stand);
checkRoles(one("SELECT 1 FROM people WHERE portal_account_id=? AND event_id=? AND registered AND badge_kind='sponsor'",
 [$sponsorProfile,$otherId])!==null&&
 one("SELECT 1 FROM mail_outbox WHERE kind='registration' AND recipient='sponsor-only@example.test'")!==null,
 'Assigning a stand alone must register the user as Sponsor and enqueue a confirmation.');
$directOperator=(int)one("INSERT INTO users(name,email,password_hash) VALUES('Direct Sponsor','direct@example.test','unused') RETURNING id")['id'];
$eventArg=(string)$otherId;$standArg=(string)$stand;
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
 str_contains($lastPage,'<td>Ada</td><td>De Luca</td><td>'.$lastEmail.'</td>')&&
 str_contains($lastPage,'aria-label="Modifica '.$lastEmail.'"')&&str_contains($lastPage,'aria-label="Elimina '.$lastEmail.'"')&&
 !str_contains($firstPage,'aria-label="Elimina admin@example.test"'),
 'Each row must show both names and email with labeled actions, but the current admin cannot delete themselves.');
$confirm=rolesRequest('directory-all','2',$lastId);
checkRoles(str_contains($confirm,'Per confermare digita '.$lastEmail)&&str_contains($confirm,'name=csrf')&&
 str_contains(rolesRequest('directory-all','2',$lastId,'wrong@example.test'),'Digita l’indirizzo esatto')&&
 one('SELECT 1 FROM users WHERE identity_email=?',[$lastEmail])!==null,
 'Opening the confirmation or submitting the wrong address must not delete the user.');
rolesRequest('directory-all','2',$lastId,$lastEmail);
checkRoles(!one('SELECT 1 FROM portal_identities WHERE id=?',[$lastId])&&
 substr_count(rolesRequest('directory-all','2'),'<tr>')===51,
 'Confirming with the exact email must remove the user and make the last available page accessible.');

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
checkRoles($profileLayout->evaluate('count('.$profileBox.'/form/div[@class="split"][label/input[@name="fullname"]][label/input[@name="email"]])')===1.0&&
 $profileLayout->evaluate('count('.$profileBox.'/form/button[text()="Salva"])')===1.0&&
 $profileLayout->evaluate('count('.$profileBox.'/following-sibling::section/h2)')===1.0&&
 $profileLayout->evaluate('count('.$profileBox.'/../following-sibling::section/form[not(.//input[@name="fullname" or @name="email"])][button="Salva ruoli"])')===1.0&&
 !str_contains(rolesRequest('manage',(string)one('SELECT id FROM portal_identities WHERE email=?',['operator@example.test'])['id']),'value=save-profile'),
 'Only a portal profile must group name and email under one save, next to participation and separate from roles.');
foreach(['incorrect'=>'indirizzo email valido','admin@example.test'=>'già associato'] as $address=>$message){
 checkRoles(str_contains(rolesRequest('save-profile',(string)$identity,$address,'Ada Corrected'),$message)&&
  portalAccount($previous,false)['first_name']===$profile['first_name']&&
  one('SELECT name FROM users WHERE id=?',[$promoted])['name']==='New Member',
  'An invalid or duplicate address must not change the email or name.');
}
checkRoles(str_contains(rolesRequest('save-profile',(string)$identity,$newAddress,'Ada Corrected',(string)$promoted,(string)$staffVersion),
 'riservata agli amministratori')&&portalAccount($previous,false)!==null,'A non-admin must not be able to change the email.');
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$promoted,$otherId]);
rolesRequest('save-profile',(string)$identity,' Corrected@Example.Test ','Ada Corrected');
$updated=portalAccount($newAddress,false);
checkRoles($updated&&$updated['id']===$profile['id']&&flag($updated['email_unverified'])&&
 $updated['first_name']==='Ada'&&$updated['last_name']==='Corrected'&&
 (int)$updated['password_version']>(int)$profile['password_version']&&portalAccount($previous,false)===null&&
 one('SELECT email FROM portal_identities WHERE id=?',[$identity])['email']===$newAddress&&
 !one('SELECT 1 FROM portal_identities WHERE email=?',[$previous]),
 'One save must update the name and normalized email without changing the account or directory ID.');
checkRoles(one('SELECT badge,registration_kind,registered,eligible,email FROM people WHERE id=?',[$sponsorPerson])===
 ($registration+['email'=>$newAddress])&&one('SELECT email FROM people WHERE id=?',[$legacy['id']])['email']===$newAddress&&
 one('SELECT email,name,version FROM users WHERE id=?',[$promoted])===['email'=>$newAddress,'name'=>'Ada Corrected','version'=>$staffVersion+1]&&
 one('SELECT 1 FROM event_organizers WHERE user_id=? AND event_id=?',[$promoted,$otherId])!==null&&
 !one("SELECT 1 FROM mail_outbox WHERE kind='code' AND recipient=?",[$previous]),
 'Bookings and roles must be preserved while old operational sessions and codes expire.');

$portalOnly='zz01@example.test';
$portalOnlyId=one('SELECT id FROM portal_identities WHERE email=?',[$portalOnly])['id'];
rolesRequest('save-profile',(string)$portalOnlyId,$portalOnly,'Elena De Rossi');
$portalOnlyProfile=portalAccount($portalOnly,false);
checkRoles($portalOnlyProfile['last_name']==='De Rossi'&&!flag($portalOnlyProfile['email_unverified'])&&
 !one('SELECT id FROM users WHERE identity_email=?',[$portalOnly]),
 'A name-only save must persist for a portal-only profile without changing email verification or creating an operator.');

echo "Event registration role integration checks passed.\n";
