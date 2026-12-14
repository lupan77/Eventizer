<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','migrations','mail-transport','event-services','event-registration','event-operations',
 'events','participants','participant-profile','participant-booking'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkContactMail(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkContactMail(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
checkContactMail(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>bin2hex(random_bytes(32))];

$contact='organizer@example.test';
$address='participant@example.test';
$details=['first_name'=>'Ada','last_name'=>'Rossi','company'=>'','job'=>''];
$event=one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,contact_email)
 VALUES('Conference','conference','Venue','Description',now(),now()+interval '1 day',true,?) RETURNING *",[$contact]);
$id=(int)$event['id'];
$account=one('INSERT INTO portal_accounts(email) VALUES(?) RETURNING *',[$address]);
query("INSERT INTO users(name,email,admin) VALUES('Admin','admin@example.test',true)");
$_POST['registration_fields_version']=eventRegistrationFieldVersion('participant',visibleRegistrationFields($event,'participant'));

$deliveries=[];
$deliver=static function(string $to,string $subject,string $body,bool $html,array $images)use(&$deliveries){
 $deliveries[$to]=[$subject,$body,$images];
};
$process=static fn(int $mail=0)=>processOneMail(['mode'=>'graph'],$mail,$deliver)['state']??null;

checkContactMail(bookEvent($id,$account,$details,true)&&bookEvent($id,$account,$details,true),
 'Creating and replaying a booking must succeed.');
enqueuePortalMail('live','code','code@example.test','Test','Test',time()+300);
checkContactMail(processOneMail(['mode'=>'graph'],transport:$deliver,codesOnly:true)['state']==='accepted'&&
 processOneMail(['mode'=>'graph'],transport:$deliver,codesOnly:true)===null&&array_keys($deliveries)===['code@example.test'],
 'The first worker pass must send codes even when older notifications are waiting, then leave those notifications queued.');
$deliveries=[];
checkContactMail($process()==='accepted'&&$process()==='accepted'&&$process()===null&&array_keys($deliveries)===[$address,$contact],
 'A new booking must deliver exactly one confirmation to the participant and one copy to the event contact.');
checkContactMail(isset($deliveries[$address][2]['eventizer-ticket'])&&$deliveries[$contact][2]===[]&&
 str_contains($deliveries[$contact][1],'Ada Rossi <'.$address.'>')&&str_contains($deliveries[$contact][1],'Conference'),
 'Only the participant receives a ticket. The contact copy must identify the event and the participant.');

$booking=participantBookingRows($id,$account)[0];
$deliveries=[];
$resend=queueRegistrationNotice($event,$account,$booking['badge'],true);
checkContactMail($process($resend)==='accepted'&&$process()===null&&array_keys($deliveries)===[$address],
 'Resending a ticket must not notify the event contact.');

$deliveries=[];
$cancelled=cancelEventBookings($id,[$booking['id']]);
queueCancellationNotices($event,portalAccount($address,false),$cancelled);
checkContactMail($process()==='accepted'&&$process()==='accepted'&&$process()===null&&array_keys($deliveries)===[$address,$contact],
 'Self-cancellation must notify the participant and the event contact, not the platform administrator.');
checkContactMail(str_contains($deliveries[$contact][1],'Ada Rossi <'.$address.'>')&&
 $deliveries[$contact][0]===ADMIN_CANCELLATION_SUBJECT,'The event contact cancellation must identify the participant.');

$deliveries=[];
checkContactMail(bookEvent($id,$account,$details,false),'A participant must be able to register again.');
query("UPDATE events SET contact_email='' WHERE id=?",[$id]);
checkContactMail($process()==='accepted'&&$process()==='expired'&&array_keys($deliveries)===[$address],
 'A pending copy must not go to a contact whose address was removed.');
$deliveries=[];
query('UPDATE events SET contact_email=? WHERE id=?',[$contact,$id]);
$booking=participantBookingRows($id,$account)[0];
$cancelled=cancelEventBookings($id,[$booking['id']]);
queueCancellationNotices($event,portalAccount($address,false),$cancelled,false);
checkContactMail($process()==='accepted'&&$process()===null&&array_keys($deliveries)===[$address],
 'An administrative cancellation must still notify only the participant.');

$deliveries=[];
query("UPDATE events SET contact_email='' WHERE id=?",[$id]);
checkContactMail(bookEvent($id,$account,$details,false)&&$process()==='accepted'&&$process()===null&&
 array_keys($deliveries)===[$address],'Without a public contact address, only the participant receives a registration confirmation.');

$addMail=static fn()=>enqueuePortalMail('live','code',$address,'Test','Test',time()+300);
$uncertain=$addMail();
$failed=$addMail();
$settings=['mode'=>'graph'];
checkContactMail(processOneMail($settings,$uncertain,static fn()=>throw new MailSendFailure('Unknown',uncertain:true))['state']==='uncertain'&&
 processOneMail($settings,$failed,static fn()=>throw new MailSendFailure('Rejected'))['state']==='failed'&&
 one('SELECT payload FROM mail_outbox WHERE id=?',[$uncertain])['payload']!==null&&
 one('SELECT payload FROM mail_outbox WHERE id=?',[$failed])['payload']===null&&$process($uncertain)===null,
 'An uncertain send must keep its encrypted payload until expiry and must not retry automatically.');
$interrupted=$addMail();
$notDispatched=$addMail();
query("UPDATE mail_outbox SET state='processing',lease_until=clock_timestamp()-interval '1 second',
 dispatch_started=(id=?) WHERE id IN (?,?)",[$interrupted,$interrupted,$notDispatched]);
checkContactMail($process($interrupted)===null&&one('SELECT state FROM mail_outbox WHERE id=?',[$interrupted])['state']==='uncertain'&&
 $process($notDispatched)==='accepted','Only the interrupted preparation may be retried automatically.');
query('UPDATE mail_outbox SET expires_at=clock_timestamp() WHERE id=?',[$uncertain]);
expireQueuedMail();
checkContactMail(one('SELECT state,payload FROM mail_outbox WHERE id=?',[$uncertain])===['state'=>'uncertain','payload'=>null],
 'Normal expiry must purge the encrypted message but preserve the uncertain outcome.');
echo "Event contact mail integration checks passed.\n";
