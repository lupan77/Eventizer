<?php
declare(strict_types=1);
defined('AMV') || exit;

function campaignAudience(array $campaign): array {
 $test=($campaign['transport']??mailMode(participantMailSettings()))==='test';
 if($campaign['audience']==='portal')return ['SELECT email AS recipient FROM portal_accounts WHERE announcements AND test_only=?',[(int)$test]];
 return ["SELECT DISTINCT lower(trim(p.email)) AS recipient FROM people p JOIN events e ON e.id=p.event_id
  WHERE p.event_id=? AND p.registered AND p.eligible
  AND NOT e.archived AND (NOT e.test_only OR ?)",[$campaign['event_id'],(int)$test]];
}

function campaignAddresses(array $campaign): array {
 [$sql,$parameters]=campaignAudience($campaign);
 return array_filter(array_column(rows($sql,$parameters),'recipient'),fn($email)=>filter_var($email,FILTER_VALIDATE_EMAIL)!==false);
}

function startDueCampaign(string $mode): void {
 atomic(function()use($mode){
  $campaign=one("SELECT * FROM mail_campaigns WHERE state='scheduled' AND transport=? AND send_at<=clock_timestamp()
   ORDER BY send_at,id LIMIT 1 FOR UPDATE SKIP LOCKED",[$mode]);
  if(!$campaign)return;
  $addresses=campaignAddresses($campaign);
  $detail='';
  if($mode==='test'){
   $size=count($addresses);
   // Test reports exercise the queue without touching a real mailbox or displaying its audience.
   $addresses=[];
   for($i=1;$i<=max(1,$size);$i++)$addresses[]='destinatario-'.$i.'@example.test';
   $detail='Destinatario simulato. Nessuna email trasmessa.';
  }
  $insert=$GLOBALS['db']->prepare('INSERT INTO mail_campaign_recipients(campaign,recipient,detail) VALUES(?,?,?)');
  foreach($addresses as $address)$insert->execute([$campaign['id'],$address,$detail]);
  query("UPDATE mail_campaigns SET state='running',started_at=clock_timestamp() WHERE id=?",[$campaign['id']]);
 });
}

function campaignStats(int $id): array {
 $result=['queued'=>0,'sending'=>0,'accepted'=>0,'failed'=>0,'simulated'=>0,'skipped'=>0,'uncertain'=>0];
 foreach(rows('SELECT state,count(*) AS total FROM mail_campaign_recipients WHERE campaign=? GROUP BY state',[$id]) as $row)
  $result[$row['state']]=(int)$row['total'];
 return $result;
}

function finishCampaigns(): void {
 query("UPDATE mail_campaign_recipients SET state='uncertain',result_at=clock_timestamp(),
  detail='Il worker si è interrotto durante l’invio. Verifica la traccia Exchange prima di riprovare.',lease=NULL,lease_until=NULL
  WHERE state='sending' AND lease_until<=clock_timestamp()");
 query("UPDATE mail_campaigns c SET state='completed',finished_at=clock_timestamp() WHERE state='running'
  AND NOT EXISTS(SELECT 1 FROM mail_campaign_recipients r WHERE r.campaign=c.id AND r.state IN ('queued','sending'))");
}

function processCampaignMail(array $settings,?callable $transport=null): ?string {
 $mode=mailMode($settings);
 if(!in_array($mode,['graph','smtp','test'],true))return null;
 ensureCampaignSchema();
 finishCampaigns();
 startDueCampaign($mode);
 $lease=bin2hex(random_bytes(16));
 $row=one("WITH next AS (
  SELECT r.campaign,r.recipient FROM mail_campaign_recipients r JOIN mail_campaigns c ON c.id=r.campaign
  WHERE r.state='queued' AND c.state='running' AND c.transport=? AND r.ready_at<=clock_timestamp()
  ORDER BY c.send_at,r.campaign,r.ready_at,r.recipient LIMIT 1 FOR UPDATE OF r SKIP LOCKED
 ) UPDATE mail_campaign_recipients r SET state='sending',lease=?,lease_until=clock_timestamp()+interval '2 minutes'
  FROM next WHERE r.campaign=next.campaign AND r.recipient=next.recipient RETURNING r.*",[$mode,$lease]);
 if(!$row){finishCampaigns();return null;}
 if($mode==='test'){
  completeCampaignRecipient($row,'simulated',$row['detail']);
  finishCampaigns();
  return 'simulated';
 }
 $campaign=one('SELECT * FROM mail_campaigns WHERE id=?',[$row['campaign']]);
 [$sql,$args]=campaignAudience($campaign);
 if($campaign['state']!=='running'||!one('SELECT 1 FROM ('.$sql.') AS audience WHERE recipient=?',[...$args,$row['recipient']])){
  completeCampaignRecipient($row,'skipped','Destinatario non più idoneo.');
  finishCampaigns();
  return 'skipped';
 }
 if($wait=reserveMailSlot(true)){
  completeCampaignRecipient($row,'queued','In attesa del limite di invio.',$wait);
  return null;
 }
 $state='accepted';$detail=$mode==='graph'?'Accettata da Microsoft Graph.':'Accettata dal server SMTP.';$delay=0;
 try{
  [$html,$images]=campaignContent($campaign['body'],true);
  if($campaign['audience']==='portal'){
   $origin=campaignSettings()['origin'];
   if($origin==='')throw new MailSendFailure('Indirizzo pubblico del portale mancante.');
   $link=$origin.'/accedi/annulla-avvisi?t='.rawurlencode(campaignUnsubscribeToken($row['recipient']));
   $html.='<hr><p><a href="'.h($link).'">Disattiva gli avvisi sui prossimi eventi</a></p>';
  }
  if($transport)$transport($row['recipient'],$campaign['subject'],$html,$images);
  elseif($mode==='graph')sendGraphMail($settings['graph'],$row['recipient'],$campaign['subject'],$html,null,true,$images);
  else sendLegacySmtp($settings,$row['recipient'],$campaign['subject'],$html,true,$images);
 }catch(MailSendFailure $failure){
  $delay=max(30*2**min(6,(int)$row['attempts']),$failure->delay);
  if($failure->throttled)pauseMailDispatch($delay);
  $state=$failure->uncertain?'uncertain':($failure->retry&&(int)$row['attempts']<4?'queued':'failed');
  $detail=$failure->getMessage();
 }catch(Throwable $exception){
  $state='uncertain';$detail='Errore del worker. Verifica la traccia prima di riprovare.';
  error_log('AMV comunicazioni: '.$exception::class);
 }
 completeCampaignRecipient($row,$state,$detail,$delay,true);
 finishCampaigns();
 return $state;
}

function completeCampaignRecipient(array $row,string $state,string $detail,int $delay=0,bool $attempt=false): void {
 query("UPDATE mail_campaign_recipients SET state=?,detail=?,attempts=attempts+?,
  ready_at=clock_timestamp()+CAST(? AS integer)*interval '1 second',lease=NULL,lease_until=NULL,
  result_at=CASE WHEN ?='queued' THEN NULL ELSE clock_timestamp() END
  WHERE campaign=? AND recipient=? AND lease=?",
  [$state,$detail,(int)$attempt,$delay,$state,$row['campaign'],$row['recipient'],$row['lease']]);
}
