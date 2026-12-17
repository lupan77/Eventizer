<?php
declare(strict_types=1);
defined('AMV') || exit;

function campaignReactivationStatus(): ?array {
 return one('SELECT requested_at,last_account_id,reactivated,finished_at FROM campaign_reactivation WHERE singleton');
}

function queueCampaignReactivation(bool $confirmed): bool {
 if(!$confirmed)throw new DomainException('Conferma la riattivazione delle notifiche.');
 $existing=campaignReactivationStatus();
 if($existing&&$existing['finished_at']===null)return false;
 return atomic(function(){
  query("SET LOCAL lock_timeout='250ms'");
  $job=query('INSERT INTO campaign_reactivation(singleton,requested_at,max_account_id)
   VALUES(true,statement_timestamp(),coalesce((SELECT max(id) FROM portal_accounts),0))
   ON CONFLICT(singleton) DO UPDATE SET requested_at=excluded.requested_at,max_account_id=excluded.max_account_id,
    last_account_id=0,reactivated=0,finished_at=NULL
   WHERE campaign_reactivation.finished_at IS NOT NULL');
  if(!$job->rowCount())return false;
  audit('riattivazione notifiche eventi accodata');
  return true;
 });
}

function processCampaignReactivationBatch(): bool {
 return atomic(function(){
  $job=one('SELECT * FROM campaign_reactivation WHERE singleton AND finished_at IS NULL FOR UPDATE SKIP LOCKED');
  if(!$job)return false;
  query("SET LOCAL lock_timeout='250ms'");
  query("SET LOCAL statement_timeout='1500ms'");
  // Walk account IDs in bounded pages, even when very few accounts opted out.
  $batch=one('WITH batch AS (
   SELECT id FROM portal_accounts WHERE id>? AND id<=? ORDER BY id LIMIT 500
  ), changed AS (
   UPDATE portal_accounts a SET announcements=true,preference_at=statement_timestamp()
   FROM batch b WHERE a.id=b.id AND NOT a.announcements AND a.preference_at<=? RETURNING a.id
  ) SELECT (SELECT max(id) FROM batch) AS last_id,(SELECT count(*) FROM changed) AS total',
   [$job['last_account_id'],$job['max_account_id'],$job['requested_at']]);
  $last=$batch['last_id']??$job['last_account_id'];
  $finished=$batch['last_id']===null||(int)$last>=(int)$job['max_account_id'];
  $total=(int)$job['reactivated']+(int)$batch['total'];
  query('UPDATE campaign_reactivation SET last_account_id=?,reactivated=?,
   finished_at=CASE WHEN CAST(? AS boolean) THEN clock_timestamp() END WHERE singleton',[$last,$total,(int)$finished]);
  if($finished)audit('riattivazione notifiche eventi: '.$total.' account');
  return !$finished;
 });
}

function campaignAudience(array $campaign): array {
 if($campaign['audience']==='portal')return ['SELECT email AS recipient FROM portal_accounts WHERE announcements AND NOT test_only AND NOT email_unverified',[]];
 return ["SELECT DISTINCT lower(trim(p.email)) AS recipient FROM people p JOIN events e ON e.id=p.event_id
  WHERE p.event_id=? AND p.registered AND p.eligible
  AND NOT e.archived AND NOT e.test_only
  AND NOT EXISTS(SELECT 1 FROM portal_accounts a WHERE a.identity_email=lower(btrim(p.email))
   AND NOT a.test_only AND a.email_unverified)",[$campaign['event_id']]];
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
  $insert=$GLOBALS['db']->prepare('INSERT INTO mail_campaign_recipients(campaign,recipient) VALUES(?,?)');
  foreach($addresses as $address)$insert->execute([$campaign['id'],$address]);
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
 if($mode!=='graph')return null;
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
 $campaign=one('SELECT * FROM mail_campaigns WHERE id=?',[$row['campaign']]);
 if(!$campaign)return 'skipped';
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
 $state='accepted';$detail='Accettata da Microsoft Graph.';$delay=0;
 try{
  [$html,$images]=campaignContent($campaign['body'],true);
  $unsubscribe=null;
  if($campaign['audience']==='portal'){
   $campaignSettings=campaignSettings();
   $origin=$campaignSettings['origin'];
   if($origin==='')throw new MailSendFailure('Indirizzo pubblico del portale mancante.');
   $unsubscribe=campaignOneClickUrl($origin,$row['recipient']);
   if(flag($campaignSettings['unsubscribe_link'])){
    $link=$origin.'/accedi/annulla-avvisi?t='.rawurlencode(campaignUnsubscribeToken($row['recipient']));
    $html.=campaignUnsubscribeMarkup($link);
   }
  }
  if($transport)$transport($row['recipient'],$campaign['subject'],$html,$images,...($unsubscribe===null?[]:[$unsubscribe]));
  else sendGraphMail($settings['graph'],$row['recipient'],$campaign['subject'],$html,null,true,$images,$unsubscribe);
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
