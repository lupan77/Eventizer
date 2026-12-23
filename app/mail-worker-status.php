<?php
declare(strict_types=1);
defined('AMV') || exit;

const MAIL_WORKER_SUCCESS=STORAGE.'/mail-worker-success.php';
const MAIL_WORKER_ERROR=STORAGE.'/mail-worker-error.php';
const MAIL_WORKER_TURN=STORAGE.'/mail-worker-turn.php';
const MAIL_WORKER_STALE_SECONDS=180;
const MAIL_CODE_WARNING_SECONDS=120;

function mailWorkerRound(callable $campaign,callable $portal,bool $campaignFirst=true): bool {
 if($campaignFirst){
  $campaignProcessed=$campaign();
  $portalProcessed=$portal();
 }else{
  $portalProcessed=$portal();
  $campaignProcessed=$campaign();
 }
 return $campaignProcessed||$portalProcessed;
}

function mailQueueStatus(): array {
 $queue=one("SELECT floor(extract(epoch FROM statement_timestamp()-min(created_at))) AS oldest_seconds,
  count(*) FILTER(WHERE kind='code' AND expires_at<=statement_timestamp()+CAST(? AS integer)*interval '1 second') AS expiring_codes
  FROM mail_outbox WHERE transport IN ('graph','live') AND state IN ('queued','processing')
  AND expires_at>statement_timestamp()",[MAIL_CODE_WARNING_SECONDS]);
 $campaigns=one("SELECT count(*) AS due_campaigns FROM mail_campaigns
  WHERE state='scheduled' AND send_at<=statement_timestamp()");
 return $queue+$campaigns;
}

function mailWorkerStatus(): string {
 $success=is_file(MAIL_WORKER_SUCCESS)?require MAIL_WORKER_SUCCESS:null;
 $failure=is_file(MAIL_WORKER_ERROR)?require MAIL_WORKER_ERROR:null;
 $status=mailQueueStatus();
 $oldest=$status['oldest_seconds'];
 $wait=match(true){
  $oldest===null=>'Nessun messaggio in attesa',
  (int)$oldest<60=>'Meno di un minuto',
  default=>intdiv((int)$oldest,60).' min',
 };
 $html='<section class=surface><h2>Stato del worker</h2>'.
  '<p><strong>Ultimo passaggio completato:</strong> '.($success?h(formatEventTime($success['at'])):'Mai registrato').'</p>'.
  '<p><strong>Ultimo errore del worker o di invio:</strong> '.
   ($failure?h(formatEventTime($failure['at']).' · '.$failure['detail']):'Nessuno registrato').'</p>'.
  '<p><strong>Attesa del messaggio più vecchio:</strong> '.h($wait).'</p>';
 if(!$success||strtotime($success['at'])<=time()-MAIL_WORKER_STALE_SECONDS)
  $html.='<p class=alert>Il worker non ha completato un passaggio negli ultimi 3 minuti. Controlla cron e i suoi log.</p>';
 if((int)$status['due_campaigns']>0)
  $html.='<p class=alert>Comunicazioni già dovute e ancora in stato Programmato: '.(int)$status['due_campaigns'].
   '. Controlla il worker e la modalità di invio.</p>';
 if((int)$status['expiring_codes']>0)
  $html.='<p class=alert>Codici ancora in coda o in invio che scadono entro 2 minuti: '.(int)$status['expiring_codes'].'.</p>';
 return $html.'</section>';
}

function recordMailWorkerError(string $detail): void {
 setupWrite(['at'=>date(DATE_ATOM),'detail'=>$detail],MAIL_WORKER_ERROR);
}
