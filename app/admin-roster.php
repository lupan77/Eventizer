<?php
declare(strict_types=1);
defined('AMV') || exit;

function adminEventOverview(?int $eventId=null): array {
 $identity=eventPersonKey();
 return rows("SELECT e.id,e.title,e.start_at,e.venue,e.published,e.archived,e.test_only,
  count(DISTINCT $identity) FILTER (WHERE p.eligible AND p.registered) AS registrations,
  count(DISTINCT $identity) FILTER (WHERE p.checked_in IS NOT NULL) AS arrivals
  FROM events e LEFT JOIN people p ON p.event_id=e.id LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE (NOT CAST(? AS boolean) OR e.test_only)".($eventId?' AND e.id=?':'').'
  GROUP BY e.id ORDER BY e.archived,e.start_at DESC,e.id',
  $eventId?[(int)flag(me()['test_only']),$eventId]:[(int)flag(me()['test_only'])]);
}

function adminRosterLinks(array $item): string {
 $params=['e'=>$item['id']];
 $registered=(int)$item['registrations'];
 $present=(int)$item['arrivals'];
 return '<div class=roster-links>'.
  a('admin-registrations',$registered.($registered===1?' iscritto':' iscritti'),$params,'button secondary').
  a('admin-participants',$present.($present===1?' presente':' presenti'),$params,'button secondary').'</div>';
}

function adminRosterSql(bool $present,bool $report=false): string {
 $identity=eventPersonKey();
 $people=$report?"(SELECT p.*,min(p.checked_in) OVER(PARTITION BY $identity) AS arrival
  FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.event_id=?)":'people';
 $where=$report?'(p.registered OR p.checked_in IS NOT NULL)':($present?'p.checked_in IS NOT NULL':'p.eligible AND p.registered');
 if(!$report)$where='p.event_id=? AND '.$where;
 $accountOrder='(a.test_only=e.test_only) DESC NULLS LAST,(a.email=a.identity_email) DESC NULLS LAST';
 $preference=$report?'p.registered DESC,p.eligible DESC,p.cancelled_at DESC NULLS LAST,'.$accountOrder:
  ($present?'p.eligible DESC,p.checked_in DESC,(p.portal_account_id IS NOT NULL) DESC':$accountOrder);
 $status=$report?",CASE WHEN p.registered THEN 'Iscrizione' ELSE 'Desk' END AS origin,
  CASE WHEN p.registered AND NOT p.eligible THEN 'Cancellato' WHEN p.arrival IS NOT NULL THEN 'Presente'
  ELSE 'Assente' END AS status,p.arrival,CASE WHEN p.registered AND NOT p.eligible THEN p.cancelled_at END AS cancellation":'';
 return "SELECT * FROM (
  SELECT DISTINCT ON ($identity) p.first_name,p.last_name,coalesce(a.identity_email,lower(btrim(p.email))) AS email,
   p.company,p.job,coalesce(a.linkedin,legacy.linkedin,'') AS linkedin,e.title AS event_name,p.id,p.registration_kind,
   p.meal_request,p.registration_notes,p.registration_answers$status
  FROM $people p JOIN events e ON e.id=p.event_id LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  LEFT JOIN LATERAL (
   SELECT linkedin FROM portal_accounts
   WHERE a.id IS NULL AND identity_email=lower(btrim(p.email)) AND test_only=e.test_only ORDER BY id LIMIT 1
  ) legacy ON true
  WHERE $where
  ORDER BY $identity,$preference,p.id
 ) roster ORDER BY lower(last_name),lower(first_name),id";
}

function exportAdminRoster(array $event,bool $present=false,bool $report=false): never {
 $id=(int)$event['id'];
 $custom=$present?[]:array_filter(registrationFields($event),'is_array');
 $fields='first_name,last_name,email,company,job,linkedin,event_name,registration_kind';
 $columns=['Nome','Cognome','Email','Azienda','Ruolo','URL LinkedIn','Nome evento','Categoria'];
 if($report){
  $fields.=',origin,status,arrival,cancellation';
  array_push($columns,'Origine','Stato','Data e ora check-in','Data e ora annullamento');
 }
 if(!$present){
  $fields.=',meal_request,registration_notes,registration_answers';
  array_push($columns,'Preferenza pranzo','Note e richieste particolari');
  foreach($custom as $key=>$item)$columns[]='Domanda '.substr($key,6).' - '.$item['label'];
 }
 $data=query('SELECT '.$fields.' FROM ('.adminRosterSql($present,$report).') exported
  ORDER BY lower(last_name),lower(first_name),id',[$id]);
 audit($report?'export report completo evento':($present?'export presenze':'export iscritti'),$id);
 $exportRows=(function()use($data,$custom,$present,$report){
  foreach($data as $row){
   $row['registration_kind']=EVENT_REGISTRATION_KINDS[$row['registration_kind']];
   if($report)foreach(['arrival','cancellation'] as $date)
    $row[$date]=$row[$date]===null?'':formatEventTime($row[$date]);
   if(!$present){
    $answers=json_decode($row['registration_answers'],true,8,JSON_THROW_ON_ERROR);
    unset($row['registration_answers']);
    foreach($custom as $key=>$item)$row[$key]=$answers[$key]??'';
   }
   yield $row;
  }
 })();
 csv($report?'report-completo-evento.csv':(($present?'presenti':'iscritti').'.csv'),$columns,$exportRows);
}

function adminEventRoster(int $id,bool $present,bool $export): void {
 $event=adminScopedEvent($id);
 if($export)exportAdminRoster($event,$present);
 $overview=adminEventOverview($id)[0]??error(404,'Evento non disponibile.');
 $custom=array_filter(registrationFields($event),'is_array');
 $params=['e'=>$id];
 $list=$present?'admin-participants':'admin-registrations';
 $other=$present?'admin-registrations':'admin-participants';
 $title=$present?'Partecipanti presenti':'Iscritti';
 $csvRoute=$present?'admin-attendance':'admin-registrations-csv';
 $total=(int)$overview[$present?'arrivals':'registrations'];
 $pages=max(1,(int)ceil($total/50));
 $page=min(id('pagina')?:1,$pages);
 $people=rows(adminRosterSql($present).' LIMIT 50 OFFSET ?',[$id,($page-1)*50]);
 $delivery=[];
 if(!$present&&$people){
  ensureMailQueue();
  $ids=array_column($people,'id');
  $marks=implode(',',array_fill(0,count($ids),'?'));
  $delivery=array_column(rows("SELECT t.person_id,m.state FROM ticket_resends t JOIN mail_outbox m ON m.id=t.outbox_id
   WHERE t.person_id IN ($marks)",$ids),'state','person_id');
 }
 $body=heading($title,$event['title']).'<div class=toolbar>'.
  a('admin','Torna agli eventi').a('admin-users','Utenti e ruoli').
  a($other,$present?'Vedi iscritti':'Vedi presenti',$params).
  a($csvRoute,'Esporta CSV',$params,'button').'</div>'.
  '<section class=surface><div class=section-head><h2>'.h($title).' <span class=pill>'.h($total).'</span></h2></div>'.
  '<p class=muted>'.($present?'Presenze registrate al check-in.':'Iscrizioni attive all’evento.').'</p>';
 if(!$people){
  page($title,$body.'<p>Nessun nominativo da mostrare.</p></section>');
  return;
 }
 $body.='<div class=roster-scroll><table class="roster-table'.($present?'':' roster-registrations').'" role=table><thead role=rowgroup><tr role=row>'.
  ($present?'<th scope=col>Nome e cognome</th><th scope=col>Email</th>':
   '<th scope=col>Nome</th><th scope=col>Cognome</th><th scope=col>Mail</th>').
  '<th scope=col>Azienda</th><th scope=col>Ruolo</th><th scope=col>LinkedIn</th><th scope=col>Categoria</th>'.
  ($present?'':'<th scope=col>Ticket (reinvia)</th>').'</tr></thead><tbody role=rowgroup>';
 $linkIcon='<svg viewBox="0 0 24 24" aria-hidden=true><path d="m10 14 4-4m-5 2-3 3a3 3 0 0 0 4 4l3-3m-2-8 3-3a3 3 0 0 1 4 4l-3 3"/></svg>';
 $mailIcon='<svg viewBox="0 0 24 24" aria-hidden=true><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>';
 foreach($people as $person){
  $linkedin=$person['linkedin']!==''?
   '<a href="'.h($person['linkedin']).'" rel="noopener noreferrer" target=_blank'.
   ($present?'>Apri profilo':' class=roster-icon aria-label="Apri profilo LinkedIn" title="Apri profilo LinkedIn">'.$linkIcon).'</a>':'—';
  $body.='<tr role=row>'.($present?'<th scope=row role=rowheader>'.h(trim($person['first_name'].' '.$person['last_name'])).'</th>':
   '<th scope=row role=rowheader data-column=Nome>'.h($person['first_name']?:'—').'</th>'.
   '<td role=cell data-column=Cognome>'.h($person['last_name']?:'—').'</td>').
   '<td role=cell data-column='.($present?'Email':'Mail').'>'.h($person['email']?:'—').'</td>'.
   '<td role=cell data-column=Azienda>'.h($person['company']?:'—').'</td>'.
   '<td role=cell data-column=Ruolo>'.h($person['job']?:'—').'</td>'.
   '<td role=cell data-column=LinkedIn>'.($present?$linkedin:'<div class=roster-action>'.$linkedin.'</div>').'</td>'.
   '<td role=cell data-column=Categoria>'.h($present?EVENT_REGISTRATION_KINDS[$person['registration_kind']]:
    registrationBadgeLabel($person['registration_kind']));
  $answers=json_decode($person['registration_answers'],true,8,JSON_THROW_ON_ERROR);
  if($person['meal_request']!==''||$person['registration_notes']!==''||$answers){
   $body.='<details><summary>Richieste</summary>'.
    ($person['meal_request']===''?'':'<p><strong>Pranzo:</strong> '.h($person['meal_request']).'</p>').
    ($person['registration_notes']===''?'':'<p><strong>Note:</strong> '.nl2br(h($person['registration_notes']),false).'</p>');
   foreach($custom as $key=>$item){
    if(isset($answers[$key]))$body.='<p><strong>'.h($item['label']).':</strong> '.nl2br(h($answers[$key]),false).'</p>';
   }
   $body.='</details>';
  }
  $body.='</td>';
  if(!$present){
   $body.='<td role=cell data-column="Ticket (reinvia)">';
   if(filter_var($person['email'],FILTER_VALIDATE_EMAIL)){
    $state=$delivery[$person['id']]??null;
    $body.=post('admin-ticket-resend',$params+['person'=>$person['id'],'pagina'=>$page]).
     '<div class=roster-action><button type=submit class="secondary roster-icon" aria-label="Reinvia biglietto" title="Reinvia biglietto">'.$mailIcon.'</button></div>'.
     ($state?'<small>'.h(mailStateLabel($state)).'</small>':'').'</form>';
   }else $body.='<div class=roster-action>—</div>';
   $body.='</td>';
  }
  $body.='</tr>';
 }
 $body.='</tbody></table></div>';
 if($pages>1){
  $body.='<nav class=pagination aria-label="Pagine elenco">'.
   ($page>1?a($list,'Precedente',$params+['pagina'=>$page-1],'button secondary'):'<span></span>').
   '<span>Pagina '.h($page).' di '.h($pages).'</span>'.
   ($page<$pages?a($list,'Successiva',$params+['pagina'=>$page+1],'button secondary'):'<span></span>').'</nav>';
 }
 page($title,$body.'</section>');
}
