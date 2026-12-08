<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','migrations','access','account-schema','events','event-registration','event-services',
 'event-operations','participant-profile','tickets','mail-transport','sponsor'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkSponsorSharing(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkSponsorSharing(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
checkSponsorSharing(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>bin2hex(random_bytes(32))];
$event=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,sponsors_open)
 VALUES('Conference','conference','Venue','Description',now()+interval '1 day',now()+interval '2 days',true,true) RETURNING id")['id'];
$details=['first_name'=>'Test','last_name'=>'Participant','company'=>'','job'=>''];
$_POST['registration_fields_version']=eventRegistrationFieldVersion([]);
checkSponsorSharing(str_contains(eventSponsorSharingField(),'name="sponsor_sharing" value=1 checked'),
 'The booking form must preselect sharing.');
foreach([true,false] as $sharing){
 $account=one('INSERT INTO portal_accounts(email) VALUES(?) RETURNING *',[$sharing?'sharing@example.test':'private@example.test']);
 checkSponsorSharing(bookEvent($event,$account,$details,true,$sharing),'Booking must succeed with either sharing choice.');
 $person=one('SELECT id,sharing,sharing_registrants FROM people WHERE event_id=? AND portal_account_id=?',[$event,$account['id']]);
 checkSponsorSharing(flag($person['sharing'])===$sharing&&!flag($person['sharing_registrants']),
  'Booking must save the selected choice without enabling sharing before check-in.');
 query('UPDATE people SET checked_in=now() WHERE id=?',[$person['id']]);
 checkSponsorSharing((one('SELECT 1 FROM people p WHERE p.id=? AND '.SPONSOR_SHAREABLE,[$person['id']])!==null)===$sharing,
  'After check-in only a participant who enabled sharing must be available to the stand.');
 query('UPDATE people SET sharing=false WHERE id=?',[$person['id']]);
 checkSponsorSharing(bookEvent($event,$account,$details,true,true)&&
  !flag(one('SELECT sharing FROM people WHERE id=?',[$person['id']])['sharing']),
  'Repeating a booking must not re-enable sharing.');
}

echo "Sponsor sharing integration checks passed.\n";
