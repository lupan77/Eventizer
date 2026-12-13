<?php
declare(strict_types=1);
defined('AMV') || exit;

const GAMIFICATION_RULES=[
 'checkin'=>['Check-in all’evento','Registra il tuo arrivo al desk. L’accredito è automatico.'],
 'sponsor'=>['Rubrica Sponsor','Fatti inserire nella rubrica di uno sponsor.'],
 'feedback'=>['Feedback sull’evento','Invia il questionario dell’evento.'],
 'explore'=>['Esplora l’evento','Entra nella rubrica di 2 sponsor e accedi a 2 track.'],
 'tracks'=>['Fuori dal track','Registra la presenza a 2 track diverse.'],
 'afternoon'=>['Anche nel pomeriggio','Registra la presenza a una track nel pomeriggio.'],
 'passport'=>['Passaporto Sponsor','Fatti inserire nella rubrica di 4 sponsor diversi.'],
 'all_rooms'=>['Tutte per uno','Accedi a tutte le sale scansionando i QR all’ingresso'],
];

function gamificationSettings(int $eventId): ?array {
 return one('SELECT enabled,room_source,room_ids,scores FROM gamification_settings WHERE event_id=?',[$eventId]);
}

function gamificationScores(?array $settings): array {
 return json_decode($settings['scores']??one('SELECT gamification_scores() AS scores')['scores'],true,512,JSON_THROW_ON_ERROR);
}

function gamificationScore(mixed $value): int {
 if(!is_string($value)||!preg_match('/\A(?:[0-9]{1,3}|1000)\z/',$value))
  throw new DomainException('Inserisci un punteggio intero da 0 a 1000.');
 return (int)$value;
}

function gamificationRooms(array $event): array {
 if(!$event['agenda']||$event['sessionize_id']==='')return [];
 $agenda=json_decode($event['agenda'],true,512,JSON_THROW_ON_ERROR);
 $rooms=[];
 foreach(sessionizeList($agenda['rooms']??null) as $room){
  $id=$room['id']??null;
  $name=$room['name']??null;
  if((is_int($id)||is_string($id))&&(string)$id!==''&&is_string($name)&&trim($name)!=='')$rooms[$id]=$name;
 }
 uasort($rooms,'strnatcasecmp');
 return $rooms;
}

function gamificationEnabledRooms(array $event,?array $settings): array {
 if(($settings['room_source']??null)!==$event['sessionize_id'])return [];
 return array_intersect_key(gamificationRooms($event),array_flip(json_decode($settings['room_ids'],true,512,JSON_THROW_ON_ERROR)));
}

function adminGamification(int $id,bool $isPost): void {
 $event=adminScopedEvent($id);
 if(flag($event['test_only']))error(404,'Gamification non disponibile.');
 $params=['e'=>$id];
 $archived=flag($event['archived']);
 $resetParams=$params+['azzera'=>1];
 if(($_GET['azzera']??null)==='1'){
  if($archived)error(409,'L’evento è archiviato.');
  if($isPost){
   if(($_POST['action']??null)!=='reset')error(400,'Conferma l’azzeramento della classifica Gamification.');
   atomic(function()use($id){
    $current=one('SELECT archived FROM events WHERE id=? FOR UPDATE',[$id]);
    if(!$current||flag($current['archived']))throw new DomainException('Evento non modificabile.');
    // Wait for in-flight awards and block new awards until the reset commits.
    one('SELECT event_id FROM gamification_settings WHERE event_id=? FOR UPDATE',[$id]);
    query('DELETE FROM gamification_points WHERE event_id=?',[$id]);
    query('DELETE FROM gamification_room_visits WHERE event_id=?',[$id]);
    query('DELETE FROM gamification_sponsor_visits WHERE event_id=?',[$id]);
    audit('classifica gamification azzerata',$id);
   });
   flash('Classifica Gamification azzerata.');
   amvRedirect('admin-gamification',$params);
  }
  $title='Azzera classifica Gamification';
  page($title,heading($title,$event['title']).'<section class="surface setup">'.
   '<p>Verranno eliminati definitivamente i punti, le missioni completate e i progressi delle visite a sale e sponsor. '.
   'Iscrizioni, check-in al desk, impostazioni Gamification e statistiche Referral non verranno modificati.</p>'.
   post('admin-gamification',$resetParams).
   '<div class=row>'.a('admin-gamification','Annulla',$params,'button secondary').
   '<button class=danger name=action value=reset>Conferma azzeramento</button></div></form></section>');
  return;
 }
 if($isPost){
  if($archived)error(409,'L’evento è archiviato.');
  $enabled=field('enabled',1)==='1';
  $points=$_POST['points']??null;
  if(!is_array($points))throw new DomainException('Punteggi non validi.');
  $scores=[];
  foreach(GAMIFICATION_RULES as $key=>$_)$scores[$key]=gamificationScore($points[$key]??null);
  $posted=$_POST['rooms']??[];
  if(!is_array($posted)||!array_is_list($posted))throw new DomainException('Selezione delle sale non valida.');
  atomic(function()use($id,$enabled,$posted,$scores){
   $current=one('SELECT id,archived,agenda,sessionize_id FROM events WHERE id=? FOR UPDATE',[$id]);
   if(!$current||flag($current['archived']))throw new DomainException('Evento non modificabile.');
   if(field('source',150)!==$current['sessionize_id'])
    throw new DomainException('L’agenda è cambiata. Riapri la configurazione.');
   $available=gamificationRooms($current);
   foreach($posted as $room)
    if(!is_string($room)||!isset($available[$room]))
     throw new DomainException('Le sale selezionate non corrispondono all’agenda. Riapri la configurazione.');
   query('INSERT INTO gamification_settings(event_id,enabled,room_source,room_ids,scores)
    VALUES(?,?,?,CAST(? AS jsonb),CAST(? AS jsonb))
    ON CONFLICT(event_id) DO UPDATE SET enabled=excluded.enabled,room_source=excluded.room_source,room_ids=excluded.room_ids,scores=excluded.scores',
    [$id,$enabled?'true':'false',$current['sessionize_id'],json_encode(array_values(array_unique($posted)),JSON_THROW_ON_ERROR),
     json_encode($scores,JSON_THROW_ON_ERROR)]);
   audit($enabled?'configura gamification':'disattiva gamification',$id);
  });
  flash('Impostazioni Gamification salvate.');
  amvRedirect('admin-gamification',$params);
 }
 $settings=gamificationSettings($id);
 $body=heading('Gamification',$event['title']);
 if(!$archived){
  $scores=gamificationScores($settings);
  $body.='<section class="surface setup"><h2>Impostazioni</h2><p>Le modifiche valgono per le attività future.</p>'.
   post('admin-gamification',$params).
   '<input type=hidden name=source value="'.h($event['sessionize_id']).'">'.
   check('Abilita Gamification','enabled',flag($settings['enabled']??false));
  $body.='<h3>Track / sale abilitate</h3><p>Per le missioni, ogni sala conta come una track. '.
   'Le scansioni non assegnano punti per le singole sessioni.</p>';
  $rooms=gamificationRooms($event);
  $enabledRooms=gamificationEnabledRooms($event,$settings);
  if(!$rooms)$body.='<p>Nessuna sala disponibile nell’agenda Sessionize.</p>';
  foreach($rooms as $key=>$name)
   $body.='<label class=toggle><input type=checkbox name="rooms[]" value="'.h($key).'" '.
    (isset($enabledRooms[$key])?'checked':'').'>'.h($name).'</label>';
  $body.='<h3>Accrediti e missioni</h3><p>Usa 0 per disattivare un accredito o una missione.</p>';
  foreach(GAMIFICATION_RULES as $key=>[$name,$description])
   $body.=in($name.' — '.$description,'points['.$key.']',(string)$scores[$key],'number',true,'min=0 max=1000 step=1');
  $body.=button('Salva impostazioni').'</form></section>';
  if(flag($settings['enabled']??false)){
   $body.='<section class=surface><h2>QR da stampare per sala</h2>'.
    '<p>Stampa un codice fisso per ogni sala abilitata. È valido durante l’evento.</p>';
   if(!$enabledRooms)$body.='<p>Nessuna sala abilitata.</p>';
   else{
    $body.='<ul class=list>';
    foreach($enabledRooms as $room=>$name)
     $body.='<li><div>'.h($name).'</div>'.
      a('admin-gamification-room','Apri QR da stampare',$params+['sala'=>$room],'button secondary').'</li>';
    $body.='</ul>';
   }
   $body.='</section>';
  }
 }
 $body.=gamificationRanking((int)$event['id'],null,true);
 if(!$archived)$body.='<div class=profile-preference>'.
  a('admin-gamification','Azzera classifica Gamification',$resetParams).'</div>';
 page('Gamification',$body);
}

function gamificationRoomCode(array $event,string $room): string {
 global $cfg;
 return hash_hmac('sha256',json_encode(['gamification-room',(int)$event['id'],$event['sessionize_id'],$room],JSON_THROW_ON_ERROR),$cfg['secret']);
}

function gamificationRoomParameter(): string {
 $code=$_GET['sala']??null;
 if(!is_string($code)||!preg_match('/\A[0-9a-f]{64}\z/',$code))error(404,'Codice sala non valido.');
 return $code;
}

function gamificationFindRoom(array $event,array $rooms,string $code): ?string {
 foreach($rooms as $id=>$_)
  if(hash_equals(gamificationRoomCode($event,(string)$id),$code))return (string)$id;
 return null;
}

function gamificationRoomSvg(string $url,string $name): string {
 $svg='<svg xmlns="http://www.w3.org/2000/svg" width="160mm" height="180mm" viewBox="0 0 640 720" role="img">'.
  '<title>'.h($name).'</title><rect width="640" height="720" fill="#fff"/>'.
  '<image x="120" y="24" width="400" height="400" href="data:image/png;base64,'.base64_encode(qrPng($url,16)).'"/>'.
  '<g text-anchor="middle" fill="#000" font-family="sans-serif">';
 $extra=mb_strlen($name)>22?' textLength="568" lengthAdjust="spacingAndGlyphs"':'';
 return $svg.'<text x="320" y="470" font-size="36"'.$extra.'>'.h($name).'</text></g></svg>';
}

function outputGamificationRoomQr(int $eventId): never {
 $event=adminScopedEvent($eventId);
 $settings=gamificationSettings($eventId);
 if(flag($event['archived'])||flag($event['test_only'])||!flag($settings['enabled']??false))
  error(404,'QR della sala non disponibile.');
 $id=$_GET['sala']??null;
 $rooms=gamificationEnabledRooms($event,$settings);
 if(!is_string($id)||!isset($rooms[$id]))error(404,'Sala non disponibile.');
 $params=['e'=>$eventId,'sala'=>gamificationRoomCode($event,$id)];
 $origin=campaignSettings()['origin']?:PRODUCT_URL;
 $link=$origin.substr(url('participant-gamification-room',$params),strlen(portalBase()));
 header('Content-Type: image/svg+xml; charset=utf-8');
 header('Content-Disposition: inline; filename="eventizer-qr-sala.svg"');
 echo gamificationRoomSvg($link,$rooms[$id]);
 exit;
}

function gamificationRoomCandidate(array $event,string $code,int $now): array {
 $settings=gamificationSettings((int)$event['id']);
 if(flag($event['archived'])||flag($event['test_only'])||!flag($settings['enabled']??false))
  throw new DomainException('Gamification non disponibile.');
 if(flag($event['manually_completed'])||$now>=strtotime($event['end_at']))
  throw new DomainException('L’evento è concluso.');
 if($now<strtotime($event['start_at']))throw new DomainException('L’evento non è ancora iniziato.');
 $rooms=gamificationEnabledRooms($event,$settings);
 $room=gamificationFindRoom($event,$rooms,$code);
 if($room===null)throw new DomainException('Sala non abilitata o QR non più valido.');
 return ['id'=>$room,'name'=>$rooms[$room],'enabled'=>array_map('strval',array_keys($rooms))];
}

function gamificationCheckedIn(int $eventId,string $identity,bool $lock=false): bool {
 [$owner,$args]=participantBookingOwner($identity);
 return one('SELECT 1 FROM people p WHERE p.event_id=? AND p.eligible AND p.registered AND p.checked_in IS NOT NULL
  AND '.$owner.' ORDER BY p.id LIMIT 1'.($lock?' FOR SHARE OF p':''),[$eventId,...$args])!==null;
}

function recordGamificationRoom(int $eventId,string $identity,string $code): int {
 return atomic(function()use($eventId,$identity,$code){
  $current=one('SELECT * FROM events WHERE id=? FOR SHARE',[$eventId]);
  if(!$current)throw new DomainException('Evento non disponibile.');
  $room=gamificationRoomCandidate($current,$code,time());
  if(!gamificationCheckedIn($eventId,$identity,true))throw new DomainException('Fai prima il check-in all’evento.');
  return (int)one("SELECT gamification_award(?,?,'room',?,?,ARRAY(
   SELECT jsonb_array_elements_text(CAST(? AS jsonb)))) AS points",
   [$eventId,$identity,$room['id'],$room['name'],json_encode($room['enabled'],JSON_THROW_ON_ERROR)])['points'];
 });
}

function participantGamificationRoom(array $event,array $account,bool $isPost): void {
 $id=(int)$event['id'];
 $params=['e'=>$id];
 $code=gamificationRoomParameter();
 if($isPost){
  $points=recordGamificationRoom($id,$account['identity_email'],$code);
  flash('Presenza in sala registrata.'.($points>0?' +'.$points.' punti.':''));
  amvRedirect('participant-gamification',$params);
 }
 $room=gamificationRoomCandidate($event,$code,time());
 if(!gamificationCheckedIn($id,$account['identity_email']))error(403,'Fai prima il check-in all’evento.');
 page('Registra partecipazione',heading('Registra partecipazione',$event['title']).
  '<section class="surface setup"><h2>'.h($room['name']).'</h2><p>La presenza in sala contribuisce alle missioni dell’evento.</p>'.
  post('participant-gamification-room',$params+['sala'=>$code]).
  button('Registra partecipazione').'</form>'.
  '<p>'.a('participant-gamification','Torna al saldo punti',$params).'</p></section>',['noindex'=>true]);
}

function gamificationRankRows(int $eventId,?int $personId,bool $admin=false): array {
 return rows("WITH totals AS (
  SELECT person_id,sum(points) AS total,max(earned_at) AS reached_at
  FROM gamification_points WHERE event_id=? GROUP BY person_id
 ), ranked AS (
  SELECT t.person_id,rank() OVER (ORDER BY t.total DESC,t.reached_at) AS place,t.total,p.first_name,
   CASE WHEN CAST(? AS boolean) OR p.id=? THEN p.last_name ELSE '***' END AS last_name
  FROM totals t JOIN gamification_people p ON p.id=t.person_id
  WHERE EXISTS(SELECT 1 FROM gamification_people active WHERE active.event_id=p.event_id
    AND active.identity_email=p.identity_email AND active.eligible AND active.registered)
 )
 SELECT * FROM ranked WHERE place<=? OR person_id=? ORDER BY place,person_id",
 [$eventId,$admin?'true':'false',$personId??0,$admin?100:10,$personId??0]);
}

function gamificationRanking(int $eventId,?int $personId,bool $admin=false): string {
 $scores=gamificationRankRows($eventId,$personId,$admin);
 $body='<section class=surface><h2>Classifica</h2>';
 if($admin)$body.='<p>Prime 100 posizioni della classifica dell’evento.</p>';
 if(!$scores)return $body.'<p>Non ci sono ancora partecipanti in classifica.</p></section>';
 $body.='<ul class=list>';
 foreach($scores as $row){
  $name=h(trim($row['first_name'].' '.$row['last_name']));
  $own=(int)$row['person_id']===$personId;
  $body.='<li><div>'.h($row['place']).'º · '.($own?'<strong>'.$name.' (tu)</strong>':$name).
   '</div><strong>'.h($row['total']).' punti</strong></li>';
 }
 return $body.'</ul></section>';
}

function participantGamification(array $event,array $account,bool $ranking,bool $isPost): void {
 $id=(int)$event['id'];
 $settings=gamificationSettings($id);
 if(!flag($settings['enabled']??false))error(404,'Gamification non disponibile.');
 $params=['e'=>$id];
 $person=(int)one('SELECT gamification_person(?,?) AS id',[$id,$account['identity_email']])['id'];
 if(!$person)error(404,'Iscrizione non disponibile.');
 if($isPost)error(405,'Operazione non disponibile.');
 $GLOBALS['event_assets']=true;
 $body='<article class="participant-area booking-detail">'.participantEventHeader($event,'points');
 if($ranking){
  $body.=gamificationRanking($id,$person);
 }else{
  $earned=rows("SELECT kind,target,label,points FROM gamification_points
   WHERE event_id=? AND person_id=? ORDER BY earned_at DESC,kind,target",
   [$id,$person]);
  $totals=[];
  $counts=[];
  foreach($earned as $row){
   $key=$row['kind']==='mission'?$row['target']:$row['kind'];
   $totals[$key]=($totals[$key]??0)+(int)$row['points'];
   $counts[$key]=($counts[$key]??0)+1;
  }
  $place=null;
  foreach(gamificationRankRows($id,$person) as $row)if((int)$row['person_id']===$person)$place=$row['place'];
  $body.='<section class=surface><div class=section-head><h2>Hai '.array_sum($totals).' punti'.
   ($place!==null?' · '.h($place).'º posto':'').'</h2>'.
   a('participant-gamification-ranking','Vedi classifica',$params,'button secondary').'</div></section>';
  $scores=gamificationScores($settings);
  $rooms=gamificationEnabledRooms($event,$settings);
  $visited=(int)one('SELECT count(DISTINCT room_id) AS total FROM gamification_room_visits
   WHERE event_id=? AND person_id=? AND source=?',[$id,$person,$event['sessionize_id']])['total'];
  $body.='<section class=surface><h2>Missioni</h2><ul class=list>';
  foreach(GAMIFICATION_RULES as $key=>[$name,$description]){
   if(!isset($totals[$key])&&($scores[$key]===0||(!$rooms&&in_array($key,['explore','tracks','afternoon','all_rooms'],true))))continue;
   $progress=isset($totals[$key])?'':match($key){
    'explore'=>'Sponsor '.min(2,$counts['sponsor']??0).'/2 · Track '.min(2,$visited).'/2',
    'tracks'=>'Track '.min(2,$visited).'/2',
    'passport'=>'Sponsor '.min(4,$counts['sponsor']??0).'/4',
    default=>'',
   };
   $body.='<li><div><strong>'.h($name).'</strong><p class=description>'.h($description).
    ($progress!==''?'<br>'.h($progress):'').'</p></div><strong>'.
    (isset($totals[$key])?$totals[$key].' punti ottenuti':'+'.$scores[$key].' punti').'</strong></li>';
  }
  $body.='</ul></section>';
  if($earned){
   $body.='<section class=surface><h2>Storico accrediti</h2><ul class=list>';
   foreach($earned as $row){
    $key=$row['kind']==='mission'?$row['target']:$row['kind'];
    $name=$key==='session'?'Partecipazione alle sessioni':GAMIFICATION_RULES[$key][0];
    $body.='<li><div>'.h($name.($row['label']!==''?' · '.$row['label']:'')).'</div><strong>+'.
     h($row['points']).' punti</strong></li>';
   }
   $body.='</ul></section>';
  }
 }
 page($ranking?'Classifica':'Saldo punti',$body.'</article>',['noindex'=>true]);
}
