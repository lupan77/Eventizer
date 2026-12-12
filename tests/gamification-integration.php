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
checkGamification(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>random_bytes(32)];

$now=new DateTimeImmutable();
$agenda=json_encode([
 'sessions'=>[
  ['id'=>'100','title'=>'Introduzione','startsAt'=>$now->format(DATE_ATOM),'roomId'=>1,'categoryItems'=>[1]],
  ['id'=>'200','title'=>'Laboratorio','startsAt'=>$now->format(DATE_ATOM),'roomId'=>2,'categoryItems'=>[2]],
  ['id'=>'break','title'=>'Pausa','startsAt'=>$now->format(DATE_ATOM),'roomId'=>1,'isServiceSession'=>true],
 ],
 'rooms'=>[['id'=>1,'name'=>'Sala & 1'],['id'=>2,'name'=>'Sala 2']],
 'categories'=>[['title'=>'Track','items'=>[['id'=>1,'name'=>'Cloud'],['id'=>2,'name'=>'Apps']]]],
],JSON_THROW_ON_ERROR);
$event=one("INSERT INTO events(title,slug,venue,description,start_at,end_at,desk_open,sessionize_id,agenda)
 VALUES('Gamification','gamification','Venue','Description',now(),now()+interval '1 day',false,'source',CAST(? AS jsonb)) RETURNING *",[$agenda]);
$eventId=(int)$event['id'];
checkGamification(!str_contains(participantEventHeader($event,'details'),'Saldo punti'),'The tab is hidden by default.');
$operator=(int)one("INSERT INTO users(name,email) VALUES('Staff','staff@example.test') RETURNING id")['id'];
$sponsors=rows("INSERT INTO sponsors(event_id,name) VALUES(?,'Cloud'),(?,'Apps') RETURNING id",[$eventId,$eventId]);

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
query("INSERT INTO gamification_settings(event_id,enabled,scores)
 VALUES(?,true,'{\"checkin\":5,\"sponsor\":10,\"feedback\":10,\"explore\":15,\"afternoon\":10,\"tracks\":10}')",[$eventId]);
query("INSERT INTO gamification_sessions(event_id,source,session_id,points) VALUES(?,'source','100',5),(?,'source','200',5)",
 [$eventId,$eventId]);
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
checkGamification($svg->loadXML(gamificationRoomSvg($publicUrl,'Sala & 1',['Cloud']))&&
 $svg->getElementsByTagName('image')->item(0)->getAttribute('x')==='120'&&
 $svg->getElementsByTagName('text')->item(0)->getAttribute('x')==='320'&&
 str_contains($svg->textContent,'Sala & 1')&&str_contains($svg->textContent,'Track: Cloud'),
 'The printable image contains a centered QR, room name and track.');
$sessions=gamificationSessions($event);
$start=$now->getTimestamp();
checkGamification(gamificationRoomSession($sessions,'1',$start-301)===null&&
 gamificationRoomSession($sessions,'1',$start-300)['id']==='100'&&
 gamificationRoomSession($sessions,'1',$start+900)['id']==='100'&&
 gamificationRoomSession($sessions,'1',$start+901)===null,
 'The exact opening and closing times apply per room.');
$overlapping=$sessions;
$overlapping[200]['room_id']='1';
try{
 gamificationRoomSession($overlapping,'1',$start);
 throw new RuntimeException('Overlapping sessions should not be selected.');
}catch(DomainException){}
checkGamification(gamificationRoomCode(array_replace($event,['slug'=>'renamed']),'1')===$code&&
 gamificationFindRoom(array_replace($event,['sessionize_id'=>'other']),$sessions,$code)===null,
 'A printed QR survives an event rename but does not apply to a different agenda source.');

[$person,$account,$badge]=addGamificationParticipant($eventId,'Marta','Riservato');
[$other,$otherAccount,$otherBadge]=addGamificationParticipant($eventId,'Rita','Nascosto');
$checkSessionRejected=function(string $session,string $email,string $code)use($eventId): void {
 try{recordGamificationSession($eventId,$email,$code,$session);}
 catch(DomainException){return;}
 throw new RuntimeException('Invalid session scan was accepted.');
};
$email='marta@example.test';
$checkSessionRejected('100',$email,$code);
query('UPDATE people SET checked_in=now() WHERE id IN (?,?)',[$person,$other]);
query('UPDATE people SET checked_in=now() WHERE id=?',[$person]);
$checkSessionRejected('100',$email,str_repeat('0',64));
$checkSessionRejected('200',$email,$code);
$checkSessionRejected('100','outsider@example.test',$code);
$checkSessionRejected('break',$email,$code);

$first=['e'=>$eventId,'s'=>$sponsors[0]['id']];
$second=['e'=>$eventId,'s'=>$sponsors[1]['id']];
checkGamification(saveStandCapture($first,$person,$badge,$operator,'','')&&
 !saveStandCapture($first,$person,$badge,$operator,'','')&&saveStandCapture($second,$person,$badge,$operator,'',''),
 'Only a newly registered contact should qualify, once per sponsor.');
query('UPDATE people SET sharing=false WHERE id=?',[$person]);
checkGamification(recordGamificationSession($eventId,$email,$code,'100')===5&&
 recordGamificationSession($eventId,$email,$code,'100')===0&&recordGamificationSession($eventId,$email,$code2,'200')===5,
 'Distinct room scans award points independently of sponsor sharing or the desk being open.');
query('INSERT INTO event_feedback(event_id,account_id,rating,comment) VALUES(?,?,1,?)',[$eventId,$account,'']);
query('UPDATE event_feedback SET rating=5 WHERE event_id=? AND account_id=?',[$eventId,$account]);
$points=one('SELECT sum(points) AS total,count(*) AS movements FROM gamification_points WHERE event_id=? AND person_id=?',
 [$eventId,$person]);
checkGamification((int)$points['total']===70&&(int)$points['movements']===8,
 'The balance must include each source and each completed mission exactly once.');

checkGamification(gamificationRankRows($eventId,$person)===[],'The leaderboard is opt-in.');
query('INSERT INTO gamification_leaderboard(event_id,person_id) VALUES(?,?),(?,?)',[$eventId,$person,$eventId,$other]);
$ranking=gamificationRanking($eventId,$person);
checkGamification(str_contains($ranking,'Marta Riservato (tu)')&&str_contains($ranking,'Rita ***')&&!str_contains($ranking,'Nascosto'),
 'Only the current participant sees their own full name.');
checkGamification(str_contains(gamificationRanking($eventId,null,true),'Rita Nascosto'),'Admins can identify the participants.');

query('UPDATE gamification_settings SET enabled=false WHERE event_id=?',[$eventId]);
$checkSessionRejected('200','rita@example.test',$code2);
query('INSERT INTO event_feedback(event_id,account_id,rating,comment) VALUES(?,?,3,?)',[$eventId,$otherAccount,'']);
checkGamification(!str_contains(participantEventHeader($event,'details'),'Saldo punti')&&
 !one("SELECT 1 FROM gamification_points WHERE person_id=? AND kind='feedback'",[$other]),
 'Disabling hides the tab and stops accrual.');
query('UPDATE gamification_settings SET enabled=true WHERE event_id=?',[$eventId]);
checkGamification(recordGamificationSession($eventId,$email,$code2,'200')===0&&
 (int)one('SELECT sum(points) AS total FROM gamification_points WHERE person_id=?',[$person])['total']===70,
 'Re-enabling preserves the balance and does not allow repeating previous activities.');
echo "Gamification integration checks passed.\n";
