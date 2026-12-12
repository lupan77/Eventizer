<?php
declare(strict_types=1);
defined('AMV') || exit;

const EVENT_REFERRAL_COOKIE='amv_referral_device';

function eventReferralDevice(): ?string {
 foreach([$_SESSION['event_referral_device']??null,$_COOKIE[EVENT_REFERRAL_COOKIE]??null] as $device)
  if(is_string($device)&&preg_match('/\A[0-9a-f]{64}\z/',$device))return $device;
 return null;
}

function eventReferralNetwork(string $address): ?string {
 if(!filter_var($address,FILTER_VALIDATE_IP))return null;
 $ip=inet_pton($address);
 if($ip===false)return null;
 if(str_starts_with($ip,str_repeat("\0",10)."\xff\xff"))$ip=substr($ip,12);
 return strlen($ip)===16?substr($ip,0,8):$ip;
}

function eventReferralKey(int $eventId,string $kind,string $value): string {
 global $cfg;
 return hash_hmac('sha256',"eventizer/referral/v1/$eventId/$kind/".$value,$cfg['secret']);
}

function recordEventReferralClick(int $eventId,string $ref,string $device,string $network): void {
 query('INSERT INTO event_referral_clicks(event_id,ref,device_key,network_key) VALUES(?,?,?,?)
  ON CONFLICT DO NOTHING',[$eventId,$ref,eventReferralKey($eventId,'device',$device),
  eventReferralKey($eventId,'network',$network)]);
}

function eventReferral(int $eventId,?string $encodedRef,bool $isPost): never {
 $ref=$encodedRef===null?'':rawurldecode($encodedRef);
 if(!preg_match('/\A[^\p{Cc}]{1,120}\z/u',$ref)||!preg_match('/\S/u',$ref))
  error(404,'Link referral non valido.');
 $event=event($eventId);
 if(!publicEventVisible($event))error(404,'Evento non disponibile.');
 if(!eventCompleted($event)&&($network=eventReferralNetwork($_SERVER['REMOTE_ADDR']??''))!==null){
  // A pasted URL may lack browser activation. Require a CSRF-protected confirmation rather than counting previews.
  if(!$isPost&&($_SERVER['HTTP_SEC_FETCH_USER']??null)!=='?1'){
   $title='Link Referral';
   page($title,heading($title,$event['title']).'<section class="surface setup">'.
    '<p>Conferma il clic sul link Referral per aprire la scheda dell’evento.</p>'.
    post('event-referral',['e'=>$eventId,'ref'=>$ref]).
    '<div class=row><button>Conferma e prosegui</button>'.
    a('event','Prosegui senza confermare',['e'=>$eventId],'button secondary').'</div></form></section>');
   exit;
  }
  $device=eventReferralDevice()??bin2hex(random_bytes(32));
  recordEventReferralClick($eventId,$ref,$device,$network);
  $_SESSION['event_referral_device']=$device;
  if(!setcookie(EVENT_REFERRAL_COOKIE,$device,['expires'=>time()+31536000,'path'=>portalBase().'/',
   'secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Lax']))
   error_log('Eventizer: impossibile inviare il cookie Referral.');
 }
 amvRedirect('event',['e'=>$eventId]);
}

function claimEventReferral(int $eventId,int $accountId): void {
 $device=eventReferralDevice();
 if($device===null)return;
 // bookEvent holds the event lock, so concurrent bookings cannot claim the same click or account.
 query('UPDATE event_referral_clicks SET account_id=? WHERE event_id=? AND device_key=? AND account_id IS NULL
  AND NOT EXISTS (SELECT 1 FROM event_referral_clicks WHERE event_id=? AND account_id=?)',
  [$accountId,$eventId,eventReferralKey($eventId,'device',$device),$eventId,$accountId]);
}

function eventReferralRanking(int $eventId): array {
 return rows('SELECT ref,count(*) AS clicks,count(a.id) AS registrations,count(*)+5*count(a.id) AS total
  FROM event_referral_clicks c LEFT JOIN portal_accounts a ON a.id=c.account_id AND NOT a.email_unverified
   AND EXISTS (SELECT 1 FROM people p WHERE p.event_id=c.event_id AND p.portal_account_id=a.id
    AND p.eligible AND p.registered)
  WHERE c.event_id=? GROUP BY ref ORDER BY total DESC,ref',[$eventId]);
}

function adminEventReferral(int $eventId,bool $isPost): void {
 $event=adminScopedEvent($eventId);
 $params=['e'=>$eventId];
 if($isPost){
  if(($_POST['action']??null)!=='reset')error(400,'Conferma l’azzeramento delle statistiche Referral.');
  atomic(function()use($eventId){
   query('DELETE FROM event_referral_clicks WHERE event_id=?',[$eventId]);
   audit('statistiche referral azzerate',$eventId);
  });
  flash('Statistiche Referral azzerate.');
  amvRedirect('admin-event-referral',$params);
 }
 if(($_GET['azzera']??null)==='1'){
  $title='Azzera statistiche Referral';
  page($title,heading($title,$event['title']).'<section class="surface setup">'.
   '<p>Verranno eliminati definitivamente i clic e le attribuzioni Referral di questo evento. '.
   'Le iscrizioni all’evento non verranno modificate.</p>'.post('admin-event-referral',$params).
   '<div class=row>'.a('admin-event-referral','Annulla',$params,'button secondary').
   '<button class=danger name=action value=reset>Conferma azzeramento</button></div></form></section>');
  return;
 }
 $example=url('event-referral',['e'=>$eventId,'ref'=>'slug']);
 $ranking=eventReferralRanking($eventId);
 $body=heading('Referral',$event['title']).'<section class=surface>'.
  '<p>Condividi un link come <code>'.h($example).'</code>, sostituendo <code>slug</code> con il testo del referral.</p>'.
  '<p>Un punto per clic valido e cinque per iscrizione attiva con email verificata.</p>';
 if(!$ranking)$body.='<p class=muted>Nessun clic valido registrato.</p>';
 else{
  $body.='<div class=roster-scroll><table class=roster-table role=table><thead role=rowgroup><tr role=row>'.
   '<th scope=col role=columnheader>Ref</th><th scope=col role=columnheader>Clic</th>'.
   '<th scope=col role=columnheader>Iscritti</th><th scope=col role=columnheader>Totale</th></tr></thead><tbody role=rowgroup>';
  foreach($ranking as $row)$body.='<tr role=row><th scope=row role=rowheader>'.h($row['ref']).
   '</th><td role=cell data-column=Clic>'.h($row['clicks']).'</td><td role=cell data-column=Iscritti>'.
   h($row['registrations']).'</td><td role=cell data-column=Totale>'.h($row['total']).'</td></tr>';
  $body.='</tbody></table></div>';
 }
 page('Referral',$body.'</section><div class=profile-preference>'.
  a('admin-event-referral','Azzera statistiche Referral',$params+['azzera'=>1]).'</div>');
}
