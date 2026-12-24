<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','access','covers','events','event-registration','event-services','mail-transport','manage','migrations','participants','public',
 'navigation','seo'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkLifecycle(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkLifecycle(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if(isset($argv[1])){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $admin=one("SELECT id,version FROM users WHERE email='slug-admin@example.test'");
 $_SESSION=['uid'=>$admin['id'],'version'=>$admin['version'],'admin_mfa_verified'=>true];
 if($argv[2]==='--duplicate'){
  $_GET['e']=$argv[1];
  management('admin-duplicate',true);
  exit;
 }
 $_POST=['slug'=>$argv[2],'title'=>'Slug test','locality'=>'Treviso','start'=>'2030-03-02T12:00','end'=>'2030-03-02T18:00',
  'capacity'=>'10','pin_limit'=>'5','published'=>'1'];
 try{saveEventEditor((int)$argv[1]);}
 catch(EventEditorFieldError $error){echo $error->field;}
 exit;
}

function saveLifecycleEvent(int $id,string $slug): string {
 $process=proc_open([PHP_BINARY,__FILE__,(string)$id,$slug],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkLifecycle(is_resource($process),'Starting the editor request failed.');
 $output=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $errors=stream_get_contents($pipes[2]);fclose($pipes[2]);
 checkLifecycle(proc_close($process)===0&&$errors==='', 'Editor request failed: '.$errors);
 return $output;
}

checkLifecycle(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>bin2hex(random_bytes(32))];
$area='desk';

$future=one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,sponsors_open,desk_open)
 VALUES('Future','future','Venue','',now()+interval '2 days',now()+interval '3 days',true,true,true) RETURNING *");
$past=one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published)
 VALUES('Past','past','Venue','',now()-interval '3 days',now()-interval '2 days',true) RETURNING *");
$id=(int)$future['id'];
$upcomingMarkup=cards([$future]);
checkLifecycle(str_contains($upcomingMarkup,formatEventTime($future['start_at']))&&!str_contains($upcomingMarkup,'Evento concluso'),
 'An upcoming event must still show its date.');
checkLifecycle(str_contains(cards([$past]),'Evento concluso')&&!str_contains(cards([$past]),formatEventTime($past['start_at'])),
 'A past event must replace its date with the closed label.');
$completed=one('UPDATE events SET manually_completed=true WHERE id=? RETURNING *',[$id]);
checkLifecycle(eventRegistrationStatus($completed)==='closed'&&str_contains(cards([$completed]),'Evento concluso')&&
 !str_contains(cards([$completed]),formatEventTime($future['start_at']))&&$completed['end_at']===$future['end_at'],
 'Manual completion must close registration and replace the card date without rewriting event dates.');

$staff=one("INSERT INTO users(name,email) VALUES('Operator','operator@example.test') RETURNING id,version");
$_SESSION=['uid'=>$staff['id'],'version'=>$staff['version'],'admin_mfa_verified'=>true];
$uid=(int)$staff['id'];
$account=one("INSERT INTO portal_accounts(email) VALUES('participant@example.test') RETURNING id,email");
$person=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,checked_in,sharing,portal_account_id)
 VALUES(?,'Ada','Rossi',?, ?,true,now(),true,?) RETURNING id",[$id,$account['email'],str_repeat('a',32),$account['id']]);
$stand=one("INSERT INTO sponsors(event_id,name) VALUES(?,'Stand') RETURNING id",[$id]);
query('INSERT INTO contacts(event_id,sponsor_id,person_id) VALUES(?,?,?)',[$id,$stand['id'],$person['id']]);
query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?)',[$uid,$stand['id']]);
query('INSERT INTO desks(user_id,event_id) VALUES(?,?)',[$uid,$id]);
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$uid,$id]);
checkLifecycle(count(participantEvents($account['email']))===1,'The participant must initially see the booking.');

query('UPDATE events SET archived=true,desk_open=false WHERE id=?',[$id]);
checkLifecycle(!publicEventMatches('Future',false)&&!participantEvents($account['email']),
 'Archiving must hide the event from the catalog and the participant’s history.');
checkLifecycle(organizesEvent($uid,$id)&&desksFor($uid)&&assignedStands($uid,$id)&&
 flag(desk($id,true)['archived'])&&flag(sponsor((int)$stand['id'])['archived']),
 'Assigned organizers, desk staff and sponsors must retain authenticated access to the archive.');
checkLifecycle(!desksFor($uid+1)&&!assignedStands($uid+1,$id), 'The archive must not grant access to unassigned staff.');

$code=eventDeletionChallenge($id,$uid);
checkLifecycle(preg_match('/\A[0-9]{8}\z/',$code)===1&&!confirmEventDeletion($id+1,$uid,$code)&&!confirmEventDeletion($id,$uid,$code),
 'An eight-digit code must be event-bound and consumed by a failed attempt.');
$code=eventDeletionChallenge($id,$uid);
checkLifecycle(!confirmEventDeletion($id,$uid,$code==='12345678'?'87654321':'12345678'),'A different eight-digit code must fail.');
$code=eventDeletionChallenge($id,$uid);
$_SESSION['event_deletion'][3]=time()-1;
checkLifecycle(!confirmEventDeletion($id,$uid,$code),'An expired code must be rejected.');
$code=eventDeletionChallenge($id,$uid);
checkLifecycle(confirmEventDeletion($id,$uid,$code)&&!confirmEventDeletion($id,$uid,$code),'A valid code must work exactly once.');

query('UPDATE events SET archived=false WHERE id=?',[$id]);
checkLifecycle(publicEventMatches('Future',false)!==[],'Removing the event from the archive must restore catalog visibility.');
$campaign=one("INSERT INTO mail_campaigns(audience,event_id,subject,body) VALUES('event',?,'Subject','Body') RETURNING id",[$id]);
query('INSERT INTO mail_campaign_recipients(campaign,recipient) VALUES(?,?)',[$campaign['id'],$account['email']]);
$token=str_repeat('b',32);
query('INSERT INTO mail_campaign_images(token,admin_id,campaign) VALUES(?,?,?)',[$token,$uid,$campaign['id']]);
query('ALTER TABLE mail_outbox DROP COLUMN event_id');
query('UPDATE portal_schema_version SET version=5');
$unreadable=[];
foreach(['not encrypted',sealMailData('{invalid JSON','message'),sealMailData('"not a message"','message')] as $payload){
 $bad=one("INSERT INTO mail_outbox(transport,kind,recipient,payload,state,expires_at)
  VALUES('live','registration',?,?,'queued',now()+interval '1 hour') RETURNING id",[$account['email'],$payload]);
 $unreadable[$bad['id']]=$payload;
}
$legacy=one("INSERT INTO mail_outbox(transport,kind,recipient,payload,state,expires_at)
 VALUES('live','registration',?,?,'queued',now()+interval '1 hour') RETURNING id",[$account['email'],
 sealMailData(json_encode(['ticket'=>['event_id'=>$id]],JSON_THROW_ON_ERROR),'message')]);
checkLifecycle(migratePortalSchema()&&!migratePortalSchema()&&
 (int)one('SELECT event_id FROM mail_outbox WHERE id=?',[$legacy['id']])['event_id']===$id,
 'Unreadable mail must not interrupt the upgrade or prevent recovery of valid event references.');
foreach($unreadable as $mailId=>$payload)
 checkLifecycle(one('SELECT event_id,payload FROM mail_outbox WHERE id=?',[$mailId])===['event_id'=>null,'payload'=>$payload],
  'Unreadable messages must remain unchanged and unlinked.');
$mail=enqueuePortalMail('test','registration',$account['email'],'Ticket','Body',time()+600,['event_id'=>$id]);
$globalMail=enqueuePortalMail('test','probe',$account['email'],'Probe','Body',time()+600);
audit('event-scoped entry',$id);
audit('global entry');
deleteEventData($id);
foreach(['events'=>'id','people'=>'event_id','contacts'=>'event_id','sponsors'=>'event_id','desks'=>'event_id',
 'event_organizers'=>'event_id','mail_campaigns'=>'event_id','mail_outbox'=>'event_id','audit'=>'event_id'] as $table=>$column)
 checkLifecycle(!one("SELECT 1 FROM $table WHERE $column=?",[$id]),'Deleting an event must clear '.$table.'.');
checkLifecycle(!one('SELECT 1 FROM mail_outbox WHERE id=?',[$mail])&&
 !one('SELECT 1 FROM mail_campaign_recipients WHERE campaign=?',[$campaign['id']])&&
 one('SELECT 1 FROM mail_campaign_image_cleanup WHERE token=?',[$token])!==null,
 'Deleting an event must clear mail records and schedule removal of campaign files.');
checkLifecycle(one('SELECT 1 FROM users WHERE id=?',[$uid])!==null&&
 one('SELECT 1 FROM portal_accounts WHERE id=?',[$account['id']])!==null&&
 one('SELECT 1 FROM mail_outbox WHERE id=?',[$globalMail])!==null&&
 one('SELECT 1 FROM events WHERE id=?',[$past['id']])!==null,
 'Deleting an event must preserve users, global accounts, unrelated mail, and other events.');

$slugAdmin=(int)one("INSERT INTO users(name,email,admin) VALUES('Slug admin','slug-admin@example.test',true) RETURNING id")['id'];
$localAdmin=(int)one("INSERT INTO users(name,email,password_hash,admin)
 VALUES('Local admin','local-admin-lifecycle@example.test','local-hash',true) RETURNING id")['id'];
$localOtherProfile=(int)one("INSERT INTO portal_accounts(email)
 VALUES('local-admin-lifecycle@example.test') RETURNING id")['id'];
$slugProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('slug-profile@example.test','Slug','Admin') RETURNING id")['id'];
$otherSlugProfile=(int)one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('slug-admin@example.test','Different','Person') RETURNING id")['id'];
$otherSlugBooking=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,portal_account_id)
 VALUES(?,'Different','Person','slug-admin@example.test',?,true,?) RETURNING id,first_name,last_name,registered,eligible",
 [$past['id'],bin2hex(random_bytes(16)),$otherSlugProfile]);
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://lifecycle.example.test','slug-admin')",[$slugProfile]);
atomic(fn()=>staffOidcBind($slugProfile,$slugAdmin));
$pastId=(int)$past['id'];
$staffCount=static fn(int $event): int=>(int)one("SELECT count(*) AS n FROM people WHERE event_id=?
 AND portal_account_id=? AND registered AND eligible AND badge_kind='staff'",[$event,$slugProfile])['n'];
checkLifecycle(saveLifecycleEvent($pastId,'--duplicate')==='','Duplicating the past event must succeed.');
$copy=(int)one("SELECT id FROM events WHERE title='Past (copia)' AND NOT published")['id'];
checkLifecycle($copy>0&&$staffCount($copy)===0,'Duplicating a past event must not create historical Staff registrations.');
checkLifecycle(saveLifecycleEvent($copy,'past-copy')===''&&$staffCount($copy)===1&&$staffCount($pastId)===0,
 'Saving future dates on the copy must enroll the active admin only on the copy.');
checkLifecycle(!one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$copy,$localOtherProfile])&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$localAdmin]),
 'The real event editor must skip an unlinked local administrator without claiming a profile by email.');
checkLifecycle(saveLifecycleEvent($copy,'past-copy')===''&&$staffCount($copy)===1,
 'Saving again must not duplicate the Staff registration.');
$conflictRestore=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,archived)
 VALUES('Restore conflict','restore-conflict','Venue','',now()+interval '1 day',now()+interval '2 days',true) RETURNING id")['id'];
$orphan=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
 VALUES(?,'Unknown','Owner','slug-profile@example.test',?,true) RETURNING id",
 [$conflictRestore,bin2hex(random_bytes(16))])['id'];
checkLifecycle(changeEventArchive($conflictRestore,false)&&
 one('SELECT 1 FROM people WHERE id=? AND portal_account_id IS NULL',[$orphan])&&
 !one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$conflictRestore,$slugProfile])&&
 in_array($conflictRestore,array_map('intval',array_column(adminEnrollmentStatus($slugAdmin)['conflicts'],'id')),true),
 'Restoring an event with an unverified registration must succeed and expose the conflict without claiming it.');
checkLifecycle(saveLifecycleEvent(0,'past')==='slug','An assigned slug must be rejected by the editor.');
checkLifecycle(saveLifecycleEvent($pastId,'past-updated')===''&&
 (int)one("SELECT event_id FROM event_slugs_history WHERE slug='past'")['event_id']===$pastId,
 'Renaming an event must leave its previous slug available as a redirect.');
checkLifecycle(saveLifecycleEvent(0,'past')==='','A new event must be able to claim another event’s historical slug.');
$reused=(int)one("SELECT id FROM events WHERE slug='past'")['id'];
checkLifecycle(one("SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND registered AND eligible AND badge_kind='staff'",
 [$reused,$slugProfile])!==null&&!one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$reused,$otherSlugProfile])&&
 one('SELECT id,first_name,last_name,registered,eligible FROM people WHERE id=?',[$otherSlugBooking['id']])===$otherSlugBooking,
 'Saving a new event must enroll the linked profile by ID without changing another profile with the operator email.');
$route='event';
$_SERVER['REQUEST_METHOD']='GET';
bindRoute(['event'=>'past']);
checkLifecycle((int)$_GET['e']===$reused&&$reused!==$pastId&&!one("SELECT 1 FROM event_slugs_history WHERE slug='past'"),
 'A reused URL must resolve to the new event and must not retain the old redirect.');
checkLifecycle(saveLifecycleEvent($reused,'future')==='','An existing event must be able to claim the slug of a deleted event.');
deleteEventData($reused);
checkLifecycle(!one('SELECT 1 FROM event_slugs_history WHERE event_id=?',[$reused])&&
 saveLifecycleEvent($pastId,'past')===''&&(int)one("SELECT id FROM events WHERE slug='past'")['id']===$pastId,
 'Deleting an event must free its current slug and remove its redirects so former slugs can be claimed again.');
echo "Event lifecycle integration checks passed.\n";
