<?php
declare(strict_types=1);
defined('AMV') || exit;

function adminEventOverview(?int $eventId=null): array {
 $identity=eventPersonKey();
 $staff=me();
 $scope=flag($staff['admin'])?'(NOT CAST(? AS boolean) OR e.test_only)':
  'NOT e.test_only AND EXISTS(SELECT 1 FROM event_organizers o WHERE o.event_id=e.id AND o.user_id=?)';
 return rows("SELECT e.id,e.title,e.start_at,e.venue,e.published,e.archived,e.test_only,
  count(DISTINCT $identity) FILTER (WHERE p.eligible AND p.registered) AS registrations,
  count(DISTINCT $identity) FILTER (WHERE p.checked_in IS NOT NULL) AS arrivals,
  count(DISTINCT $identity) FILTER (WHERE p.registered AND (p.eligible OR p.cancelled_at IS NOT NULL))
   - count(DISTINCT $identity) FILTER (WHERE p.eligible AND p.registered) AS cancellations
  FROM events e LEFT JOIN people p ON p.event_id=e.id LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE ".$scope.($eventId?' AND e.id=?':'').'
  GROUP BY e.id ORDER BY e.archived,e.start_at DESC,e.id',
  array_merge([flag($staff['admin'])?(int)flag($staff['test_only']):(int)$staff['id']],$eventId?[$eventId]:[]));
}

function adminRosterLinks(array $item): string {
 $params=['e'=>$item['id']];
 $registered=(int)$item['registrations'];
 $present=(int)$item['arrivals'];
 $cancelled=(int)$item['cancellations'];
 return '<div class=roster-links>'.
  a('admin-registrations',$registered.($registered===1?' iscritto':' iscritti'),$params,'button secondary').
  a('admin-participants',$present.($present===1?' presente':' presenti'),$params,'button secondary').
  a('admin-cancelled',$cancelled.($cancelled===1?' cancellato':' cancellati'),$params,'button secondary').'</div>';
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
   p.company,p.job,coalesce(a.linkedin,legacy.linkedin,'') AS linkedin,e.title AS event_name,p.id,p.badge_kind AS registration_kind,
   p.registration_kind AS base_registration_kind,p.admin_staff,
   p.registration_answers,p.badge$status
  FROM $people p JOIN events e ON e.id=p.event_id LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  LEFT JOIN LATERAL (
   SELECT linkedin FROM portal_accounts
   WHERE a.id IS NULL AND identity_email=lower(btrim(p.email)) AND test_only=e.test_only ORDER BY id LIMIT 1
  ) legacy ON true
  WHERE $where
  ORDER BY $identity,$preference,p.id
 ) roster ORDER BY lower(last_name),lower(first_name),id";
}

function adminCancelledRoster(int $id): void {
 $event=adminScopedEvent($id);
 $overview=adminEventOverview($id)[0]??error(404,'Evento non disponibile.');
 $total=(int)$overview['cancellations'];
 $pages=max(1,(int)ceil($total/50));
 $page=min(id('pagina')?:1,$pages);
 $people=rows('SELECT first_name,last_name,email,cancellation FROM ('.adminRosterSql(false,true).') roster
  WHERE cancellation IS NOT NULL ORDER BY lower(last_name),lower(first_name),id LIMIT 50 OFFSET ?',[$id,($page-1)*50]);
 $params=['e'=>$id];
 $body=heading('Cancellati',$event['title']).'<div class=toolbar>'.
  a(flag(me()['admin'])?'admin':'admin-assigned-events','Torna agli eventi').
  a('admin-registrations','Vedi iscritti',$params).a('admin-participants','Vedi presenti',$params).'</div>'.
  '<section class=surface><h2>Cancellati <span class=pill>'.h($total).'</span></h2>';
 if(!$people){
  page('Cancellati',$body.'<p>Nessuna iscrizione cancellata.</p></section>');
  return;
 }
 $body.='<ul class=list>';
 foreach($people as $person)
  $body.='<li><div><strong>'.h(trim($person['first_name'].' '.$person['last_name'])).'</strong><small>'.h($person['email']).
   '</small></div><small>'.h(formatEventTime($person['cancellation'])).'</small></li>';
 $body.='</ul>';
 if($pages>1){
  $body.='<nav class=pagination aria-label="Pagine elenco">'.
   ($page>1?a('admin-cancelled','Precedente',$params+['pagina'=>$page-1],'button secondary'):'<span></span>').
   '<span>Pagina '.h($page).' di '.h($pages).'</span>'.
   ($page<$pages?a('admin-cancelled','Successiva',$params+['pagina'=>$page+1],'button secondary'):'<span></span>').'</nav>';
 }
 page('Cancellati',$body.'</section>');
}

function exportAdminRoster(array $event,bool $present=false,bool $report=false,bool $registrantsOnly=false): never {
 $id=(int)$event['id'];
 $custom=$present?[]:array_filter(registrationFields($event),'is_array');
 $fields='first_name,last_name,email,company,job,linkedin,event_name,registration_kind';
 $columns=['Nome','Cognome','Email','Azienda','Ruolo','URL LinkedIn','Nome evento','Categoria'];
 if($report){
  $fields.=',origin,status,arrival,cancellation';
  array_push($columns,'Origine','Stato','Data e ora check-in','Data e ora annullamento');
 }
 if(!$present){
  $fields.=',registration_answers';
  foreach($custom as $key=>$item)$columns[]='Domanda '.substr($key,6).' - '.$item['label'];
 }
 $data=query('SELECT '.$fields.' FROM ('.adminRosterSql($present,$report).') exported'.
  ($registrantsOnly?" WHERE origin='Iscrizione'":'').' ORDER BY lower(last_name),lower(first_name),id',[$id]);
 audit($report?'export report completo evento':($present?'export presenze':'export iscritti'),$id);
 $awaitingCheckIn=$registrantsOnly&&!eventCompleted($event);
 $exportRows=(function()use($data,$custom,$present,$report,$awaitingCheckIn){
  foreach($data as $row){
   $row['registration_kind']=EVENT_REGISTRATION_KINDS[$row['registration_kind']];
   if($awaitingCheckIn&&$row['status']==='Assente')$row['status']='In attesa di check-in';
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
 $filename=$report?($registrantsOnly?'report-iscritti-evento.csv':'report-completo-evento.csv'):($present?'presenti.csv':'iscritti.csv');
 csv($filename,$columns,$exportRows);
}

function adminCancellationToken(int $id,int $person,string $badge): string {
 return hash_hmac('sha256',"$id:$person:$badge",$_SESSION[csrfSessionKey()]);
}

function adminRosterSearch(): array {
 $term=$_GET['q']??'';
 if(!is_string($term)||!preg_match('/\A[^\x00]{0,120}\z/u',$term))
  throw new DomainException('Inserisci un termine di ricerca di massimo 120 caratteri.');
 $term=trim($term);
 return $term===''?[]:['q'=>$term];
}

function adminRosterAction(int $id,string $list): void {
 $event=adminScopedEvent($id);
 if(flag($event['archived']))error(409,'L’evento è archiviato.');
 $person=id('person');
 $action=field('action');
 $return=['e'=>$id,'pagina'=>id('pagina')?:1]+($list==='admin-registrations'?adminRosterSearch():[]);
 if($action==='print'){
  $people=rows('UPDATE people SET badge_pdf=coalesce(badge_pdf,clock_timestamp())
   WHERE id=? AND event_id=? AND (eligible OR checked_in IS NOT NULL) RETURNING *',[$person,$id]);
  if(!$people)error(404,'Nessuna etichetta disponibile.');
  printBadges($event,$people,$id,0,true,$list,$return);
  return;
 }
 if(!in_array($action,['category','cancel'],true)||($action==='cancel'&&$list!=='admin-registrations'))
  error(405,'Operazione non disponibile.');
 if($action==='cancel'&&($_POST['confirm']??null)!=='1')throw new DomainException('Conferma l’annullamento dell’iscrizione.');
 atomic(function()use($id,$person,$action){
  $current=one('SELECT * FROM events WHERE id=? FOR UPDATE',[$id])??throw new DomainException('Evento non disponibile.');
  if(flag($current['archived']))throw new DomainException('L’evento è archiviato.');
  if($action==='category'){
   updateEventPersonCategory($id,$person);
   return;
  }
  $badge=one('SELECT badge FROM people WHERE id=? AND event_id=? AND eligible AND registered FOR UPDATE',[$person,$id])['badge']??null;
  if($badge===null||!hash_equals(adminCancellationToken($id,$person,$badge),field('booking_token',64)))
   throw new DomainException('L’iscrizione è cambiata. Riapri l’elenco e conferma di nuovo.');
  $bookings=rows('SELECT p.id,p.portal_account_id,p.email FROM people p WHERE p.eligible AND p.registered AND '.
   eventPersonPredicate().' FOR UPDATE OF p',[$id,$id,$id,$person]);
  $cancelled=cancelEventBookings($id,array_column($bookings,'id'));
  if(!flag($current['test_only'])&&mailMode(participantMailSettings())==='graph'){
   $booking=$bookings[0];
   $account=$booking['portal_account_id']?one('SELECT * FROM portal_accounts WHERE id=?',[$booking['portal_account_id']]):
    portalAccount($booking['email'],false);
   if($account&&!flag($account['test_only'])&&!flag($account['email_unverified']))
    queueCancellationNotices($current,$account,$cancelled,false);
  }
  promoteWaitlist($current);
  audit('iscrizione annullata dall’amministratore',$id);
 });
 flash($action==='category'?'Categoria aggiornata. Puoi stampare il badge aggiornato.':'Iscrizione annullata. Un eventuale check-in è stato conservato.');
 amvRedirect($list,$return);
}

function adminEventRoster(int $id,bool $present,bool $export): void {
 $event=adminScopedEvent($id);
 $archived=flag($event['archived']);
 if($export)exportAdminRoster($event,$present);
 $overview=adminEventOverview($id)[0]??error(404,'Evento non disponibile.');
 $custom=array_filter(registrationFields($event),'is_array');
 $params=['e'=>$id];
 $list=$present?'admin-participants':'admin-registrations';
 $other=$present?'admin-registrations':'admin-participants';
 $title=$present?'Partecipanti presenti':'Iscritti';
 $csvRoute=$present?'admin-attendance':'admin-registrations-csv';
 $search=$present?[]:adminRosterSearch();
 $sql=adminRosterSql($present);
 $bindings=[$id];
 $total=(int)$overview[$present?'arrivals':'registrations'];
 if($search){
  $filter=' FROM ('.$sql.") roster WHERE strpos(lower(concat_ws(' ',first_name,last_name,email,company,job)),lower(?))>0";
  $bindings[]=$search['q'];
  $total=(int)one('SELECT count(*) AS total'.$filter,$bindings)['total'];
  $sql='SELECT *'.$filter.' ORDER BY lower(last_name),lower(first_name),id';
 }
 $pages=max(1,(int)ceil($total/50));
 $page=min(id('pagina')?:1,$pages);
 $people=rows($sql.' LIMIT 50 OFFSET ?',array_merge($bindings,[($page-1)*50]));
 $delivery=[];
 if(!$present&&$people){
  $ids=array_column($people,'id');
  $marks=implode(',',array_fill(0,count($ids),'?'));
  $delivery=array_column(rows("SELECT t.person_id,m.state FROM ticket_resends t JOIN mail_outbox m ON m.id=t.outbox_id
   WHERE t.person_id IN ($marks)",$ids),'state','person_id');
 }
 $globalAdmin=flag(me()['admin']);
 $body=heading($title,$event['title']).'<div class=toolbar>'.
  a($globalAdmin?'admin':'admin-assigned-events','Torna agli eventi').
  ($globalAdmin?a('admin-users','Utenti e ruoli'):'').
  a($other,$present?'Vedi iscritti':'Vedi presenti',$params).
  a($csvRoute,'Esporta CSV',$params,'button').'</div>';
 if(!$present)$body.='<form class=roster-search id=roster-search role=search method=get action="'.h(url($list)).'">'.
  '<input type=hidden name=e value="'.h($id).'">'.
  in('Cerca iscritti','q',$search['q']??'','search',false,
   'maxlength=120 placeholder="Nome, cognome, email, azienda o ruolo" aria-controls=roster-results').
  button('Cerca','secondary').'</form><p id=roster-search-status class=sr-only role=status></p>';
 $body.='<section class=surface'.($present?'':' id=roster-results').
  '><div class=section-head><h2>'.h($title).' <span class=pill>'.h($total).'</span></h2></div>'.
  '<p class=muted>'.($present?'Presenze registrate al check-in.':'Iscrizioni attive all’evento.').'</p>';
 if(!$people){
  page($title,$body.'<p>'.($search?'Nessun iscritto corrisponde alla ricerca.':'Nessun nominativo da mostrare.').'</p></section>');
  return;
 }
 $body.='<div class=roster-scroll><table class="roster-table'.($present?'':' roster-registrations').'" role=table><thead role=rowgroup><tr role=row>'.
  ($present?'<th scope=col>Nome e cognome</th><th scope=col>Email</th>':
   '<th scope=col>Nome</th><th scope=col>Cognome</th><th scope=col>Mail</th>').
  '<th scope=col>Azienda</th><th scope=col>Ruolo</th>'.($present?'<th scope=col>LinkedIn</th>':'').'<th scope=col>Categoria</th>'.
  ($present||$archived?'':'<th scope=col>Azioni</th>').'</tr></thead><tbody role=rowgroup>';
 $mailIcon='<svg viewBox="0 0 24 24" aria-hidden=true><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>';
 $printIcon='<svg viewBox="0 0 24 24" aria-hidden=true><path d="M6 9V3h12v6M6 17H4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2M6 14h12v7H6zM17 12h1"/></svg>';
 $trashIcon='<svg viewBox="0 0 24 24" aria-hidden=true><path d="M3 6h18M9 6V3h6v3m4 0-1 15H6L5 6m5 4v7m4-7v7"/></svg>';
 foreach($people as $person){
  $linkedin=$present&&$person['linkedin']!==''?
   '<a href="'.h($person['linkedin']).'" rel="noopener noreferrer" target=_blank>Apri profilo</a>':'—';
  $body.='<tr role=row>'.($present?'<th scope=row role=rowheader>'.h(trim($person['first_name'].' '.$person['last_name'])).'</th>':
   '<th scope=row role=rowheader data-column=Nome>'.h($person['first_name']?:'—').'</th>'.
   '<td role=cell data-column=Cognome>'.h($person['last_name']?:'—').'</td>').
   '<td role=cell data-column='.($present?'Email':'Mail').'>'.h($person['email']?:'—').'</td>'.
   '<td role=cell data-column=Azienda>'.h($person['company']?:'—').'</td>'.
   '<td role=cell data-column=Ruolo>'.h($person['job']?:'—').'</td>'.
   ($present?'<td role=cell data-column=LinkedIn>'.$linkedin.'</td>':'').
   '<td role=cell data-column=Categoria>'.h($present?EVENT_REGISTRATION_KINDS[$person['registration_kind']]:
    registrationBadgeLabel($person['registration_kind']));
  $answers=json_decode($person['registration_answers'],true,8,JSON_THROW_ON_ERROR);
  if($answers){
   $body.='<details><summary class=person-detail-summary>Risposte</summary>';
   foreach($custom as $key=>$item){
    if(isset($answers[$key]))$body.='<p><strong>'.h($item['label']).':</strong> '.nl2br(h($answers[$key]),false).'</p>';
   }
   $body.='</details>';
  }
  $personParams=$params+['person'=>$person['id'],'pagina'=>$page]+$search;
  $canCancel=!flag($person['admin_staff']);
  if(!$archived&&$globalAdmin&&$canCancel)$body.=eventPersonCategoryForm($list,$personParams,$person);
  $printForm=$archived?'':post($list,$personParams).'<input type=hidden name=action value=print>'.
   ($present?button('Stampa / ristampa badge','secondary'):
    '<button type=submit class="secondary roster-icon" aria-label="Stampa / ristampa badge" title="Stampa / ristampa badge">'.$printIcon.'</button>').
   '</form>';
  if($present)$body.=$printForm;
  $body.='</td>';
  if(!$present&&!$archived){
   $body.='<td role=cell data-column=Azioni><div class=roster-actions>';
   if(filter_var($person['email'],FILTER_VALIDATE_EMAIL)){
    $body.=post('admin-ticket-resend',$personParams).
     '<button type=submit class="secondary roster-icon" aria-label="Reinvia biglietto" title="Reinvia biglietto">'.$mailIcon.'</button></form>';
   }else $body.='<span></span>';
   $body.=$printForm;
   if($canCancel)$body.='<details class=roster-cancel><summary class="button secondary roster-icon" title="Annulla iscrizione">'.
    $trashIcon.'<span class=sr-only>Annulla iscrizione</span></summary>'.post($list,$personParams).
    '<input type=hidden name=action value=cancel><input type=hidden name=booking_token value="'.
    h(adminCancellationToken($id,(int)$person['id'],$person['badge'])).'"><label class=toggle><input type=checkbox name=confirm value=1 required>'.
    'Confermo: annulla solo l’iscrizione. Il check-in resta registrato.</label>'.button('Conferma annullamento','danger').'</form></details>';
   $state=$delivery[$person['id']]??null;
   $body.='</div>'.($state?'<small>'.h(mailStateLabel($state)).'</small>':'').'</td>';
  }
  $body.='</tr>';
 }
 $body.='</tbody></table></div>';
 if($pages>1){
  $body.='<nav class=pagination aria-label="Pagine elenco">'.
   ($page>1?a($list,'Precedente',$params+['pagina'=>$page-1]+$search,'button secondary'):'<span></span>').
   '<span>Pagina '.h($page).' di '.h($pages).'</span>'.
   ($page<$pages?a($list,'Successiva',$params+['pagina'=>$page+1]+$search,'button secondary'):'<span></span>').'</nav>';
 }
 page($title,$body.'</section>');
}
