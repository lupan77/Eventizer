<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/event-registration-roles.php';

const EVENT_REGISTRATION_KINDS=['participant'=>'Partecipante','sponsor'=>'Sponsor','speaker'=>'Speaker','staff'=>'Staff'];
const EVENT_CUSTOM_FIELD_COUNT=6;

function registrationFields(array $event): array {
 return json_decode($event['registration_fields']??'{}',true,8,JSON_THROW_ON_ERROR);
}

function eventRegistrationFieldVersion(string $kind,array $fields): string {
 return hash('sha256',json_encode([$kind,$fields],JSON_THROW_ON_ERROR));
}

function configurableRegistrationFields(array $event): array {
 $keys=array_map(static fn($i)=>'field_'.$i,range(1,EVENT_CUSTOM_FIELD_COUNT));
 return array_intersect_key(registrationFields($event),array_flip($keys));
}

function visibleRegistrationFields(array $event,string $kind): array {
 $fields=array_filter(configurableRegistrationFields($event),static fn($field)=>
  $field['enabled']&&in_array($kind,$field['kinds']??array_keys(EVENT_REGISTRATION_KINDS),true));
 return array_map(static fn($field)=>$field['label'],$fields);
}

function adminRegistrationFields(array $event,callable $input,callable $toggle): string {
 $fields=configurableRegistrationFields($event);
 $body='<h3 id=campi-iscrizione>Campi di iscrizione</h3><p>Per ogni domanda, scegli in quali moduli di iscrizione mostrarla. '.
  'Seleziona tutte le categorie per una domanda comune. Le risposte sono facoltative e valgono solo per questo evento.</p>'.
  '<input type=hidden name=registration_fields_editor value=1>'.
  '<p class=muted>Puoi definire fino a sei domande di testo. Una domanda con risposte salvate può essere disattivata, ma non rinominata.</p><div class=split>';
 for($i=1;$i<=EVENT_CUSTOM_FIELD_COUNT;$i++){
  $field=$fields['field_'.$i]??[];
  $kinds=$field['kinds']??array_keys(EVENT_REGISTRATION_KINDS);
  $body.='<div>'.$input('Testo domanda '.$i,'registration_label_'.$i,$field['label']??'','text',false,'maxlength=120').
   $toggle('Mostra domanda '.$i,'registration_enabled_'.$i,$field['enabled']??false).
   '<fieldset><legend>Categorie per la domanda '.$i.'</legend><div class=split>';
  foreach(EVENT_REGISTRATION_KINDS as $kind=>$label)
   $body.=$toggle($label,'registration_kind_'.$i.'_'.$kind,in_array($kind,$kinds,true));
  $body.='</div></fieldset></div>';
 }
 return $body.'</div>';
}

// Call under the event row lock so the question cannot change while an answer is saved.
function saveRegistrationFields(int $eventId,array $previous): void {
 $old=registrationFields($previous);
 // Keep labels for historical answers to retired questions in admin exports.
 $fields=array_intersect_key($old,['field_7'=>true,'field_8'=>true]);
 for($i=1;$i<=EVENT_CUSTOM_FIELD_COUNT;$i++){
  $key='field_'.$i;
  $name='registration_label_'.$i;
  $label=eventEditorField($name,120);
  $enabled=isset($_POST['registration_enabled_'.$i]);
  $kinds=array_values(array_filter(array_keys(EVENT_REGISTRATION_KINDS),
   static fn($kind)=>isset($_POST['registration_kind_'.$i.'_'.$kind])));
  if($label===''&&$enabled)throw new EventEditorFieldError($name,'Scrivi il testo della domanda '.$i.' prima di attivarla.');
  if($enabled&&!$kinds)throw new EventEditorFieldError($name,'Seleziona almeno una categoria per la domanda '.$i.'.');
  if(isset($old[$key])&&$old[$key]['label']!==$label&&
   one('SELECT 1 FROM people WHERE event_id=? AND jsonb_exists(registration_answers,?) LIMIT 1',[$eventId,$key]))
   throw new EventEditorFieldError($name,'La domanda '.$i.' ha già ricevuto risposte. Disattivala e usa un altro campo.');
  if($label!=='')$fields[$key]=['label'=>$label,'enabled'=>$enabled,'kinds'=>$kinds];
 }
 query('UPDATE events SET registration_fields=CAST(? AS jsonb) WHERE id=?',[json_encode((object)$fields,JSON_THROW_ON_ERROR),$eventId]);
}

function registrationBadgeLabel(string $kind): string {
 return $kind==='participant'?'Attendee':EVENT_REGISTRATION_KINDS[$kind];
}

function eventPersonCategoryForm(string $route,array $params,array $person,string $extra=''): string {
 $options='';
 foreach(EVENT_REGISTRATION_KINDS as $kind=>$label)
  $options.='<option value="'.h($kind).'"'.(($person['base_registration_kind']??$person['registration_kind'])===$kind?' selected':'').'>'.h(registrationBadgeLabel($kind)).'</option>';
 return '<details><summary class=person-detail-summary>Categoria</summary>'.post($route,$params+['person'=>$person['id']]).
  '<input type=hidden name=action value=category>'.$extra.
  '<label>Categoria di iscrizione<select name=registration_kind required>'.$options.'</select></label>'.
  '<p class=muted>Il badge mostra la categoria con priorità più alta, incluse quelle assegnate dai ruoli.</p>'.
  button('Salva categoria','secondary').'</form></details>';
}

function eventPersonPredicate(): string {
 $key=eventPersonKey();
 return "p.event_id=? AND p.id IN (
  SELECT p.id FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND $key=(
   SELECT $key FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.event_id=? AND p.id=?
  )
 )";
}

function updateEventPersonCategory(int $eventId,int $personId): void {
 if(!standard()||!flag(me()['admin']??false))error(403,'Solo un amministratore può modificare la categoria.');
 $kind=field('registration_kind',32);
 if(!isset(EVENT_REGISTRATION_KINDS[$kind]))throw new DomainException('Categoria badge non valida.');
 if(!one('SELECT 1 FROM people WHERE event_id=? AND id=? AND (eligible OR checked_in IS NOT NULL)',[$eventId,$personId]))
  throw new DomainException('Partecipante non disponibile.');
 if(one('SELECT 1 FROM people p WHERE p.admin_staff AND '.eventPersonPredicate(),[$eventId,$eventId,$eventId,$personId]))
  throw new DomainException('Gli amministratori hanno sempre il badge Staff.');
 query("UPDATE people p SET registration_kind=?,staff_questions_pending=staff_questions_pending AND
  (assigned_staff OR operational_staff OR ?='staff') WHERE ".
  eventPersonPredicate(),[$kind,$kind,$eventId,$eventId,$eventId,$personId]);
 audit('categoria badge modificata',$eventId);
}

function registrationInviteToken(): string {
 $alphabet='0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
 for($attempt=0;$attempt<10;$attempt++){
  $token='';
  for($i=0;$i<5;$i++)$token.=$alphabet[random_int(0,strlen($alphabet)-1)];
  if(!one('SELECT 1 FROM event_registration_links WHERE token=?',[$token]))return $token;
 }
 throw new DomainException('Impossibile generare un nuovo codice di invito. Riprova.');
}

function eventRegistrationKind(int $id,?string $invite,bool $publicRequest=false): string {
 if($invite===null)return 'participant';
 $scope='registration-invite';
 $source=$publicRequest&&strlen($invite)===5?$id.'|'.($_SERVER['REMOTE_ADDR']??''):null;
 if($source!==null&&one("SELECT 1 FROM login_limits WHERE key=? AND attempts>=120
  AND started>=clock_timestamp()-interval '10 minutes'",[hash('sha256',$scope.'|'.$source)]))
  error(429,'Troppi tentativi. Riprova tra dieci minuti.');
 $match=one('SELECT kind FROM event_registration_links WHERE event_id=? AND token=?',[$id,$invite]);
 if($match)return $match['kind'];
 if($source!==null)rateAttempt($scope,$source,120);
 throw new DomainException('Il link di invito non è valido per questo evento o è stato sostituito.');
}

function eventRegistrationText(string $key,int $limit): string {
 $text=field($key,$limit*4);
 if(!mb_check_encoding($text,'UTF-8')||str_contains($text,"\0")||mb_strlen($text)>$limit)
  throw new DomainException('Controlla la lunghezza e il contenuto delle richieste per l’evento.');
 return $text;
}

function submittedEventAnswers(array $event,string $kind,bool $visibleOnly=false): string {
 $fields=visibleRegistrationFields($event,$kind);
 if(!hash_equals(eventRegistrationFieldVersion($kind,$fields),field('registration_fields_version',64)))
  throw new DomainException('Le domande di iscrizione sono cambiate. Riapri il modulo prima di confermare.');
 $answers=[];
 for($i=1;$i<=EVENT_CUSTOM_FIELD_COUNT;$i++){
  $key='field_'.$i;
  if($visibleOnly&&!isset($fields[$key]))continue;
  $answer=isset($fields[$key])?eventRegistrationText('registration_'.$key,1000):'';
  $answers[$key]=$answer===''?null:$answer;
 }
 return json_encode((object)$answers,JSON_THROW_ON_ERROR);
}

function eventRegistrationExtraFields(array $event,string $kind): string {
 $fields=visibleRegistrationFields($event,$kind);
 $html='';
 foreach($fields as $key=>$label)
  $html.='<label>'.h($label).' (facoltativa)<textarea name="registration_'.h($key).'" rows=2 maxlength=1000></textarea></label>';
 return '<input type=hidden name=registration_fields_version value="'.eventRegistrationFieldVersion($kind,$fields).'">'.($html===''?'':$html.
  '<p class=muted>Gli amministratori possono consultare ed esportare le richieste. Le informazioni necessarie per il pasto possono essere comunicate al servizio di ristorazione. Indica solo ciò che serve all’organizzazione, senza aggiungere dettagli medici non necessari.</p>');
}

function adminRegistrationLinks(array $event): string {
 if(flag($event['archived'])||flag($event['test_only']))return '';
 $id=(int)$event['id'];
 $tokens=array_column(rows('SELECT kind,token FROM event_registration_links WHERE event_id=?',[$id]),'token','kind');
 $body='<section class="surface event-maintenance"><h2>Link di iscrizione</h2>'.
  '<p>Il link Partecipante è pubblico. Invia gli altri link solo agli invitati: chi riceve un link riservato può iscriversi anche a capienza raggiunta, ma non ottiene permessi operativi. Rigenerando un link, quello precedente smette di funzionare.</p>'.
  '<p class=muted>I link funzionano quando l’evento è pubblicato e le iscrizioni sono aperte.</p>'.
  '<p>In <a href="#campi-iscrizione">Campi di iscrizione</a> puoi scegliere quali domande mostrare per ogni categoria.</p>'.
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
  query('SELECT pg_advisory_xact_lock(68170435)');
  query('INSERT INTO event_registration_links(event_id,kind,token) VALUES(?,?,?)
   ON CONFLICT(event_id,kind) DO UPDATE SET token=excluded.token',[$id,$kind,registrationInviteToken()]);
  audit('generato link iscrizione '.$kind,$id);
 });
 flash('Link di iscrizione aggiornato.');
 amvRedirect('admin-event',['e'=>$id,'scheda'=>'iscrizioni']);
}
