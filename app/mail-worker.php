<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/mail-transport.php';
require __DIR__.'/mail-queue.php';
require __DIR__.'/account-schema.php';
require __DIR__.'/event-schema.php';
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
 ensureAccountSchema();
 ensureEventSchema();
 expireQueuedMail();
 queueEventOperations();
 $deadline=microtime(true)+53;
 $count=0;
 while($count<100&&microtime(true)<$deadline){
  $settings=participantMailSettings();
  if(processOneMail($settings)!==null){$count++;continue;}
  $campaign=processCampaignMail($settings);
  if($campaign===null)break;
  $count++;
  if(in_array($campaign,['accepted','failed','queued','uncertain'],true)&&microtime(true)+2.5<$deadline)usleep(2500000);
 }
 if($count)fwrite(STDOUT,"Email elaborate: ".$count."\n");
}catch(Throwable $exception){
 fwrite(STDERR,"AMV: elaborazione della coda email non riuscita (".$exception::class.").\n");
 exit(1);
}
