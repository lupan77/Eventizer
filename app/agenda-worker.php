<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/campaign-schema.php';
require __DIR__.'/account-schema.php';
require __DIR__.'/event-schema.php';
require __DIR__.'/agenda.php';

try{
 $cfg=is_file(STATE)?require STATE:null;
 if(!($cfg['complete']??false))throw new DomainException('Completa prima l’installazione del portale.');
 $db=db($cfg);
 $db->exec('SET search_path TO amv_web, pg_catalog');
 if(!flag(one('SELECT pg_try_advisory_lock(68170436) AS acquired')['acquired']))exit;
 ensureAccountSchema();
 ensureEventSchema();
 $updated=$failed=0;
 $due=rows("SELECT id,sessionize_id FROM events WHERE sessionize_id<>'' AND NOT archived AND NOT test_only AND end_at>=now()
  AND (agenda_attempted IS NULL OR agenda_attempted<=now()-interval '15 minutes')
  ORDER BY agenda_attempted NULLS FIRST,id LIMIT 10");
 foreach($due as $event){
  try{
   if(syncSessionizeAgenda((int)$event['id'],$event['sessionize_id'],true))$updated++;
  }catch(DomainException $exception){
   $failed++;
   fwrite(STDERR,'Sessionize, evento '.$event['id'].': '.$exception->getMessage()."\n");
  }
 }
 if($updated)fwrite(STDOUT,"Agende aggiornate: ".$updated."\n");
 exit($failed?1:0);
}catch(DomainException $exception){
 fwrite(STDERR,$exception->getMessage()."\n");
 exit(1);
}catch(Throwable $exception){
 fwrite(STDERR,'Eventizer: sincronizzazione Sessionize non riuscita ('.$exception::class.").\n");
 exit(1);
}
