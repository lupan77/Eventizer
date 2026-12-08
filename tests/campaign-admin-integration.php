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

function checkCampaign(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

function renderCampaignHistory(): string {
 ob_start();
 try{campaignHistory();return ob_get_contents();}finally{ob_end_clean();}
}

$area='admin';
foreach(['admin-campaigns','admin-campaign','admin-campaign-settings','admin-mail'] as $route){
 $tabs=campaignNavigation($route);
 checkCampaign(substr_count($tabs,'<a href=')===4&&substr_count($tabs,'aria-current=page')===1&&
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
