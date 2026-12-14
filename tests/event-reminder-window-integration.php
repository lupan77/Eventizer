<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','events','install','migrations','mail-transport','event-operations','event-services'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkReminderWindow(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkReminderWindow(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
checkReminderWindow(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>bin2hex(random_bytes(32))];

$addEvent=static fn(string $slug,string $delay)=>(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,reminder_days)
 SELECT ?,?,'Venue','',starts_at,starts_at+interval '1 hour',true,7 FROM
 (SELECT ((now() AT TIME ZONE 'Europe/Rome')+CAST(? AS interval)) AT TIME ZONE 'Europe/Rome' AS starts_at) timing
 RETURNING id",[$slug,$slug,$delay])['id'];
$addPerson=static fn(int $event,string $email)=>query("INSERT INTO people(event_id,first_name,last_name,email,badge,eligible,registered)
 VALUES(?,'Ada','Rossi',?,?,true,true)",[$event,$email,bin2hex(random_bytes(16))]);
$countReminders=static fn(int $event)=>(int)one('SELECT count(*) AS total FROM event_reminders r
 JOIN people p ON p.id=r.person_id WHERE p.event_id=?',[$event])['total'];

$expired=$addEvent('expired','3 days');
$recent=$addEvent('recent','6 days 12 hours');
$future=$addEvent('future','10 days');
foreach([$expired,$recent,$future] as $id)$addPerson($id,'first@example.test');

queueEventOperations();
checkReminderWindow($countReminders($expired)===0,'Reminders due four days ago must not be queued.');
checkReminderWindow($countReminders($recent)===1,'Reminders due about twelve hours ago must be queued.');
checkReminderWindow($countReminders($future)===0,'Future reminders must not be queued early.');

$addPerson($expired,'second@example.test');
queueEventOperations();
checkReminderWindow($countReminders($expired)===0,'A new registration must not revive an expired reminder.');
checkReminderWindow($countReminders($recent)===1,'A second pass must not duplicate a reminder within the catch-up window.');

$broken=$addEvent('broken-waitlist','1 day');
$healthy=$addEvent('healthy-waitlist','2 days');
$due=$addEvent('due-reminder','6 days 12 hours');
$addPerson($due,'due@example.test');
$account=one("INSERT INTO portal_accounts(email) VALUES('waiting@example.test') RETURNING id")['id'];
query('UPDATE events SET waitlist_enabled=true,capacity=100 WHERE id IN (?,?)',[$broken,$healthy]);
query('INSERT INTO event_waitlist(event_id,account_id) VALUES(?,?),(?,?)',[$broken,$account,$healthy,$account]);
$lockingDb=new PDO($dsn);
$lockingDb->beginTransaction();
try{
 $lockingDb->query('SELECT id FROM amv_web.events WHERE id='.$broken.' FOR UPDATE')->fetch();
 $started=microtime(true);
 $errors=queueEventOperations($started+3);
 checkReminderWindow(microtime(true)-$started<3,'A locked event must not use up the preparation budget.');
}finally{
 $lockingDb->rollBack();
}
checkReminderWindow(count($errors)===1&&str_contains($errors[0],'evento #'.$broken.':')&&str_contains($errors[0],'lock'),
 'Preparation must report the failing event: '.implode('; ',$errors));
checkReminderWindow(waitlistEntry($broken,(int)$account)['offer_until']===null&&
 flag(waitlistEntry($healthy,(int)$account)['offered'])&&$countReminders($due)===1,
 'A failing waitlist must not prevent later offers or reminders.');
query('UPDATE events SET waitlist_enabled=false WHERE id=?',[$broken]);

$held=waitlistEntry($healthy,(int)$account);
checkReminderWindow(!is_file(PARTICIPANT_MAIL)&&$held['notified_at']===null,
 'Use empty disposable storage; the active offer must initially have no notification.');
$expiredOffer=one("INSERT INTO portal_accounts(email) VALUES('expired-offer@example.test') RETURNING id")['id'];
query("INSERT INTO event_waitlist(event_id,account_id,offer_until) VALUES(?,?,now()-interval '1 minute')",[$healthy,$expiredOffer]);
queueEventOperations();
try{
 setupWrite(['mode'=>'graph'],PARTICIPANT_MAIL);
 queueEventOperations();
 queueEventOperations();
 $recovered=waitlistEntry($healthy,(int)$account);
 checkReminderWindow($recovered['offer_until']===$held['offer_until']&&$recovered['notified_at']!==null&&
  array_column(rows("SELECT recipient FROM mail_outbox WHERE kind='waitlist' AND event_id=?",[$healthy]),'recipient')===['waiting@example.test'],
  'Re-enabling mail must queue the active offer exactly once without extending it or notifying an expired offer.');
}finally{
 unlink(PARTICIPANT_MAIL);
}
echo "Event reminder window integration checks passed.\n";
