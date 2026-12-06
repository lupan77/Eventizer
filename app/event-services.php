<?php
declare(strict_types=1);
defined('AMV') || exit;

function adminScopedEvent(int $id): array {
 $event=event($id);
 if(flag(me()['test_only'])&&!flag($event['test_only']))error(404,'Evento non disponibile.');
 return $event;
}

function eventRegistrationStatus(array $event): string {
 $now=time();
 if($now>=strtotime($event['registrations_close_at']??$event['end_at']))return 'closed';
 if(!empty($event['registrations_open_at'])&&$now<strtotime($event['registrations_open_at']))return 'scheduled';
 return 'open';
}

function eventRegistrationMessage(array $event): string {
 return match(eventRegistrationStatus($event)){
  'scheduled'=>'Iscrizioni dal '.formatEventTime($event['registrations_open_at']),
  'closed'=>'Iscrizioni chiuse',
  default=>!empty($event['registrations_close_at'])?'Iscrizioni fino al '.formatEventTime($event['registrations_close_at']):'',
 };
}

function eventPublicationChecklist(array $event): string {
 $steps=[
  'Descrizione'=>trim($event['description'])!==''?'Aggiunta':'Da aggiungere',
  'Luogo'=>match(true){
   $event['online_url']!==''=>'Collegamento online configurato',
   $event['address']!==''=>'Indirizzo configurato',
   default=>'Verifica l’indirizzo della sede',
  },
  'Date'=>strtotime($event['end_at'])<=time()?'Evento concluso':formatEventTime($event['start_at']).' – '.formatEventTime($event['end_at']),
  'Iscrizioni'=>eventRegistrationMessage($event)?:'Iscrizioni aperte con la pubblicazione',
  'Agenda'=>$event['agenda']?'Sincronizzata':($event['sessionize_id']?'Da sincronizzare':'Sessionize da configurare'),
  'Desk'=>flag($event['desk_open'])?'Abilitato':'Disabilitato',
 ];
 $html='<details class="surface event-maintenance"><summary>Controlli prima della pubblicazione</summary><dl class=event-checklist>';
 foreach($steps as $key=>$value)$html.='<div><dt>'.h($key).'</dt><dd>'.h($value).'</dd></div>';
 return $html.'</dl></details>';
}

function eventServicePager(string $route,int $id,int $page,int $pages): string {
 if($pages<=1)return '';
 $params=['e'=>$id];
 return '<nav class=pagination aria-label="Pagine elenco">'.
  ($page>1?a($route,'Precedente',$params+['pagina'=>$page-1],'button secondary'):'').
  '<span>Pagina '.$page.' di '.$pages.'</span>'.
  ($page<$pages?a($route,'Successiva',$params+['pagina'=>$page+1],'button secondary'):'').'</nav>';
}

function resendEventTicket(array $event,int $personId,?string $identity=null): void {
 ensureMailQueue();
 $eventId=(int)$event['id'];
 $queued=atomic(function()use($eventId,$personId,$identity){
  $event=one('SELECT * FROM events WHERE id=? FOR UPDATE',[$eventId]);
  if(!$event||flag($event['test_only']))
   throw new DomainException('Iscrizione non disponibile.');
  [$filter,$args]=$identity===null?['true',[]]:participantBookingOwner($identity);
  $person=one('SELECT p.id,p.badge,coalesce(a.identity_email,lower(btrim(p.email))) AS email,coalesce(a.email_unverified,false) AS email_unverified
   FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
   WHERE p.id=? AND p.event_id=? AND p.registered AND p.eligible AND '.$filter.' FOR UPDATE OF p',
   [$personId,$eventId,...$args]);
  if(!$person||!filter_var($person['email'],FILTER_VALIDATE_EMAIL)||!badgeCode($person['badge']))
   throw new DomainException('Biglietto o indirizzo email non disponibile.');
  if(flag($person['email_unverified']))throw new DomainException('Il biglietto è disponibile nel portale. Verifica l’indirizzo prima di inviarlo via email.');
  if(one("SELECT 1 FROM ticket_resends WHERE person_id=? AND requested_at>clock_timestamp()-interval '1 minute'",[$personId]))return false;
  $outbox=queueRegistrationNotice($event,$person,$person['badge'],true);
  query('INSERT INTO ticket_resends(person_id,outbox_id) VALUES(?,?) ON CONFLICT(person_id) DO UPDATE
   SET outbox_id=excluded.outbox_id,requested_at=clock_timestamp()',[$personId,$outbox]);
  audit('biglietto reinviato',$eventId);
  return true;
 });
 flash($queued?'Biglietto aggiunto alla coda email.':'Il biglietto è già stato richiesto. Riprova tra un minuto.');
}

function adminTicketResend(int $eventId): never {
 $event=adminScopedEvent($eventId);
 resendEventTicket($event,id('person'));
 amvRedirect('admin-registrations',['e'=>$eventId,'pagina'=>max(1,id('pagina'))]);
}

function adminWaitlist(int $eventId,bool $saving): void {
 $event=adminScopedEvent($eventId);
 if($saving){
  ensureMailQueue();
  $account=id('account');
  $action=field('action');
  if(!$account||!in_array($action,['release','resend'],true))error(405,'Operazione non disponibile.');
  $message=atomic(function()use($eventId,$account,$action){
   $current=one('SELECT * FROM events WHERE id=? FOR UPDATE',[$eventId]);
   if(!$current||flag($current['archived'])||flag($current['test_only']))
    throw new DomainException('Evento non disponibile.');
   $entry=one("SELECT w.*,a.email,w.offer_until>clock_timestamp() AND NOT w.expired AS offered,
    w.notified_at>clock_timestamp()-interval '1 minute' AS recently_notified FROM event_waitlist w
    JOIN portal_accounts a ON a.id=w.account_id
    WHERE w.event_id=? AND w.account_id=? AND a.test_only=? FOR UPDATE OF w",
    [$eventId,$account,(int)flag($current['test_only'])]);
   if(!$entry||!flag($entry['offered']))return 'Il posto riservato è già scaduto o è stato confermato.';
   if($action==='release'){
    if(($_POST['confirm']??null)!=='1')throw new DomainException('Conferma prima di liberare il posto.');
    query('UPDATE event_waitlist SET expired=true WHERE event_id=? AND account_id=?',[$eventId,$account]);
    promoteWaitlist($current);
    audit('posto riservato liberato',$eventId);
    return 'Posto liberato.';
   }
   if(!waitlistOpen($current))throw new DomainException('La lista d’attesa è chiusa.');
   if(flag($entry['recently_notified']))return 'Avviso già richiesto. Riprova tra un minuto.';
   queueWaitlistOffer($current,$account,$entry['email'],$entry['offer_until']);
   audit('avviso lista d’attesa reinviato',$eventId);
   return 'Avviso aggiunto alla coda email.';
  });
  flash($message);
  amvRedirect('admin-event-waitlist',['e'=>$eventId,'pagina'=>max(1,id('pagina'))]);
 }
 $page=max(1,id('pagina'));
 $count=(int)one('SELECT count(*) AS total FROM event_waitlist WHERE event_id=?',[$eventId])['total'];
 $pages=max(1,(int)ceil($count/50));
 $page=min($page,$pages);
 $items=rows('SELECT w.*,a.first_name,a.last_name,a.email,w.offer_until>clock_timestamp() AND NOT w.expired AS offered
  FROM event_waitlist w JOIN portal_accounts a ON a.id=w.account_id
  WHERE event_id=? ORDER BY w.expired,w.joined_at,w.account_id LIMIT 50 OFFSET ?',[$eventId,($page-1)*50]);
 $html=heading('Lista d’attesa',$event['title']).'<div class=toolbar>'.a('admin-event','Torna all’evento',['e'=>$eventId]).
  '</div><section class=surface>';
 if(!$items)$html.='<p>Nessun nominativo in lista.</p>';
 else {
  $html.='<ul class=list>';
  foreach($items as $item){
   $offered=flag($item['offered']);
   $state=$offered?'Riservato fino al '.formatEventTime($item['offer_until']):
    (flag($item['expired'])||$item['offer_until']!==null?'Offerta scaduta o ritirata':'In lista d’attesa');
   $html.='<li><div><strong>'.h(trim($item['first_name'].' '.$item['last_name'])?:$item['email']).'</strong><small>'.
    h($item['email'].' · '.$state).'</small></div>';
   if($offered&&!flag($event['archived'])){
    $params=['e'=>$eventId,'pagina'=>$page,'account'=>$item['account_id']];
    $html.='<div class=row>'.($offered&&waitlistOpen($event)?post('admin-event-waitlist',$params).
     '<button class=secondary name=action value=resend>Reinvia avviso</button></form>':'').
     '<details><summary>Libera posto</summary>'.post('admin-event-waitlist',$params).
     '<label class=toggle><input type=checkbox name=confirm value=1 required>Confermo di liberare il posto</label>'.
     '<button name=action value=release>Libera posto</button></form></details></div>';
   }
   $html.='</li>';
  }
  $html.='</ul>'.eventServicePager('admin-event-waitlist',$eventId,$page,$pages);
 }
 page('Lista d’attesa',$html.'</section>');
}
