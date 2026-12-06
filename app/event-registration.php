<?php
declare(strict_types=1);
defined('AMV') || exit;

const EVENT_REGISTRATION_KINDS=['participant'=>'Partecipante','sponsor'=>'Sponsor','speaker'=>'Speaker','staff'=>'Staff'];
const EVENT_CUSTOM_FIELD_COUNT=8;

function registrationFields(array $event): array {
 return json_decode($event['registration_fields']??'{}',true,8,JSON_THROW_ON_ERROR);
}

function eventRegistrationFieldVersion(array $fields): string {
 return hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR));
}

function adminRegistrationFields(array $event): string {
 $fields=registrationFields($event);
 $body='<section class=surface><h2>Campi di iscrizione</h2><p>Attiva i campi da mostrare anche nei moduli su invito. Le risposte sono facoltative e valgono solo per questo evento.</p>'.
  '<input type=hidden name=registration_fields_editor value=1>'.
  check('Mostra Preferenza pranzo','registration_meal',$fields['meal']??false).
  check('Mostra Note e richieste particolari','registration_notes_enabled',$fields['notes']??false).
  '<h3>Domande personalizzate</h3><p class=muted>Scrivi fino a otto domande di testo, per esempio «Hai intolleranze alimentari da segnalare?». Una domanda con risposte salvate può essere disattivata, ma non rinominata.</p><div class=split>';
 for($i=1;$i<=EVENT_CUSTOM_FIELD_COUNT;$i++){
  $key='field_'.$i;
  $body.='<div>'.in('Testo domanda '.$i,'registration_label_'.$i,$fields[$key]['label']??'','text',false,'maxlength=120').
   check('Mostra domanda '.$i,'registration_enabled_'.$i,$fields[$key]['enabled']??false).'</div>';
 }
 return $body.'</div></section>';
}

// Call under the event row lock so the question cannot change while an answer is saved.
function saveRegistrationFields(int $eventId,array $previous): void {
 $fields=['meal'=>isset($_POST['registration_meal']),'notes'=>isset($_POST['registration_notes_enabled'])];
 $old=registrationFields($previous);
 for($i=1;$i<=EVENT_CUSTOM_FIELD_COUNT;$i++){
  $key='field_'.$i;
  $label=eventRegistrationText('registration_label_'.$i,120);
  $enabled=isset($_POST['registration_enabled_'.$i]);
  if($label===''&&$enabled)throw new DomainException('Scrivi il testo della domanda '.$i.' prima di attivarla.');
  if(isset($old[$key])&&$old[$key]['label']!==$label&&
   one('SELECT 1 FROM people WHERE event_id=? AND jsonb_exists(registration_answers,?) LIMIT 1',[$eventId,$key]))
   throw new DomainException('La domanda '.$i.' ha già ricevuto risposte. Disattivala e usa un altro campo.');
  if($label!=='')$fields[$key]=['label'=>$label,'enabled'=>$enabled];
 }
 query('UPDATE events SET registration_fields=CAST(? AS jsonb) WHERE id=?',[json_encode($fields,JSON_THROW_ON_ERROR),$eventId]);
}

function eventRegistrationKind(int $id,?string $invite): string {
 if($invite===null)return 'participant';
 return one('SELECT kind FROM event_registration_links WHERE event_id=? AND token=?',[$id,$invite])['kind']
  ??throw new DomainException('Il link di invito non è valido per questo evento o è stato sostituito.');
}

function eventRegistrationText(string $key,int $limit): string {
 $text=field($key,$limit*4);
 if(!mb_check_encoding($text,'UTF-8')||str_contains($text,"\0")||mb_strlen($text)>$limit)
  throw new DomainException('Controlla la lunghezza e il contenuto delle richieste per l’evento.');
 return $text;
}

function eventRegistrationExtras(array $event): array {
 $fields=registrationFields($event);
 if(!hash_equals(eventRegistrationFieldVersion($fields),field('registration_fields_version',64)))
  throw new DomainException('Le domande di iscrizione sono cambiate. Riapri il modulo prima di confermare.');
 $answers=[];
 foreach($fields as $key=>$value){
  if(is_array($value)&&$value['enabled']&&($answer=eventRegistrationText('registration_'.$key,1000))!=='')$answers[$key]=$answer;
 }
 return [
  ($fields['meal']??false)?eventRegistrationText('meal_request',200):'',
  ($fields['notes']??false)?eventRegistrationText('registration_notes',1000):'',
  json_encode((object)$answers,JSON_THROW_ON_ERROR),
 ];
}

function eventRegistrationExtraFields(array $event): string {
 $fields=registrationFields($event);
 $html='';
 if($fields['meal']??false)
  $html.=in('Preferenza pranzo (facoltativa)','meal_request','','text',false,'maxlength=200 placeholder="Es. pranzo vegano"');
 if($fields['notes']??false)
  $html.='<label>Note e richieste particolari (facoltative)<textarea name=registration_notes rows=3 maxlength=1000></textarea></label>';
 foreach($fields as $key=>$value){
  if(is_array($value)&&$value['enabled'])
   $html.='<label>'.h($value['label']).' (facoltativa)<textarea name="registration_'.h($key).'" rows=2 maxlength=1000></textarea></label>';
 }
 return '<input type=hidden name=registration_fields_version value="'.eventRegistrationFieldVersion($fields).'">'.($html===''?'':$html.
  '<p class=muted>Gli amministratori possono consultare ed esportare le richieste. Le informazioni necessarie per il pasto possono essere comunicate al servizio di ristorazione. Indica solo ciò che serve all’organizzazione, senza aggiungere dettagli medici non necessari.</p>');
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
