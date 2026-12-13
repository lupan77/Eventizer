<?php
declare(strict_types=1);
defined('AMV') || exit;

function loadSessionizeAgenda(string $id): array {
 if(!extension_loaded('curl'))throw new DomainException('Abilita cURL su PHP per Sessionize.');
 $handle=curl_init('https://sessionize.com/api/v2/'.rawurlencode($id).'/view/All');
 $data='';
 curl_setopt_array($handle,[CURLOPT_TIMEOUT=>9,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_FOLLOWLOCATION=>false,
  CURLOPT_HTTPHEADER=>['Accept: application/json'],
  CURLOPT_WRITEFUNCTION=>function($handle,string $chunk)use(&$data){
   if(strlen($data)+strlen($chunk)>5_000_000)return 0;
   $data.=$chunk;
   return strlen($chunk);
  }]);
 $ok=curl_exec($handle);
 $status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
 curl_close($handle);
 if(!$ok||$status<200||$status>=300)
  throw new DomainException('Sessionize non ha restituito l’agenda. Verifica che la vista All data sia pubblica.');
 try{$decoded=json_decode($data,false,64,JSON_THROW_ON_ERROR);}
 catch(JsonException $exception){throw new DomainException('Sessionize non ha restituito un documento JSON valido.');}
 if(!$decoded instanceof stdClass||!is_array($decoded->sessions??null)||
  array_filter($decoded->sessions,static fn($session)=>!$session instanceof stdClass))
  throw new DomainException('La risposta Sessionize non contiene le sessioni. Verifica la vista All data.');
 return get_object_vars($decoded);
}

function syncSessionizeAgenda(int $id,string $source,bool $automatic): bool {
 $attempt=one('UPDATE events SET agenda_attempted=clock_timestamp() WHERE id=? AND sessionize_id=? AND NOT archived'.
  ($automatic?" AND NOT test_only AND NOT manually_completed AND end_at>now()
   AND (agenda_attempted IS NULL OR agenda_attempted<=now()-interval '15 minutes')":"").
  ' RETURNING agenda_attempted,start_at,end_at',[$id,$source]);
 if(!$attempt)return false;
 $keys=[$id,$source,$attempt['agenda_attempted'],$attempt['start_at'],$attempt['end_at']];
 try{
  $data=loadSessionizeAgenda($source);
  validateSessionizeAgendaDates($data,$attempt);
 }catch(DomainException $exception){
  if(!query('UPDATE events SET agenda_sync_error=? WHERE id=? AND sessionize_id=? AND agenda_attempted=?
   AND start_at=? AND end_at=? AND NOT archived',[$exception->getMessage(),...$keys])->rowCount())return false;
  throw $exception;
 }
 return query('UPDATE events SET agenda=?,agenda_updated=clock_timestamp(),agenda_sync_error=NULL
  WHERE id=? AND sessionize_id=? AND agenda_attempted=? AND NOT archived AND start_at=? AND end_at=?',
  [json_encode($data,JSON_THROW_ON_ERROR),...$keys])->rowCount()===1;
}

function validateSessionizeAgendaDates(array $data,array $event): void {
 $zone=new DateTimeZone('Europe/Rome');
 $first=(new DateTimeImmutable($event['start_at']))->setTimezone($zone)->format('Y-m-d');
 $last=(new DateTimeImmutable($event['end_at']))->setTimezone($zone)->format('Y-m-d');
 foreach($data['sessions'] as $entry){
  $session=(array)$entry;
  foreach(['startsAt','endsAt'] as $field){
   $value=$session[$field]??null;
   if($value===null||$value==='')continue;
   $time=agendaTime($value)??throw new DomainException('Sessionize contiene una data di sessione non valida.');
   $day=$time->format('Y-m-d');
   if($day<$first||$day>$last)
    throw new DomainException('Sessionize contiene una sessione del '.$time->format('d/m/Y').
     ' fuori dalle date dell’evento. Verifica l’ID Sessionize e le date.');
  }
 }
}

function agendaAdmin(int $id,bool $save): void {
 $event=event($id);
 $source=$event['sessionize_id'];
 if($save){
  if(!$source)throw new DomainException('Imposta l’ID Sessionize nella scheda dell’evento.');
  if(flag($event['archived']))throw new DomainException('Ripristina l’evento prima di aggiornare l’agenda.');
  if(!syncSessionizeAgenda($id,$source,false))
   throw new DomainException('La configurazione o la sincronizzazione dell’evento è cambiata. Riapri la pagina.');
  flash('Agenda aggiornata.');
  amvRedirect('admin-agenda',['e'=>$id]);
 }
 $GLOBALS['event_assets']=true;
 $actions=($source&&!flag($event['archived']))?post('admin-agenda',['e'=>$id]).
  button('Aggiorna da Sessionize').'</form>':'<p>Imposta un endpoint All data nella scheda di un evento attivo.</p>';
 $status=$source?'<p>Ultimo aggiornamento riuscito: '.h($event['agenda_updated']?formatEventTime($event['agenda_updated']):'mai').'.</p>'.
  ($event['agenda_attempted']?'<p>Ultimo tentativo: '.h(formatEventTime($event['agenda_attempted'])).'.</p>':'').
  ($event['agenda_sync_error']?'<p class=alert>'.h($event['agenda_sync_error']).
   ($event['agenda_updated']?' L’ultima agenda valida resta disponibile.':'').'</p>':''):'';
 page('Agenda Sessionize',heading('Agenda Sessionize',$event['title']).'<div class=toolbar>'.a('admin-event','Torna all’evento',['e'=>$id]).
  '</div><section class="surface setup">'.$status.$actions.'</section>'.renderAgenda($event));
}

function sessionizeList(mixed $value): array {
 return is_array($value)?array_values(array_filter($value,'is_array')):[];
}

function agendaTime(mixed $value): ?DateTimeImmutable {
 if(!is_string($value)||!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}/',$value))return null;
 $zone=new DateTimeZone('Europe/Rome');
 try{
  $time=new DateTimeImmutable($value,$zone);
  return DateTimeImmutable::getLastErrors()===false?$time->setTimezone($zone):null;
 }
 catch(Exception $exception){return null;}
}

function agendaSessionId(array $session): ?string {
 $id=$session['id']??null;
 return (is_string($id)||is_int($id))&&preg_match('/\A[a-z0-9_-]{1,120}\z/i',(string)$id)?(string)$id:null;
}

function agendaTrackLabels(array $data): array {
 $tracks=[];
 foreach(sessionizeList($data['categories']??null) as $group){
  if(!preg_match('/\b(track|tracks|traccia|tracce|percorso|percorsi)\b/i',(string)($group['title']??$group['name']??'')))continue;
  foreach(sessionizeList($group['items']??null) as $item){
   if(isset($item['id'],$item['name']))$tracks[$item['id']]=(string)$item['name'];
  }
 }
 return $tracks;
}

function renderAgenda(array $event,bool $showEmpty=true,?array $personal=null): string {
 $data=$event['agenda']?json_decode($event['agenda'],true):[];
 $rooms=[];
 foreach(sessionizeList($data['rooms']??null) as $room){
  if(isset($room['id'],$room['name']))$rooms[$room['id']]=['name'=>(string)$room['name'],'order'=>(int)($room['sort']??0)];
 }
 $speakers=array_column(sessionizeList($data['speakers']??null),'fullName','id');
 $tracks=agendaTrackLabels($data);
 $groups=[];$filters=[];
 foreach(sessionizeList($data['sessions']??null) as $session){
  $sessionId=agendaSessionId($session);
  if($personal&&$personal['only_saved']&&!isset($personal['saved'][$sessionId??'']))continue;
  $start=agendaTime($session['startsAt']??null);
  if(!$start)continue;
  $room=$rooms[$session['roomId']??'']??['name'=>'','order'=>PHP_INT_MAX];
  $ids=is_array($session['categoryItems']??null)?$session['categoryItems']:[];
  $labels=[];
  foreach($ids as $key){
   if(is_scalar($key)&&isset($tracks[$key]))$labels[]=$tracks[$key];
  }
  $common=!empty($session['isPlenumSession'])||!empty($session['isServiceSession']);
  if($room['name']!=='')$labels[]=$room['name'];
  $options=[];
  foreach(array_unique($labels) as $label){
   $options[]=hash('sha256',$label);
   if(!$common)$filters[hash('sha256',$label)]=$label;
  }
  $nameList=[];
  foreach(is_array($session['speakers']??null)?$session['speakers']:[] as $key){
   if(is_scalar($key)&&isset($speakers[$key]))$nameList[]=$speakers[$key];
  }
  $end=agendaTime($session['endsAt']??null);
  $slot=$start->getTimestamp();
  $groups[$start->format('Y-m-d')][$slot][]=[
   'id'=>$sessionId,'time'=>$start->format('H:i').($end?' – '.$end->format('H:i'):''),
   'title'=>(string)($session['title']??'Sessione'),'description'=>(string)($session['description']??''),
   'room'=>$room,'labels'=>array_unique($labels),'filters'=>$options,'speakers'=>$nameList,'common'=>$common,
  ];
 }
 if(!$groups&&!$showEmpty)return '';
 $GLOBALS['event_assets']=true;
 $html='<section id=agenda class="surface event-agenda'.($groups?' event-agenda-populated':'').'"><h2>'.
  ($personal&&$personal['only_saved']?'Sessioni salvate':'Agenda').'</h2>';
 if(!$groups)return $html.'<p>'.($personal&&$personal['only_saved']?'Nessuna sessione salvata.':'Programma non ancora disponibile.').'</p></section>';
 $html.='<div class="agenda-controls split" data-agenda-controls hidden>'.
  in('Cerca nell’agenda','agenda_search','','search',false,'placeholder="Sessione o relatore" data-agenda-search');
 if(count($filters)>1){
  natcasesort($filters);
  $html.='<label>Sala o track<select data-agenda-track><option value="">Tutte le sale e le track</option>';
  foreach($filters as $key=>$name)$html.='<option value="'.$key.'">'.h($name).'</option>';
  $html.='</select></label>';
 }
 $html.='</div><p data-agenda-empty role=status hidden>Nessuna sessione corrispondente.</p>';
 ksort($groups);
 foreach($groups as $day=>$slots){
  ksort($slots);
  $html.='<div data-agenda-day><h3 class=agenda-day>'.h(date('d/m/Y',strtotime($day))).'</h3>';
  foreach($slots as $slot=>$sessions){
   usort($sessions,fn($a,$b)=>$a['room']['order']<=>$b['room']['order']);
   $html.='<section class=agenda-slot data-agenda-slot><p class=agenda-time>'.h(date('H:i',$slot)).'</p><div class=agenda-parallel>';
   foreach($sessions as $session){
    $html.='<details class=session-card data-agenda-session data-tracks="'.h(implode(' ',$session['filters'])).'"'.
     ($session['common']?' data-common':'').'><summary>'.
     ($session['labels']?'<small>'.h(implode(' · ',$session['labels'])).'</small>':'').
     '<strong>'.h($session['title']).'</strong><span>'.h($session['time']).'</span>'.
     ($session['speakers']?'<span>'.h(implode(', ',$session['speakers'])).'</span>':'').'</summary>'.
     ($session['description']!==''?'<p class=description>'.h($session['description']).'</p>':'').
     ($personal&&$session['id']!==null?agendaSaveForm($personal,$session['id']):'').'</details>';
   }
   $html.='</div></section>';
  }
  $html.='</div>';
 }
 return $html.'</section>';
}


function agendaSaveForm(array $personal,string $session): string {
 $saved=isset($personal['saved'][$session]);
 return post('participant-agenda',$personal['params']).'<input type=hidden name=session value="'.h($session).'">'.
  '<button class=secondary name=operation value="'.($saved?'remove':'save').'">'.
  ($saved?'Rimuovi dalla mia agenda':'Salva nella mia agenda').'</button></form>';
}

function agendaSavedConflict(array $sessions,array $saved): bool {
 $slots=[];
 foreach($sessions as $session){
  $id=agendaSessionId($session);
  if($id===null||!isset($saved[$id]))continue;
  $start=agendaTime($session['startsAt']??null);
  $end=agendaTime($session['endsAt']??null);
  if($start&&$end&&$end>$start)$slots[]=[$start->getTimestamp(),$end->getTimestamp()];
 }
 sort($slots);
 $latestEnd=0;
 foreach($slots as [$start,$end]){
  if($start<$latestEnd)return true;
  $latestEnd=max($latestEnd,$end);
 }
 return false;
}

function participantAgendaAvailable(array $event): bool {
 if(!$event['agenda']||$event['sessionize_id']==='')return false;
 $data=json_decode($event['agenda'],true);
 foreach(sessionizeList($data['sessions']??null) as $session)
  if(agendaTime($session['startsAt']??null)!==null)return true;
 return false;
}

function participantAgenda(array $event,array $account,bool $isPost): void {
 $id=(int)$event['id'];
 if(!participantAgendaAvailable($event))error(404,'Agenda non disponibile.');
 $params=['e'=>$id];
 $onlySaved=($_GET['vista']??null)!=='programma';
 if(!$onlySaved)$params['vista']='programma';
 $data=json_decode($event['agenda'],true);
 $sessions=sessionizeList($data['sessions']??null);
 $keys=[$id,$account['id'],$event['sessionize_id']];
 if($isPost){
  $target=field('session',120);
  $operation=field('operation',10);
  if($operation==='remove'){
   query('DELETE FROM event_personal_agenda WHERE event_id=? AND account_id=? AND source=? AND session_id=?',[...$keys,$target]);
   flash('Sessione rimossa.');
  }elseif($operation==='save'){
   atomic(function()use($id,$keys,$target,$event){
    $current=one('SELECT sessionize_id,agenda FROM events WHERE id=? FOR UPDATE',[$id]);
    $agenda=json_decode($current['agenda']??'',true);
    $active=array_map('agendaSessionId',sessionizeList($agenda['sessions']??null));
    if($current['sessionize_id']!==$event['sessionize_id']||$target===''||!in_array($target,$active,true))
     throw new DomainException('La sessione non è più disponibile.');
    query('INSERT INTO event_personal_agenda(event_id,account_id,source,session_id) VALUES(?,?,?,?) ON CONFLICT DO NOTHING',
     [...$keys,$target]);
   });
   flash('Sessione salvata.');
  }else error(405,'Operazione non disponibile.');
  amvRedirect('participant-agenda',$params);
 }
 $saved=array_fill_keys(array_column(rows('SELECT session_id FROM event_personal_agenda WHERE event_id=? AND account_id=? AND source=?',$keys),'session_id'),true);
 $body='<article class="participant-area booking-detail">'.participantEventHeader($event,$onlySaved?'saved':'agenda').
  (agendaSavedConflict($sessions,$saved)?'<p class=notice>Alcune sessioni salvate si sovrappongono. Controlla gli orari delle tue scelte.</p>':'').
  renderAgenda($event,true,['saved'=>$saved,'only_saved'=>$onlySaved,'params'=>$params]).'</article>';
 page('La mia agenda',$body,['noindex'=>true]);
}
