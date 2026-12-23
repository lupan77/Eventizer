<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/routes.php';
require __DIR__.'/mail-transport.php';
require __DIR__.'/mail-queue.php';
require __DIR__.'/account-schema.php';
require __DIR__.'/install.php';
require __DIR__.'/migrations.php';
require __DIR__.'/mail-worker-status.php';
require __DIR__.'/campaign-content.php';
require __DIR__.'/campaign-queue.php';
require __DIR__.'/event-operations.php';
require __DIR__.'/event-services.php';
require __DIR__.'/events.php';

try{
 $cfg=is_file(STATE)?require STATE:null;
 if(!($cfg['complete']??false))throw new DomainException('Completa prima l’installazione del portale.');
 $db=db($cfg);
 $db->exec('SET search_path TO amv_web, pg_catalog');
 if(!flag(one('SELECT pg_try_advisory_lock(68170431) AS acquired')['acquired']))exit;
 requirePortalSchema();
 $deadline=microtime(true)+53;
 expireQueuedMail();
 $count=0;
 $settings=participantMailSettings();
 $processPortalMail=static function(bool $codesOnly=false)use(&$count,$settings): bool {
  $message=processOneMail($settings,codesOnly:$codesOnly);
  if($message===null)return false;
  if(in_array($message['state'],['failed','queued','uncertain'],true))recordMailWorkerError($message['detail']);
  $count++;
  return true;
 };
 $processCampaign=static function()use(&$count,$settings,$deadline): bool {
  if($count>=100||microtime(true)>=$deadline)return false;
  $campaign=processCampaignMail($settings);
  if($campaign===null)return false;
  if(in_array($campaign,['failed','queued','uncertain'],true))
   recordMailWorkerError('Errore di invio di una comunicazione. Controlla il rapporto in Comunicazioni.');
  $count++;
  if(in_array($campaign,['accepted','failed','queued','uncertain'],true)&&microtime(true)+2.5<$deadline)usleep(2500000);
  return true;
 };
 $turn=is_file(MAIL_WORKER_TURN)?require MAIL_WORKER_TURN:[];
 $campaignFirst=($turn['next']??'portal')==='campaign';
 setupWrite(['next'=>$campaignFirst?'portal':'campaign'],MAIL_WORKER_TURN);
 mailWorkerRound($processCampaign,static function()use($deadline,$processPortalMail){
  return microtime(true)<$deadline&&$processPortalMail(true);
 },$campaignFirst);
 try{
  $eventErrors=queueEventOperations($deadline);
 }catch(Throwable $exception){
  $eventErrors=['Preparazione di lista d’attesa e promemoria non riuscita: '.
   ($exception instanceof DomainException?$exception->getMessage():$exception::class.'.')];
 }
 try{
  $reactivationDeadline=min($deadline-2,microtime(true)+2);
  for($batch=0;$batch<10&&microtime(true)<$reactivationDeadline;$batch++){
   if(!processCampaignReactivationBatch())break;
  }
 }catch(PDOException $exception){
  $eventErrors[]='Lotto di riattivazione delle notifiche rinviato (SQLSTATE '.$exception->getCode().').';
 }
 foreach($eventErrors as $detail)fwrite(STDERR,'AMV: '.$detail."\n");
 while($count<100&&microtime(true)<$deadline){
  if(!mailWorkerRound($processCampaign,static function()use(&$count,$deadline,$processPortalMail){
   return $count<100&&microtime(true)<$deadline&&$processPortalMail();
  }))break;
 }
 if($count)fwrite(STDOUT,"Email elaborate: ".$count."\n");
 if($eventErrors){
  recordMailWorkerError(count($eventErrors)===1?$eventErrors[0]:
   $eventErrors[0].' Altri errori del worker: '.(count($eventErrors)-1).'. Controlla i log del worker.');
  exit(1);
 }
 setupWrite(['at'=>date(DATE_ATOM)],MAIL_WORKER_SUCCESS);
}catch(Throwable $exception){
 $detail=$exception instanceof DomainException?$exception->getMessage():
  'Elaborazione della coda email non riuscita ('.$exception::class.').';
 fwrite(STDERR,'AMV: '.$detail."\n");
 try{
  recordMailWorkerError($detail);
 }catch(Throwable $statusError){
  fwrite(STDERR,'AMV: impossibile registrare lo stato del worker ('.$statusError::class.").\n");
 }
 exit(1);
}
