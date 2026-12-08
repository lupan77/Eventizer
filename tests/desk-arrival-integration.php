<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','migrations','account-schema','event-operations','participants','participant-activation','access','desk','sponsor','campaign-queue'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkDeskArrival(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkDeskArrival(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
checkDeskArrival(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
query("INSERT INTO portal_accounts(email,test_only,announcements,preference_at) VALUES
 ('previous-default@example.test',false,false,NULL),
 ('unsubscribed@example.test',false,false,clock_timestamp()),
 ('test-only@example.test',true,false,NULL)");
query('UPDATE portal_schema_version SET version=4 WHERE singleton');
migratePortalSchema();
checkDeskArrival(flag(portalAccount('previous-default@example.test',false)['announcements'])&&
 !flag(portalAccount('unsubscribed@example.test',false)['announcements'])&&
 !flag(portalAccount('test-only@example.test',true)['announcements']),
 'The upgrade must enable updates only for real profiles without a recorded preference.');

$profile=['first_name'=>'Self','last_name'=>'Signup','company'=>'','job'=>'','linkedin'=>''];
$signup=createUnverifiedParticipant('self@example.test',$profile,password_hash('Example123!',PASSWORD_DEFAULT));
$verifiedSignup=atomic(fn()=>verifiedParticipantAccount('verified-signup@example.test',$profile));
checkDeskArrival(flag($signup['announcements'])&&flag($signup['email_unverified'])&&
 flag($verifiedSignup['announcements'])&&!flag($verifiedSignup['email_unverified']),
 'New public signups must default to updates on with or without Exchange.');

$id=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,desk_open,capacity)
 VALUES('Conference','conference','Venue','Description',now(),now()+interval '1 day',true,1) RETURNING id")['id'];
$details=['email'=>'arrival@example.test','first_name'=>'Desk','last_name'=>'Participant','company'=>'','job'=>''];
$request=bin2hex(random_bytes(16));
registerDeskArrival($id,$details,$request,false,true);
$account=portalAccount($details['email'],false);
checkDeskArrival($account&&flag($account['announcements'])&&flag($account['email_unverified'])&&mailLoginEligible($details['email']),
 'A new arrival must get a portal profile eligible for email login but not yet verified.');
checkDeskArrival(!in_array($details['email'],campaignAddresses(['audience'=>'portal']),true),
 'An unverified desk profile must not receive event updates.');
$person=one('SELECT * FROM people WHERE event_id=? AND portal_account_id=?',[$id,$account['id']]);
checkDeskArrival($person&&flag($person['registered'])&&$person['checked_in']!==null&&flag($person['sharing'])&&!flag($person['sharing_registrants']),
 'The arrival must be registered, checked in, and have the standard sponsor preference.');
checkDeskArrival(!one('SELECT 1 FROM people p WHERE p.id=? AND '.SPONSOR_SHAREABLE,[$person['id']]),
 'The desk must not mark the email as verified or expose an unverified contact.');
$verified=atomic(fn()=>verifiedParticipantAccount($details['email'],[]));
checkDeskArrival($verified['id']===$account['id']&&!flag($verified['email_unverified'])&&
 flag(participantEvents($details['email'],$id)[0]['attended'])&&
 one('SELECT 1 FROM people p WHERE p.id=? AND '.SPONSOR_SHAREABLE,[$person['id']])!==null,
 'After email verification the same account must show the attended event and be shareable.');
checkDeskArrival(in_array($details['email'],campaignAddresses(['audience'=>'portal']),true),
 'A verified desk profile must be eligible for event updates by default.');
query('UPDATE people SET sharing=false WHERE id=?',[$person['id']]);
registerDeskArrival($id,$details,$request,false,true);
checkDeskArrival(!flag(one('SELECT sharing FROM people WHERE id=?',[$person['id']])['sharing']),
 'Replaying the request must not restore sharing after a revocation.');

$second=['email'=>'second@example.test']+$details;
$secondRequest=bin2hex(random_bytes(16));
checkDeskArrival(registerDeskArrival($id,$second,$secondRequest,false,false)===[1,1]&&!portalAccount($second['email'],false),
 'Over-capacity confirmation must not create a profile before the operator confirms.');
registerDeskArrival($id,$second,$secondRequest,true,false);
checkDeskArrival(one('SELECT 1 FROM participant_applications WHERE email=?',[$second['email']])!==null,
 'When Exchange is off, staff must be able to activate the account using the existing approval flow.');
registerDeskArrival($id,['email'=>'unsubscribed@example.test']+$details,bin2hex(random_bytes(16)),true,true);
checkDeskArrival(!flag(portalAccount('unsubscribed@example.test',false)['announcements']),
 'Registering an existing profile at the Desk must not undo an opt-out.');
echo "Desk arrival integration checks passed.\n";
