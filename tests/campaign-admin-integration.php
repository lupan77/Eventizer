<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/../app/base.php';
require __DIR__.'/../app/routes.php';
require __DIR__.'/../app/navigation.php';
require __DIR__.'/../app/appearance.php';
require __DIR__.'/../app/public.php';
require __DIR__.'/../app/pwa.php';
require __DIR__.'/../app/seo.php';
require __DIR__.'/../app/migrations.php';
require __DIR__.'/../app/campaign-content.php';
require __DIR__.'/../app/campaign-admin.php';
require __DIR__.'/../app/campaign-queue.php';
require __DIR__.'/../app/campaign-schema.php';
require __DIR__.'/../app/mail-transport.php';
require __DIR__.'/../app/mail-queue.php';
require __DIR__.'/../app/mail-admin.php';

function checkCampaign(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$order=[];
for($i=0;$i<3;$i++)checkCampaign(mailWorkerRound(
 static function()use(&$order){$order[]='campaign';return true;},
 static function()use(&$order){$order[]='portal';return true;}
),'Both backlogged queues must make progress.');
checkCampaign($order===['campaign','portal','campaign','portal','campaign','portal']&&
 !mailWorkerRound(static fn()=>false,static fn()=>false),
 'The worker must alternate queues and stop when both are empty.');
$order=[];
foreach([false,true] as $campaignFirst){
 $available=true;
 mailWorkerRound(
  static function()use(&$order,&$available){if(!$available)return false;$order[]='campaign';$available=false;return true;},
  static function()use(&$order,&$available){if(!$available)return false;$order[]='portal';$available=false;return true;},
  $campaignFirst);
}
checkCampaign($order===['portal','campaign'],'Alternating the initial queue must prevent starvation when one send consumes the whole run.');

function renderCampaignHistory(): string {
 ob_start();
 try{campaignHistory();return ob_get_contents();}finally{ob_end_clean();}
}

$area='admin';
foreach(['admin-campaigns','admin-campaign','admin-campaign-settings','admin-mail','admin-campaign-reactivate'] as $route){
 $tabs=campaignNavigation($route);
 checkCampaign(substr_count($tabs,'<a href=')===5&&substr_count($tabs,'aria-current=page')===1&&
  str_contains($tabs,'>Servizio email</a><a href="'.h(url('admin-campaign-reactivate')).'"')&&
  str_contains($tabs,'href="'.h(url($route)).'" aria-current=page'),'Each section must show the same tabs and select only the current one.');
 $nav=portalAreaNavigation(['admin'=>true]);
 checkCampaign(str_contains($nav,'href="'.h(url('admin-campaigns')).'" aria-current=page'),
  'The administration menu must keep Communications selected across its sections.');
}
$route='admin-campaigns';

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkCampaign(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),
 'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database (with PGUSER/PGPASSWORD if needed).');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
checkCampaign(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
query('DROP TABLE mail_campaign_image_cleanup');
query('UPDATE portal_schema_version SET version=2');
checkCampaign(migratePortalSchema()&&portalSchemaVersion()===PORTAL_SCHEMA_VERSION&&!migratePortalSchema(),
 'An existing schema must be upgraded once.');
query('ALTER TABLE mail_campaign_settings DROP COLUMN unsubscribe_link');
query("INSERT INTO mail_campaign_settings(origin,per_minute,per_day) VALUES('https://portal.example.test/events',15,3000)");
query('UPDATE portal_schema_version SET version=7');
checkCampaign(migratePortalSchema()&&campaignSettings()===['origin'=>'https://portal.example.test/events',
 'per_minute'=>15,'per_day'=>3000,'unsubscribe_link'=>false],
 'Upgrading must preserve the public URL and quotas while disabling the unsubscribe link by default.');
query('DROP TABLE campaign_reactivation');
query('UPDATE portal_schema_version SET version=24');
checkCampaign(migratePortalSchema()&&campaignReactivationStatus()===null&&!migratePortalSchema(),
 'Upgrading from version 24 must provision an empty reactivation queue exactly once.');

$cfg=['secret'=>bin2hex(random_bytes(32))];
$admin=['id'=>1,'email'=>'admin@example.test'];
$settings=['mode'=>'graph','graph'=>['mailbox'=>'sender@example.test']];
$token=bin2hex(random_bytes(16));
$image=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR4nGMAAQAABQABDQottAAAAABJRU5ErkJggg==',true);
$message='<p><strong>Current message</strong></p><img data-mail-image="'.$token.'" alt="Preview">';
query('INSERT INTO mail_campaign_images(token,admin_id) VALUES(?,?)',[$token,$admin['id']]);
try{
 checkCampaign(file_put_contents(campaignImagePath($token),$image)!==false,'Could not create the preview image fixture.');
 foreach([
  [['mode'=>'off'],$admin,'Subject',$message,'Attiva prima Exchange Online.'],
  [$settings,$admin,'Subject','<p><br></p>','Inserisci il contenuto della comunicazione.'],
  [$settings,['id'=>2,'email'=>$admin['email']],'Subject',$message,'Un’immagine caricata non è disponibile.'],
 ] as [$mode,$sender,$subject,$body,$expected]){
  try{
   queueCampaignTest($mode,0,$sender,$subject,$body);
   throw new RuntimeException('An invalid preview was queued.');
  }catch(DomainException $error){
   checkCampaign($error->getMessage()===$expected,'The preview must report the validation failure.');
  }
 }
 checkCampaign(!one('SELECT 1 FROM mail_outbox'),'Invalid previews must not queue any mail.');
 $outbox=queueCampaignTest($settings,0,$admin,'Subject',$message);
 $deliveries=[];
 $result=processOneMail($settings,$outbox,static function(...$delivery)use(&$deliveries){$deliveries[]=$delivery;});
 checkCampaign($result['state']==='accepted'&&count($deliveries)===1,'The preview must deliver exactly one message.');
 [$to,$subject,$body,$html,$attachments,$testUnsubscribe]=$deliveries[0];
 checkCampaign($to===$admin['email']&&$subject==='[TEST] Subject'&&$html&&
  str_contains($body,'<strong>Current message</strong>')&&str_contains($body,'src="cid:'.$token.'"')&&
  $attachments[$token]['data']===$image&&!str_contains($body,'annulla-avvisi'),
  'The administrator must receive the current formatted content and image, without an unsubscribe link.');
 checkCampaign(str_starts_with($testUnsubscribe,'https://portal.example.test/events/accedi/annulla-avvisi/one-click?t='),
  'The probe must carry a one-click URL under the configured portal path.');
 query('INSERT INTO portal_accounts(email) VALUES(?)',[$admin['email']]);
 $account=one('SELECT * FROM portal_accounts WHERE email=?',[$admin['email']]);
 parse_str(parse_url($testUnsubscribe,PHP_URL_QUERY),$params);
 consumeCampaignOneClick($params['t']);
 checkCampaign($account===one('SELECT * FROM portal_accounts WHERE email=?',[$admin['email']]),
  'A probe must not affect a real subscriber who has the same email as the administrator.');
 query('DELETE FROM portal_accounts WHERE email=?',[$admin['email']]);
 checkCampaign(!one('SELECT 1 FROM mail_campaigns')&&!one('SELECT 1 FROM mail_campaign_recipients')&&
  one('SELECT campaign FROM mail_campaign_images WHERE token=?',[$token])['campaign']===null,
  'Testing in the new composer must not create a campaign, select recipients or attach images to a draft.');
}finally{
 $path=campaignImagePath($token);
 if(is_file($path))unlink($path);
 query('DELETE FROM mail_campaign_images WHERE token=?',[$token]);
}

$probeRecipient='mail-probe@example.test';
query('INSERT INTO portal_accounts(email) VALUES(?)',[$probeRecipient]);
$probeAccount=one('SELECT * FROM portal_accounts WHERE email=?',[$probeRecipient]);
foreach(['campaign'=>'Campagna','event'=>'Evento'] as $type=>$label){
 $outbox=queueMailServiceTest($settings,$probeRecipient,$type);
 $deliveries=[];
 $result=processOneMail($settings,$outbox,static function(...$delivery)use(&$deliveries){$deliveries[]=$delivery;});
 checkCampaign($result['state']==='accepted'&&count($deliveries)===1&&$deliveries[0][0]===$probeRecipient&&
  str_starts_with($deliveries[0][1],'[TEST] '.$label.' - '),
  'The service test must send only one message of the selected type to the chosen recipient.');
 if($type==='campaign'){
  checkCampaign($deliveries[0][3]&&isset($deliveries[0][5]),'The campaign test must carry an HTML one-click probe.');
  parse_str(parse_url($deliveries[0][5],PHP_URL_QUERY),$params);
  consumeCampaignOneClick($params['t']);
  checkCampaign($probeAccount===one('SELECT * FROM portal_accounts WHERE email=?',[$probeRecipient]),
   'The service campaign test must not change or delete any preferences when the link is used.');
 }else{
  checkCampaign(!$deliveries[0][3]&&count($deliveries[0])===5,'The event test must use the plain JSON path without a one-click URL.');
 }
}
query('DELETE FROM portal_accounts WHERE email=?',[$probeRecipient]);

$event=one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
 VALUES('Conference','conference','Venue','',now(),now()+interval '1 day') RETURNING id");
[$savedHtml]=campaignMessage('Subject',$message);
$draft=one("INSERT INTO mail_campaigns(audience,event_id,subject,body) VALUES('event',?,'Subject',?) RETURNING *",
 [$event['id'],$savedHtml]);
$input=['audience'=>'event','event_id'=>(string)$event['id'],'subject'=>'Subject','body'=>campaignContent($savedHtml,false)[0]];
checkCampaign(campaignDraftMatches($draft,$input),'Browser preview HTML with image URLs must still match the saved draft.');
$person=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,eligible)
 VALUES(?,'Test','Recipient','recipient@example.test',?,true,true) RETURNING id",[$event['id'],bin2hex(random_bytes(16))]);
$graph=['mode'=>'graph','graph'=>['mailbox'=>'sender@example.test']];
checkCampaign(campaignAddresses(['audience'=>'event','event_id'=>$event['id']])===['recipient@example.test']&&
 campaignSendSummary($draft,$input,$graph)===['count'=>1,'sender'=>'sender@example.test'],
 'The live count and the review must use the same eligible audience and report the configured sender.');
$eventSend=one("INSERT INTO mail_campaigns(audience,event_id,subject,body,state,transport,send_at)
 VALUES('event',?,'Update','<p>Event update</p>','scheduled','graph',clock_timestamp()) RETURNING id",[$event['id']]);
$deliveries=[];
checkCampaign(processCampaignMail($graph,static function(...$delivery)use(&$deliveries){$deliveries[]=$delivery;})==='accepted'&&
 count($deliveries[0])===4,'Event campaigns must not pass a one-click URL to Graph.');
query('DELETE FROM mail_campaigns WHERE id=?',[$eventSend['id']]);
query('UPDATE people SET eligible=false WHERE id=?',[$person['id']]);
try{
 campaignSendSummary($draft,$input,$graph);
 throw new RuntimeException('A review was accepted with no eligible recipients.');
}catch(DomainException $error){
 checkCampaign(str_contains($error->getMessage(),'Non ci sono ancora destinatari validi'),'A review must check the current audience again.');
}
foreach([
 ['body'=>'<p>New text tested but not saved</p>'],
 ['subject'=>'New subject'],
 ['audience'=>'portal'],
 ['event_id'=>(string)($event['id']+1)],
] as $change){
 foreach(['now','later'] as $when){
  $_POST=$change+$input+['when'=>$when,'send_at'=>(new DateTimeImmutable('+1 day'))->format('Y-m-d\TH:i')];
  try{
   scheduleCampaign((int)$draft['id']);
   throw new RuntimeException('An unsaved draft was scheduled.');
  }catch(DomainException $error){
   checkCampaign(str_contains($error->getMessage(),'Salva le modifiche prima di inviare.'),
    'Both sending actions must reject editor changes not saved to the draft.');
  }
 }
}
$_POST=[];
checkCampaign(one('SELECT state,body FROM mail_campaigns WHERE id=?',[$draft['id']])===['state'=>'draft','body'=>$savedHtml],
 'Rejecting unsaved changes must not send or change the draft.');
query('DELETE FROM mail_campaigns WHERE id=?',[$draft['id']]);

query("INSERT INTO portal_accounts(email) VALUES('subscriber@example.test')");
query("INSERT INTO portal_accounts(email,announcements,preference_at)
 VALUES('opted-out@example.test',false,clock_timestamp())");
foreach([false,true,false] as $enabled){
 query('UPDATE mail_campaign_settings SET unsubscribe_link=?',[(int)$enabled]);
 $body='<p>Community update</p>';
 $campaign=one("INSERT INTO mail_campaigns(audience,subject,body,state,transport,send_at)
  VALUES('portal','Update',?,'scheduled','graph',clock_timestamp()) RETURNING id",[$body]);
 $deliveries=[];
 $result=processCampaignMail($settings,static function(...$delivery)use(&$deliveries){$deliveries[]=$delivery;});
 checkCampaign($result==='accepted'&&count($deliveries)===1&&$deliveries[0][0]==='subscriber@example.test',
  'Portal campaigns must deliver to the default subscriber but not to an account that opted out.');
 $html=$deliveries[0][2];
 $link='https://portal.example.test/events/accedi/annulla-avvisi?t='.rawurlencode(campaignUnsubscribeToken('subscriber@example.test'));
 checkCampaign($enabled?(str_starts_with($html,$body)&&str_contains($html,'href="'.h($link).'"')):$html===$body,
  'A portal campaign must include the unsubscribe link only when the option is enabled.');
 checkCampaign(str_starts_with($deliveries[0][4],'https://portal.example.test/events/accedi/annulla-avvisi/one-click?t='),
  'General campaigns must pass a one-click URL to Graph regardless of the footer setting.');
 query('DELETE FROM mail_campaigns WHERE id=?',[$campaign['id']]);
}
parse_str(parse_url($deliveries[0][4],PHP_URL_QUERY),$params);
try{
 consumeCampaignOneClick(($params['t'][0]==='a'?'b':'a').substr($params['t'],1));
 throw new RuntimeException('An altered one-click token was accepted.');
}catch(DomainException){}
checkCampaign(flag(one("SELECT announcements FROM portal_accounts WHERE email='subscriber@example.test'")['announcements']),
 'A tampered token must not disable notices.');
$db->beginTransaction();
try{
 consumeCampaignOneClick($params['t']);
 $preference=one("SELECT announcements,preference_at FROM portal_accounts WHERE email='subscriber@example.test'");
 consumeCampaignOneClick($params['t']);
 checkCampaign(!flag($preference['announcements'])&&$preference['preference_at']!==null&&
  $preference===one("SELECT announcements,preference_at FROM portal_accounts WHERE email='subscriber@example.test'"),
  'A valid campaign token must disable notices, and replay must preserve the timestamp.');
}finally{$db->rollBack();}

query("INSERT INTO portal_accounts(email,announcements,preference_at) VALUES
 ('no-preference@example.test',false,NULL),('post-request-opt-out@example.test',true,NULL)");
query("INSERT INTO portal_accounts(email,announcements,preference_at)
 SELECT 'bulk-opt-out-'||n||'@example.test',false,clock_timestamp() FROM generate_series(1,1001) n");
$optedOut=static fn()=>array_column(rows('SELECT email FROM portal_accounts WHERE NOT announcements ORDER BY email'),'email');
$mailCount=one('SELECT count(*) FROM mail_outbox');
$before=$optedOut();
ob_start();
try{campaignReactivatePage('admin-campaign-reactivate',false);$confirmation=ob_get_contents();}
finally{ob_end_clean();}
checkCampaign(str_contains($confirmation,'Conferma riattivazione')&&$optedOut()===$before,
 'Opening the confirmation page must not reactivate notifications.');
try{
 queueCampaignReactivation(false);
 throw new RuntimeException('Reactivation accepted without confirmation.');
}catch(DomainException){}
checkCampaign($optedOut()===$before&&campaignReactivationStatus()===null,
 'Missing confirmation must leave the job and preferences untouched.');
checkCampaign(queueCampaignReactivation(true)&&!queueCampaignReactivation(true)&&$optedOut()===$before,
 'Confirmation must queue one job without updating any accounts in the request.');
query("UPDATE portal_accounts SET announcements=false,preference_at=clock_timestamp() WHERE email='post-request-opt-out@example.test'");
query("INSERT INTO portal_accounts(email,announcements,preference_at)
 VALUES('new-account@example.test',false,statement_timestamp()-interval '1 day')");

$competing=new PDO($dsn);
$competing->beginTransaction();
try{
 $competing->query("SELECT id FROM amv_web.portal_accounts WHERE email='opted-out@example.test' FOR UPDATE");
 try{
  processCampaignReactivationBatch();
  throw new RuntimeException('A locked batch did not defer.');
 }catch(PDOException $failure){
  checkCampaign($failure->getCode()==='55P03','A conflicting account write must hit the short lock timeout.');
 }
 checkCampaign((int)campaignReactivationStatus()['last_account_id']===0&&count($optedOut())===count($before)+2,
  'A timed-out batch must not advance its cursor or commit partial changes.');
}finally{$competing->rollBack();}

checkCampaign(processCampaignReactivationBatch(),'The first lot of a large request must leave work for another batch.');
$progress=campaignReactivationStatus();
checkCampaign((int)$progress['last_account_id']>0&&(int)$progress['reactivated']>0&&(int)$progress['reactivated']<=500&&
 $progress['finished_at']===null,'A batch must commit bounded, visible progress.');
checkCampaign(processCampaignReactivationBatch()&&!processCampaignReactivationBatch()&&!processCampaignReactivationBatch(),
 'The worker must resume the job across batches and stop when it finishes.');
$finished=campaignReactivationStatus();
checkCampaign($finished['finished_at']!==null&&(int)$finished['reactivated']===1002&&
 $optedOut()===['new-account@example.test','no-preference@example.test','post-request-opt-out@example.test']&&
 one('SELECT count(*) FROM mail_outbox')===$mailCount&&
 one("SELECT 1 FROM audit WHERE action='riattivazione notifiche eventi: 1002 account'")!==null,
 'The worker must preserve recent opt-outs and new accounts, audit completion, and queue no email.');

$ids=[];
foreach(['draft','scheduled','running','cancelled','completed','completed','completed'] as $state){
 $ids[$state][]=(int)one("INSERT INTO mail_campaigns(audience,subject,body,state)
  VALUES('portal','Test','Message',?) RETURNING id",[$state])['id'];
}
[$single,$bulk,$withoutImage]=$ids['completed'];
$images=[];
$failedPath=null;
try{
 foreach([$single,$bulk,$ids['running'][0]] as $id){
  $token=bin2hex(random_bytes(16));
  query('INSERT INTO mail_campaign_images(token,admin_id,campaign) VALUES(?,1,?)',[$token,$id]);
  $images[$id]=campaignImagePath($token);
  checkCampaign(file_put_contents($images[$id],'Test image')!==false,'Could not create the image fixture.');
  query("INSERT INTO mail_campaign_recipients(campaign,recipient,state) VALUES(?,'recipient@example.test','accepted')",[$id]);
 }
 $failedToken=bin2hex(random_bytes(16));
 $failedPath=campaignImagePath($failedToken);
 checkCampaign(mkdir($failedPath),'Could not create a path that unlink cannot remove.');
 query('INSERT INTO mail_campaign_images(token,admin_id,campaign) VALUES(?,1,?)',[$failedToken,$bulk]);
 $missingToken=bin2hex(random_bytes(16));
 query('INSERT INTO mail_campaign_images(token,admin_id,campaign) VALUES(?,1,?)',[$missingToken,$bulk]);

 $html=renderCampaignHistory();
 $manage=strpos($html,'<h2>Gestisci storico</h2>');
 checkCampaign($manage!==false&&$manage>strrpos($html,'</article>')&&
  str_contains(substr($html,$manage),'3 comunicazioni e 3 report'),
  'Bulk deletion must follow the list and count completed communications and their reports, even without recipient rows.');

 try{
  deleteCompletedCampaigns($ids['running'][0]);
  throw new RuntimeException('A running communication was accepted for deletion.');
 }catch(DomainException){}

 deleteCompletedCampaigns($single);
 checkCampaign(!one('SELECT 1 FROM mail_campaigns WHERE id=?',[$single])&&!is_file($images[$single])&&
  !one('SELECT 1 FROM mail_campaign_recipients WHERE campaign=?',[$single])&&is_file($images[$bulk])&&
  one('SELECT 1 FROM mail_campaigns WHERE id=?',[$withoutImage])!==null,
  'Single deletion must remove only the selected completed communication and its report and image.');

 try{
  deleteCompletedCampaigns(null,3);
  throw new RuntimeException('Bulk deletion accepted an outdated confirmation count.');
 }catch(DomainException){}
 checkCampaign(is_file($images[$bulk])&&!one('SELECT 1 FROM mail_campaign_image_cleanup'),
  'Rejecting a stale confirmation must leave the files untouched and roll back the cleanup queue.');

 $notice=deleteCompletedCampaigns(null,2);
 checkCampaign(array_column(rows('SELECT state FROM mail_campaigns ORDER BY id'),'state')===['draft','scheduled','running','cancelled']&&
  !is_file($images[$bulk])&&is_file($images[$ids['running'][0]])&&
  array_map('intval',array_column(rows('SELECT campaign FROM mail_campaign_recipients'),'campaign'))===$ids['running'],
  'Bulk deletion must remove every completed communication and preserve all other states and their data.');
 checkCampaign(str_contains($notice,'Gestisci storico')&&is_dir($failedPath)&&
  array_column(rows('SELECT token FROM mail_campaign_image_cleanup'),'token')===[$failedToken]&&
  !one('SELECT 1 FROM mail_campaign_images WHERE token=?',[$failedToken]),
  'Only the failed image must remain queued, independently of the deleted campaign.');
 checkCampaign(deleteCompletedCampaigns(null)==='Non ci sono comunicazioni concluse da eliminare.',
  'Bulk deletion must report when nothing was deleted.');
 query('DELETE FROM mail_campaigns');
 $html=renderCampaignHistory();
 checkCampaign(str_contains($html,'Non ci sono ancora comunicazioni')&&str_contains($html,'Riprova la pulizia delle immagini')&&
  !str_contains($html,'delete-all-completed'),'Retry must be available even with an empty history.');
 checkCampaign(rmdir($failedPath)&&file_put_contents($failedPath,'Test image')!==false,'Could not restore the file for retry.');
 checkCampaign(cleanupCampaignImages()&&!file_exists($failedPath)&&!one('SELECT 1 FROM mail_campaign_image_cleanup')&&
  !str_contains(renderCampaignHistory(),'Gestisci storico'),'A successful retry must clear the file, the queue and the empty management section.');
}finally{
 foreach($images as $path)if(is_file($path))unlink($path);
 if($failedPath!==null){
  if(is_dir($failedPath))rmdir($failedPath);
  elseif(is_file($failedPath))unlink($failedPath);
 }
}

echo "Campaign administration integration checks passed.\n";
