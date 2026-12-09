<?php
declare(strict_types=1);
defined('AMV') || exit;

const BACKUP_LABELS=['queued'=>'In coda','running'=>'In preparazione','ready'=>'Pronto','failed'=>'Errore'];

function backupJobFile(array $job): ?string {
 if($job['status']!=='ready'||is_link(BACKUP_STORAGE))return null;
 $path=backupArchivePath((int)$job['id']);
 return !is_link($path)&&is_file($path)&&is_readable($path)&&filesize($path)===(int)$job['size_bytes']?$path:null;
}

function backupJobView(array $job): array {
 $download=backupJobFile($job);
 $status=$job['status']==='ready'&&$download===null?'failed':$job['status'];
 return ['id'=>(int)$job['id'],'status'=>$status,'label'=>BACKUP_LABELS[$status],
  'date'=>formatEventTime($job['created_at']),'schema_version'=>(int)$job['schema_version'],
  'size_bytes'=>$job['size_bytes']===null?null:(int)$job['size_bytes'],
  'detail'=>$status!==$job['status']?'Il file del backup non è disponibile.':$job['detail'],
  'download'=>$download===null?null:url('admin-backup-download',['b'=>$job['id']])];
}

function backupDisplaySize(int $bytes): string {
 if($bytes>=1_000_000_000)return number_format($bytes/1_000_000_000,2,',','.').' GB';
 if($bytes>0&&$bytes<10_000)return '< 0,01 MB';
 return number_format($bytes/1_000_000,2,',','.').' MB';
}

function backupStoredBytes(): ?int {
 try{
  if(is_link(BACKUP_STORAGE))throw new UnexpectedValueException('Directory di backup non valida.');
  if(!file_exists(BACKUP_STORAGE))return 0;
  $bytes=0;
  foreach(new FilesystemIterator(BACKUP_STORAGE) as $entry){
   if(preg_match('/\Aeventizer-[1-9][0-9]*\.zip\.age\z/',$entry->getFilename())&&!$entry->isLink()&&$entry->isFile())
    $bytes+=$entry->getSize();
  }
  return $bytes;
 }catch(RuntimeException $ex){
  error_log('Eventizer: calcolo dello spazio degli archivi di backup non riuscito. '.$ex->getMessage());
  return null;
 }
}

function adminBackup(bool $post): void {
 $missing=backupDependencies();
 if($post){
  if($missing)flash('Backup non accodato: '.implode(' ',$missing));
  elseif(enqueueBackup()===null)flash('Un backup è già in coda o in preparazione.');
  else flash('Backup completo accodato.');
  amvRedirect('admin-backup');
 }
 $jobs=rows('SELECT * FROM backup_jobs ORDER BY id DESC LIMIT 50');
 $active=in_array($jobs[0]['status']??null,['queued','running'],true);
 $storedBytes=backupStoredBytes();
 $body=heading('Backup').'<section class=surface><h2>Backup completo</h2>'.
  '<p>L’archivio cifrato contiene il database e i dati locali del portale. Per ripristinarlo serve la chiave privata age.</p>'.
  '<p>Gli archivi rimangono sul server dopo il download e non scadono automaticamente. La rimozione è manuale.</p>'.
  '<p>Spazio occupato dagli archivi sul server: <strong>'.
  ($storedBytes===null?'Non disponibile':h(backupDisplaySize($storedBytes))).'</strong>.</p>';
 if($missing){
  $body.='<ul class=alert role=alert>';
  foreach($missing as $reason)$body.='<li>'.h($reason).'</li>';
  $body.='</ul>';
 }elseif(!$active)$body.=post('admin-backup').button('Crea backup completo').'</form>';
 $body.='</section><section class=surface><h2>Ultimi backup</h2><p class=muted>La pagina mostra al massimo gli ultimi 50 lavori.</p>';
 if(!$jobs)$body.='<p class=muted>Nessun backup.</p>';
 foreach($jobs as $job){
  $view=backupJobView($job);
  $body.='<article><h3>Backup #'.$view['id'].' · '.h($view['label']).'</h3><p>'.
   h($view['date']).' · Schema '.$view['schema_version'].' · '.
   ($view['size_bytes']===null?'Dimensione non disponibile':h(backupDisplaySize($view['size_bytes']))).'</p>';
  if($view['detail'])$body.='<p class=alert>'.h($view['detail']).'</p>';
  if($view['download'])$body.=a('admin-backup-download','Scarica backup',['b'=>$view['id']],'button');
  if(in_array($view['status'],['queued','running'],true))
   $body.='<p data-backup-status="'.h(url('admin-backup-status',['b'=>$view['id']])).'" data-state="'.
    h($view['status']).'">'.a('admin-backup','Aggiorna stato').'</p>';
  $body.='</article>';
 }
 page('Backup',$body.'</section>');
}

function adminBackupStatus(): never {
 $job=one('SELECT * FROM backup_jobs WHERE id=?',[id('b')])??error(404,'Backup non trovato.');
 header('Content-Type: application/json; charset=UTF-8');
 echo json_encode(backupJobView($job),JSON_THROW_ON_ERROR);
 exit;
}

function downloadBackup(): never {
 $job=one('SELECT * FROM backup_jobs WHERE id=?',[id('b')]);
 $path=$job===null?null:backupJobFile($job);
 $stream=$path===null?false:fopen($path,'rb');
 if(!$stream)error(404,'Archivio non disponibile.');
 try{
  audit('backup completo scaricato #'.$job['id']);
  session_write_close();
  header('Content-Type: application/octet-stream');
  header('Content-Disposition: attachment; filename="'.basename($path).'"');
  header('Content-Length: '.$job['size_bytes']);
  if(fpassthru($stream)===false)error_log('Eventizer: lettura del backup #'.$job['id'].' non riuscita.');
 }finally{fclose($stream);}
 exit;
}
