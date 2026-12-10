<?php
declare(strict_types=1);
defined('AMV') || exit;

const BACKUP_STORAGE=STORAGE.'/backups';
const BACKUP_FORMAT=2;
const BACKUP_PHASE_TIMEOUT=900;
const RESTORE_PHASE_TIMEOUT=300;
const BACKUP_MANIFEST_LIMIT=16*1024*1024;
const BACKUP_SETTINGS=['appearance.php','app-icon.php','mail.php','mail-certificate.php','wallet.php'];

function backupExecutable(string $name): ?string {
 foreach(explode(PATH_SEPARATOR,(string)getenv('PATH',true)) as $dir){
  if(!str_starts_with($dir,'/'))continue;
  $path=$dir.'/'.$name;
  if(is_file($path)&&is_executable($path))return $path;
 }
 return null;
}

function backupDependencies(bool $restore=false): array {
 $missing=[];
 foreach($restore?['pg_restore','psql','age']:['pg_dump','age'] as $name){
  if(backupExecutable($name)===null)$missing[]=$name.' non disponibile nel PATH di PHP.';
 }
 if(!class_exists(ZipArchive::class))$missing[]='Estensione PHP zip mancante.';
 if(!function_exists('proc_open'))$missing[]='Abilita proc_open in PHP.';
 if(!is_writable(STORAGE)||(!$restore&&(is_link(BACKUP_STORAGE)||(file_exists(BACKUP_STORAGE)&&
  (!is_dir(BACKUP_STORAGE)||!is_writable(BACKUP_STORAGE))))))$missing[]='La cartella di storage del backup non è scrivibile.';
 if($restore){
  $key=getenv('EVENTIZER_BACKUP_IDENTITY',true);
  if(!is_string($key)||!str_starts_with($key,'/')||!is_file($key)||!is_readable($key))
   $missing[]='Configura EVENTIZER_BACKUP_IDENTITY con il percorso assoluto della chiave privata age, leggibile da PHP.';
 }elseif(!preg_match('/\Aage1[023456789acdefghjklmnpqrstuvwxyz]{58}\z/',(string)getenv('EVENTIZER_BACKUP_RECIPIENT',true))){
  $missing[]='Configura EVENTIZER_BACKUP_RECIPIENT con una chiave pubblica age (age1…).';
 }
 return $missing;
}

function backupProcess(string $name,array $args,?array $env=null,int $timeout=BACKUP_PHASE_TIMEOUT): void {
 $path=backupExecutable($name);
 if($path===null)throw new DomainException($name.' non disponibile.');
 $process=proc_open([$path,...$args],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],
  2=>['file','/dev/null','w']],$pipes,null,$env===null?null:$env+['PATH'=>(string)getenv('PATH',true)]);
 // Tool diagnostics may contain sensitive connection or database details.
 if(!is_resource($process))throw new DomainException('Impossibile avviare '.$name.'.');
 $deadline=hrtime(true)+$timeout*1_000_000_000;
 try{
  while(($status=proc_get_status($process))['running']){
   if(hrtime(true)>=$deadline){
    proc_terminate($process);
    $grace=hrtime(true)+1_000_000_000;
    do{
     usleep(50_000);
     $status=proc_get_status($process);
    }while($status['running']&&hrtime(true)<$grace);
    if($status['running'])proc_terminate($process,9);
    throw new DomainException($name.' ha superato il limite di '.$timeout.' secondi. Controlla il carico del server e riprova.');
   }
   usleep(50_000);
  }
 }finally{proc_close($process);}
 if($status['exitcode']!==0)
  throw new DomainException($name.' non riuscito (codice '.$status['exitcode'].'). Controlla configurazione, compatibilità e spazio disponibile.');
}

function backupPgEnvironment(array $config): array {
 $env=['PGHOST'=>$config['host'],'PGPORT'=>$config['port'],'PGDATABASE'=>$config['name'],
  'PGUSER'=>$config['user'],'PGPASSWORD'=>$config['password'],'PGSSLMODE'=>$config['tls'],'PGCONNECT_TIMEOUT'=>'6'];
 if(!empty($config['ca']))$env['PGSSLROOTCERT']=$config['ca'];
 return $env;
}

function backupAsset(string $name): bool {
 return preg_match('/\A(?:(?:site-logo|home-social|cover-[1-9][0-9]*|campaign-[a-f0-9]{32})\.image|home-banner-[1-5]\.image(?:\.compact)?)\z/',$name)===1;
}

function backupChecksum(string $path): string {
 $hash=hash_file('sha256',$path);
 if($hash===false)throw new DomainException('Impossibile calcolare il checksum di '.basename($path).'.');
 return $hash;
}

function backupRemove(string $path): void {
 if(is_dir($path)&&!is_link($path)){
  foreach(new FilesystemIterator($path) as $entry)backupRemove($entry->getPathname());
  if(!rmdir($path))throw new RuntimeException('Impossibile pulire la directory temporanea del backup.');
 }elseif((is_file($path)||is_link($path))&&!unlink($path)){
  throw new RuntimeException('Impossibile pulire un file del backup.');
 }
}

function backupMkdir(string $dir): void {
 if(!mkdir($dir,0700))throw new DomainException('Impossibile creare la directory riservata del backup.');
}

function backupArchivePath(int $id): string {return BACKUP_STORAGE.'/eventizer-'.$id.'.zip.age';}

function buildBackupArchive(string $work,string $target,array $cfg,int $version,int $timeout=BACKUP_PHASE_TIMEOUT): int {
 $dump=$work.'/database.dump';
 $packed=$work.'/backup.zip';
 backupProcess('pg_dump',['--no-password','--format=custom','--schema=amv_web',
  '--exclude-table-data=amv_web.backup_jobs','--exclude-table-data=amv_web.operator_tokens',
  '--lock-wait-timeout=10s','--file='.$dump],backupPgEnvironment($cfg),$timeout);
 if(!is_file($dump)||filesize($dump)===0)throw new DomainException('pg_dump non ha prodotto un archivio valido.');
 $settings=['config.php'=>$cfg];
 foreach(BACKUP_SETTINGS as $name){
  $file=STORAGE.'/'.$name;
  if($name==='wallet.php'&&!is_file($file))$file=STORAGE.'/wallet-restore.php';
  if(!is_file($file))continue;
  $data=require $file;
  if(!is_array($data))throw new DomainException('Impostazioni non valide in '.$name.'.');
  $settings[$name]=$data;
 }
 $zip=new ZipArchive();
 if($zip->open($packed,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new DomainException('Impossibile creare il pacchetto ZIP.');
 try{
  $json=json_encode($settings,JSON_THROW_ON_ERROR);
  $checksums=['settings.json'=>hash('sha256',$json),'database.dump'=>backupChecksum($dump)];
  if(!$zip->addFromString('settings.json',$json)||
   !$zip->addFile($dump,'database.dump')||!$zip->setCompressionName('database.dump',ZipArchive::CM_STORE))
   throw new DomainException('Impossibile aggiungere dati al pacchetto ZIP.');
  foreach(new FilesystemIterator(STORAGE) as $file){
   $name=$file->getFilename();
   if(!backupAsset($name))continue;
   $snapshot=$work.'/'.$name;
   if($file->isLink()||!$file->isFile()||!copy($file->getPathname(),$snapshot)||!$zip->addFile($snapshot,'storage/'.$name))
    throw new DomainException('Impossibile includere un asset del portale.');
   $checksums['storage/'.$name]=backupChecksum($snapshot);
  }
  $manifest=['format'=>BACKUP_FORMAT,'schema'=>$version,'created_at'=>date(DATE_ATOM),'sha256'=>$checksums];
  $revision=getenv('EVENTIZER_REVISION',true)?:'$Format:%H$';
  if(preg_match('/\A[a-zA-Z0-9._+-]{1,128}\z/',$revision))$manifest['revision']=$revision;
  $json=json_encode($manifest,JSON_THROW_ON_ERROR);
  if(strlen($json)>BACKUP_MANIFEST_LIMIT||!$zip->addFromString('manifest.json',$json))
   throw new DomainException('Impossibile aggiungere il manifest al pacchetto ZIP.');
 }finally{
  if(!$zip->close())throw new DomainException('Impossibile completare il pacchetto ZIP.');
 }
 $encrypted=$work.'/backup.zip.age';
 backupProcess('age',['--encrypt','--recipient',(string)getenv('EVENTIZER_BACKUP_RECIPIENT',true),'--output',$encrypted,$packed],null,$timeout);
 $size=is_file($encrypted)?filesize($encrypted):false;
 if(!$size||!chmod($encrypted,0600)||!rename($encrypted,$target))
  throw new DomainException('Impossibile pubblicare l’archivio cifrato.');
 return $size;
}

function enqueueBackup(): ?int {
 return atomic(function(){
  $job=one("INSERT INTO backup_jobs(schema_version) VALUES (?) ON CONFLICT DO NOTHING RETURNING id",[portalSchemaVersion()]);
  if(!$job)return null;
  audit('backup completo accodato #'.$job['id']);
  return (int)$job['id'];
 });
}

function runBackupWorker(array $cfg,int $timeout=BACKUP_PHASE_TIMEOUT): bool {
 if(!flag(one('SELECT pg_try_advisory_lock(68170438) AS acquired')['acquired']))return false;
 try{
  // Only the lock holder can reconcile files left behind by a terminated worker.
  $interrupted=one("SELECT id FROM backup_jobs WHERE status='running'");
  if($interrupted){
   $id=(int)$interrupted['id'];
   backupRemove(BACKUP_STORAGE.'/work-'.$id);
   backupRemove(backupArchivePath($id));
   query("UPDATE backup_jobs SET status='failed',detail='Worker interrotto. Accoda un nuovo backup.' WHERE id=?",[$id]);
  }
  $job=one("UPDATE backup_jobs SET status='running',schema_version=?
   WHERE status='queued' RETURNING id,schema_version",[portalSchemaVersion()]);
  if(!$job)return false;
  $id=(int)$job['id'];
  $work=BACKUP_STORAGE.'/work-'.$id;
  $target=backupArchivePath($id);
  try{
   $missing=backupDependencies();
   if($missing)throw new DomainException(implode(' ',$missing));
   if(!is_dir(BACKUP_STORAGE))backupMkdir(BACKUP_STORAGE);
   backupMkdir($work);
   try{$size=buildBackupArchive($work,$target,$cfg,(int)$job['schema_version'],$timeout);}
   finally{backupRemove($work);}
   query("UPDATE backup_jobs SET status='ready',size_bytes=? WHERE id=?",[$size,$id]);
  }catch(Throwable $exception){
   $detail=$exception instanceof DomainException?$exception->getMessage():'Errore interno nella preparazione del backup.';
   query("UPDATE backup_jobs SET status='failed',detail=? WHERE id=?",[$detail,$id]);
   backupRemove($target);
   throw $exception;
  }
  return true;
 }finally{
  query('SELECT pg_advisory_unlock(68170438)');
 }
}
