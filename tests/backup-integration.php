<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','navigation','seo','appearance','pwa','public','install','migrations','backup',
 'backup-restore','admin-backup','access','manage','participants'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkBackup(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$cfg=json_decode((string)getenv('EVENTIZER_TEST_BACKUP_CONFIG'),true,flags:JSON_THROW_ON_ERROR);
$db=db($cfg);
$db->exec('SET search_path TO amv_web, pg_catalog');
$area='admin';
if(isset($argv[1])){
 $portalSchemaReady=true;
 $staff=one('SELECT id,version FROM users WHERE email=?',[$argv[2]]);
 $_SESSION=['uid'=>$staff['id'],'version'=>$staff['version']];
 if($argv[2]==='pin@example.test')$_SESSION['pin_event']=1;
 $_SERVER['REQUEST_METHOD']=($argv[4]??'')==='post'?'POST':'GET';
 $_SERVER['REQUEST_URI']=$argv[1];
 $_GET=['b'=>$argv[3],'e'=>'1'];
 [$route]=requestRoute();
 register_shutdown_function(static function(){fwrite(STDERR,(string)http_response_code());});
 management($route,$_SERVER['REQUEST_METHOD']==='POST');
 exit;
}

function backupRequest(string $path,string $user,int $id,bool $post=false): array {
 $args=[PHP_BINARY];
 $ini=php_ini_loaded_file();
 if($ini)$args=array_merge($args,['-c',$ini]);
 $process=proc_open([...$args,__FILE__,$path,$user.'@example.test',(string)$id,$post?'post':'get'],
  [1=>['pipe','w'],2=>['pipe','w']],$pipes);
 $body=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $status=stream_get_contents($pipes[2]);fclose($pipes[2]);
 checkBackup(proc_close($process)===0,'Request failed: '.$status);
 return [(int)$status,$body];
}

checkBackup(!file_exists(STATE)&&!file_exists(BACKUP_STORAGE)&&!file_exists(STORAGE.'/site-logo.image')&&
 !file_exists(STORAGE.'/mail.php'),
 'Run in a disposable checkout with empty storage.');
checkBackup(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'Use a disposable source database.');
$restoreCfg=$cfg;
$restoreCfg['name']=(string)getenv('EVENTIZER_TEST_BACKUP_RESTORE_DB');
checkBackup($restoreCfg['name']!==''&&$restoreCfg['name']!==$cfg['name'],'Specify a different disposable restore database.');
$destination=db($restoreCfg);
checkBackup(!$destination->query("SELECT 1 FROM pg_namespace WHERE nspname='amv_web'")->fetchColumn(),'Use an empty restore database.');
checkBackup(!backupDependencies()&&!backupDependencies(true),'Provide pg_dump, pg_restore, PHP zip, age recipient and identity.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
migratePortalSchema();
$admin=one("INSERT INTO users(name,email,admin) VALUES('Admin','admin@example.test',true) RETURNING id,version");
query("INSERT INTO users(name,email,admin) VALUES ('Organizer','organizer@example.test',false),
 ('Desk','desk@example.test',false),('Sponsor','sponsor@example.test',false),('PIN','pin@example.test',true)");
query("INSERT INTO events(title,slug,venue,description,start_at,end_at) VALUES ('Event','event','Venue','',now(),now()+interval '1 day')");
query("INSERT INTO event_organizers(event_id,user_id) SELECT 1,id FROM users WHERE email='organizer@example.test'");
query("INSERT INTO desks(event_id,user_id) SELECT 1,id FROM users WHERE email='desk@example.test'");
query("INSERT INTO sponsors(event_id,name) VALUES (1,'Sponsor')");
query("INSERT INTO sponsor_users(sponsor_id,user_id) SELECT 1,id FROM users WHERE email='sponsor@example.test'");
$_SESSION=['uid'=>$admin['id'],'version'=>$admin['version']];
$cfg['secret']=str_repeat('a',64);
$cfg['complete']=true;
$logo=STORAGE.'/site-logo.image';
$mail=STORAGE.'/mail.php';
$fake=STORAGE.'/fake-backup-tools';
checkBackup(!file_exists($fake),'Unexpected test tool directory.');
$path=getenv('PATH');
umask(0077);
try{
 file_put_contents($logo,'fixture image');
 setupWrite(['mode'=>'graph','fixture'=>'mail settings'],$mail);
 $id=enqueueBackup();
 checkBackup($id!==null&&enqueueBackup()===null,'Two queue requests must create only one job.');
 $view=fn()=>backupJobView(one('SELECT * FROM backup_jobs WHERE id=?',[$id]));
 checkBackup($view()['label']==='In coda'&&$view()['download']===null,'Queued job must not be downloadable.');
 query("UPDATE backup_jobs SET status='running' WHERE id=?",[$id]);
 checkBackup($view()['label']==='In preparazione'&&enqueueBackup()===null,'Running job must also block another request.');
 query("UPDATE backup_jobs SET status='queued' WHERE id=?",[$id]);
 foreach(['organizer','desk','sponsor','pin'] as $user){
  foreach([''=>false,'/stato'=>false,'/scarica'=>false,'?create'=>true] as $suffix=>$post){
   [$status,$body]=backupRequest('/amministrazione/backup'.$suffix,$user,$id,$post);
   checkBackup($status===403&&!str_contains($body,'>Backup</a>'),'Operational sessions must not see or access backup controls.');
  }
 }
 checkBackup(backupRequest('/amministrazione/backup/scarica','admin',$id)[0]===404,'Queued download must return 404.');
 checkBackup(runBackupWorker($cfg),'A worker must process a queued job.');
 $ready=$view();
 checkBackup($ready['label']==='Pronto'&&$ready['size_bytes']>0&&$ready['schema_version']===PORTAL_SCHEMA_VERSION,
  'Ready jobs expose the encrypted file size and schema version.');
 checkBackup(!file_exists(BACKUP_STORAGE.'/work-'.$id),'Successful backups must clean plaintext temporaries.');
 [$status,$body]=backupRequest('/amministrazione/backup','admin',$id);
 checkBackup(str_contains($body,'>Backup</a>')&&str_contains($body,'Scarica backup'),'Admin page must expose the ready download.');
 [$status,$body]=backupRequest('/amministrazione/backup/stato','admin',$id);
 checkBackup(json_decode($body,true,flags:JSON_THROW_ON_ERROR)===$ready,'Status endpoint must return the published job.');
 [$status,$body]=backupRequest('/amministrazione/backup/scarica','admin',$id);
 checkBackup($body===file_get_contents(backupArchivePath($id))&&str_starts_with($body,'age-encryption.org/'),
  'Download must stream the encrypted archive.');
 checkBackup(count(rows("SELECT id FROM audit WHERE action LIKE 'backup completo %'"))===2,'Queue and download must be audited.');

 backupMkdir($fake);
 putenv('PATH='.$fake.PATH_SEPARATOR.$path);
 foreach(['pg_dump','age'] as $tool){
  $failing=enqueueBackup();
  file_put_contents($fake.'/'.$tool,"#!/bin/sh\nexit 42\n");
  chmod($fake.'/'.$tool,0700);
  try{
   runBackupWorker($cfg);
   throw new RuntimeException($tool.' failure was not reported.');
  }catch(DomainException $ex){
   checkBackup(str_contains($ex->getMessage(),$tool)&&str_contains($ex->getMessage(),'42'),'Tool failure must identify the failing stage.');
  }finally{unlink($fake.'/'.$tool);}
  $job=one('SELECT * FROM backup_jobs WHERE id=?',[$failing]);
  checkBackup($job['status']==='failed'&&backupJobView($job)['download']===null&&
   !file_exists(BACKUP_STORAGE.'/work-'.$failing)&&!file_exists(backupArchivePath($failing)),
   'Failed backups must be visible and leave neither temporaries nor downloads.');
 }
 $interrupted=enqueueBackup();
 query("UPDATE backup_jobs SET status='running' WHERE id=?",[$interrupted]);
 backupMkdir(BACKUP_STORAGE.'/work-'.$interrupted);
 file_put_contents(BACKUP_STORAGE.'/work-'.$interrupted.'/database.dump','interrupted');
 checkBackup(!runBackupWorker($cfg)&&!file_exists(BACKUP_STORAGE.'/work-'.$interrupted)&&
  one('SELECT status FROM backup_jobs WHERE id=?',[$interrupted])['status']==='failed',
  'A new worker must reconcile an interrupted job and clean its files.');

 unlink($logo);
 unlink($mail);
 $db=$destination;
 $restoreCfg['site']='Restored fixture';
 $restoreCfg['secret']=str_repeat('b',64);
 restoreFullBackup(backupArchivePath($id),$restoreCfg);
 $restored=require STATE;
 $restoredMail=require $mail;
 checkBackup($restored['complete']&&$restored['name']===$restoreCfg['name']&&$restored['site']==='Restored fixture'&&
  $restored['secret']===$cfg['secret']&&file_get_contents($logo)==='fixture image',
  'Restore must keep the original secret and assets but use the destination configuration.');
 checkBackup($restoredMail===['mode'=>'off','fixture'=>'mail settings'],'Restore must retain mail settings with delivery disabled.');
 checkBackup(one('SELECT email FROM users WHERE id=?',[$admin['id']])['email']==='admin@example.test'&&
  !rows('SELECT id FROM backup_jobs'),'Restore must recover portal data without stale backup jobs.');
 foreach(new FilesystemIterator(STORAGE) as $entry)
  checkBackup(!str_starts_with($entry->getFilename(),'restore-'),'Restore must clean plaintext temporaries.');
 echo "Backup integration OK\n";
}finally{
 putenv('PATH='.$path);
 foreach([$logo,$mail,$fake,STATE,BACKUP_STORAGE] as $file)backupRemove($file);
}
