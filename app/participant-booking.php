<?php
declare(strict_types=1);
defined('AMV') || exit;

function participantBookingRows(int $eventId,array $account,bool $lock=false,bool $present=false): array {
 [$owner,$args]=participantBookingOwner($account['identity_email']);
 return rows('SELECT p.id,p.badge FROM people p WHERE p.event_id=? AND p.eligible AND p.registered AND '.$owner.
  ($present?' AND p.checked_in IS NOT NULL':'').' ORDER BY (p.portal_account_id=?) DESC NULLS LAST,p.id'.
  ($lock?' FOR UPDATE OF p':''),[$eventId,...$args,$account['id']]);
}

function participantCancellationToken(int $eventId,array $account,array $bookings): string {
 return hash_hmac('sha256',json_encode([$eventId,(int)$account['id'],$bookings],JSON_THROW_ON_ERROR),
  $_SESSION[csrfSessionKey()]);
}

function queueCancellationNotices(array $event,array $account,array $cancelled,bool $selfCancellation=true): void {
 $address=$account['email'];
 $eventDetails=$event['title']."\n".formatEventTime($event['start_at']);
 enqueuePortalMail('live','cancellation',$address,'Iscrizione annullata | Eventizer',
  "La tua iscrizione è stata annullata.\n\n".$eventDetails,time()+86400,
  cancellation:['event_id'=>$event['id'],'account_id'=>$account['id'],'person_id'=>$cancelled['id'],
   'cancelled_at'=>$cancelled['cancelled_at']]);
 if(!$selfCancellation)return;
 $body="Un partecipante ha annullato la propria iscrizione.\n\n".$eventDetails;
 if($event['contact_email']!==''){
  queueEventContactNotice($event,$account,'cancellation',ADMIN_CANCELLATION_SUBJECT,$body,time()+86400);
  return;
 }
 if(mailMode(participantMailSettings())!=='graph')return;
 $admins=rows('SELECT DISTINCT identity_email AS email FROM users WHERE admin AND active
  AND NOT test_only AND identity_email<>?',[$address]);
 foreach($admins as $admin){
  enqueuePortalMail('live','admin-alert',$admin['email'],ADMIN_CANCELLATION_SUBJECT,
   $body.participantMailReference($account),time()+86400,eventId:(int)$event['id']);
 }
}

function cancelEventBookings(int $eventId,array $ids): array {
 if(!$ids)throw new DomainException('Iscrizione non più disponibile.');
 $marks=implode(',',array_fill(0,count($ids),'?'));
 if(one("SELECT 1 FROM people WHERE event_id=? AND admin_staff AND id IN ($marks)",[$eventId,...$ids]))
  throw new DomainException('Le iscrizioni automatiche degli amministratori non si possono annullare.');
 return one("UPDATE people SET eligible=false,sharing=false,sharing_registrants=false,staff_questions_pending=false,
  registration_answers='{}',cancelled_at=statement_timestamp()
  WHERE event_id=? AND eligible AND registered AND id IN ($marks) RETURNING id,cancelled_at",[$eventId,...$ids])
  ??throw new DomainException('Iscrizione non più disponibile.');
}

function participantCancel(int $eventId,array $account,bool $isPost): void {
 $event=event($eventId);
 if(flag($event['test_only'])!==flag($account['test_only']))error(404,'Iscrizione non disponibile.');
 if(flag((participantEvents($account['identity_email'],$eventId)[0]??[])['admin_staff']??false))
  error(403,'Le iscrizioni automatiche degli amministratori non si possono annullare.');
 if($isPost){
  if(($_POST['confirm']??null)!=='1'){
   flash('Seleziona la casella per confermare l’annullamento.');
   amvRedirect('participant-cancel',['e'=>$eventId]);
  }
  $result=atomic(function()use($eventId,$account){
   $current=one('SELECT * FROM events WHERE id=? FOR UPDATE',[$eventId]);
   if(!$current||flag($current['test_only'])!==flag($account['test_only']))return 'missing';
   $bookings=participantBookingRows($eventId,$account,true);
   if(!$bookings)return 'missing';
   $token=$_POST['booking_token']??null;
   if(!is_string($token)||!hash_equals(participantCancellationToken($eventId,$account,$bookings),$token))return 'stale';
   $cancelled=cancelEventBookings($eventId,array_column($bookings,'id'));
   queueCancellationNotices($current,$account,$cancelled);
   promoteWaitlist($current);
   audit('iscrizione annullata dal partecipante',$eventId);
   return 'cancelled';
  });
  if($result==='missing')error(404,'Iscrizione non disponibile. Potrebbe essere già stata annullata.');
  if($result==='stale'){
   flash('L’iscrizione è cambiata. Verifica i dati prima di confermare.');
   amvRedirect('participant-cancel',['e'=>$eventId]);
  }
  flash('Iscrizione annullata. Le notifiche sono state registrate.');
  amvRedirect('participant-home');
 }
 $bookings=participantBookingRows($eventId,$account);
 if(!$bookings)error(404,'Iscrizione non disponibile.');
 $form=post('participant-cancel',['e'=>$eventId]);
 page('Annulla iscrizione',heading('Annulla iscrizione',$event['title']).
  '<section class="surface setup" aria-label="Conferma annullamento">'.
  '<p>La tua iscrizione a questo evento verrà annullata e il biglietto non sarà più valido.</p>'.
  $form.'<input type=hidden name=booking_token value="'.h(participantCancellationToken($eventId,$account,$bookings)).'">'.
  '<label class=toggle><input type=checkbox name=confirm value=1 required>Confermo di voler annullare la mia iscrizione</label>'.
  '<div class=booking-actions>'.a('participant-event','Mantieni iscrizione',['e'=>$eventId],'button secondary').
  button('Conferma annullamento','danger').'</div></form></section>', ['noindex'=>true]);
}

function pendingStaffEvent(string $identity): ?array {
 [$owner,$args]=participantBookingOwner($identity);
 $events=rows("SELECT DISTINCT e.id,e.start_at,e.registration_fields FROM events e JOIN people p ON p.event_id=e.id
  WHERE p.eligible AND p.registered AND p.staff_questions_pending
   AND NOT e.archived AND NOT e.test_only AND NOT e.manually_completed AND e.end_at>CURRENT_TIMESTAMP AND $owner
  ORDER BY e.start_at,e.id",$args);
 foreach($events as $event)if(visibleRegistrationFields($event,'staff'))return $event;
 return null;
}

function saveStaffRegistrationAnswers(int $eventId,string $identity): bool {
 return atomic(function()use($eventId,$identity){
  $current=one('SELECT * FROM events WHERE id=? AND NOT archived AND NOT test_only
   AND NOT manually_completed AND end_at>CURRENT_TIMESTAMP FOR UPDATE',[$eventId]);
  if(!$current||!visibleRegistrationFields($current,'staff'))return false;
  [$owner,$args]=participantBookingOwner($identity);
  if(!rows("SELECT p.id FROM people p
   WHERE p.event_id=? AND p.eligible AND p.registered AND p.staff_questions_pending AND $owner
   ORDER BY p.id FOR UPDATE",[$eventId,...$args]))return false;
  $answers=submittedEventAnswers($current,'staff',visibleOnly:true);
  return query("UPDATE people p SET staff_questions_pending=false,
   registration_answers=jsonb_strip_nulls(registration_answers || CAST(? AS jsonb))
   WHERE p.event_id=? AND p.eligible AND p.registered AND p.staff_questions_pending AND $owner",
   [$answers,$eventId,...$args])->rowCount()>0;
 });
}

function resumeAfterStaffQuestions(string $identity,?int $eventId=null): never {
 if($eventId===null)flash('Le domande di iscrizione non sono più disponibili.');
 if(isset($_SESSION['participant_after_staff'])){
  $return=$_SESSION['participant_after_staff'];
  unset($_SESSION['participant_after_staff']);
  continueParticipantSignIn(...$return);
 }
 if($next=pendingStaffEvent($identity))amvRedirect('participant-staff-questions',['e'=>$next['id']]);
 if($eventId!==null)amvRedirect('participant-event',['e'=>$eventId]);
 amvRedirect('participant-home');
}

function participantStaffQuestions(array $event,string $identity,bool $isPost): void {
 $eventId=(int)$event['id'];
 $pending=flag($event['staff_questions_pending'])&&!eventCompleted($event)&&visibleRegistrationFields($event,'staff');
 if(!$pending||$isPost){
  if($pending&&!saveStaffRegistrationAnswers($eventId,$identity))resumeAfterStaffQuestions($identity);
  resumeAfterStaffQuestions($identity,$eventId);
 }
 page('Domande di iscrizione',heading('Domande di iscrizione',$event['title']).'<section class="surface setup">'.
  '<p>Sei già iscritto come Staff. Le risposte sono facoltative: puoi proseguire anche senza compilare i campi.</p>'.
  post('participant-staff-questions',['e'=>$eventId]).eventRegistrationExtraFields($event,'staff').
  button('Continua','participant-form-submit').'</form></section>',['noindex'=>true]);
}

function participantSponsorPreferenceAvailable(array $event): bool {
 return flag($event['sponsors_open'])||flag($event['sharing_enabled']);
}

function participantSponsorPreference(array $event,array $account,bool $isPost): void {
 $id=(int)$event['id'];
 $test=flag($event['test_only']);
 if(!participantSponsorPreferenceAvailable($event))error(404,'Preferenza non disponibile per questo evento.');
 routeEvent($event);
 $params=['e'=>$id];
 $unverified=flag($account['email_unverified']);
 $sponsors=rows('SELECT name FROM sponsors WHERE event_id=? AND active ORDER BY name,id',[$id]);
 if($isPost){
  $choice=field('sharing');
  if(!in_array($choice,['0','1'],true))error(400,'Indica la preferenza di condivisione.');
  $enabled=(int)$choice;
  if($enabled&&$unverified)throw new DomainException('Verifica la tua email prima di autorizzare la condivisione con gli sponsor.');
  [$owner,$args]=participantBookingOwner($account['identity_email']);
  $updated=query('UPDATE people p SET sharing=?,sharing_registrants=? FROM events e WHERE e.id=? AND e.id=p.event_id
   AND e.test_only=? AND p.eligible AND p.registered AND '.$owner.'
   AND (NOT CAST(? AS boolean) OR (e.sponsors_open AND EXISTS(SELECT 1 FROM sponsors s WHERE s.event_id=e.id AND s.active)))',
   [$enabled,$enabled,$id,(int)$test,...$args,$enabled])->rowCount();
  if(!$updated)error(404,'Preferenza non disponibile per questo evento.');
  flash($enabled?'Condivisione con gli sponsor attivata.':'Condivisione con gli sponsor revocata.');
  if($enabled||flag($event['sponsors_open']))amvRedirect('participant-sharing',$params);
  amvRedirect('participant-sponsor-preferences');
 }
 $enabled=flag($event['sharing_enabled']);
 $body=heading('Dati per gli sponsor',$event['title']).'<section class="surface setup">'.
  '<p>Se autorizzi la condivisione, gli sponsor di questo evento potranno ricevere nome, cognome, azienda, ruolo ed email per contattarti in relazione all’evento, anche se non fai check-in.</p>'.
  ($sponsors?'<p><strong>Sponsor attivi</strong><br>'.h(implode(', ',array_column($sponsors,'name'))).'</p>':'').
  '<p>'.($unverified?'I dati non sono disponibili agli sponsor finché la tua email non è verificata.':
   ($enabled?(!flag($event['sharing_registrants_enabled'])?'Condivisione attiva solo in caso di presenza. Puoi estenderla anche se non partecipi.':'Condivisione attiva anche senza check-in.'):'Condivisione disattivata.')).'</p>';
 if($enabled||(!$unverified&&$sponsors&&flag($event['sponsors_open']))){
  $body.=post('participant-sharing',$params).'<div class=booking-actions>'.
   a('participant-sponsor-preferences','Torna alle preferenze',[],'button secondary').
   ($enabled?'<button name=sharing value=0>Revoca condivisione</button>':'').
   (!$enabled||!flag($event['sharing_registrants_enabled'])?'<button name=sharing value=1>Autorizza condivisione</button>':'').
   '</div></form>';
 }else $body.=a('participant-sponsor-preferences','Torna alle preferenze',[],'button secondary');
 page('Dati per gli sponsor',$body.'</section>',['noindex'=>true]);
}

function participantEventHeader(array $event,string $active): string {
 routeEvent($event);
 $params=['e'=>$event['id']];
 $tabs=['details'=>['participant-event','Dettagli',$params]];
 if(participantAgendaAvailable($event)){
  $tabs['agenda']=['participant-agenda','Agenda',$params+['vista'=>'programma']];
  if(in_array($active,['agenda','saved'],true))$tabs['saved']=['participant-agenda','Sessioni salvate',$params];
 }
 $tabs['address-book']=['participant-address-book','Rubrica',$params];
 if(flag(gamificationSettings((int)$event['id'])['enabled']??false)){
  $tabs['details'][1]='Dettaglio';
  $tabs['points']=['participant-gamification','Saldo punti',$params];
 }
 $html=heading($event['title'],'La mia iscrizione').'<nav class=section-tabs aria-label="Sezioni dell’iscrizione">';
 foreach($tabs as $tab=>[$route,$label,$link])
  $html.='<a href="'.h(url($route,$link)).'"'.($tab===$active?' aria-current=page':'').'>'.h($label).'</a>';
 return $html.'</nav>';
}

function participantContactSponsors(int $eventId,string $identity,int $sponsorId=0): array {
 [$owner,$args]=participantBookingOwner($identity);
 return rows('SELECT s.id,s.name,s.website,s.logo IS NOT NULL AS has_logo FROM sponsors s WHERE s.event_id=? AND EXISTS(
  SELECT 1 FROM contacts c JOIN people p ON p.event_id=c.event_id AND p.id=c.person_id
  WHERE c.event_id=s.event_id AND c.sponsor_id=s.id AND p.registered AND p.eligible AND '.$owner.')'.
  ($sponsorId?' AND s.id=?':'').' ORDER BY lower(s.name),s.id',
  $sponsorId?[$eventId,...$args,$sponsorId]:[$eventId,...$args]);
}

function participantAddressBook(array $event,string $identity): void {
 $eventId=(int)$event['id'];
 $sponsors=participantContactSponsors($eventId,$identity);
 $GLOBALS['event_assets']=true;
 $body='<article class="participant-area booking-detail">'.participantEventHeader($event,'address-book').
  '<section class="surface event-sponsors" aria-labelledby=participant-address-book-title><h2 id=participant-address-book-title>Rubrica</h2>'.
  ($sponsors?renderSponsorGrid($sponsors,$eventId,'participant-address-book-logo'):
   '<p>Nessuno sponsor ti ha ancora aggiunto alla propria rubrica per questo evento.</p>').'</section></article>';
 page('Rubrica',$body,['noindex'=>true]);
}

function participantBookingPage(array $event,string $identity,bool $test): void {
 $eventId=(int)$event['id'];
 $GLOBALS['event_assets']=true;
 $where=eventAddress($event);
 $description=eventDescription($event);
 $body='<article class="participant-area booking-detail">'.participantEventHeader($event,'details').
  '<section class="surface booking-summary" aria-labelledby=booking-summary-title>'.
  '<div class=booking-title><h2 id=booking-summary-title>Riepilogo iscrizione</h2>'.
  '<div class=booking-status><span class=pill>Iscrizione confermata</span>'.
  (flag($event['attended'])?'<span class=pill>Presenza registrata</span>':'').
  ($test?'<span class=pill>Evento di prova</span>':'').'</div></div>'.
  '<dl class=booking-facts><div><dt>Data e ora</dt><dd>'.h(formatEventTime($event['start_at'])).'</dd></div>'.
  ($where===''?'':'<div><dt>Luogo</dt><dd>'.h($where).'</dd></div>').
  '<div><dt>Categoria</dt><dd>'.h(EVENT_REGISTRATION_KINDS[$event['registration_kind']]).'</dd></div>'.
  '<div><dt>Email</dt><dd>'.h($identity).'</dd></div></dl>'.
  '<div class=booking-actions>'.
  a('participant-ticket-view','Mostra biglietto',['e'=>$eventId],'button').
  (flag($event['staff_questions_pending'])&&!eventCompleted($event)&&visibleRegistrationFields($event,'staff')?
   a('participant-staff-questions','Domande di iscrizione',['e'=>$eventId],'button secondary'):'').
  (feedbackOpen($event)?a('participant-feedback','Lascia un feedback',['e'=>$eventId],'button secondary'):'').
  (flag($event['admin_staff'])?'':a('participant-cancel','Annulla iscrizione',['e'=>$eventId],'button secondary booking-cancel')).
  '</div></section>'.
  '<section class="surface ticket-card"><div><h2>Biglietto per il check-in</h2><p>Mostra questo QR al desk dal telefono o dall’email di conferma.</p></div>'.
  '<img class=ticket-qr src="'.h(url('participant-ticket',['e'=>$eventId])).'" width=264 height=264 alt="QR personale per il check-in">'.
  walletButtons($event).
  post('participant-ticket-resend',['e'=>$eventId]).button('Reinvia biglietto via email','secondary').'</form></section>'.
  ($description===''?'':'<section class=surface><h2>Informazioni sull’evento</h2><div class=event-prose>'.$description.'</div></section>').'</article>';
 page($event['title'],$body,['noindex'=>true]);
}
