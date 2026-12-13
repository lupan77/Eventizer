<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','migrations','agenda','gamification','participants','participant-booking','tickets','sponsor'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkGamification(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkGamification(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if(isset($argv[1])){
 foreach(['access','account-schema','event-registration','events','event-services','manage','navigation','appearance','public','pwa','seo'] as $file)
  require_once __DIR__.'/../app/'.$file.'.php';
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $cfg=['secret'=>str_repeat('a',64)];
 $portalSchemaReady=true;
 $area='admin';
 $route='admin-gamification';
 $_GET=['e'=>$argv[1]];
 $mode=$argv[2];
 $actor=one('SELECT id,version FROM users WHERE email=?',[$argv[3]]);
 $_SESSION=['uid'=>$actor['id'],'version'=>$actor['version'],'admin_mfa_verified'=>true];
 $isPost=in_array($mode,['unconfirmed','reset'],true);
 $_SERVER['SCRIPT_NAME']='/index.php';
 $_SERVER['REQUEST_METHOD']=$isPost?'POST':'GET';
 if($mode!=='ranking')$_GET['azzera']='1';
 if($mode==='reset')$_POST['action']='reset';
 management($route,$isPost);
 exit;
}

function gamificationAdminRequest(int $eventId,string $mode,string $actor='admin@example.test'): string {
 $process=proc_open([PHP_BINARY,'-d','display_errors=stderr',__FILE__,(string)$eventId,$mode,$actor],
  [1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkGamification(is_resource($process),'Starting the Gamification admin request failed.');
 $output=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $errors=stream_get_contents($pipes[2]);fclose($pipes[2]);
 checkGamification(proc_close($process)===0&&$errors==='','Gamification admin request failed: '.$errors);
 return $output;
}

checkGamification(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>random_bytes(32)];

$agenda=json_encode([
 'rooms'=>[['id'=>1,'name'=>'Sala & 1'],['id'=>2,'name'=>'Sala 2'],['id'=>3,'name'=>'Non abilitata']],
],JSON_THROW_ON_ERROR);
$event=one("INSERT INTO events(title,slug,venue,description,start_at,end_at,desk_open,sessionize_id,agenda)
 VALUES('Gamification','gamification','Venue','Description',now()-interval '2 hours',now()+interval '1 day',false,'source',CAST(? AS jsonb)) RETURNING *",[$agenda]);
$eventId=(int)$event['id'];
checkGamification(!str_contains(participantEventHeader($event,'details'),'Saldo punti'),'The tab is hidden by default.');
$operator=(int)one("INSERT INTO users(name,email) VALUES('Staff','staff@example.test') RETURNING id")['id'];
$sponsors=rows("INSERT INTO sponsors(event_id,name) SELECT ?,name FROM (VALUES('Cloud'),('Apps'),('Data'),('AI')) names(name)
 RETURNING id",[$eventId]);

function addGamificationParticipant(int $eventId,string $name,string $surname): array {
 $email=strtolower($name).'@example.test';
 $account=(int)one('INSERT INTO portal_accounts(email) VALUES(?) RETURNING id',[$email])['id'];
 $badge=bin2hex(random_bytes(16));
 $person=(int)one('INSERT INTO people(event_id,first_name,last_name,email,badge,portal_account_id,registered,sharing)
  VALUES(?,?,?,?,?,?,true,true) RETURNING id',[$eventId,$name,$surname,$email,$badge,$account])['id'];
 return [$person,$account,$badge];
}

[$early,$earlyAccount,$earlyBadge]=addGamificationParticipant($eventId,'Luca','Privato');
query('UPDATE people SET checked_in=now() WHERE id=?',[$early]);
query('INSERT INTO event_feedback(event_id,account_id,rating,comment) VALUES(?,?,3,?)',[$eventId,$earlyAccount,'']);
query("INSERT INTO gamification_settings(event_id,enabled,room_source,room_ids) VALUES(?,true,'source','[\"1\",\"2\"]')",[$eventId]);
checkGamification(str_contains(participantEventHeader($event,'details'),'Saldo punti'),'Enabling exposes the tab.');
query('UPDATE people SET checked_in=now() WHERE id=?',[$early]);
query('UPDATE event_feedback SET rating=4 WHERE event_id=? AND account_id=?',[$eventId,$earlyAccount]);
checkGamification(!one('SELECT 1 FROM gamification_points WHERE event_id=?',[$eventId]),
 'Turning on gamification must not reward previous check-ins or feedback edits.');

$code=gamificationRoomCode($event,'1');
$code2=gamificationRoomCode($event,'2');
$roomUrl=url('participant-gamification-room',['e'=>$eventId,'sala'=>$code]);
$_SERVER['REQUEST_URI']=$roomUrl;
checkGamification(requestRoute()===['participant-gamification-room',[]],'The QR URL resolves to the room check-in, not an event slug.');
$publicUrl='https://eventizer.it'.$roomUrl;
$svg=new DOMDocument();
checkGamification($svg->loadXML(gamificationRoomSvg($publicUrl,'Sala & 1'))&&
 $svg->getElementsByTagName('image')->item(0)->getAttribute('x')==='120'&&
 $svg->getElementsByTagName('text')->item(0)->getAttribute('x')==='320'&&
 str_contains($svg->textContent,'Sala & 1'),'The printable image contains a centered QR and the room name.');
$image=$svg->getElementsByTagName('image')->item(0);
$png=base64_decode(substr($image->getAttribute('href'),strlen('data:image/png;base64,')),true);
$printSize=$png===false?false:getimagesizefromstring($png);
$defaultSize=getimagesizefromstring(qrPng($publicUrl));
checkGamification($printSize!==false&&$defaultSize!==false&&
 $printSize[0]===2*$defaultSize[0]&&$printSize[1]===2*$defaultSize[1]&&
 $image->getAttribute('width')==='400'&&$image->getAttribute('height')==='400'&&
 $svg->documentElement->getAttribute('width')==='160mm'&&$svg->documentElement->getAttribute('height')==='180mm',
 'The room QR doubles the raster resolution without changing the print dimensions.');
$rooms=gamificationEnabledRooms($event,gamificationSettings($eventId));
checkGamification(gamificationRoomCode(array_replace($event,['slug'=>'renamed']),'1')===$code&&
 gamificationFindRoom(array_replace($event,['sessionize_id'=>'other']),$rooms,$code)===null,
 'A printed QR survives an event rename but does not apply to a different agenda source.');
checkGamification(gamificationRoomCandidate($event,$code,strtotime($event['start_at']))['id']==='1',
 'An enabled room is available from the event start, even without any sessions.');
foreach([strtotime($event['start_at'])-1,strtotime($event['end_at'])] as $outside){
 try{gamificationRoomCandidate($event,$code,$outside);}
 catch(DomainException){continue;}
 throw new RuntimeException('Room scans must be limited to the event window.');
}

[$person,$account,$badge]=addGamificationParticipant($eventId,'Marta','Riservato');
[$other,$otherAccount,$otherBadge]=addGamificationParticipant($eventId,'Rita','Nascosto');
$checkScanRejected=function(string $email,string $code)use($eventId): void {
 try{recordGamificationRoom($eventId,$email,$code);}
 catch(DomainException){return;}
 throw new RuntimeException('Invalid room scan was accepted.');
};
$email='marta@example.test';
$checkScanRejected($email,$code);
query('UPDATE people SET checked_in=now() WHERE id IN (?,?)',[$person,$other]);
query('UPDATE people SET checked_in=now() WHERE id=?',[$person]);
$checkScanRejected($email,str_repeat('0',64));
$checkScanRejected('outsider@example.test',$code);
$checkScanRejected($email,gamificationRoomCode($event,'3'));

$first=['e'=>$eventId,'s'=>$sponsors[0]['id']];
$second=['e'=>$eventId,'s'=>$sponsors[1]['id']];
checkGamification(saveStandCapture($first,$person,$badge,$operator,'','')&&
 !saveStandCapture($first,$person,$badge,$operator,'','')&&saveStandCapture($second,$person,$badge,$operator,'',''),
 'Only a newly registered contact should qualify, once per sponsor.');
query('UPDATE people SET sharing=false WHERE id=?',[$person]);
$firstScan=recordGamificationRoom($eventId,$email,$code);
$afternoon=flag(one("SELECT (scanned_at AT TIME ZONE 'Europe/Rome')::time >= time '12:00' AS afternoon
 FROM gamification_room_visits WHERE person_id=?",[$person])['afternoon']);
checkGamification($firstScan===($afternoon?15:0)&&recordGamificationRoom($eventId,$email,$code)===0&&
 recordGamificationRoom($eventId,$email,$code2)===25,
 'Only distinct rooms qualify for room-count missions; no session or direct room points are awarded.');
checkGamification(!one("SELECT 1 FROM gamification_points WHERE person_id=? AND kind='mission' AND target='all_rooms'",[$person]),
 'Fast scans qualify for the other missions but not Tutte per uno.');
query("INSERT INTO gamification_room_visits VALUES(?,?,'source','1','2026-04-17 10:00:00+02')",[$eventId,$other]);
$qualifiesAt=fn(string $scan)=>flag(one("SELECT gamification_all_rooms(?,?,'source',ARRAY['1','2'],'2',?) AS qualified",
 [$eventId,$other,$scan])['qualified']);
checkGamification(!$qualifiesAt('2026-04-17 10:29:59+02')&&$qualifiesAt('2026-04-17 10:30:00+02'),
 'Tutte per uno rejects a 29:59 gap and accepts exactly 30 minutes.');
query("INSERT INTO gamification_room_visits VALUES(?,?,'source','2','2026-04-17 10:20:00+02')",[$eventId,$other]);
$qualifiesThree=fn()=>flag(one("SELECT gamification_all_rooms(?,?,'source',ARRAY['1','2','3'],'3','2026-04-17 11:00:00+02') AS qualified",
 [$eventId,$other])['qualified']);
checkGamification(!$qualifiesThree(),'A one-hour span is not sufficient if consecutive room visits are too close.');
query("INSERT INTO gamification_room_visits VALUES(?,?,'source','2','2026-04-17 10:30:00+02')",[$eventId,$other]);
checkGamification($qualifiesThree(),'A repeated room scan can form a valid three-room sequence.');
query("UPDATE gamification_room_visits SET scanned_at=scanned_at-interval '31 minutes' WHERE person_id=? AND room_id='1'",[$person]);
checkGamification(recordGamificationRoom($eventId,$email,$code2)===20,
 'Rescanning a room can complete Tutte per uno without counting a disabled room.');
query('UPDATE people SET sharing=true WHERE id=?',[$person]);
foreach(array_slice($sponsors,2) as $sponsor)
 checkGamification(saveStandCapture(['e'=>$eventId,'s'=>$sponsor['id']],$person,$badge,$operator,'',''),
  'Another distinct sponsor can save the contact.');
query('INSERT INTO event_feedback(event_id,account_id,rating,comment) VALUES(?,?,1,?)',[$eventId,$account,'']);
query('UPDATE event_feedback SET rating=5 WHERE event_id=? AND account_id=?',[$eventId,$account]);
$points=one('SELECT sum(points) AS total,count(*) AS movements FROM gamification_points WHERE event_id=? AND person_id=?',
 [$eventId,$person]);
checkGamification((int)$points['total']===115+($afternoon?15:0)&&(int)$points['movements']===10+($afternoon?1:0),
 'The balance must include each source and each completed mission exactly once.');

$ranked=gamificationRankRows($eventId,$person);
checkGamification(array_map('intval',array_column($ranked,'person_id'))===[$person,$other]&&
 (int)$ranked[1]['total']===5,'Anyone with points ranks automatically, including check-in-only players, but not zero-point attendees.');
$ranking=gamificationRanking($eventId,$person);
checkGamification(str_contains($ranking,'Marta Riservato (tu)')&&str_contains($ranking,'Rita ***')&&!str_contains($ranking,'Nascosto'),
 'Only the current participant sees their own full name.');
checkGamification(str_contains(gamificationRanking($eventId,null,true),'Rita Nascosto'),'Admins can identify the participants.');

query('UPDATE gamification_settings SET enabled=false WHERE event_id=?',[$eventId]);
$checkScanRejected('rita@example.test',$code2);
query('INSERT INTO event_feedback(event_id,account_id,rating,comment) VALUES(?,?,3,?)',[$eventId,$otherAccount,'']);
checkGamification(!str_contains(participantEventHeader($event,'details'),'Saldo punti')&&
 !one("SELECT 1 FROM gamification_points WHERE person_id=? AND kind='feedback'",[$other]),
 'Disabling hides the tab and stops accrual.');
query('UPDATE gamification_settings SET enabled=true WHERE event_id=?',[$eventId]);
checkGamification(recordGamificationRoom($eventId,$email,$code2)===0&&
 (int)one('SELECT sum(points) AS total FROM gamification_points WHERE person_id=?',[$person])['total']===(int)$points['total'],
 'Re-enabling preserves the balance and does not allow repeating previous activities.');

query("UPDATE gamification_settings SET scores=scores||'{\"checkin\":27,\"feedback\":0,\"tracks\":35,\"afternoon\":0,\"all_rooms\":0}'::jsonb
 WHERE event_id=?",[$eventId]);
[$new,$newAccount]=addGamificationParticipant($eventId,'Nuovo','Partecipante');
query('UPDATE people SET checked_in=now() WHERE id=?',[$new]);
query("INSERT INTO event_feedback(event_id,account_id,rating,comment) VALUES(?,?,3,'')",[$eventId,$newAccount]);
checkGamification(recordGamificationRoom($eventId,'nuovo@example.test',$code)===0&&
 recordGamificationRoom($eventId,'nuovo@example.test',$code2)===35&&
 (int)one('SELECT sum(points) AS total FROM gamification_points WHERE person_id=?',[$new])['total']===62&&
 (int)one('SELECT sum(points) AS total FROM gamification_points WHERE person_id=?',[$person])['total']===(int)$points['total'],
 'Custom accrual and mission scores apply to future activities, zero disables scoring and past points remain unchanged.');

query("UPDATE gamification_settings SET scores=scores||'{\"sponsor\":0,\"passport\":15}'::jsonb WHERE event_id=?",[$eventId]);
[$visitor,,$visitorBadge]=addGamificationParticipant($eventId,'Visite','Sponsor');
query('UPDATE people SET checked_in=now() WHERE id=?',[$visitor]);
foreach($sponsors as $sponsor)
 checkGamification(saveStandCapture(['e'=>$eventId,'s'=>$sponsor['id']],$visitor,$visitorBadge,$operator,'',''),
  'A distinct sponsor contact must be accepted even without individual points.');
checkGamification(rows("SELECT kind,target,points FROM gamification_points WHERE person_id=? AND kind IN ('sponsor','mission')",[$visitor])===
 [['kind'=>'mission','target'=>'passport','points'=>15]],'Four visits must award the passport but no individual points.');

[$laterTotal]=addGamificationParticipant($eventId,'Paolo','Parità');
[$earlierTotal]=addGamificationParticipant($eventId,'Elena','Parità');
[$higherTotal]=addGamificationParticipant($eventId,'Marco','Vetta');
query("INSERT INTO gamification_points(event_id,person_id,kind,points,earned_at) VALUES
 (?,?,'checkin',50,'2026-04-17 09:00:00+02'),
 (?,?,'feedback',150,'2026-04-17 12:00:00+02'),
 (?,?,'checkin',50,'2026-04-17 10:00:00+02'),
 (?,?,'feedback',150,'2026-04-17 11:00:00+02'),
 (?,?,'checkin',300,'2026-04-17 13:00:00+02')",
 [$eventId,$laterTotal,$eventId,$laterTotal,$eventId,$earlierTotal,$eventId,$earlierTotal,$eventId,$higherTotal]);
$podium=array_slice(gamificationRankRows($eventId,$laterTotal),0,3);
checkGamification(array_map('intval',array_column($podium,'person_id'))===[$higherTotal,$earlierTotal,$laterTotal]&&
 array_map('intval',array_column($podium,'place'))===[1,2,3],
 'Rank by total first, then by when that total was reached, not by the first accrual or participant ID.');

query("INSERT INTO users(name,email,admin) VALUES('Admin','admin@example.test',true)");
$otherEvent=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
 VALUES('Other','other','Venue','',now(),now()+interval '1 day') RETURNING id")['id'];
[$otherPerson]=addGamificationParticipant($otherEvent,'Altro','Evento');
query("INSERT INTO gamification_points(event_id,person_id,kind,points) VALUES(?,?,'checkin',5)",[$otherEvent,$otherPerson]);
query("INSERT INTO gamification_room_visits VALUES(?,?,'source','1',now())",[$otherEvent,$otherPerson]);
query("INSERT INTO event_referral_clicks(event_id,ref,device_key,network_key) VALUES(?,'test',?,?)",
 [$eventId,str_repeat('1',64),str_repeat('2',64)]);
$settings=gamificationSettings($eventId);
$roster=one('SELECT registered,checked_in FROM people WHERE id=?',[$person]);
$resetUrl=url('admin-gamification',['e'=>$eventId,'azzera'=>1]);
checkGamification(str_contains(gamificationAdminRequest($eventId,'ranking'),'href="'.h($resetUrl).'"'),
 'The admin classifica must link to the reset confirmation.');
$confirm=gamificationAdminRequest($eventId,'confirm');
checkGamification(str_contains($confirm,'name=csrf')&&str_contains($confirm,'action="'.h($resetUrl).'"')&&
 str_contains($confirm,'name=action value=reset'),'The reset must require a protected confirmation.');
gamificationAdminRequest($eventId,'unconfirmed');
gamificationAdminRequest($eventId,'reset','staff@example.test');
query('UPDATE events SET archived=true WHERE id=?',[$eventId]);
gamificationAdminRequest($eventId,'reset');
checkGamification(gamificationRankRows($eventId,null,true)!==[],
 'Viewing the confirmation or posting without confirmation, access or an editable event must not reset the ranking.');
query('UPDATE events SET archived=false WHERE id=?',[$eventId]);
gamificationAdminRequest($eventId,'reset');
checkGamification(gamificationRankRows($eventId,null,true)===[]&&gamificationRankRows($eventId,$person)===[]&&
 !one('SELECT 1 FROM gamification_room_visits WHERE event_id=?',[$eventId])&&
 !one('SELECT 1 FROM gamification_sponsor_visits WHERE event_id=?',[$eventId]),
 'The reset must clear the rankings and the progress from room and sponsor visits.');
checkGamification(gamificationRankRows($otherEvent,null,true)!==[]&&
 one('SELECT 1 FROM gamification_room_visits WHERE event_id=?',[$otherEvent])!==null&&
 one('SELECT 1 FROM event_referral_clicks WHERE event_id=?',[$eventId])!==null&&
 gamificationSettings($eventId)===$settings&&one('SELECT registered,checked_in FROM people WHERE id=?',[$person])===$roster,
 'The reset must preserve other events, Referral data, settings, and desk check-ins.');
checkGamification(recordGamificationRoom($eventId,$email,$code2)===0&&recordGamificationRoom($eventId,$email,$code)===35,
 'After reset, fresh scans must count without combining with visits from before the reset.');
echo "Gamification integration checks passed.\n";
