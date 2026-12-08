<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/../app/base.php';
require __DIR__.'/../app/routes.php';
require __DIR__.'/../app/navigation.php';
require __DIR__.'/../app/migrations.php';
require __DIR__.'/../app/campaign-content.php';
require __DIR__.'/../app/campaign-admin.php';

function checkCampaign(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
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

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkCampaign(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),
 'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database (with PGUSER/PGPASSWORD if needed).');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
checkCampaign(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();

$ids=[];
foreach(['draft','scheduled','running','cancelled','completed','completed','completed'] as $state){
 $ids[$state][]=(int)one("INSERT INTO mail_campaigns(audience,subject,body,state)
  VALUES('portal','Test','Message',?) RETURNING id",[$state])['id'];
}
[$single,$bulk,$withoutImage]=$ids['completed'];
$images=[];
try{
 foreach([$single,$bulk,$ids['running'][0]] as $id){
  $token=bin2hex(random_bytes(16));
  query('INSERT INTO mail_campaign_images(token,admin_id,campaign) VALUES(?,1,?)',[$token,$id]);
  $images[$id]=campaignImagePath($token);
  checkCampaign(file_put_contents($images[$id],'Test image')!==false,'Could not create the image fixture.');
  query("INSERT INTO mail_campaign_recipients(campaign,recipient,state) VALUES(?,'recipient@example.test','accepted')",[$id]);
 }

 try{
  deleteCompletedCampaigns($ids['running'][0]);
  throw new RuntimeException('A running communication was accepted for deletion.');
 }catch(DomainException){}

 deleteCompletedCampaigns($single);
 checkCampaign(!one('SELECT 1 FROM mail_campaigns WHERE id=?',[$single])&&!is_file($images[$single])&&
  !one('SELECT 1 FROM mail_campaign_recipients WHERE campaign=?',[$single])&&is_file($images[$bulk])&&
  one('SELECT 1 FROM mail_campaigns WHERE id=?',[$withoutImage])!==null,
  'Single deletion must remove only the selected completed communication and its report and image.');

 deleteCompletedCampaigns(null);
 checkCampaign(array_column(rows('SELECT state FROM mail_campaigns ORDER BY id'),'state')===['draft','scheduled','running','cancelled']&&
  !is_file($images[$bulk])&&is_file($images[$ids['running'][0]])&&
  array_map('intval',array_column(rows('SELECT campaign FROM mail_campaign_recipients'),'campaign'))===$ids['running'],
  'Bulk deletion must remove every completed communication and preserve all other states and their data.');
 checkCampaign(deleteCompletedCampaigns(null)==='Non ci sono comunicazioni concluse da eliminare.',
  'Bulk deletion must report when nothing was deleted.');
}finally{
 foreach($images as $path)if(is_file($path))unlink($path);
}

echo "Campaign administration integration checks passed.\n";
