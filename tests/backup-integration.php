<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','navigation','seo','appearance','pwa','public','install','migrations','backup',
 'backup-restore','admin-backup','admin-mfa','access','manage','participants'] as $file)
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
 $_SESSION=['uid'=>$staff['id'],'version'=>$staff['version'],'admin_mfa_verified'=>true];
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

function expectBackupFailure(callable $action,string $message): void {
 try{$action();}
 catch(DomainException $ex){
  checkBackup(str_contains($ex->getMessage(),$message),'Unexpected failure: '.$ex->getMessage());
  return;
 }
 throw new RuntimeException('Expected failure: '.$message);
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
$_SESSION=['uid'=>$admin['id'],'version'=>$admin['version'],'admin_mfa_verified'=>true];
$cfg['secret']=str_repeat('a',64);
$cfg['complete']=true;
$adminSecret=random_bytes(20);
checkBackup(count(verifyAdminMfa((int)$admin['id'],(int)$admin['version'],
 adminMfaTotp($adminSecret,intdiv(time(),30)),$adminSecret,'')??[])===8,'Cannot enroll the backup administrator.');
$logo=STORAGE.'/site-logo.image';
$banner=STORAGE.'/home-banner-1.image';
$compact=$banner.'.compact';
$mail=STORAGE.'/mail.php';
$fake=STORAGE.'/fake-backup-tools';
checkBackup(!file_exists($fake),'Unexpected test tool directory.');
$path=getenv('PATH');
$revision=getenv('EVENTIZER_REVISION',true);
umask(0077);
try{
 putenv('EVENTIZER_REVISION=integration-test');
 file_put_contents($logo,'fixture image');
 file_put_contents($banner,'fixture banner');
 file_put_contents($compact,'compact banner');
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
 checkBackup(str_contains($body,' MB')&&str_contains($body,'rimangono sul server dopo il download'),
  'The admin page must show a human-readable size and retention notice.');
 [$status,$body]=backupRequest('/amministrazione/backup/stato','admin',$id);
 checkBackup(json_decode($body,true,flags:JSON_THROW_ON_ERROR)===$ready,'Status endpoint must return the published job.');
 [$status,$body]=backupRequest('/amministrazione/backup/scarica','admin',$id);
 checkBackup($body===file_get_contents(backupArchivePath($id))&&str_starts_with($body,'age-encryption.org/'),
  'Download must stream the encrypted archive.');
 checkBackup(count(rows("SELECT id FROM audit WHERE action LIKE 'backup completo %'"))===2,'Queue and download must be audited.');

 query("INSERT INTO backup_jobs(schema_version,status) SELECT ?,'failed' FROM generate_series(1,50)",[PORTAL_SCHEMA_VERSION]);
 $unlisted=backupArchivePath(10000000);
 $link=backupArchivePath(10000001);
 file_put_contents($unlisted,str_repeat('x',1_250_000));
 symlink($unlisted,$link);
 file_put_contents(BACKUP_STORAGE.'/temporary.zip.age',str_repeat('x',1_250_000));
 [$status,$body]=backupRequest('/amministrazione/backup','admin',$id);
 $usageLabel='Spazio occupato dagli archivi sul server: <strong>';
 checkBackup(!str_contains($body,'<h3>Backup #'.$id.' ·')&&
  str_contains($body,$usageLabel.h(backupDisplaySize($ready['size_bytes']+1_250_000)).'</strong>'),
  'Usage must count archives outside the last 50 jobs and without a job, but not links or unrelated files.');
 unlink($unlisted);
 [$status,$body]=backupRequest('/amministrazione/backup','admin',$id);
 checkBackup(str_contains($body,$usageLabel.h(backupDisplaySize($ready['size_bytes'])).'</strong>'),
  'Usage must reflect manual removal, not the job history.');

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
 $timedOut=enqueueBackup();
 file_put_contents($fake.'/pg_dump',"#!/bin/sh\ntrap '' TERM\nexec sleep 60\n");
 chmod($fake.'/pg_dump',0700);
 $started=hrtime(true);
 try{expectBackupFailure(fn()=>runBackupWorker($cfg,1),'pg_dump ha superato il limite');}
 finally{unlink($fake.'/pg_dump');}
 checkBackup(hrtime(true)-$started<5_000_000_000&&
  one('SELECT status FROM backup_jobs WHERE id=?',[$timedOut])['status']==='failed'&&
  !file_exists(BACKUP_STORAGE.'/work-'.$timedOut),
  'A tool ignoring TERM must still time out, fail its job and clean its work directory.');
 checkBackup(flag(db($cfg)->query('SELECT pg_try_advisory_xact_lock(68170438)')->fetchColumn()),
  'The timed-out worker must release its lock for another connection.');
 $interrupted=enqueueBackup();
 query("UPDATE backup_jobs SET status='running' WHERE id=?",[$interrupted]);
 backupMkdir(BACKUP_STORAGE.'/work-'.$interrupted);
 file_put_contents(BACKUP_STORAGE.'/work-'.$interrupted.'/database.dump','interrupted');
 checkBackup(!runBackupWorker($cfg)&&!file_exists(BACKUP_STORAGE.'/work-'.$interrupted)&&
  one('SELECT status FROM backup_jobs WHERE id=?',[$interrupted])['status']==='failed',
  'A new worker must reconcile an interrupted job and clean its files.');

 query('UPDATE users SET active=false WHERE admin');
 $noAdmin=enqueueBackup();
 checkBackup(runBackupWorker($cfg),'The fixture without an active administrator must be available for restore testing.');
 query('UPDATE users SET active=true WHERE admin');
 $packed=$fake.'/inspect.zip';
 $badArchive=$fake.'/corrupted.zip.age';
 backupProcess('age',['--decrypt','--identity',(string)getenv('EVENTIZER_BACKUP_IDENTITY',true),
  '--output',$packed,backupArchivePath($id)]);
 $zip=new ZipArchive();
 checkBackup($zip->open($packed)===true,'The decrypted archive must be readable.');
 $manifest=json_decode($zip->getFromName('manifest.json'),true,flags:JSON_THROW_ON_ERROR);
 checkBackup($manifest['revision']==='integration-test'&&count($manifest['sha256'])===$zip->numFiles-1&&
  $zip->getFromName('storage/home-banner-1.image.compact')==='compact banner','Manifest or compact banner missing.');
 foreach($manifest['sha256'] as $entry=>$hash)
  checkBackup(hash('sha256',$zip->getFromName($entry))===$hash,'Unexpected checksum for '.$entry);
 checkBackup($zip->addFromString('storage/home-banner-1.image.compact','modified')&&$zip->close(),
  'Unable to tamper with a test payload.');
 backupProcess('age',['--encrypt','--recipient',(string)getenv('EVENTIZER_BACKUP_RECIPIENT',true),
  '--output',$badArchive,$packed]);
 unlink($logo);
 unlink($banner);
 unlink($compact);
 unlink($mail);
 $db=$destination;
 $restoreCfg['site']='Restored fixture';
 $restoreCfg['secret']=str_repeat('b',64);
 expectBackupFailure(fn()=>restoreFullBackup($badArchive,$restoreCfg),'Checksum SHA-256 non valido');
 expectBackupFailure(fn()=>restoreFullBackup(backupArchivePath($noAdmin),$restoreCfg),'amministratore attivo');
 checkBackup(restoreBackupSchema()===null&&!file_exists($logo)&&!file_exists(STATE),
  'An invalid archive must leave no imported schema, published assets or configuration.');
 mkdir(STATE,0700);
 try{
  expectBackupFailure(fn()=>@restoreFullBackup(backupArchivePath($id),$restoreCfg),'Database importato, installazione incompleta');
  checkBackup(restoreBackupSchema()!==null&&is_file(RESTORE_INTENT)&&is_file($compact),
   'The imported schema and published files must be recoverable after a configuration write failure.');
 }finally{rmdir(STATE);}
 expectBackupFailure(fn()=>restoreFullBackup(backupArchivePath($noAdmin),$restoreCfg),'Carica lo stesso archivio');
 file_put_contents($fake.'/pg_restore',"#!/bin/sh\nexit 42\n");
 chmod($fake.'/pg_restore',0700);
 restoreFullBackup(backupArchivePath($id),$restoreCfg);
 $restored=require STATE;
 $restoredMail=require $mail;
 $state=adminMfaState((int)$admin['id']);
 checkBackup($state&&openAdminMfaSecret((int)$admin['id'],$state['secret'])===$adminSecret,
  'Restore must preserve the encrypted authenticator secret.');
 checkBackup($restored['complete']&&$restored['name']===$restoreCfg['name']&&$restored['site']==='Restored fixture'&&
  $restored['secret']===$cfg['secret']&&file_get_contents($logo)==='fixture image'&&
  file_get_contents($compact)==='compact banner'&&!is_file(RESTORE_INTENT),
  'Restore must keep the original secret and assets but use the destination configuration.');
 checkBackup($restoredMail===['mode'=>'off','fixture'=>'mail settings'],'Restore must retain mail settings with delivery disabled.');
 checkBackup(one('SELECT email FROM users WHERE id=?',[$admin['id']])['email']==='admin@example.test'&&
  !rows('SELECT id FROM backup_jobs'),'Restore must recover portal data without stale backup jobs.');
 foreach(new FilesystemIterator(STORAGE) as $entry)
  checkBackup(!str_starts_with($entry->getFilename(),'restore-'),'Restore must clean plaintext temporaries.');
 echo "Backup integration OK\n";
}finally{
 putenv('PATH='.$path);
 foreach([$logo,$banner,$compact,$mail,$fake,STATE,RESTORE_INTENT,BACKUP_STORAGE] as $file)backupRemove($file);
}
