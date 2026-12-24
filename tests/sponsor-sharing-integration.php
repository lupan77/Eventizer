<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','migrations','access','account-schema','events','event-registration','event-services',
 'event-operations','participant-profile','participant-activation','participant-booking','tickets','mail-transport','manage','sponsor',
 'admin-roster','brand-images','appearance','navigation','public','pwa','seo'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkSponsorSharing(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkSponsorSharing(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$area='sponsor';
if(isset($argv[1])){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $route=$argv[1];
 $staff=one('SELECT id,version FROM users WHERE email=?',[$route==='admin-users'?'admin@example.test':'operator@example.test']);
 $_SESSION=['uid'=>$staff['id'],'version'=>$staff['version'],'admin_mfa_verified'=>true];
 if($route==='admin-users'){
  $area='admin';
  $_GET=['q'=>$argv[4]];
  management($route,false);
  exit;
 }
 $_GET=['s'=>$argv[2],'e'=>(string)one('SELECT event_id FROM sponsors WHERE id=?',[$argv[2]])['event_id']];
 if($route==='stand'){
  parse_str($argv[4],$query);
  $_GET+=$query;
 }else{
  $_GET+=['person'=>$argv[3],(in_array($route,['stand-config','stand-add'],true)?'q':'tipo')=>$argv[4]];
 }
 if($argv[5]==='PARTIAL')$_GET['partial']='1';
 $saving=$argv[5]==='POST';
 if($saving)$_POST=$route==='stand-config'?['action'=>$argv[4]==='remove-user'?'remove-user':'add-user','member'=>$argv[3]]:
  (isset($argv[6])?json_decode($argv[6],true,512,JSON_THROW_ON_ERROR):['action'=>'complete-profile','company'=>'New company','job'=>'Replacement']);
 try{stand($route,$saving);}
 catch(DomainException $ex){error(400,$ex->getMessage());}
 exit;
}

function runSponsorRequest(string $route,int $stand,int $person,string $kind='',bool $saving=false,bool $partial=false,?array $post=null): string {
 $process=proc_open([PHP_BINARY,'-d','display_errors=stderr','-d','error_reporting=-1',
  __FILE__,$route,(string)$stand,(string)$person,$kind,($saving||$post!==null)?'POST':($partial?'PARTIAL':'GET'),
  ...($post===null?[]:[json_encode($post,JSON_THROW_ON_ERROR)])],
  [1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkSponsorSharing(is_resource($process),'Starting the sponsor request failed.');
 $output=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $errors=stream_get_contents($pipes[2]);fclose($pipes[2]);
 checkSponsorSharing(proc_close($process)===0&&$errors==='', 'Sponsor request failed: '.$errors);
 return $output;
}

checkSponsorSharing(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>bin2hex(random_bytes(32))];
$event=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,sponsors_open)
 VALUES('Conference','conference','Venue','Description',now()+interval '1 day',now()+interval '2 days',true,true) RETURNING id")['id'];
$details=['first_name'=>'Test','last_name'=>'Participant','company'=>'','job'=>''];
$_POST['registration_fields_version']=eventRegistrationFieldVersion('participant',[]);
foreach([true,false] as $selfService){
 $account=one('INSERT INTO portal_accounts(email,announcements,preference_at) VALUES(?,false,now()) RETURNING *',
  [$selfService?'self@example.test':'admin-booked@example.test']);
 checkSponsorSharing(bookEvent($event,$account,$details,$selfService),
  'Booking must succeed without a sponsor form field.');
 checkSponsorSharing(flag(one('SELECT announcements FROM portal_accounts WHERE id=?',[$account['id']])['announcements'])===$selfService,
  'Only self-service booking can reactivate event updates.');
 $person=one('SELECT id,sharing,sharing_registrants FROM people WHERE event_id=? AND portal_account_id=?',[$event,$account['id']]);
 checkSponsorSharing(flag($person['sharing'])&&!flag($person['sharing_registrants']),
  'New bookings must default to sharing after check-in only.');
 query('UPDATE people SET checked_in=now() WHERE id=?',[$person['id']]);
 checkSponsorSharing(one('SELECT 1 FROM people p WHERE p.id=? AND '.SPONSOR_SHAREABLE,[$person['id']])!==null,
  'The participant must be available to the stand after check-in.');
 query('UPDATE people SET sharing=false WHERE id=?',[$person['id']]);
 query('UPDATE portal_accounts SET announcements=false WHERE id=?',[$account['id']]);
 checkSponsorSharing(bookEvent($event,$account,$details,$selfService)&&
  !flag(one('SELECT sharing FROM people WHERE id=?',[$person['id']])['sharing']),
  'Repeating a booking must not re-enable sharing.');
 checkSponsorSharing(!flag(one('SELECT announcements FROM portal_accounts WHERE id=?',[$account['id']])['announcements']),
  'Repeating an active booking must not re-enable event updates.');
 cancelEventBookings($event,[(int)$person['id']]);
 $account=portalAccount($account['identity_email'],false);
 checkSponsorSharing(bookEvent($event,$account,$details,$selfService)&&
  one('SELECT sharing,sharing_registrants FROM people WHERE id=?',[$person['id']])===['sharing'=>true,'sharing_registrants'=>false],
  'Rebooking after cancellation must restore the check-in-only default.');
 checkSponsorSharing(flag(one('SELECT announcements FROM portal_accounts WHERE id=?',[$account['id']])['announcements'])===$selfService,
  'Rebooking must reactivate updates only when confirmed by the participant.');
}

$account=one("SELECT * FROM portal_accounts WHERE email='self@example.test'");
query('UPDATE people SET sharing=false WHERE event_id=? AND portal_account_id=?',[$event,$account['id']]);
query('UPDATE portal_accounts SET announcements=false WHERE id=?',[$account['id']]);
$anotherEvent=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published)
 VALUES('Another conference','another-conference','Venue','Description',now()+interval '2 days',now()+interval '3 days',true)
 RETURNING id")['id'];
checkSponsorSharing(bookEvent($anotherEvent,$account,$details,true)&&
 flag(one('SELECT announcements FROM portal_accounts WHERE id=?',[$account['id']])['announcements'])&&
 one('SELECT sharing,sharing_registrants FROM people WHERE event_id=? AND portal_account_id=?',[$anotherEvent,$account['id']])
  ===['sharing'=>true,'sharing_registrants'=>false]&&
 !flag(one('SELECT sharing FROM people WHERE event_id=? AND portal_account_id=?',[$event,$account['id']])['sharing']),
 'A new event must apply both defaults without undoing sponsor opt-out for the earlier event.');

$account=one("INSERT INTO portal_accounts(email) VALUES('pending@example.test') RETURNING *");
$pending=one("INSERT INTO people(event_id,first_name,last_name,email,badge)
 VALUES(?,'Pending','Participant',?,?) RETURNING id",[$event,$account['email'],bin2hex(random_bytes(16))]);
checkSponsorSharing(bookEvent($event,$account,$details,true)&&
 one('SELECT sharing,sharing_registrants FROM people WHERE id=?',[$pending['id']])===['sharing'=>true,'sharing_registrants'=>false]&&
 !one('SELECT 1 FROM people p WHERE p.id=? AND '.SPONSOR_SHAREABLE,[$pending['id']]),
 'Booking an existing pending participant must enable sharing without exposing their details before check-in.');

$operator=(int)one("INSERT INTO users(name,email,password_hash) VALUES('Operator','operator@example.test','unused') RETURNING id")['id'];
query("INSERT INTO users(name,email,admin,password_hash) VALUES('Admin','admin@example.test',true,'unused')");
$stands=[];
foreach(['First stand','Second stand'] as $name)
 $stands[]=['e'=>$event,'s'=>(int)one('INSERT INTO sponsors(event_id,name) VALUES(?,?) RETURNING id',[$event,$name])['id']];
[$firstStand,$secondStand]=$stands;
$account=(int)one("INSERT INTO portal_accounts(email) VALUES('capture@example.test') RETURNING id")['id'];
$code=bin2hex(random_bytes(16));
$person=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,checked_in,sharing,sharing_registrants,job)
 VALUES(?,'Capture','Participant','capture@example.test',?,?,now(),true,false,'Event role') RETURNING id",[$event,$code,$account])['id'];

$route='stand-capture';
$scan=function(array $params,string $code,array $draft=[]): string {
 $_POST=['code'=>$code]+$draft;
 ob_start();
 try{standCapture(['name'=>'Stand'],$params);return ob_get_contents();}
 finally{ob_end_clean();}
};
$before=$scan($firstStand,$code);
checkSponsorSharing(str_contains($before,'name="company"')&&str_contains($before,'name="job"'),
 'Both inputs must be offered when the global profile is empty, even when the registration has a role.');
checkSponsorSharing(str_contains($before,'name="appointment_date"')&&str_contains($before,'name=appointment_mode'),
 'The capture confirmation must offer an optional appointment.');
$invalidCapture=$scan($firstStand,$code,['confirm'=>'1','appointment_mode'=>'online','company'=>'Draft company']);
checkSponsorSharing(http_response_code()===400&&str_contains($invalidCapture,'href="#stand-appointment">Torna al modulo</a>')&&
 str_contains($invalidCapture,'<option value=online selected>')&&str_contains($invalidCapture,'value="Draft company"')&&
 one('SELECT 1 FROM contacts WHERE sponsor_id=? AND person_id=?',[$firstStand['s'],$person])===null,
 'Invalid appointments must keep the capture draft available without recording a contact.');
http_response_code(200);
foreach([['2027-02-29','14:30','online'],['2027-03-28','02:30','online'],['2027-07-14','','online'],
 ['2027-07-14','14:30','phone']] as $invalid){
 try{standAppointment(...$invalid);throw new RuntimeException('An invalid or incomplete appointment was accepted.');}
 catch(DomainException){}
}
checkSponsorSharing(saveStandCapture($firstStand,$person,$code,$operator,'First company','Profile role'),
 'The first capture must succeed.');
checkSponsorSharing(one('SELECT company,job FROM portal_accounts WHERE id=?',[$account])===['company'=>'First company','job'=>'Profile role']&&
 one('SELECT job FROM people WHERE id=?',[$person])['job']==='Event role',
 'Capture must fill the global profile even when registration data exists, without editing the registration.');
$after=$scan($secondStand,$code);
checkSponsorSharing(str_contains($after,'First company')&&str_contains($after,'Profile role')&&
 !str_contains($after,'name="company"')&&!str_contains($after,'name="job"'),
 'A later stand must see the global profile details immediately after scanning, without editable fields.');
checkSponsorSharing(!saveStandCapture($firstStand,$person,$code,$operator,'Duplicate company','Duplicate role'),
 'A duplicate capture must not edit the profile.');
checkSponsorSharing(saveStandCapture($secondStand,$person,$code,$operator,'Second company','Second role'),
 'The second stand must still be able to register its own contact.');
$contactSql='SELECT '.STAND_COMPANY.' AS company,'.STAND_JOB.' AS job'.STAND_CONTACTS.' AND p.id=?';
checkSponsorSharing(one($contactSql,[$secondStand['s'],$event,$person])===['company'=>'First company','job'=>'Profile role'],
 'The second stand must see the global profile details, and its own submission must not overwrite them.');
$_GET['q']='First company';
checkSponsorSharing(str_contains(standAddressBook($secondStand,''),'Capture Participant'),
 'Searching by the new company must find the contact in the second stand.');
checkSponsorSharing(one('SELECT sharing,sharing_registrants FROM people WHERE id=?',[$person])===['sharing'=>true,'sharing_registrants'=>false],
 'Capture must not change either sponsor sharing preference.');
query('UPDATE people SET sharing=false WHERE id=?',[$person]);
checkSponsorSharing(one($contactSql,[$secondStand['s'],$event,$person])===null&&
 !str_contains(standAddressBook($secondStand,''),'Capture Participant'),
 'Revoking sharing must also hide the enriched contact.');
unset($_GET['q']);

$account=(int)one("INSERT INTO portal_accounts(email) VALUES('blocked@example.test') RETURNING id")['id'];
$code=bin2hex(random_bytes(16));
$person=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,checked_in,sharing)
 VALUES(?,'Blocked','Participant','blocked@example.test',?,?,now(),false) RETURNING id",[$event,$code,$account])['id'];
checkSponsorSharing(!saveStandCapture($firstStand,$person,$code,$operator,'Blocked company','Blocked role'),
 'Confirmation must fail when the participant is no longer sharing.');
query('UPDATE people SET sharing=true WHERE id=?',[$person]);
query('UPDATE portal_accounts SET email_unverified=true WHERE id=?',[$account]);
checkSponsorSharing(!saveStandCapture($firstStand,$person,$code,$operator,'Blocked company','Blocked role'),
 'Confirmation must fail for an unverified participant.');
checkSponsorSharing(one('SELECT company,job FROM portal_accounts WHERE id=?',[$account])===['company'=>'','job'=>''],
 'A blocked capture must never update the profile.');
query('UPDATE portal_accounts SET email_unverified=false WHERE id=?',[$account]);
[$start,$mode]=standAppointment('2027-07-14','14:30','online');
checkSponsorSharing(saveStandCapture($firstStand,$person,$code,$operator,'','New role',$start,$mode),
 'After sharing becomes available, a stand may submit only the role.');
checkSponsorSharing(one('SELECT company,job FROM portal_accounts WHERE id=?',[$account])===['company'=>'','job'=>'New role'],
 'The role must be saved even when the optional company is omitted.');
$partial=$scan($secondStand,$code);
checkSponsorSharing(str_contains($partial,'name="company"')&&!str_contains($partial,'name="job"')&&str_contains($partial,'New role'),
 'Only the remaining empty profile field must be offered to the next stand.');

query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?)',[$operator,$firstStand['s']]);
$standPage=runSponsorRequest('stand',$firstStand['s'],0);
$standHeading='<h1 class="surface setup stand-logo-card">';
checkSponsorSharing(str_contains($standPage,$standHeading.'First stand</h1>'),
 'A stand without a logo must show its name in the same card as a stand with a logo.');
$scanUrl=h(url('stand',$firstStand+['scheda'=>'scansiona']));
checkSponsorSharing(str_contains($standPage,'<h2>Rubrica dello stand</h2>')&&
 str_contains($standPage,'data-mobile-scan="'.$scanUrl.'"'),
 'A stand entry must render the address book and offer automatic mobile navigation to the scanner.');
checkSponsorSharing(preg_match('/>Scansiona<\/a>.*aria-label="Aggiungi contatto"[^>]*>\+<\/a>.*>Rubrica<\/a>.*>Riepilogo<\/a>/s',$standPage)===1,
 'The add button must sit between the scanner and the address book.');
foreach(['scheda=rubrica','q=Capture&pagina=1','scheda=riepilogo'] as $query){
 $tab=runSponsorRequest('stand',$firstStand['s'],0,$query);
 checkSponsorSharing(!str_contains($tab,'data-mobile-scan')&&!str_contains($tab,'id=stand-scan-title'),
  'An explicitly selected tab or address book search must not auto-open the scanner.');
}
query("UPDATE sponsors SET logo=decode('PHN2Zy8+','base64') WHERE id=?",[$firstStand['s']]);
$standPage=runSponsorRequest('stand',$firstStand['s'],0,'scheda=scansiona');
checkSponsorSharing(!str_contains($standPage,'data-mobile-scan')&&
 (bool)preg_match('/<h1[^>]*stand-logo-card[^>]*><img[^>]*alt="First stand"><\/h1>.*<h2 id=stand-scan-title>Scansiona badge/s',$standPage),
 'The logo card must keep the stand name accessible as the heading and show above the scanner.');
$site='https://example.test/stand?x=1&y=2';
query('UPDATE sponsors SET website=? WHERE id=?',[$site,$firstStand['s']]);
$standPage=runSponsorRequest('stand',$firstStand['s'],0);
$brandLink='<a href="'.h($site).'" rel=noreferrer>';
checkSponsorSharing(str_contains($standPage,'stand-logo-card">'.$brandLink.'<img class=sponsor-logo')&&
 !str_contains($standPage,'Sito web dello sponsor'),'A stand website must be linked from the logo rather than a separate text link.');
query('UPDATE sponsors SET logo=NULL WHERE id=?',[$firstStand['s']]);
checkSponsorSharing(str_contains(runSponsorRequest('stand',$firstStand['s'],0),$standHeading.$brandLink.'First stand</a></h1>'),
 'Without a logo, the sponsor name inside the card must link to the website.');
query("UPDATE sponsors SET website='' WHERE id=?",[$firstStand['s']]);
$ics=runSponsorRequest('stand-appointment',$firstStand['s'],$person);
checkSponsorSharing(str_contains($ics,"DTSTART:20270714T123000Z\r\n")&&str_contains($ics,"LOCATION:Online\r\n")&&
 !str_contains($ics,'blocked@example.test'),'The appointment download must use UTC, include its mode and omit email.');
checkSponsorSharing(str_contains(runSponsorRequest('stand-appointment',$secondStand['s'],$person),'Accesso a questo stand non abilitato.'),
 'The appointment must not be available to another stand.');
query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?)',[$operator,$secondStand['s']]);
checkSponsorSharing(str_contains(runSponsorRequest('stand-appointment',$secondStand['s'],$person),'Appuntamento non disponibile'),
 'An operator assigned to both stands must only find the appointment in the stand that saved it.');
query('DELETE FROM sponsor_users WHERE user_id=? AND sponsor_id=?',[$operator,$secondStand['s']]);

$otherEvent=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,sponsors_open)
 VALUES('Other conference','other-conference','Venue','Description',now(),now()+interval '1 day',true,true) RETURNING id")['id'];
foreach([['Candidate','sponsor',$event],['Attendee','participant',$event],['External','sponsor',$otherEvent],
 ['Recategorized','sponsor',$event],['Unverified','sponsor',$event],['Eligible profile','sponsor',$event]] as [$label,$kind,$eid]){
 $candidateEmail=strtolower(str_replace(' ','-',$label)).'@example.test';
 $candidatePerson=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,registration_kind)
  VALUES(?,'Team',?,?,?,true,?) RETURNING id",[$eid,$label,$candidateEmail,bin2hex(random_bytes(16)),$kind])['id'];
 $candidateIds[$label]=$candidatePerson;
 if(in_array($label,['Unverified','Eligible profile'],true)){
  query('INSERT INTO portal_accounts(email,email_unverified) VALUES(?,?)',[$candidateEmail,(int)($label==='Unverified')]);
 }else{
  query("INSERT INTO users(name,email,password_hash) VALUES(?,?,'unused')",[$label,$candidateEmail]);
 }
}
$config=runSponsorRequest('stand-config',$firstStand['s'],$person,'TEAM',partial:true);
checkSponsorSharing(str_starts_with($config,'<div id=stand-member-results>')&&!str_contains($config,'Profilo aziendale')&&
 str_contains($config,'Team Candidate')&&str_contains($config,'Team Eligible profile')&&
 !str_contains($config,'Team Attendee')&&!str_contains($config,'Team External')&&!str_contains($config,'Team Unverified'),
 'Inline stand search must return only the case-insensitive results for eligible sponsor identities at the same event.');
checkSponsorSharing(str_contains($config,'type=radio name=member required value="'.$candidateIds['Candidate'].'"')&&
 str_contains($config,'Conferma aggiunta allo stand')&&
 count(standTeam($firstStand['s']))===1,
 'Search results must allow selection and explicit confirmation without adding any users.');
checkSponsorSharing(str_contains(runSponsorRequest('stand-config',$firstStand['s'],$person,'No match',partial:true),
 'Nessun utente sponsor disponibile')&&
 !str_contains(runSponsorRequest('stand-config',$firstStand['s'],$person,' ',partial:true),'name=member'),
 'A query with no matches or only whitespace must not offer a member to confirm.');
query("UPDATE people SET registration_kind='participant' WHERE id=?",[$candidateIds['Recategorized']]);
$socialProfile=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('social-stand@example.test','Social','Colleague',false) RETURNING id,password_version");
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://accounts.google.com','social-stand-subject')",[$socialProfile['id']]);
$socialPerson=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,registration_kind,portal_account_id)
 VALUES(?,'Social','Colleague','social-stand@example.test',?,true,'sponsor',?) RETURNING id",
 [$event,bin2hex(random_bytes(16)),$socialProfile['id']]);
addStandMember($firstStand,(int)$socialPerson['id'],$operator);
checkSponsorSharing(one('SELECT 1 FROM staff_portal_links l JOIN users u ON u.id=l.user_id
 JOIN sponsor_users s ON s.user_id=u.id WHERE l.portal_account_id=? AND s.sponsor_id=? AND u.password_hash IS NULL',
 [$socialProfile['id'],$firstStand['s']])!==null&&
 one('SELECT password_version FROM portal_accounts WHERE id=?',[$socialProfile['id']])['password_version']===$socialProfile['password_version'],
 'Selecting a verified social participant must create a linked sponsor without password or revoking the participant session.');
query('DELETE FROM sponsor_users WHERE sponsor_id=? AND user_id=(SELECT user_id FROM staff_portal_links WHERE portal_account_id=?)',
 [$firstStand['s'],$socialProfile['id']]);
$conflictProfile=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('social-conflict@example.test','Other','Person',false) RETURNING id");
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://accounts.google.com','social-conflict-subject')",[$conflictProfile['id']]);
$conflictUser=one("INSERT INTO users(name,email) VALUES('Different operator','social-conflict@example.test') RETURNING id");
$conflictPerson=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,registration_kind,portal_account_id)
 VALUES(?,'Other','Person','social-conflict@example.test',?,true,'sponsor',?) RETURNING id",
 [$event,bin2hex(random_bytes(16)),$conflictProfile['id']]);
try{addStandMember($firstStand,(int)$conflictPerson['id'],$operator);throw new RuntimeException('An unrelated operator received a sponsor role.');}
catch(DomainException){}
checkSponsorSharing(!one('SELECT 1 FROM sponsor_users WHERE user_id=? AND sponsor_id=?',[$conflictUser['id'],$firstStand['s']])&&
 !one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=?',[$conflictProfile['id']]),
 'A matching email alone must neither link the social profile nor grant the operator a sponsor role.');
foreach([[$firstStand,'Recategorized'],[$firstStand,'External'],[$secondStand,'Candidate']] as [$target,$label]){
 try{addStandMember($target,$candidateIds[$label],$operator);throw new RuntimeException('An out-of-scope association succeeded.');}
 catch(DomainException){}
}
runSponsorRequest('stand-config',$firstStand['s'],$candidateIds['Candidate'],saving:true);
checkSponsorSharing(one("SELECT 1 FROM sponsor_users m JOIN users u ON u.id=m.user_id WHERE m.sponsor_id=? AND u.email='candidate@example.test'",[$firstStand['s']])!==null,
 'Confirmation must add the selected eligible colleague who already has operating credentials.');
checkSponsorSharing(!str_contains(runSponsorRequest('stand-config',$firstStand['s'],$person,'TEAM',partial:true),'Team Candidate'),
 'An associated member must no longer appear in the candidate search.');
$candidateUser=(int)one("SELECT id FROM users WHERE email='candidate@example.test'")['id'];
$candidateProfile=one("INSERT INTO portal_accounts(email) VALUES('candidate@example.test') RETURNING id")['id'];
query('UPDATE people SET portal_account_id=? WHERE id=?',[$candidateProfile,$candidateIds['Candidate']]);
$directory=runSponsorRequest('admin-users',$firstStand['s'],$person,'@example.test');
checkSponsorSharing(str_contains($directory,'candidate@example.test</small></div><span class=pill>Operatore sponsor</span>')&&
 str_contains($directory,'eligible-profile@example.test</small></div><span class=pill>Account portale</span>')&&
 str_contains($directory,'operator@example.test</small></div><span class=pill>Operatore sponsor</span>')&&
 str_contains($directory,'self@example.test</small></div><span class=pill>Partecipante</span>'),
 'The global directory must not promote an event sponsor category into a global role.');
query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?)',[$candidateUser,$secondStand['s']]);
query('UPDATE users SET active=false WHERE id=?',[$candidateUser]);
$teamConfig=runSponsorRequest('stand-config',$firstStand['s'],$person);
checkSponsorSharing(str_contains($teamConfig,'value="'.$candidateUser.'"')&&str_contains($teamConfig,'Accesso disattivo')&&
 substr_count($teamConfig,'Conferma rimozione')===1,
 'Only the other assigned user may be removed, even when that user is inactive.');
query('UPDATE users SET active=true WHERE id=?',[$candidateUser]);
try{removeStandMember($firstStand,$operator,$operator);throw new RuntimeException('An operator removed themselves.');}
catch(DomainException){}
try{removeStandMember($secondStand,$candidateUser,$operator);throw new RuntimeException('An operator removed a user from another stand.');}
catch(DomainException){}
checkSponsorSharing(sponsorAssignment($operator,$firstStand['s'])!==null&&sponsorAssignment($candidateUser,$secondStand['s'])!==null,
 'Rejected removals must not alter access.');
runSponsorRequest('stand-config',$firstStand['s'],$candidateUser,'remove-user',saving:true);
checkSponsorSharing(sponsorAssignment($candidateUser,$firstStand['s'])===null&&sponsorAssignment($candidateUser,$secondStand['s'])!==null&&
 one("SELECT 1 FROM audit WHERE user_id=? AND sponsor_id=? AND action='accesso sponsor rimosso'",[$operator,$firstStand['s']])!==null,
 'Confirmed removal must revoke only the selected stand access and record the actor in the audit log.');
query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?)',[$operator,$secondStand['s']]);
runSponsorRequest('stand-config',$secondStand['s'],$candidateUser,'remove-user',saving:true);
query('DELETE FROM sponsor_users WHERE user_id=? AND sponsor_id=?',[$operator,$secondStand['s']]);
checkSponsorSharing(str_contains(runSponsorRequest('admin-users',$firstStand['s'],$person,'candidate@example.test'),
 'candidate@example.test</small></div><span class=pill>Account portale</span>')&&
 one('SELECT registration_kind FROM people WHERE id=?',[$candidateIds['Candidate']])['registration_kind']==='sponsor'&&
 str_contains(runSponsorRequest('stand-config',$firstStand['s'],$person,'TEAM',partial:true),'Team Candidate'),
 'Removing the last stand assignment must preserve the per-event sponsor category and allow the colleague to be added again.');
runSponsorRequest('stand-config',$firstStand['s'],$candidateIds['Candidate'],saving:true);
$detail=runSponsorRequest('stand-contact',$firstStand['s'],$person);
checkSponsorSharing(str_contains($detail,'Completa azienda e ruolo')&&str_contains($detail,'name="company"')&&
 !str_contains($detail,'name="job"'),'The existing contact must offer only the remaining empty profile field.');
checkSponsorSharing(str_contains($detail,'Scarica appuntamento (.ics)')&&str_contains($detail,'value="2027-07-14"')&&
 str_contains($detail,'value="14:30"')&&str_contains($detail,'<option value=online selected>'),
 'The acquired contact must offer a download and prefill the editable appointment in Italian time.');
checkSponsorSharing(!completeStandProfile($secondStand,$person,'Other stand company',''),
 'A stand without an acquired contact must not be able to complete its profile.');
query("UPDATE contacts SET notes='Saved note',revision=3 WHERE sponsor_id=? AND person_id=?",[$firstStand['s'],$person]);
runSponsorRequest('stand-contact',$firstStand['s'],$person,saving:true);
checkSponsorSharing(one('SELECT company,job FROM portal_accounts WHERE id=?',[$account])===['company'=>'New company','job'=>'New role']&&
 one('SELECT notes,revision FROM contacts WHERE sponsor_id=? AND person_id=?',[$firstStand['s'],$person])===['notes'=>'Saved note','revision'=>3]&&
 !str_contains(runSponsorRequest('stand-contact',$firstStand['s'],$person),'Completa azienda e ruolo'),
 'Completion must fill the missing field, preserve the existing profile and follow-up, and hide the completed form.');

$saveContact=fn(array $post): string=>runSponsorRequest('stand-contact',$firstStand['s'],$person,post:$post+[
 'notes'=>'Saved note','tags'=>'Demo, Call','follow_up'=>'in_progress','assignee'=>(string)$candidateUser]);
$downloadAppointment=fn(): string=>runSponsorRequest('stand-appointment',$firstStand['s'],$person);
$readSponsorCsv=fn(string $csv): array=>array_map(fn(string $line): array=>str_getcsv($line,escape:''),
 explode("\n",rtrim(substr($csv,3),"\n")));
$saveContact(['revision'=>'3','remove_appointment'=>'1','appointment_date'=>'2027-07-14',
 'appointment_time'=>'14:30','appointment_mode'=>'online']);
$withoutAppointment=$readSponsorCsv(runSponsorRequest('stand-csv',$firstStand['s'],$person,'contacts'));
checkSponsorSharing(str_contains($downloadAppointment(),'Appuntamento non disponibile')&&
 !str_contains(runSponsorRequest('stand-contact',$firstStand['s'],$person),'Scarica appuntamento (.ics)')&&
 count($withoutAppointment[1])===count($withoutAppointment[0])&&array_slice($withoutAppointment[1],-3)===['','',''],
 'Removing an appointment must remove its download and clear the CSV cells.');
$invalidAppointment=$saveContact(['revision'=>'4','appointment_date'=>'2027-07-15','notes'=>'Unsaved draft']);
checkSponsorSharing(str_contains($invalidAppointment,'indica una data')&&
 str_contains($invalidAppointment,'href="#stand-appointment">Torna al modulo</a>')&&
 str_contains($invalidAppointment,'<fieldset id=stand-appointment tabindex=-1>')&&
 str_contains($invalidAppointment,'name="appointment_date" value="2027-07-15"')&&
 str_contains($invalidAppointment,'name=notes maxlength=2000>Unsaved draft</textarea>')&&
 str_contains($invalidAppointment,'name=revision value="4"')&&
 one('SELECT notes,revision FROM contacts WHERE sponsor_id=? AND person_id=?',[$firstStand['s'],$person])===['notes'=>'Saved note','revision'=>4]&&
 str_contains($downloadAppointment(),'Appuntamento non disponibile'),
 'An incomplete appointment must keep the unsaved form available without changing the contact or creating a download.');
$saveContact(['revision'=>'4','appointment_date'=>'2027-07-15','appointment_time'=>'16:00','appointment_mode'=>'online']);
checkSponsorSharing(str_contains($downloadAppointment(),"DTSTART:20270715T140000Z\r\n"),
 'A stand must be able to schedule an appointment from a contact that is already in its address book.');
checkSponsorSharing(str_contains($saveContact(['revision'=>'4','remove_appointment'=>'1']),'Scheda da verificare')&&
 str_contains($downloadAppointment(),"DTSTART:20270715T140000Z\r\n"),
 'A stale contact form must not remove a newer appointment.');
$saveContact(['revision'=>'5','appointment_date'=>'2027-08-03','appointment_time'=>'11:15','appointment_mode'=>'in_person',
 'follow_up'=>'completed','tags'=>'Demo, Incontro','notes'=>'Updated note']);
$updated=$downloadAppointment();
checkSponsorSharing(str_contains($updated,"DTSTART:20270803T091500Z\r\n")&&str_contains($updated,"LOCATION:In presenza\r\n")&&
 one('SELECT c.follow_up,c.tags,c.notes,a.user_id FROM contacts c JOIN contact_assignments a USING(sponsor_id,person_id)
  WHERE c.sponsor_id=? AND c.person_id=?',[$firstStand['s'],$person])===
  ['follow_up'=>'completed','tags'=>'Demo, Incontro','notes'=>'Updated note','user_id'=>$candidateUser],
 'Appointment changes must update the download and save alongside the stand follow-up fields.');

query("UPDATE people SET company='Event company',job='Event role',registered=true WHERE id=?",[$person]);
query("UPDATE events SET start_at=now()-interval '2 days',end_at=now()-interval '1 day' WHERE id=?",[$event]);
query("UPDATE sponsors SET registrants_export=true,full_export=true,export_until=now()+interval '1 day' WHERE id=?",[$firstStand['s']]);
foreach(['contacts','registrants','present'] as $kind){
 $output=runSponsorRequest('stand-csv',$firstStand['s'],$person,$kind);
 checkSponsorSharing(str_contains($output,'Blocked,Participant,"New company","New role",blocked@example.test')&&
  !str_contains($output,'Event company'),'Each sponsor CSV must prefer the verified profile: '.$kind);
 [$columns,$contactRow]=$readSponsorCsv($output);
 if($kind==='contacts'){
  checkSponsorSharing(array_slice($columns,5)===['Note','Tag','Assegnatario','Stato',
   'Data appuntamento','Orario appuntamento (ora italiana)','Modalità appuntamento']&&
   count($contactRow)===count($columns)&&array_slice($contactRow,-3)===['2027-08-03','11:15','In presenza'],
   'The stand contact export must include all appointment fields in Italian local time.');
 }else{
  checkSponsorSharing($columns===['Nome','Cognome','Azienda','Ruolo','Email']&&count($contactRow)===5,
   'Extended sponsor exports must not include private stand fields: '.$kind);
 }
}
query("UPDATE portal_accounts SET company=' ' WHERE id=?",[$account]);
foreach(['contacts','registrants','present'] as $kind)
 checkSponsorSharing(str_contains(runSponsorRequest('stand-csv',$firstStand['s'],$person,$kind),
  'Blocked,Participant,"Event company","New role",blocked@example.test'),'Each CSV must fall back field by field: '.$kind);

$manualProfile=one("INSERT INTO portal_accounts(email) VALUES('manual-contact@example.test') RETURNING id");
$manualIds=[];
foreach(['Consent','Opt-out','Absent','Other event'] as $variant)
 $manualIds[$variant]=one('INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,checked_in,sharing)
  VALUES(?, ?, ?, ?, ?, ?, CASE WHEN ?=1 THEN now() END, CAST(? AS boolean)) RETURNING id',
  [$variant==='Other event'?$anotherEvent:$event,$variant,'Manual Test','manual-contact@example.test',bin2hex(random_bytes(16)),
   $variant==='Consent'?$manualProfile['id']:null,(int)($variant!=='Absent'),(int)($variant!=='Opt-out')])['id'];
$manualPage=runSponsorRequest('stand-add',$firstStand['s'],0);
checkSponsorSharing(str_contains($manualPage,'id=stand-contact-search data-inline-search')&&
 str_contains($manualPage,'title="Aggiungi contatto" aria-current=page>+</a>')&&!str_contains($manualPage,'data-mobile-scan'),
 'The manual tab must stay open when selected and use the shared live search.');
$results=runSponsorRequest('stand-add',$firstStand['s'],0,'MANUAL TEST',partial:true);
checkSponsorSharing(str_starts_with($results,'<div id=stand-contact-results>')&&
 str_contains($results,'Consent Manual Test')&&!str_contains($results,'Opt-out Manual Test')&&
 !str_contains($results,'Absent Manual Test')&&!str_contains($results,'Other event Manual Test')&&
 !str_contains($results,'manual-contact@example.test'),
 'Live search must show only consenting attendees of this event and must not include email addresses.');
checkSponsorSharing(str_contains(runSponsorRequest('stand-add',$secondStand['s'],0,'Manual Test',partial:true),
 'Accesso a questo stand non abilitato.'),'Manual search must respect stand assignment.');
$manual=$manualIds['Consent'];
$selection=['member'=>(string)$manual];
$confirmation=runSponsorRequest('stand-add',$firstStand['s'],$manual,post:$selection);
checkSponsorSharing(str_contains($confirmation,'Consent Manual Test')&&str_contains($confirmation,'name="company"')&&
 str_contains($confirmation,'name="job"')&&str_contains($confirmation,'name=notes')&&!str_contains($confirmation,'name=code'),
 'Selecting a result must open the capture form with company, role and notes without a badge code.');
$manualInput=$selection+['confirm'=>'1','company'=>'Manual company','job'=>'Manual role','notes'=>'Private manual note'];
query('UPDATE people SET sharing=false WHERE id=?',[$manual]);
checkSponsorSharing(str_contains(runSponsorRequest('stand-add',$firstStand['s'],$manual,post:$manualInput),
 'Contatto non disponibile per questo stand.')&&!one('SELECT 1 FROM contacts WHERE person_id=?',[$manual]),
 'A change in consent between selection and save must prevent capture.');
query('UPDATE people SET sharing=true WHERE id=?',[$manual]);
runSponsorRequest('stand-add',$firstStand['s'],$manual,post:$manualInput);
runSponsorRequest('stand-add',$firstStand['s'],$manual,post:['notes'=>'Duplicate note']+$manualInput);
checkSponsorSharing(rows('SELECT notes,captured_by FROM contacts WHERE sponsor_id=? AND person_id=?',[$firstStand['s'],$manual])===
 [['notes'=>'Private manual note','captured_by'=>$operator]]&&
 one('SELECT company,job FROM portal_accounts WHERE id=?',[$manualProfile['id']])===['company'=>'Manual company','job'=>'Manual role']&&
 str_contains(runSponsorRequest('stand-contact',$firstStand['s'],$manual),'Private manual note'),
 'Manual capture must save to the existing address book, complete empty profile fields, and avoid duplicate writes.');

query('UPDATE events SET archived=true,sponsors_open=false WHERE id=?',[$event]);
$archivedStand=runSponsorRequest('stand',$firstStand['s'],0);
checkSponsorSharing(str_contains($archivedStand,'<h2>Rubrica dello stand</h2>')&&
 !str_contains($archivedStand,'data-mobile-scan')&&!str_contains($archivedStand,'?scheda=scansiona')&&
 !str_contains($archivedStand,'aria-label="Aggiungi contatto"')&&
 str_contains(runSponsorRequest('stand-add',$firstStand['s'],0,'Manual Test',partial:true),'Lo stand è in sola lettura.'),
 'An archived stand must open the address book without offering scanning or manual capture.');
checkSponsorSharing(!str_contains(runSponsorRequest('stand-config',$firstStand['s'],$person),'Conferma rimozione')&&
 str_contains(runSponsorRequest('stand-config',$firstStand['s'],$candidateUser,'remove-user',saving:true),'Lo stand è in sola lettura.')&&
 sponsorAssignment($candidateUser,$firstStand['s'])!==null,
 'Archived stands must neither offer nor accept member removal.');
$archived=runSponsorRequest('stand-contact',$firstStand['s'],$person);
checkSponsorSharing(str_contains($archived,'Blocked Participant')&&str_contains($archived,'Event company')&&
 str_contains($archived,'<dd>Updated note</dd>')&&str_contains($archived,'>Rubrica</a>')&&
 str_contains($archived,'Scarica appuntamento (.ics)')&&!str_contains($archived,'name="appointment_date"')&&
 !str_contains($archived,'Completa azienda e ruolo')&&!str_contains($archived,'Salva scheda')&&
 !str_contains($archived,'Scansiona'),
 'An archived stand contact must show its saved data and address book link without editing or scanning controls.');
checkSponsorSharing(str_contains(runSponsorRequest('stand-contact',$firstStand['s'],$person,saving:true),'Lo stand è in sola lettura.')&&
 one('SELECT company FROM portal_accounts WHERE id=?',[$account])['company']===' ',
 'Posting to an archived stand contact must be rejected without changing the profile.');

query('UPDATE people SET sharing=false WHERE id=?',[$person]);
checkSponsorSharing(!completeStandProfile($firstStand,$person,'Revoked company',''),
 'A stand must not complete a contact after sharing is revoked.');
checkSponsorSharing(str_contains(runSponsorRequest('stand-appointment',$firstStand['s'],$person),'Appuntamento non disponibile')&&
 !str_contains(runSponsorRequest('stand-csv',$firstStand['s'],$person,'contacts'),'blocked@example.test'),
 'Revoking sharing must also stop appointment downloads and remove the contact from the export.');

$migrationEvents=['archived'=>$event];
foreach(['upcoming','completed','test'] as $state){
 $migrationEvents[$state]=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,test_only)
  SELECT ?,?,'Venue','Description',starts,starts+interval '1 hour',CAST(? AS boolean)
  FROM (SELECT now()+CAST(? AS interval) AS starts) dates RETURNING id",
  [$state,'migration-'.$state,(int)($state==='test'),$state==='completed'?'-2 days':'2 days'])['id'];
}
$migrationCases=[
 'upcoming'=>['upcoming',true,true],
 'completed'=>['completed',true,true],
 'archived'=>['archived',true,true],
 'legacy'=>['archived',true,true],
 'extended'=>['archived',true,true],
 'cancelled'=>['archived',false,false],
 'ineligible'=>['archived',false,false],
 'unregistered'=>['archived',false,false],
 'unverified'=>['archived',true,false],
 'test-event'=>['test',false,false],
 'test-account'=>['archived',false,false],
];
$migrationRows=[];
foreach($migrationCases as $case=>[$state]){
 $email=$case.'-migration@example.test';
 $id=one("INSERT INTO portal_accounts(email,announcements,preference_at,test_only,email_unverified)
  VALUES(?,false,'2025-01-01',?,?) RETURNING id",[$email,(int)($case==='test-account'),(int)($case==='unverified')])['id'];
 $booking=one("INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,eligible,registered,
  cancelled_at,sharing,sharing_registrants) VALUES(?,'Test','Migration',?,?,?,?,?,
  CASE WHEN CAST(? AS boolean) THEN now() END,?,?) RETURNING id",
  [$migrationEvents[$state],$case==='legacy'?' '.strtoupper($email).' ':$email,'migration-'.$case,
   $case==='legacy'?null:$id,(int)($case!=='ineligible'),(int)($case!=='unregistered'),(int)($case==='cancelled'),
   (int)($case==='extended'),(int)($case==='extended')])['id'];
 $migrationRows[$case]=[$booking,$id];
}
query('UPDATE portal_schema_version SET version=22');
checkSponsorSharing(migratePortalSchema()&&portalSchemaVersion()===PORTAL_SCHEMA_VERSION,
 'Schema 22 must upgrade with existing subscriptions.');
foreach($migrationCases as $case=>[, $sharing, $announcements]){
 [$booking,$id]=$migrationRows[$case];
 checkSponsorSharing(one('SELECT sharing,sharing_registrants FROM people WHERE id=?',[$booking])===
  ['sharing'=>$sharing,'sharing_registrants'=>$case==='extended'],'Unexpected sponsor preference for '.$case);
 checkSponsorSharing(one("SELECT announcements,preference_at>'2025-01-01' AS preference_updated FROM portal_accounts WHERE id=?",[$id])===
  ['announcements'=>$announcements,'preference_updated'=>$announcements],'Unexpected email preference for '.$case);
}
[$booking,$id]=$migrationRows['archived'];
checkSponsorSharing(!one('SELECT 1 FROM people p WHERE p.id=? AND '.SPONSOR_SHAREABLE,[$booking]),
 'Migrated sponsor sharing must still require check-in.');
query('UPDATE people SET checked_in=now() WHERE id=?',[$booking]);
checkSponsorSharing(one('SELECT 1 FROM people p WHERE p.id=? AND '.SPONSOR_SHAREABLE,[$booking])!==null,
 'After check-in, a migrated registration must be shareable.');
query('UPDATE people SET sharing=false WHERE id=?',[$booking]);
query('UPDATE portal_accounts SET announcements=false WHERE id=?',[$id]);
checkSponsorSharing(!migratePortalSchema()&&!flag(one('SELECT sharing FROM people WHERE id=?',[$booking])['sharing'])&&
 !flag(one('SELECT announcements FROM portal_accounts WHERE id=?',[$id])['announcements']),
 'Rerunning migrations must not undo later opt-outs.');

echo "Sponsor sharing integration checks passed.\n";
