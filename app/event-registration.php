<?php
declare(strict_types=1);
defined('AMV') || exit;

const EVENT_REGISTRATION_KINDS=['participant'=>'Partecipante','sponsor'=>'Sponsor','speaker'=>'Speaker','staff'=>'Staff'];

function eventRegistrationKind(int $id,?string $invite): string {
 if($invite===null)return 'participant';
 return one('SELECT kind FROM event_registration_links WHERE event_id=? AND token=?',[$id,$invite])['kind']
  ??throw new DomainException('Il link di invito non è valido per questo evento o è stato sostituito.');
}

function eventRegistrationExtras(): array {
 $meal=field('meal_request',800);
 $notes=field('registration_notes',4000);
 if(!mb_check_encoding([$meal,$notes],'UTF-8')||str_contains($meal,"\0")||str_contains($notes,"\0")||
  mb_strlen($meal)>200||mb_strlen($notes)>1000)
  throw new DomainException('Controlla la lunghezza e il contenuto delle richieste per l’evento.');
 return ['meal_request'=>$meal,'registration_notes'=>$notes];
}

function eventRegistrationExtraFields(): string {
 return in('Preferenza pranzo (facoltativa)','meal_request','','text',false,'maxlength=200 placeholder="Es. pranzo vegano"').
  '<label>Note e richieste particolari (facoltative)<textarea name=registration_notes rows=3 maxlength=1000></textarea></label>'.
  '<p class=muted>Gli amministratori possono consultare ed esportare le richieste. Le informazioni necessarie per il pasto possono essere comunicate al servizio di ristorazione. Indica solo ciò che serve all’organizzazione, senza aggiungere dettagli medici non necessari.</p>';
}

function adminRegistrationLinks(array $event): string {
 if(flag($event['archived'])||flag($event['test_only']))return '';
 $id=(int)$event['id'];
 $tokens=array_column(rows('SELECT kind,token FROM event_registration_links WHERE event_id=?',[$id]),'token','kind');
 $body='<section class="surface event-maintenance"><h2>Link di iscrizione</h2>'.
  '<p>Il link Partecipante è pubblico. Invia gli altri link solo agli invitati: chi riceve un link riservato può iscriversi anche a capienza raggiunta, ma non ottiene permessi operativi. Rigenerando un link, quello precedente smette di funzionare.</p>'.
  '<p class=muted>I link funzionano quando l’evento è pubblicato e le iscrizioni sono aperte.</p>'.
  in('Partecipante','public_registration_link',eventAbsoluteUrl('event',['e'=>$id]),'url',false,'readonly').'<div class=split>';
 foreach(EVENT_REGISTRATION_KINDS as $kind=>$label){
  if($kind==='participant')continue;
  $token=$tokens[$kind]??null;
  $body.='<div>'.($token!==null?
   in($label,'registration_link_'.$kind,eventAbsoluteUrl('participant-enrol',['e'=>$id,'invito'=>$token]),'url',false,'readonly'):
   '<p><strong>'.h($label).'</strong> · Link non generato</p>').
   post('admin-registration-links',['e'=>$id]).
   '<button class=secondary name=kind value="'.h($kind).'">'.($token===null?'Genera link ':'Rigenera link ').h($label).'</button></form></div>';
 }
 return $body.'</div></section>';
}

function generateEventRegistrationLink(int $id): never {
 adminScopedEvent($id);
 $kind=field('kind',20);
 if($kind==='participant'||!isset(EVENT_REGISTRATION_KINDS[$kind]))error(400,'Categoria di invito non valida.');
 atomic(function()use($id,$kind){
  $event=one('SELECT archived,test_only FROM events WHERE id=? FOR UPDATE',[$id]);
  if(!$event||flag($event['archived'])||flag($event['test_only']))
   throw new DomainException('Non è possibile generare link per questo evento.');
  query('INSERT INTO event_registration_links(event_id,kind,token) VALUES(?,?,?)
   ON CONFLICT(event_id,kind) DO UPDATE SET token=excluded.token',[$id,$kind,bin2hex(random_bytes(32))]);
  audit('generato link iscrizione '.$kind,$id);
 });
 flash('Link di iscrizione aggiornato.');
 amvRedirect('admin-event',['e'=>$id]);
}
