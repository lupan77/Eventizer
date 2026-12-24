<?php
declare(strict_types=1);
defined('AMV') || exit;

const EVENT_REMINDER_CATCHUP_HOURS=24;

function eventMailUrl(array $event,string $prefix,string $suffix): string {
 $origin=campaignSettings()['origin']?:PRODUCT_URL;
 return $origin.$prefix.rawurlencode($event['slug']).$suffix;
}

function waitlistOpen(array $event): bool {
 return flag($event['waitlist_enabled'])&&publicEventVisible($event)&&eventRegistrationStatus($event)==='open'&&strtotime($event['start_at'])>time();
}

function eventFilled(int $id,int $exceptPerson=0): int {
 $identity=eventPersonKey();
 return (int)one("SELECT count(DISTINCT $identity) AS total FROM people p
  LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.event_id=?
  AND ((p.eligible AND p.registered) OR p.checked_in IS NOT NULL)
  AND $identity IS DISTINCT FROM (SELECT $identity FROM people p
   LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.id=?)",[$id,$exceptPerson])['total'];
}

function eventPresent(int $id): int {
 return (int)one('SELECT count(DISTINCT '.eventPersonKey().') AS total
  FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND p.checked_in IS NOT NULL',[$id])['total'];
}

function queueEventAdminAlert(array $event,string $subject,string $message): void {
 if(mailMode(participantMailSettings())!=='graph')return;
 foreach(rows('SELECT DISTINCT identity_email AS email FROM users WHERE admin AND active AND NOT test_only') as $admin)
  enqueuePortalMail('live','admin-alert',$admin['email'],$subject.' | '.$event['title'],
   $message."\n\nEvento: ".$event['title'],time()+86400,eventId:(int)$event['id']);
}

function waitlistOfferExpiry(array $event): int {
 return min(strtotime($event['start_at']),strtotime($event['registrations_close_at']??$event['end_at']),
  time()+3600*(int)$event['waitlist_offer_hours']);
}

function waitlistCanNotify(array $account): bool {
 return !flag($account['email_unverified'])&&mailMode(participantMailSettings())==='graph';
}

// Call while holding the event row lock.
function reserveWaitlistOffer(array $event,array $candidate,int $expires,bool $manual): bool {
 $account=(int)$candidate['account_id'];
 $offer=one('UPDATE event_waitlist SET offer_until=to_timestamp(?),manual_offer=?,notified_at=NULL
  WHERE event_id=? AND account_id=? RETURNING offer_until',
  [$expires,(int)$manual,$event['id'],$account]);
 if(!$offer)throw new DomainException('La persona non è più in lista d’attesa.');
 if(!waitlistCanNotify($candidate))return false;
 queueWaitlistOffer($event,$account,$candidate['email'],$offer['offer_until']);
 return true;
}

function waitlistEntry(int $eventId,int $accountId): ?array {
 return one('SELECT *,offer_until>clock_timestamp() AND NOT expired AS offered
  FROM event_waitlist WHERE event_id=? AND account_id=?',[$eventId,$accountId]);
}

function waitlistHolds(int $eventId,int $exceptAccount=0): int {
 return (int)one('SELECT count(*) AS total FROM event_waitlist
  WHERE event_id=? AND NOT expired AND offer_until>clock_timestamp() AND account_id<>?',[$eventId,$exceptAccount])['total'];
}

// Call while holding a row lock on the event.
function promoteWaitlist(array $event): void {
 if(!waitlistOpen($event))return;
 $id=(int)$event['id'];
 if(mailMode(participantMailSettings())==='graph'){
  $unnotified=rows('SELECT w.account_id,w.offer_until,a.email FROM event_waitlist w
   JOIN portal_accounts a ON a.id=w.account_id
   WHERE w.event_id=? AND NOT w.expired AND w.offer_until>clock_timestamp() AND w.notified_at IS NULL
   AND NOT a.email_unverified AND NOT a.test_only
   ORDER BY w.offer_until,w.account_id LIMIT 25',[$id]);
  foreach($unnotified as $offer)queueWaitlistOffer($event,(int)$offer['account_id'],$offer['email'],$offer['offer_until']);
 }
 query('UPDATE event_waitlist SET expired=true WHERE event_id=? AND NOT expired AND offer_until<=clock_timestamp()',[$id]);
 $free=(int)$event['capacity']-eventFilled($id)-waitlistHolds($id);
 if($free<=0)return;
 $candidates=rows('SELECT w.account_id,a.email,a.email_unverified FROM event_waitlist w JOIN portal_accounts a ON a.id=w.account_id
  WHERE w.event_id=? AND NOT w.expired AND w.offer_until IS NULL AND a.test_only=?
  ORDER BY w.priority,w.joined_at,w.account_id LIMIT '.min($free,25),[$id,(int)flag($event['test_only'])]);
 $expires=waitlistOfferExpiry($event);
 if($expires<=time())return;
 foreach($candidates as $candidate)reserveWaitlistOffer($event,$candidate,$expires,false);
}

function queueWaitlistOffer(array $event,int $account,string $email,string $until): void {
 $id=(int)$event['id'];
 $expires=strtotime($until);
 $message="Hai un posto riservato per ".$event['title'].".\n\nConferma l’iscrizione entro il ".formatEventTime($until).
  " accedendo a Eventizer.";
 if(flag($event['test_only']))throw new DomainException('Le notifiche non sono disponibili per gli eventi storici.');
 enqueuePortalMail('live','waitlist',$email,'Posto disponibile | '.$event['title'],$message,$expires,
  [],['event_id'=>$id,'account_id'=>$account,'until'=>$until],['Conferma l’iscrizione'=>eventMailUrl($event,'/eventi/','/iscriviti')]);
 query('UPDATE event_waitlist SET notified_at=clock_timestamp() WHERE event_id=? AND account_id=?',[$id,$account]);
}

function waitlistOfferValid(array $offer): bool {
 return one('SELECT 1 FROM event_waitlist w JOIN events e ON e.id=w.event_id
  WHERE w.event_id=? AND w.account_id=? AND w.offer_until=? AND w.offer_until>clock_timestamp() AND NOT w.expired
  AND e.published AND NOT e.archived AND NOT e.manually_completed AND e.waitlist_enabled AND e.start_at>clock_timestamp()
  AND (e.registrations_open_at IS NULL OR e.registrations_open_at<=clock_timestamp())
  AND coalesce(e.registrations_close_at,e.end_at)>clock_timestamp()',
  [$offer['event_id'],$offer['account_id'],$offer['until']])!==null;
}

function changeWaitlist(int $eventId,array $account,bool $join): void {
 atomic(function()use($eventId,$account,$join){
  $event=one('SELECT * FROM events WHERE id=? FOR UPDATE',[$eventId]);
  if(!$event||flag($event['test_only'])!==flag($account['test_only'])||!waitlistOpen($event))
   throw new DomainException('La lista d’attesa è chiusa.');
  if(eventAccountBooking($eventId,$account))return;
  if($join){
   $joined=query('INSERT INTO event_waitlist(event_id,account_id,priority)
    VALUES(?,?,(SELECT coalesce(max(priority)+1,0) FROM event_waitlist WHERE event_id=? AND NOT expired AND offer_until IS NULL))
    ON CONFLICT(event_id,account_id) DO UPDATE SET joined_at=clock_timestamp(),expired=false,offer_until=NULL,
     manual_offer=false,priority=excluded.priority,notified_at=NULL
    WHERE event_waitlist.expired OR event_waitlist.offer_until<=clock_timestamp()',[$eventId,$account['id'],$eventId])->rowCount();
  }else query('DELETE FROM event_waitlist WHERE event_id=? AND account_id=?',[$eventId,$account['id']]);
  promoteWaitlist($event);
  if($join&&$joined&&!flag(waitlistEntry($eventId,(int)$account['id'])['offered']))
   queueEventAdminAlert($event,'Nuova persona in lista d’attesa','Una persona è entrata in lista d’attesa. Apri Gestisci lista d’attesa per consultarla.');
 });
}

function waitlistMayBook(array $event,?array $account,?array $person=null): bool {
 $id=(int)$event['id'];
 if(waitlistOpen($event)){
  $myOffer=$account?waitlistEntry($id,(int)$account['id']):null;
  if($myOffer&&flag($myOffer['offered']))return true;
  $waiting=one('SELECT 1 FROM event_waitlist WHERE event_id=? AND NOT expired
   AND (offer_until IS NULL OR offer_until<=clock_timestamp()) LIMIT 1',[$id]);
  if($waiting)return false;
  return eventFilled($id,(int)($person['id']??0))+waitlistHolds($id)<(int)$event['capacity'];
 }
 return eventFilled($id,(int)($person['id']??0))<(int)$event['capacity'];
}

function waitlistPageSection(array $event,array $account,bool $canBook): string {
 if(!waitlistOpen($event))return $canBook?'':'<p class=notice>I posti disponibili sono esauriti.</p>';
 $params=['e'=>$event['id']];
 $entry=waitlistEntry((int)$event['id'],(int)$account['id']);
 if($entry&&flag($entry['offered'])){
  return '<p class=notice>Hai un posto riservato fino al '.h(formatEventTime($entry['offer_until'])).'. Conferma l’iscrizione entro quella scadenza.</p>'.
   post('participant-enrol',$params).'<button class="secondary participant-form-submit" name=action value=leave-waitlist>Rinuncia al posto</button></form>';
 }
 if($canBook)return '';
 $notice=waitlistCanNotify($account)?'Se ti viene riservato un posto, il portale accoderà un avviso email. Controlla lo stato anche in I miei eventi.':
  'Non riceverai un avviso email. Controlla la lista d’attesa in I miei eventi.';
 if($entry&&!flag($entry['expired'])&&$entry['offer_until']===null){
  return '<p class=notice>Sei in lista d’attesa. '.h($notice).'</p>'.
   post('participant-enrol',$params).'<button class="secondary participant-form-submit" name=action value=leave-waitlist>Esci dalla lista d’attesa</button></form>';
 }
 return '<p class=notice>'.($entry?'La tua offerta è scaduta. Puoi rimetterti in lista.':'I posti sono esauriti. Puoi entrare in lista d’attesa.').' '.h($notice).'</p>'.
  post('participant-enrol',$params).'<button class=participant-form-submit name=action value=join-waitlist>Entra in lista d’attesa</button></form>';
}

function eventWaitlistSummary(string $address): string {
 $account=participantEventAccount($address,false);
 if(!$account)return '';
 $items=rows('SELECT e.id,e.slug,e.title,w.offer_until,w.expired,
  NOT w.expired AND w.offer_until>clock_timestamp() AS offered,
  e.manually_completed OR coalesce(e.registrations_close_at,e.end_at)<=clock_timestamp() AS closed,
  e.registrations_open_at>clock_timestamp() AS scheduled
  FROM event_waitlist w JOIN portal_accounts a ON a.id=w.account_id JOIN events e ON e.id=w.event_id
  WHERE a.id=? AND NOT a.test_only AND NOT e.test_only
  AND e.waitlist_enabled AND e.published AND NOT e.archived AND e.start_at>clock_timestamp()
  ORDER BY e.start_at,e.id',[$account['id']]);
 if(!$items)return '';
 $html='<section class="surface event-waitlist"><h2>Lista d’attesa</h2><ul class=list>';
 foreach($items as $item){
  routeEvent($item);
  $open=!flag($item['closed'])&&!flag($item['scheduled']);
  $status=match(true){
   flag($item['closed'])=>'Iscrizioni chiuse',
   flag($item['scheduled'])=>'Iscrizioni non ancora aperte',
   flag($item['offered'])=>'Conferma entro '.formatEventTime($item['offer_until']),
   $item['offer_until']!==null||flag($item['expired'])=>'Offerta scaduta',
   default=>'In attesa',
  };
  $html.='<li><div><strong>'.h($item['title']).'</strong><small>'.h($status).'</small></div>'.
   a($open?'participant-enrol':'event',$open?'Gestisci':'Vedi evento',['e'=>$item['id']],'button secondary').'</li>';
 }
 return $html.'</ul></section>';
}

function reminderDraftBody(): string {
 $template=field('reminder_template');
 if($template==='standard')return '';
 if($template!==''&&$template!=='custom')throw new DomainException('Scegli il tipo di messaggio del promemoria.');
 $images=[];
 $html=cleanEmailText(field('reminder_body',80000),$images,false);
 return preg_match('/[^\s\p{Z}]/u',html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8'))?$html:'';
}

function eventReminderMessage(array $event,bool $test=false,bool $preview=false): array {
 $address=eventAddress($event);
 $details=formatEventTime($event['start_at'])."\n".$address;
 $ticketText=$test?'Questa è una prova: non contiene un biglietto né consente di annullare un’iscrizione.':
  'Mostra il QR di questa email al desk.';
 $body="Ti aspettiamo a ".$event['title'].".\n\n".$details."\n\n".$ticketText;
 $links=[];
 if($address!==''&&$address!=='Online')$links['Apri la mappa']='https://www.google.com/maps/search/?api=1&query='.rawurlencode($address);
 if(!$test)$links['Annulla l’iscrizione']=$preview?'#':eventMailUrl($event,'/i-miei-eventi/','/annulla');
 $custom=$event['reminder_body'];
 $formatted=$custom===''?'':$custom.'<p>'.nl2br(h($details),false).'</p><p>'.h($ticketText).'</p>';
 return [$body,$links,$formatted];
}

function eventReminderPreview(array $event): string {
 [$body,$links,$formatted]=eventReminderMessage($event,preview:true);
 $badge=str_repeat('0',32);
 return mailMessageHtml($body,$links,$formatted?:null).
  mailTicketMarkup($badge,'data:image/png;base64,'.base64_encode(ticketPng($badge))).
  (walletProviders()&&walletEventOpen($event)?eventMailLinks(['Salva il biglietto nel Wallet'=>'#']):'');
}

function queueEventOperations(?float $deadline=null): array {
 $errors=[];
 $hasTime=static fn(): bool => $deadline===null||microtime(true)<$deadline;
 $prepare=static function(string $operation,int $eventId,callable $work)use(&$errors): void {
  try{
   atomic(static function()use($work){
    query("SET LOCAL lock_timeout='500ms'");
    $work();
   });
  }
  catch(Throwable $exception){
   $detail=match((string)$exception->getCode()){
    '55P03'=>'Attesa del lock del database scaduta.',
    default=>$exception instanceof DomainException?$exception->getMessage():$exception::class.'.',
   };
   $errors[$operation.'-'.$eventId]='Preparazione '.$operation.' non riuscita per l’evento #'.$eventId.': '.
    $detail;
  }
 };
 if(!$hasTime())return [];
 $recoverOffers=mailMode(participantMailSettings())==='graph';
 $list=rows('SELECT id FROM events WHERE waitlist_enabled AND published AND NOT archived AND start_at>clock_timestamp()
  AND NOT test_only AND NOT manually_completed
  AND (registrations_open_at IS NULL OR registrations_open_at<=clock_timestamp())
  AND coalesce(registrations_close_at,end_at)>clock_timestamp()
  AND EXISTS(SELECT 1 FROM event_waitlist w JOIN portal_accounts a ON a.id=w.account_id
   WHERE w.event_id=events.id AND NOT w.expired
   AND (w.offer_until IS NULL OR w.offer_until<=clock_timestamp() OR
    (CAST(? AS boolean) AND w.notified_at IS NULL AND NOT a.email_unverified AND NOT a.test_only)))
  ORDER BY start_at,id',[(int)$recoverOffers]);
 foreach($list as $item){
  if(!$hasTime())return array_values($errors);
  $prepare('lista d’attesa',(int)$item['id'],static function()use($item){
   $event=one('SELECT * FROM events WHERE id=? FOR UPDATE',[$item['id']]);
   if($event)promoteWaitlist($event);
  });
 }
 if(!$hasTime())return array_values($errors);
 $reminders=rows("SELECT e.*,p.id AS person_id,p.badge,p.email FROM events e JOIN people p ON p.event_id=e.id
  CROSS JOIN LATERAL (SELECT ((e.start_at AT TIME ZONE 'Europe/Rome')-interval '1 day'*e.reminder_days)
   AT TIME ZONE 'Europe/Rome' AS due) reminder
  WHERE e.reminder_days IS NOT NULL AND e.published AND NOT e.archived AND e.start_at>clock_timestamp()
  AND reminder.due<=statement_timestamp() AND reminder.due>statement_timestamp()-interval '1 hour'*CAST(? AS integer)
  AND NOT e.test_only AND NOT e.manually_completed AND p.eligible AND p.registered AND p.checked_in IS NULL AND p.email<>''
  AND NOT EXISTS(SELECT 1 FROM portal_accounts a WHERE a.identity_email=lower(btrim(p.email))
   AND NOT a.test_only AND a.email_unverified)
  AND NOT EXISTS(SELECT 1 FROM event_reminders r WHERE r.person_id=p.id AND r.badge=p.badge AND r.starts_at=e.start_at)
  ORDER BY e.start_at,p.id LIMIT 100",[EVENT_REMINDER_CATCHUP_HOURS]);
 foreach($reminders as $event){
  if(!$hasTime())break;
  $prepare('promemoria',(int)$event['id'],static function()use($event){
   $inserted=query('INSERT INTO event_reminders(person_id,badge,starts_at)
    SELECT id,badge,CAST(? AS timestamptz) FROM people WHERE id=? AND badge=? AND eligible AND registered AND checked_in IS NULL
    ON CONFLICT DO NOTHING',[$event['start_at'],$event['person_id'],$event['badge']])->rowCount();
   if(!$inserted)return;
   [$body,$links,$formatted]=eventReminderMessage($event);
   $expires=strtotime($event['start_at']);
   enqueuePortalMail('live','reminder',$event['email'],'Promemoria | '.$event['title'],$body,$expires,
    ['badge'=>$event['badge'],'event_id'=>(int)$event['id'],'reminder_start'=>$event['start_at']],[],$links,$formatted);
  });
 }
 return array_values($errors);
}

const DESK_METRIC_LABELS=[
 'registered'=>'Iscritti', 'arrivals'=>'Presenti', 'queued'=>'Badge in coda',
 'claimed'=>'Badge in lavorazione', 'printed'=>'Stampe confermate', 'delivered'=>'Badge consegnati',
];

function deskBadgeOrder(): string {
 return '(p.delivered IS NOT NULL) DESC,(p.printed IS NOT NULL) DESC,(p.print_owner IS NOT NULL) DESC,
  p.eligible DESC,p.checked_in DESC NULLS LAST,(p.portal_account_id IS NOT NULL) DESC,p.id';
}

function deskBadgePeople(bool $arrivedOnly=true): string {
 $identity=eventPersonKey();
 $scope=$arrivedOnly?'p.checked_in IS NOT NULL':'p.eligible';
 return "SELECT DISTINCT ON ($identity) p.*,$identity AS person_key FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND $scope ORDER BY $identity,".deskBadgeOrder();
}

function eventDeskMetrics(int $id): array {
 $identity=eventPersonKey();
 return array_map('intval',one("WITH badge_people AS (".deskBadgePeople().")
  SELECT (SELECT count(DISTINCT $identity) FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
   WHERE p.event_id=? AND p.eligible AND p.registered) AS registered,
   count(*) AS arrivals,
   count(*) FILTER(WHERE delivered IS NULL AND print_owner IS NULL AND printed IS NULL) AS queued,
   count(*) FILTER(WHERE delivered IS NULL AND print_owner IS NOT NULL AND printed IS NULL) AS claimed,
   count(*) FILTER(WHERE printed IS NOT NULL) AS printed,
   count(*) FILTER(WHERE delivered IS NOT NULL) AS delivered FROM badge_people",[$id,$id]));
}

function deskLive(int $id): void {
 header('Content-Type: application/json; charset=utf-8');
 echo json_encode(eventDeskMetrics($id),JSON_THROW_ON_ERROR);
}

function deskLiveMarkup(int $id,array $count): string {
 $html='<dl class=desk-metrics aria-label="Stato del desk" data-desk-live="'.h(url('desk-live',['e'=>$id])).'">';
 foreach(DESK_METRIC_LABELS as $field=>$label)
  $html.='<div><dt>'.h($label).'</dt><dd data-metric="'.$field.'">'.h($count[$field]).'</dd></div>';
 return $html.'</dl><p class=muted role=status data-desk-live-error hidden>Stato in tempo reale non disponibile. Ricaricamento automatico in corso.</p>';
}

const EVENT_FEEDBACK_CATEGORIES=[
 'location_rating'=>'Location',
 'organization_rating'=>'Organizzazione',
 'sessions_rating'=>'Qualità sessioni',
 'catering_rating'=>'Catering e servizio',
];

function adminEventReport(int $id): void {
 $event=adminScopedEvent($id);
 $exportType=id('csv');
 if($exportType===3)exportAdminRoster($event,report:true);
 $categories=array_keys(EVENT_FEEDBACK_CATEGORIES);
 if($exportType===2){
  admin();
  $feedbackColumns=implode(',',array_map(fn($field)=>"f.$field",$categories));
  $responses=query("SELECT a.first_name,a.last_name,a.email,f.rating,f.comment,$feedbackColumns
   FROM event_feedback f JOIN portal_accounts a ON a.id=f.account_id
   WHERE f.event_id=? ORDER BY f.updated_at DESC,f.account_id",[$id]);
  audit('export feedback evento',$id);
  csv('feedback-evento.csv',['Nome','Cognome','Email','Voto complessivo (storico)','Commento',...array_values(EVENT_FEEDBACK_CATEGORIES)],$responses);
 }
 $params=['e'=>$id];
 $identity=eventPersonKey();
 $counts=one("SELECT count(*) FILTER(WHERE confirmed) AS iscritti,
  count(*) FILTER(WHERE attended) AS presenti,
  count(*) FILTER(WHERE cancelled AND NOT confirmed) AS annullati,
  count(*) FILTER(WHERE confirmed AND NOT attended) AS assenti,
  count(*) FILTER(WHERE attended AND NOT confirmed) AS ingressi_desk
  FROM (SELECT bool_or(p.registered AND p.eligible) AS confirmed,
   bool_or(p.checked_in IS NOT NULL) AS attended,bool_or(p.cancelled_at IS NOT NULL) AS cancelled
   FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.event_id=? GROUP BY $identity) stats",[$id]);
 $ended=eventCompleted($event);
 if(!$ended)unset($counts['assenti']);
 if(waitlistOpen($event)){
  $counts+=one('SELECT count(*) FILTER(WHERE NOT expired AND offer_until IS NULL) AS in_attesa,
   count(*) FILTER(WHERE NOT expired AND offer_until>clock_timestamp()) AS posti_riservati
   FROM event_waitlist WHERE event_id=?',[$id]);
 }
 $categoryAverages=implode(',',array_map(fn($field)=>"round(avg($field),2) AS media_$field",$categories));
 $feedback=one("SELECT count(*) AS risposte,$categoryAverages FROM event_feedback WHERE event_id=?",[$id]);
 if($exportType===1){
  $export=$counts+$feedback;
  csv('report-evento.csv',['Evento',...array_keys($export)],[[$event['title'],...array_values($export)]]);
 }
 $labels=['iscritti'=>'Iscritti confermati','presenti'=>'Presenti','annullati'=>'Iscrizioni annullate',
  'assenti'=>'Iscritti assenti','ingressi_desk'=>'Presenti non iscritti',
  'in_attesa'=>'In lista d’attesa','posti_riservati'=>'Posti riservati','risposte'=>'Risposte al questionario'];
 foreach(EVENT_FEEDBACK_CATEGORIES as $field=>$label)$labels['media_'.$field]=$label;
 $body=heading('Report evento',$event['title']).'<div class=toolbar>'.a('admin-event','Torna all’evento',$params).
  a('admin-event-report','Esporta report CSV completo',$params+['csv'=>3],'button').
  a('admin-event-report','Esporta riepilogo CSV',$params+['csv'=>1],'button secondary').
  (flag(me()['admin'])&&(int)$feedback['risposte']>0?
   a('admin-event-report','Esporta feedback CSV',$params+['csv'=>2],'button secondary'):'').
  '</div><dl class="desk-metrics event-report-metrics">';
 foreach($counts+$feedback as $field=>$value)$body.='<div><dt>'.h($labels[$field]).'</dt><dd>'.h($value??'—').'</dd></div>';
 $body.='</dl><p class=muted>Il report completo include assenti, cancellati e ingressi al Desk senza iscrizione. È riservato all’uso amministrativo. '.
  'Le risposte eliminate all’annullamento non sono recuperabili.'.
  ($ended?'':' Prima della fine dell’evento, Assente indica che il check-in non è ancora registrato.').'</p>';
 page('Report evento',$body);
}

function feedbackOpen(array $event): bool {
 return !flag($event['archived']??false)&&flag($event['feedback_enabled'])&&flag($event['attended'])&&
  (eventCompleted($event)||time()>=strtotime($event['start_at'])+(int)$event['feedback_delay_minutes']*60);
}

function feedbackRatingField(string $field,string $label,?array $response): string {
 $html='<label>'.h($label).'<select name="'.h($field).'" required><option value="">Scegli un voto da 1 a 5</option>';
 for($i=1;$i<=5;$i++)$html.='<option'.((int)($response[$field]??0)===$i?' selected':'').'>'.$i.'</option>';
 return $html.'</select></label>';
}

function participantFeedback(array $event,array $account,bool $isPost): void {
 if(!feedbackOpen($event))error(404,'Feedback non disponibile.');
 $params=['e'=>$event['id']];
 $keys=[$event['id'],$account['id']];
 if($isPost){
  $ratings=[];
  foreach(EVENT_FEEDBACK_CATEGORIES as $field=>$label){
   $value=field($field);
   if(!preg_match('/\A[1-5]\z/',$value))throw new DomainException($label.': seleziona un voto da 1 a 5.');
   $ratings[]=(int)$value;
  }
  $comment=field('comment',8000);
  if(mb_strlen($comment)>2000)throw new DomainException('Il commento può contenere al massimo 2000 caratteri.');
  atomic(function()use($keys,$ratings,$comment,$account){
   $current=one('SELECT feedback_enabled,feedback_delay_minutes,start_at,end_at,archived,manually_completed FROM events WHERE id=? FOR UPDATE',[$keys[0]]);
   $booking=participantBookingRows((int)$keys[0],$account,false,true)[0]??null;
   if(!$current||!feedbackOpen($current+['attended'=>$booking!==null]))throw new DomainException('Feedback non disponibile.');
   query('INSERT INTO event_feedback(event_id,account_id,location_rating,organization_rating,sessions_rating,catering_rating,comment)
    VALUES(?,?,?,?,?,?,?) ON CONFLICT(event_id,account_id) DO UPDATE SET
    location_rating=excluded.location_rating,organization_rating=excluded.organization_rating,
    sessions_rating=excluded.sessions_rating,catering_rating=excluded.catering_rating,
    comment=excluded.comment,updated_at=clock_timestamp()', [...$keys,...$ratings,$comment]);
  });
  flash('Grazie, abbiamo salvato il tuo feedback.');
  amvRedirect('participant-feedback',$params);
 }
 $response=one('SELECT * FROM event_feedback WHERE event_id=? AND account_id=?',$keys);
 $fields='';
 foreach(EVENT_FEEDBACK_CATEGORIES as $field=>$label)$fields.=feedbackRatingField($field,$label,$response);
 page('Feedback',heading('Feedback',$event['title']).'<section class="surface setup">'.
  '<p>Le tue risposte saranno visibili solo agli amministratori dell\'evento</p>'.
  post('participant-feedback',$params).$fields.
  '<label>Commento facoltativo<textarea name=comment maxlength=2000 rows=5>'.h($response['comment']??'').'</textarea></label>'.
  button($response?'Aggiorna feedback':'Invia feedback').'</form><p>'.a('participant-event','Torna all’iscrizione',$params).'</p></section>');
}
