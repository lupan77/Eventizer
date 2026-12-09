<?php
declare(strict_types=1);
defined('AMV') || exit;

const RESTORE_INTENT=STORAGE.'/restore-intent.php';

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

function restoreBackupJson(ZipArchive $zip,string $entry,int $maxBytes,?array $checksums=null): array {
 $stat=$zip->statName($entry);
 if(!$stat||$stat['size']>$maxBytes)throw new DomainException('Metadati del backup mancanti o troppo grandi.');
 $data=$zip->getFromName($entry);
 if($data!==false)verifyBackupChecksum($checksums,$entry,hash('sha256',$data));
 try{$decoded=$data===false?null:json_decode($data,true,32,JSON_THROW_ON_ERROR);}
 catch(JsonException){throw new DomainException('Metadati del backup non validi.');}
 if(!is_array($decoded))throw new DomainException('Metadati del backup non validi.');
 return $decoded;
}

function verifyBackupChecksum(?array $checksums,string $entry,string $actual): void {
 if($checksums===null)return; // Archives created before the checksum inventory.
 $expected=$checksums[$entry]??null;
 if(!is_string($expected)||!hash_equals($expected,$actual))
  throw new DomainException('Checksum SHA-256 non valido o mancante per '.$entry.'.');
}

function restoreBackupSchema(): ?array {
 return one("SELECT pg_catalog.obj_description(oid,'pg_namespace') AS marker FROM pg_catalog.pg_namespace WHERE nspname='amv_web'");
}

function importBackupSchema(string $work,array $config,int $version,string $marker): void {
 $sql=$work.'/database.sql';
 backupProcess('pg_restore',['--no-owner','--no-privileges','--file='.$sql,$work.'/database.dump'],null,RESTORE_PHASE_TIMEOUT);
 $before=$work.'/before.sql';
 $after=$work.'/after.sql';
 $guard="SET LOCAL lock_timeout='4s'; SELECT pg_advisory_xact_lock(68170425);\n";
 // psql's transaction keeps the imported schema invisible until these checks pass.
 $validation=<<<SQL
DO \$validate\$
BEGIN
 IF (SELECT version FROM amv_web.portal_schema_version WHERE singleton) IS DISTINCT FROM $version THEN
  RAISE EXCEPTION 'Schema version does not match the manifest';
 END IF;
 IF NOT EXISTS (SELECT 1 FROM amv_web.users WHERE admin AND active AND NOT test_only) THEN
  RAISE EXCEPTION 'No active administrator';
 END IF;
END
\$validate\$;
COMMENT ON SCHEMA amv_web IS '$marker';
SQL;
 if(file_put_contents($before,$guard)!==strlen($guard)||file_put_contents($after,$validation)!==strlen($validation))
  throw new DomainException('Impossibile preparare la verifica del database.');
 try{
  backupProcess('psql',['--no-psqlrc','--no-password','--set=ON_ERROR_STOP=1','--single-transaction',
   '--file='.$before,'--file='.$sql,'--file='.$after],backupPgEnvironment($config),RESTORE_PHASE_TIMEOUT);
 }catch(DomainException $ex){
  throw new DomainException($ex->getMessage().' Controlla anche la versione dello schema e la presenza di un amministratore attivo.',0,$ex);
 }
}

function restoreFullBackup(string $source,array $config): void {
 $missing=backupDependencies(true);
 if($missing)throw new DomainException(implode(' ',$missing));
 $intent=is_file(RESTORE_INTENT)?require RESTORE_INTENT:null;
 $destination=[$config['host'],$config['port'],$config['name']];
 if($intent!==null&&$intent['destination']!==$destination)
  throw new DomainException('C’è un tentativo di ripristino da verificare. Usa lo stesso host, porta e database.');
 $schema=restoreBackupSchema();
 if($schema!==null&&($intent===null||!str_starts_with((string)$schema['marker'],'eventizer-restore:'.$intent['token'].':')))
  throw new DomainException('Lo schema Eventizer esiste già. Seleziona un database vuoto.');
 $intent??=['token'=>bin2hex(random_bytes(16)),'destination'=>$destination];
 $marker='eventizer-restore:'.$intent['token'].':'.backupChecksum($source);
 if($schema!==null&&$schema['marker']!==$marker)
  throw new DomainException('Database importato, installazione incompleta. Carica lo stesso archivio usato nel tentativo precedente.');
 $imported=$schema!==null;
 $work=STORAGE.'/restore-'.bin2hex(random_bytes(16));
 backupMkdir($work);
 try{
  $packed=$work.'/backup.zip';
  backupProcess('age',['--decrypt','--identity',(string)getenv('EVENTIZER_BACKUP_IDENTITY',true),'--output',$packed,$source],null,RESTORE_PHASE_TIMEOUT);
  $zip=new ZipArchive();
  if($zip->open($packed,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true)throw new DomainException('Pacchetto ZIP non valido.');
  try{
   $manifest=restoreBackupJson($zip,'manifest.json',BACKUP_MANIFEST_LIMIT);
   $version=$manifest['schema']??null;
   $format=$manifest['format']??null;
   if(!in_array($format,[1,BACKUP_FORMAT],true)||!is_int($version)||$version<7||$version>PORTAL_SCHEMA_VERSION)
    throw new DomainException('Formato o versione dello schema del backup non compatibili.');
   $checksums=$format===1?null:($manifest['sha256']??null);
   if($format!==1&&!is_array($checksums))throw new DomainException('Inventario SHA-256 mancante o non valido.');
   $settings=restoreBackupJson($zip,'settings.json',16*1024*1024,$checksums);
   $secret=$settings['config.php']['secret']??null;
   if(!is_string($secret)||!preg_match('/\A[a-f0-9]{64}\z/',$secret))
    throw new DomainException('Segreto applicativo mancante o non valido nel backup.');
   restoreBackupEntry($zip,'database.dump',$work.'/database.dump');
   if($checksums!==null)verifyBackupChecksum($checksums,'database.dump',backupChecksum($work.'/database.dump'));
   $files=[];
   $seen=[];
   for($i=0;$i<$zip->numFiles;$i++){
    $entry=$zip->getNameIndex($i);
    if(!is_string($entry)||isset($seen[$entry]))throw new DomainException('Il pacchetto contiene una voce non valida o duplicata.');
    $seen[$entry]=true;
    if(in_array($entry,['manifest.json','settings.json','database.dump'],true))continue;
    if(!str_starts_with($entry,'storage/')||!backupAsset($name=substr($entry,8)))
     throw new DomainException('Il pacchetto contiene un percorso non previsto.');
    restoreBackupEntry($zip,$entry,$work.'/'.$name);
    if($checksums!==null)verifyBackupChecksum($checksums,$entry,backupChecksum($work.'/'.$name));
    $files[$name]=$work.'/'.$name;
   }
   if($checksums!==null&&count($checksums)!==count($seen)-1)
    throw new DomainException('L’inventario SHA-256 non corrisponde al contenuto del pacchetto.');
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
   if(!file_exists($target)&&!is_link($target))continue;
   if(!$imported||is_link($target)||!is_file($target)||backupChecksum($target)!==backupChecksum($path))
    throw new DomainException('Lo storage di destinazione non è vuoto o non è scrivibile.');
   unset($files[$name]);
  }
  if(!$imported){
   setupWrite($intent,RESTORE_INTENT);
   importBackupSchema($work,$config,$version,$marker);
   if((restoreBackupSchema()['marker']??null)!==$marker)
    throw new DomainException('Impossibile confermare l’importazione del database.');
   $imported=true;
  }
  query('SET search_path TO amv_web, pg_catalog');
  migratePortalSchema();
  if(!one('SELECT id FROM users WHERE admin AND active AND NOT test_only LIMIT 1'))
   throw new DomainException('Il backup non contiene un amministratore attivo.');
  foreach($files as $name=>$path){
   if(!link($path,STORAGE.'/'.$name))throw new DomainException('Impossibile pubblicare '.$name.' nello storage.');
  }
  $config['secret']=$secret;
  $config['complete']=true;
  setupWrite($config);
  try{backupRemove(RESTORE_INTENT);}
  catch(RuntimeException $ex){error_log('Eventizer: '.$ex->getMessage());}
 }catch(Throwable $ex){
  if(!$imported)throw $ex;
  $detail=$ex instanceof DomainException?' '.$ex->getMessage():' Controlla i log del server.';
  if(!($ex instanceof DomainException))error_log('Eventizer: ripristino incompleto ('.$ex::class.', riga '.$ex->getLine().').');
  throw new DomainException('Database importato, installazione incompleta. Ripeti il ripristino con lo stesso archivio e database.'.$detail,0,$ex);
 }finally{
  try{backupRemove($work);}
  catch(RuntimeException $ex){error_log('Eventizer: '.$ex->getMessage());}
 }
}
