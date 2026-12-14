<?php
declare(strict_types=1);
defined('AMV') || exit;

function deskFast(array $event): void {
 $id=(int)$event['id'];$params=['e'=>$id];
 $recovery=deskRecoveryMode($event);
 $title=$recovery?'Recupera scansioni':'Scansiona QR';
 $body='<section class="surface setup desk-scan" id=desk-offline data-sync="'.h(url('desk-sync',$params)).
  '" data-desktop-scan="'.h(url('desk-scan',$params)).
  '" data-search="'.h(url('desk',$params+['vista'=>'registrazione']).'#desk-search-heading').
  '" data-scope="'.h(portalBase().':'.$id.':'.me()['id']).'" data-recovery="'.($recovery?'1':'0').'">'.csrf().
  '<h1>'.$title.'</h1><button type=button id=camera-start disabled'.($recovery?' hidden':'').'>Apri fotocamera</button>'.
  '<video id=camera-video hidden playsinline muted></video>'.
  '<p id=camera-status role=status>'.($recovery?'Desk chiuso: puoi sincronizzare le scansioni in attesa su questo dispositivo.':'Preparazione della scansione…').'</p>'.
  '<p id=desk-pending role=status tabindex=-1>Conteggio delle scansioni in attesa non disponibile.</p>'.
  '<section id=desk-review class=surface aria-labelledby=desk-review-title hidden>'.
  '<h2 id=desk-review-title>Scansioni da verificare</h2><p id=desk-review-status role=status></p><ul class=list></ul></section>'.
  '<form id=desk-reprint method=post hidden>'.csrf().button('Ristampa badge').'</form>'.
  '<button type=button id=desk-retry class=secondary hidden>Riprova</button>'.
  '<form id=desk-local-scan hidden><input id=badge-code type=hidden data-submit-scan data-no-autofocus></form>'.
  '<noscript><p>Per usare la fotocamera è necessario JavaScript.</p></noscript></section>';
 foreach(['desk-offline.js?v=10',...($recovery?[]:['jsqr.js','scanner.js?v=4'])] as $script)$body.='<script defer src="'.h(asset($script)).'"></script>';
 page($title,$body,['desk_camera'=>true]);
}

function deskSync(int $id): never {
 $station=field('station',32);
 $pending=filter_var(field('pending',3),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>500]]);
 try{$scans=json_decode(field('scans',6000),true,5,JSON_THROW_ON_ERROR);}
 catch(JsonException){throw new DomainException('Coda di scansioni non valida.');}
 if(!preg_match('/\A[a-f0-9]{32}\z/',$station)||!is_array($scans)||!array_is_list($scans)||
  count($scans)>25||$pending===false||$pending<count($scans))
  throw new DomainException('Dati di sincronizzazione non validi.');
 foreach($scans as $scan){
  if(!is_array($scan)||!is_string($scan['key']??null)||!preg_match('/\A[a-f0-9]{32}\z/',$scan['key'])||
   !is_string($scan['hash']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$scan['hash'])||
   !is_string($scan['person']??null)||!filter_var($scan['person'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))
   throw new DomainException('Scansione non valida.');
 }
 $operator=me()??error(401,'Accedi con lo stesso operatore per sincronizzare le scansioni.');
 $user=(int)$operator['id'];
 $keys=[$id,$user,$station];
 $result=atomic(function()use($id,$user,$keys,$pending,$scans){
  $event=one('SELECT * FROM events WHERE id=? AND NOT test_only FOR UPDATE',[$id]);
  if(!$event)return null;
  $recovery=deskRecoveryMode($event);
  $account=one('SELECT admin FROM users WHERE id=? AND version=? AND active AND NOT test_only FOR SHARE',
   [$user,$_SESSION['version']]);
  $canManage=$account&&canManageEvent($account+['id'=>$user],$id);
  $assignment=($account&&!$canManage)?
   one('SELECT version FROM desks WHERE event_id=? AND user_id=? FOR SHARE',[$id,$user]):null;
  if(!$account||(!$canManage&&!$assignment)||($recovery&&!standard())||
   (!standard()&&[$id,(int)$event['pin_epoch'],(int)$assignment['version']]!==
    [$_SESSION['pin_event'],$_SESSION['pin_epoch'],$_SESSION['pin_version']]))
   return null;
  if($recovery&&!one('SELECT 1 FROM desk_stations WHERE event_id=? AND user_id=? AND station=?',$keys)){
   if($scans)return null;
   return ['outcomes'=>[],'recovery'=>true];
  }
  query('INSERT INTO desk_stations(event_id,user_id,station,seen,pending) VALUES(?,?,?,clock_timestamp(),?)
   ON CONFLICT(event_id,user_id,station) DO UPDATE SET seen=excluded.seen,pending=excluded.pending',
   [...$keys,$pending-count($scans)]);
  $outcomes=[];
  foreach($scans as $scan){
   $scanKeys=[...$keys,$scan['key']];
   $receipt=one('SELECT outcome,person_id FROM desk_scan_receipts WHERE event_id=? AND user_id=? AND station=? AND scan=?',$scanKeys);
   $outcome=$receipt?$receipt['outcome']:recordDeskQueuedScan($id,$scan,$event);
   if(!$receipt)query('INSERT INTO desk_scan_receipts(event_id,user_id,station,scan,outcome,person_id) VALUES(?,?,?,?,?,?)',
    [...$scanKeys,$outcome,$outcome==='duplicate'?$scan['person']:null]);
   $result=['key'=>$scan['key'],'outcome'=>$outcome];
   if($outcome==='duplicate'&&!$recovery){
    $source=$receipt?$receipt['person_id']:$scan['person'];
    $badge=one('SELECT canonical.id FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
     JOIN ('.deskBadgePeople().') canonical ON canonical.person_key='.eventPersonKey().'
     WHERE p.event_id=? AND p.id=? AND p.eligible',[$id,$id,$source]);
    if($badge)$result['reprint']=url('badge',['e'=>$id,'person'=>$badge['id'],'stampa'=>1]);
   }
   $outcomes[]=$result;
  }
  $result=['outcomes'=>$outcomes];
  if($recovery)$result['recovery']=true;
  elseif(($_POST['roster']??null)==='1'){
   $result['roster']=[];
   foreach(query('SELECT id,badge FROM people WHERE event_id=? AND eligible',[$id]) as $person)
    $result['roster'][]=[hash('sha256',$person['badge']),(string)$person['id']];
  }
  return $result;
 });
 if($result===null)error(403,'Postazione non riconosciuta o accesso non disponibile. Usa lo stesso dispositivo e operatore.');
 header('Content-Type: application/json; charset=UTF-8');
 echo json_encode($result,JSON_THROW_ON_ERROR);
 exit;
}

function recordDeskQueuedScan(int $id,array $scan,?array $event=null): string {
 $identity=eventPersonKey();
 $person=one("SELECT p.id,p.badge,p.checked_in,$identity AS identity FROM people p
  LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.event_id=? AND p.id=? AND p.eligible FOR UPDATE OF p",
  [$id,$scan['person']]);
 if(!$person||!hash_equals(hash('sha256',$person['badge']),$scan['hash']))return 'invalid';
 if($person['checked_in']!==null||one("SELECT 1 FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND p.checked_in IS NOT NULL AND $identity=? LIMIT 1",[$id,$person['identity']]))return 'duplicate';
 $checkedAt=null;
 $archived=$event!==null&&flag($event['archived']);
 if($event!==null&&array_key_exists('at',$scan)){
  $at=$scan['at'];
  if(!is_int($at)||$at<=0||$at>floor(microtime(true)*1000)+5000)return 'invalid_time';
  $checkedAt=gmdate('Y-m-d\TH:i:s',intdiv($at,1000)).sprintf('.%03dZ',$at%1000);
  if($archived&&!one("SELECT 1 FROM events WHERE id=?
   AND (CAST(? AS timestamptz) AT TIME ZONE 'Europe/Rome')::date BETWEEN
    (start_at AT TIME ZONE 'Europe/Rome')::date AND (end_at AT TIME ZONE 'Europe/Rome')::date
   AND (archived_at IS NULL OR CAST(? AS timestamptz)<=archived_at)",[$id,$checkedAt,$checkedAt]))
   return 'invalid_time';
 }
 query('UPDATE people SET checked_in=coalesce(CAST(? AS timestamptz),clock_timestamp()) WHERE id=?',[$checkedAt,$person['id']]);
 if($archived&&$checkedAt!==null)
  query("SELECT gamification_award(event_id,identity_email,'checkin',checked_at=>CAST(? AS timestamptz))
   FROM gamification_people WHERE id=? AND eligible AND registered",[$checkedAt,$person['id']]);
 audit('desk-checkin',$id);
 return 'recorded';
}

function adminDeskStations(int $id): void {
 $event=adminScopedEvent($id);
 $stations=rows("SELECT s.station,u.name,s.seen,s.pending,s.seen>clock_timestamp()-interval '90 seconds' AS online,
  count(r.scan) FILTER (WHERE r.outcome='duplicate') AS duplicates,
  count(r.scan) FILTER (WHERE r.outcome IN ('invalid','invalid_time')) AS rejected
  FROM desk_stations s JOIN users u ON u.id=s.user_id
  LEFT JOIN desk_scan_receipts r USING(event_id,user_id,station)
  WHERE s.event_id=? GROUP BY s.event_id,s.user_id,s.station,u.name ORDER BY s.seen DESC",[$id]);
 $params=['e'=>$id];
 $body=heading('Stato postazioni',$event['title']).'<div class=toolbar>'.
  a('admin-event','Torna all’evento',$params).a('admin-desk-stations','Aggiorna riepilogo',$params,'button secondary').'</div>'.
  '<section class=surface><p>Una postazione è operativa se ha comunicato negli ultimi 90 secondi. Durante un’interruzione la coda indicata è l’ultima ricevuta, non quella in tempo reale.</p>';
 if(!$stations)$body.='<p>Nessuna postazione ha ancora sincronizzato la scansione rapida.</p>';
 else{
  $body.='<ul class=list>';
  foreach($stations as $station){
   $status=flag($event['desk_open'])&&!flag($event['archived'])&&flag($station['online'])?'Operativa':'Non raggiungibile o chiusa';
   $body.='<li><div><strong>'.h($station['name'].' · '.substr($station['station'],0,8)).'</strong>'.
    '<small>Ultimo contatto: '.h(formatEventTime($station['seen'])).'</small><small>'.
    h($station['pending']).' in attesa (ultimo dato) · '.h($station['duplicates']).' possibili duplicati · '.
    h($station['rejected']).' rifiutate</small></div><span class=pill>'.h($status).'</span></li>';
  }
  $body.='</ul>';
 }
 $body.='</section><section class=surface><h2>Ultimi possibili duplicati</h2>';
 $duplicates=rows("SELECT p.first_name,p.last_name,r.received,u.name,r.station
  FROM desk_scan_receipts r JOIN users u ON u.id=r.user_id
  LEFT JOIN people p ON p.event_id=r.event_id AND p.id=r.person_id
  WHERE r.event_id=? AND r.outcome='duplicate' ORDER BY r.received DESC LIMIT 30",[$id]);
 if(!$duplicates)$body.='<p>Nessun possibile duplicato segnalato.</p>';
 else{
  $body.='<ul class=list>';
  foreach($duplicates as $item)
   $body.='<li><div><strong>'.h($item['first_name']===null?'Biglietto non più disponibile':
    $item['first_name'].' '.$item['last_name']).'</strong><small>'.
    h($item['name'].' · '.substr($item['station'],0,8).' · '.formatEventTime($item['received'])).'</small></div></li>';
  $body.='</ul>';
 }
 page('Stato postazioni',$body.'</section>');
}
