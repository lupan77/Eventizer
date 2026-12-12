<?php
declare(strict_types=1);
defined('AMV') || exit;

// Cruscotto dal vivo dell'evento: per amministratori e Organizer dell'evento (rotta delegabile in management()).
const EVENT_LIVE_REFRESH_SECONDS=20;
const EVENT_LIVE_BUCKET_MINUTES=15;
const EVENT_LIVE_MAX_BUCKETS=48;
const EVENT_LIVE_RECENT=8;

function eventLiveData(array $event): array {
 $id=(int)$event['id'];
 $identity=eventPersonKey();
 $people=one("SELECT count(*) FILTER(WHERE confirmed) AS registered,count(*) FILTER(WHERE attended) AS arrivals,
  count(*) FILTER(WHERE attended AND NOT confirmed) AS walkins,
  count(*) FILTER(WHERE arrived>clock_timestamp()-interval '15 minutes') AS last15,
  count(*) FILTER(WHERE arrived>clock_timestamp()-interval '60 minutes') AS last60
  FROM (SELECT bool_or(p.registered AND p.eligible) AS confirmed,bool_or(p.checked_in IS NOT NULL) AS attended,
   min(p.checked_in) AS arrived
   FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.event_id=? GROUP BY $identity) stats",[$id]);
 $badges=eventDeskMetrics($id);
 $totem=(int)one("SELECT count(*) AS n FROM audit WHERE event_id=? AND action='totem-checkin'",[$id])['n'];
 $arrivals=(int)$people['arrivals'];
 $registered=(int)$people['registered'];
 $waitlist=waitlistOpen($event)?(int)one('SELECT count(*) AS n FROM event_waitlist
  WHERE event_id=? AND NOT expired AND offer_until IS NULL',[$id])['n']:null;
 $stations=one("SELECT count(*) AS total,count(*) FILTER(WHERE seen>clock_timestamp()-interval '90 seconds') AS online
  FROM desk_stations WHERE event_id=?",[$id]);
 $game=gamificationSettings($id);
 $gamification=null;
 if($game&&flag($game['enabled'])){
  $points=one('SELECT coalesce(sum(points),0) AS points,count(DISTINCT person_id) AS players FROM gamification_points WHERE event_id=?',[$id]);
  $gamification=['points'=>(int)$points['points'],'players'=>(int)$points['players']];
 }
 $contacts=(int)one('SELECT count(*) AS n FROM contacts WHERE event_id=?',[$id])['n'];
 return [
  'updated'=>(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('H:i:s'),
  'registered'=>$registered,
  'arrivals'=>$arrivals,
  'percent'=>$registered>0?(int)round(min($arrivals,$registered)*100/$registered):null,
  'capacity'=>$event['capacity']!==null?(int)$event['capacity']:null,
  'walkins'=>(int)$people['walkins'],
  'last15'=>(int)$people['last15'],
  'last60'=>(int)$people['last60'],
  'totem'=>min($totem,$arrivals),
  'desk'=>max(0,$arrivals-$totem),
  'printed'=>$badges['printed'],
  'delivered'=>$badges['delivered'],
  'queued'=>$badges['queued']+$badges['claimed'],
  'waitlist'=>$waitlist,
  'stations'=>['online'=>(int)$stations['online'],'total'=>(int)$stations['total']],
  'gamification'=>$gamification,
  'contacts'=>$contacts,
  'timeline'=>eventLiveTimeline($id),
  'recent'=>eventLiveRecent($id),
 ];
}

// Arrivi per quarto d'ora (ora italiana), dal primo check-in a ora, al massimo le ultime 12 ore.
function eventLiveTimeline(int $id): array {
 $identity=eventPersonKey();
 $minutes=EVENT_LIVE_BUCKET_MINUTES;
 $rows=rows("WITH arrivals AS (
   SELECT min(p.checked_in) AS arrived FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
   WHERE p.event_id=? AND p.checked_in IS NOT NULL GROUP BY $identity),
  bounds AS (SELECT date_bin(interval '$minutes minutes',min(arrived),timestamptz '2000-01-01 00:00:00+00') AS first,
   greatest(max(arrived),least(clock_timestamp(),max(arrived)+interval '6 hours')) AS last FROM arrivals),
  slots AS (SELECT generate_series(greatest(first,date_bin(interval '$minutes minutes',last,timestamptz '2000-01-01 00:00:00+00')
   -interval '".($minutes*(EVENT_LIVE_MAX_BUCKETS-1))." minutes'),last,interval '$minutes minutes') AS slot FROM bounds WHERE first IS NOT NULL)
  SELECT to_char(s.slot AT TIME ZONE 'Europe/Rome','HH24:MI') AS t,
   (SELECT count(*) FROM arrivals WHERE arrived>=s.slot AND arrived<s.slot+interval '$minutes minutes') AS n
  FROM slots s ORDER BY s.slot",[$id]);
 return array_map(fn($row)=>['t'=>$row['t'],'n'=>(int)$row['n']],$rows);
}

function eventLiveRecent(int $id): array {
 $rows=rows('SELECT first_name,last_name,company,checked_in FROM ('.deskBadgePeople().') arrived
  ORDER BY checked_in DESC LIMIT '.EVENT_LIVE_RECENT,[$id]);
 $zone=new DateTimeZone('Europe/Rome');
 return array_map(fn($row)=>[
  'name'=>trim($row['first_name'].' '.$row['last_name']),
  'company'=>(string)$row['company'],
  'time'=>(new DateTimeImmutable($row['checked_in']))->setTimezone($zone)->format('H:i'),
 ],$rows);
}

function adminEventLive(int $id): void {
 $event=adminScopedEvent($id);
 if(isset($_GET['dati'])){
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode(eventLiveData($event),JSON_THROW_ON_ERROR);
  return;
 }
 $params=['e'=>$id];
 $data=eventLiveData($event);
 $tile=fn(string $key,string $label,string $hint='')=>'<div class=live-tile data-live-tile="'.$key.'"><dt>'.h($label).'</dt>'.
  '<dd data-live="'.$key.'">–</dd>'.($hint!==''?'<p class=live-hint data-live-hint="'.$key.'">'.h($hint).'</p>':'').'</div>';
 $body=heading('Cruscotto dal vivo',$event['title']).
  '<div class="toolbar no-print">'.a('admin-event','Torna all’evento',$params).
  '<button type=button class="button secondary" data-live-fullscreen>Schermo intero</button>'.
  '<label class=live-privacy><input type=checkbox data-live-hide-names> Nascondi i nomi (monitor pubblico)</label></div>'.
  '<section class="surface live-board" data-live-board data-live-url="'.h(url('admin-event-live',$params+['dati'=>1])).'" '.
  'data-live-refresh="'.EVENT_LIVE_REFRESH_SECONDS.'">'.
  '<p class="live-status" role=status><span class=live-dot aria-hidden=true></span> <span data-live-status>Aggiornato alle '.h($data['updated']).'</span></p>'.
  '<div class=live-hero><div class=live-gauge><svg viewBox="0 0 120 120" aria-hidden=true><circle class=live-gauge-bg cx=60 cy=60 r=52 />'.
  '<circle class=live-gauge-fg cx=60 cy=60 r=52 data-live-gauge /></svg><div class=live-gauge-text><strong data-live="percent">–</strong>'.
  '<span>presenti</span></div></div>'.
  '<dl class=live-tiles>'.
  $tile('arrivals','Arrivati','').
  $tile('registered','Iscritti confermati','').
  $tile('last15','Ultimi 15 minuti','').
  $tile('last60','Ultima ora','').
  '</dl></div>'.
  '<div class=live-grid>'.
  '<section class=live-panel><h2>Arrivi ogni '.EVENT_LIVE_BUCKET_MINUTES.' minuti</h2><div class=live-chart data-live-chart role=img aria-label="Grafico degli arrivi"></div>'.
  '<p class="muted live-empty" data-live-chart-empty hidden>Ancora nessun arrivo.</p></section>'.
  '<section class=live-panel><h2>Ultimi arrivi</h2><ol class=live-recent data-live-recent></ol>'.
  '<p class="muted live-empty" data-live-recent-empty hidden>Ancora nessun arrivo.</p></section>'.
  '</div>'.
  '<dl class="live-tiles live-tiles-small">'.
  $tile('desk','Check-in al desk').
  $tile('totem','Check-in al totem').
  $tile('walkins','Presenti non iscritti').
  $tile('printed','Etichette stampate').
  $tile('queued','Etichette da stampare').
  $tile('stations','Postazioni desk attive').
  $tile('waitlist','In lista d’attesa').
  $tile('contacts','Contatti raccolti dagli sponsor').
  $tile('gamification','Punti gamification').
  '</dl>'.
  '<p class=live-error role=alert data-live-error hidden>Aggiornamento non riuscito: riprovo tra poco. I numeri mostrati potrebbero non essere aggiornati.</p>'.
  '<script type="application/json" data-live-initial>'.json_encode($data,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>'.
  '</section>';
 $GLOBALS['live_assets']=true;
 page('Cruscotto dal vivo',$body);
}
