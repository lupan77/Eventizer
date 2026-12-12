<?php
declare(strict_types=1);
defined('AMV') || exit;

const GAMIFICATION_RULES=[
 'checkin'=>['Check-in all’evento','Registra il tuo arrivo al desk.',5],
 'sponsor'=>['Rubrica sponsor','Fatti inserire nella rubrica di uno sponsor. Vale una volta per sponsor.',10],
 'feedback'=>['Feedback sull’evento','Invia il questionario dell’evento: il voto non influisce sui punti.',10],
 'explore'=>['Esplora l’evento','Entra nella rubrica di 2 sponsor e registra l’ingresso a 2 sessioni con punti.',15],
 'tracks'=>['Fuori dal tuo track','Registra l’ingresso a 2 sessioni con punti di track diversi.',0],
 'afternoon'=>['Anche nel pomeriggio','Registra l’ingresso a una sessione con punti al mattino e una al pomeriggio.',0],
 'passport'=>['Passaporto sponsor','Fatti inserire nella rubrica di 4 sponsor diversi.',0],
];

function gamificationSettings(int $eventId): ?array {
 return one('SELECT enabled,scores FROM gamification_settings WHERE event_id=?',[$eventId]);
}

function gamificationSessions(array $event): array {
 if(!$event['agenda']||$event['sessionize_id']==='')return [];
 $agenda=json_decode($event['agenda'],true,512,JSON_THROW_ON_ERROR);
 $rooms=array_column(sessionizeList($agenda['rooms']??null),'name','id');
 $tracks=agendaTrackLabels($agenda);
 $sessions=[];
 foreach(sessionizeList($agenda['sessions']??null) as $session){
  $id=agendaSessionId($session);
  $start=agendaTime($session['startsAt']??null);
  if($id===null||!$start||!empty($session['isServiceSession']))continue;
  $name=(string)($session['title']??'');
  if($name==='')continue;
  $trackIds=[];
  foreach(is_array($session['categoryItems']??null)?$session['categoryItems']:[] as $category)
   if((is_string($category)||is_int($category))&&isset($tracks[$category]))$trackIds[]=(string)$category;
  $sessions[$id]=['name'=>$name,'room'=>(string)($rooms[$session['roomId']??'']??''),
   'start'=>$start,'period'=>(int)$start->format('G')<12?'morning':'afternoon','tracks'=>array_unique($trackIds)];
 }
 uasort($sessions,fn($a,$b)=>$a['start']<=>$b['start']?:strcmp($a['name'],$b['name']));
 return $sessions;
}

function gamificationSessionScores(array $event): array {
 return array_column(rows('SELECT session_id,points FROM gamification_sessions WHERE event_id=? AND source=?',
  [$event['id'],$event['sessionize_id']]),'points','session_id');
}

function gamificationScore(mixed $value): int {
 if(!is_string($value)||!preg_match('/\A(?:[0-9]{1,3}|1000)\z/D',$value))
  throw new DomainException('Inserisci un punteggio da 0 a 1000.');
 return (int)$value;
}

function adminGamification(int $id,bool $isPost): void {
 $event=adminScopedEvent($id);
 if(flag($event['test_only']))error(404,'Gamification non disponibile.');
 $params=['e'=>$id];
 $archived=flag($event['archived']);
 if($isPost){
  if($archived)error(409,'L’evento è archiviato.');
  $enabled=field('enabled',1)==='1';
  $scores=[];
  foreach(GAMIFICATION_RULES as $key=>$_)$scores[$key]=gamificationScore($_POST['points'][$key]??null);
  $posted=$_POST['sessions']??[];
  if(!is_array($posted))throw new DomainException('Punteggi delle sessioni non validi.');
  atomic(function()use($id,$enabled,$scores,$posted){
   $current=one('SELECT id,archived,agenda,sessionize_id FROM events WHERE id=? FOR UPDATE',[$id]);
   if(!$current||flag($current['archived']))throw new DomainException('Evento non modificabile.');
   if(field('source',150)!==$current['sessionize_id'])
    throw new DomainException('L’agenda è cambiata. Riapri la configurazione.');
   $available=gamificationSessions($current);
   if(array_diff_key($posted,$available)||array_diff_key($available,$posted))
    throw new DomainException('Le sessioni inviate non corrispondono all’agenda. Riapri la configurazione.');
   query('INSERT INTO gamification_settings(event_id,enabled,scores) VALUES(?,?,CAST(? AS jsonb))
    ON CONFLICT(event_id) DO UPDATE SET enabled=excluded.enabled,scores=excluded.scores',
    [$id,$enabled?'true':'false',json_encode($scores,JSON_THROW_ON_ERROR)]);
   foreach($posted as $session=>$value){
    if(gamificationScore($value)===0){
     query('DELETE FROM gamification_sessions WHERE event_id=? AND source=? AND session_id=?',
      [$id,$current['sessionize_id'],(string)$session]);
    }else{
     query('INSERT INTO gamification_sessions(event_id,source,session_id,points) VALUES(?,?,?,?)
      ON CONFLICT(event_id,source,session_id) DO UPDATE SET points=excluded.points',
      [$id,$current['sessionize_id'],(string)$session,(int)$value]);
    }
   }
   audit($enabled?'configura gamification':'disattiva gamification',$id);
  });
  flash('Impostazioni Gamification salvate.');
  amvRedirect('admin-gamification',$params);
 }
 $settings=gamificationSettings($id);
 $body=heading('Gamification',$event['title']);
 if(!$archived){
  $scores=$settings?json_decode($settings['scores'],true,512,JSON_THROW_ON_ERROR):[];
  $body.='<section class="surface setup"><h2>Impostazioni</h2><p>Le modifiche valgono per le attività future. '.
   'Usa 0 per disattivare un accredito o una missione.</p>'.post('admin-gamification',$params).
   '<input type=hidden name=source value="'.h($event['sessionize_id']).'">'.
   check('Abilita Gamification','enabled',flag($settings['enabled']??false));
  foreach(GAMIFICATION_RULES as $key=>[$name,$description,$default])
   $body.=in($name.' — '.$description,'points['.$key.']',(string)($scores[$key]??$default),'number',true,'min=0 max=1000');
  $body.='<h3>Punti per le sessioni</h3>';
  $sessions=gamificationSessions($event);
  $saved=gamificationSessionScores($event);
  if(!$sessions)$body.='<p>Nessuna sessione disponibile nell’agenda Sessionize.</p>';
  foreach($sessions as $key=>$session)
   $body.=in(gamificationSessionLabel($session),'sessions['.$key.']',(string)($saved[$key]??0),'number',true,'min=0 max=1000');
  $body.=button('Salva impostazioni').'</form></section>';
 }
 $body.=gamificationRanking((int)$event['id'],null,true);
 page('Gamification',$body);
}

function gamificationSessionLabel(array $session): string {
 return $session['name'].' · '.$session['start']->format('d/m/Y H:i').($session['room']!==''?' · '.$session['room']:'');
}

function recordGamificationSession(int $eventId,string $sessionId,string $source,string $badge): int {
 return atomic(function()use($eventId,$sessionId,$source,$badge){
  $current=lockOpenDesk($eventId);
  $session=gamificationSessions($current)[$sessionId]??null;
  if($source!==$current['sessionize_id']||!$session||!flag(gamificationSettings($eventId)['enabled']??false)||
   !isset(gamificationSessionScores($current)[$sessionId]))throw new DomainException('Sessione non più disponibile.');
  $person=one("SELECT g.identity_email FROM people p JOIN gamification_people g ON g.id=p.id
   WHERE p.event_id=? AND p.badge=? AND p.eligible AND p.registered AND p.checked_in IS NOT NULL
   AND g.identity_email<>'' FOR SHARE OF p",[$eventId,$badge]);
  if(!$person)throw new DomainException('Badge non valido o check-in all’evento mancante.');
  return (int)one("SELECT gamification_award(?,?,'session',?,?,?,?,ARRAY(
   SELECT jsonb_array_elements_text(CAST(? AS jsonb)))) AS points",
   [$eventId,$person['identity_email'],$sessionId,$session['name'],$source,$session['period'],
    json_encode(array_values($session['tracks']),JSON_THROW_ON_ERROR)])['points'];
 });
}

function deskGamification(array $event,bool $isPost): void {
 $id=(int)$event['id'];
 if(!flag(gamificationSettings($id)['enabled']??false))error(404,'Gamification non disponibile.');
 $params=['e'=>$id];
 $selected=$_GET['session']??'';
 if(!is_string($selected))error(400,'Sessione non valida.');
 $sessions=array_intersect_key(gamificationSessions($event),gamificationSessionScores($event));
 if($selected!==''&&!isset($sessions[$selected]))error(404,'Sessione non disponibile.');
 $body=heading('Ingressi alle sessioni',$event['title']);
 if($selected===''){
  if($isPost)error(405,'Seleziona una sessione prima di scansionare.');
  $body.='<section class=surface><h2>Scegli una sessione</h2><ul class=list>';
  foreach($sessions as $key=>$session)
   $body.='<li>'.a('desk-gamification',gamificationSessionLabel($session),$params+['session'=>$key]).'</li>';
  $body.='</ul>'.(!$sessions?'<p>Nessuna sessione assegna punti.</p>':'').'</section>';
 }else{
  if($isPost){
   $code=badgeCode(field('code',100));
   if($code===null)throw new DomainException('Codice QR Eventizer non valido.');
   $points=recordGamificationSession($id,$selected,field('source',150),$code);
   flash($points>0?'Ingresso registrato. +'.$points.' punti.':'Ingresso già registrato.');
   amvRedirect('desk-gamification',$params+['session'=>$selected]);
  }
  $form=post('desk-gamification',$params+['session'=>$selected]).
   '<input type=hidden name=source value="'.h($event['sessionize_id']).'">'.
   deskBadgeCodeInput().button('Registra ingresso').'</form>';
  $body.='<h2>'.h(gamificationSessionLabel($sessions[$selected])).'</h2>'.
   '<p>'.a('desk-gamification','Cambia sessione',$params).'</p>'.deskScanner($form);
 }
 page('Ingressi alle sessioni',$body);
}

function gamificationRankRows(int $eventId,?int $personId,bool $admin=false): array {
 return rows("WITH totals AS (
  SELECT person_id,sum(points) AS total FROM gamification_points WHERE event_id=? GROUP BY person_id
 ), ranked AS (
  SELECT t.person_id,rank() OVER (ORDER BY t.total DESC) AS place,t.total,p.first_name,
   CASE WHEN CAST(? AS boolean) OR p.id=? THEN p.last_name ELSE '***' END AS last_name
  FROM totals t JOIN gamification_people p ON p.id=t.person_id
  WHERE (CAST(? AS boolean) OR EXISTS(SELECT 1 FROM gamification_leaderboard l
   WHERE l.event_id=p.event_id AND l.person_id=p.id))
   AND EXISTS(SELECT 1 FROM gamification_people active WHERE active.event_id=p.event_id
    AND active.identity_email=p.identity_email AND active.eligible AND active.registered)
 )
 SELECT * FROM ranked WHERE place<=? OR person_id=? ORDER BY place,person_id",
 [$eventId,$admin?'true':'false',$personId??0,$admin?'true':'false',$admin?100:10,$personId??0]);
}

function gamificationRanking(int $eventId,?int $personId,bool $admin=false): string {
 $scores=gamificationRankRows($eventId,$personId,$admin);
 $body='<section class=surface><h2>Classifica</h2>';
 if($admin)$body.='<p>Prime 100 posizioni, inclusi i partecipanti non visibili nella classifica dell’evento.</p>';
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
 if($isPost){
  if(!$ranking)error(405,'Operazione non disponibile.');
  $join=field('join',1);
  if(!in_array($join,['0','1'],true))throw new DomainException('Preferenza di classifica non valida.');
  atomic(function()use($join,$id,$person){
   if(!one('SELECT 1 FROM gamification_settings WHERE event_id=? AND enabled FOR SHARE',[$id]))
    throw new DomainException('Gamification non disponibile.');
   if($join==='1')query('INSERT INTO gamification_leaderboard(event_id,person_id) VALUES(?,?) ON CONFLICT DO NOTHING',[$id,$person]);
   else query('DELETE FROM gamification_leaderboard WHERE event_id=? AND person_id=?',[$id,$person]);
  });
  amvRedirect('participant-gamification-ranking',$params);
 }
 $GLOBALS['event_assets']=true;
 $body='<article class="participant-area booking-detail">'.participantEventHeader($event,'points');
 if($ranking){
  $joined=one('SELECT 1 FROM gamification_leaderboard WHERE event_id=? AND person_id=?',[$id,$person])!==null;
  $body.='<div class=toolbar>'.a('participant-gamification','Torna al saldo punti',$params).'</div>'.
   '<section class=surface><p>La partecipazione alla classifica è facoltativa. Gli altri iscritti vedono solo il tuo nome, '.
   'il cognome coperto da tre asterischi e il totale dei punti.</p>'.post('participant-gamification-ranking',$params).
   '<button name=join value='.($joined?'0>Smetti di comparire':'1>Partecipa alla classifica').'</button></form></section>'.
   gamificationRanking($id,$person);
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
  $scores=json_decode($settings['scores'],true,512,JSON_THROW_ON_ERROR);
  $rules=GAMIFICATION_RULES;
  if(array_intersect_key(gamificationSessions($event),gamificationSessionScores($event)))$scores['session']=1;
  $rules['session']=['Ingresso alle sessioni','Fai scansionare il badge all’ingresso delle sessioni che assegnano punti.'];
  $body.='<section class=surface><h2>Missioni</h2><ul class=list>';
  $shown=false;
  foreach($rules as $key=>[$name,$description]){
   if(empty($scores[$key])&&!isset($totals[$key]))continue;
   $shown=true;
   $progress=match($key){
    'explore'=>'Sponsor '.min(2,$counts['sponsor']??0).'/2 · Sessioni '.min(2,$counts['session']??0).'/2',
    'passport'=>'Sponsor '.min(4,$counts['sponsor']??0).'/4',
    default=>'',
   };
   $body.='<li><div><strong>'.h($name).'</strong><p class=description>'.h($description).
    ($progress!==''?'<br>'.h($progress):'').'</p></div><strong>'.
    ($totals[$key]??0).' punti</strong></li>';
  }
  $body.='</ul>'.(!$shown?'<p>Non ci sono ancora missioni attive.</p>':'').'</section>';
  if($earned){
   $body.='<section class=surface><h2>Storico accrediti</h2><ul class=list>';
   foreach($earned as $row){
    $key=$row['kind']==='mission'?$row['target']:$row['kind'];
    $body.='<li><div>'.h($rules[$key][0].($row['label']!==''?' · '.$row['label']:'')).'</div><strong>+'.
     h($row['points']).' punti</strong></li>';
   }
   $body.='</ul></section>';
  }
 }
 page($ranking?'Classifica':'Saldo punti',$body.'</article>',['noindex'=>true]);
}
