<?php
declare(strict_types=1);
defined('AMV') || exit;

function restoreBackupEntry(ZipArchive $zip,string $name,string $path): void {
 $input=$zip->getStream($name);
 if(!$input)throw new DomainException('Archivio incompleto: manca '.$name.'.');
 try{
  $output=fopen($path,'xb');
  if(!$output)throw new DomainException('Impossibile preparare i dati del ripristino.');
  try{
   $expected=$zip->statName($name)['size'];
   if(stream_copy_to_stream($input,$output)!==$expected||!fflush($output)||!chmod($path,0600))
    throw new DomainException('Lettura del backup non riuscita. Controlla l’archivio e lo spazio disponibile.');
  }finally{fclose($output);}
 }finally{fclose($input);}
}

function restoreBackupJson(ZipArchive $zip,string $entry,int $maxBytes): array {
 $stat=$zip->statName($entry);
 if(!$stat||$stat['size']>$maxBytes)throw new DomainException('Metadati del backup mancanti o troppo grandi.');
 $data=$zip->getFromName($entry);
 try{$decoded=$data===false?null:json_decode($data,true,32,JSON_THROW_ON_ERROR);}
 catch(JsonException){throw new DomainException('Metadati del backup non validi.');}
 if(!is_array($decoded))throw new DomainException('Metadati del backup non validi.');
 return $decoded;
}

function restoreFullBackup(string $source,array $config): void {
 $missing=backupDependencies(true);
 if($missing)throw new DomainException(implode(' ',$missing));
 if(one("SELECT 1 FROM pg_namespace WHERE nspname='amv_web'"))
  throw new DomainException('Lo schema Eventizer esiste già. Seleziona un database vuoto.');
 $work=STORAGE.'/restore-'.bin2hex(random_bytes(16));
 backupMkdir($work);
 $published=[];
 $complete=false;
 try{
  $packed=$work.'/backup.zip';
  backupProcess('age',['--decrypt','--identity',(string)getenv('EVENTIZER_BACKUP_IDENTITY',true),'--output',$packed,$source]);
  $zip=new ZipArchive();
  if($zip->open($packed,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true)throw new DomainException('Pacchetto ZIP non valido.');
  try{
   $manifest=restoreBackupJson($zip,'manifest.json',4096);
   $version=$manifest['schema']??null;
   if(($manifest['format']??null)!==BACKUP_FORMAT||!is_int($version)||$version<7||$version>PORTAL_SCHEMA_VERSION)
    throw new DomainException('Formato o versione dello schema del backup non compatibili.');
   $settings=restoreBackupJson($zip,'settings.json',16*1024*1024);
   $secret=$settings['config.php']['secret']??null;
   if(!is_string($secret)||!preg_match('/\A[a-f0-9]{64}\z/',$secret))
    throw new DomainException('Segreto applicativo mancante o non valido nel backup.');
   restoreBackupEntry($zip,'database.dump',$work.'/database.dump');
   $files=[];
   for($i=0;$i<$zip->numFiles;$i++){
    $entry=$zip->getNameIndex($i);
    if(in_array($entry,['manifest.json','settings.json','database.dump'],true))continue;
    if(!is_string($entry)||!str_starts_with($entry,'storage/')||!backupAsset($name=substr($entry,8)))
     throw new DomainException('Il pacchetto contiene un percorso non previsto.');
    restoreBackupEntry($zip,$entry,$work.'/'.$name);
    $files[$name]=$work.'/'.$name;
   }
  }finally{$zip->close();}
  foreach(BACKUP_SETTINGS as $name){
   if(!array_key_exists($name,$settings))continue;
   if(!is_array($settings[$name]))throw new DomainException('Impostazioni del backup non valide.');
   $values=$settings[$name];
   if($name==='mail.php')$values['mode']='off';
   if($name==='wallet.php')$name='wallet-restore.php';
   setupWrite($values,$files[$name]=$work.'/'.$name);
  }
  foreach($files as $name=>$path){
   $target=STORAGE.'/'.$name;
   if(file_exists($target)||is_link($target)||!rename($path,$target))
    throw new DomainException('Lo storage di destinazione non è vuoto o non è scrivibile.');
   $published[]=$target;
  }
  backupProcess('pg_restore',['--no-password','--exit-on-error','--single-transaction','--no-owner','--no-privileges',
   '--dbname='.$config['name'],$work.'/database.dump'],backupPgEnvironment($config));
  query('SET search_path TO amv_web, pg_catalog');
  if(portalSchemaVersion()!==$version)throw new DomainException('La versione del database ripristinato non corrisponde al manifest.');
  migratePortalSchema();
  if(!one('SELECT id FROM users WHERE admin AND active AND NOT test_only LIMIT 1'))
   throw new DomainException('Il backup non contiene un amministratore attivo.');
  $config['secret']=$secret;
  $config['complete']=true;
  setupWrite($config);
  $complete=true;
 }finally{
  if(!$complete)foreach($published as $path)backupRemove($path);
  backupRemove($work);
 }
}
