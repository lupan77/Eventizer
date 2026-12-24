<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/event-referrals.php';

function eventLocation(array $event): string {
 return ($event['locality']??'')!==''?$event['locality']:($event['venue']?:(($event['online_url']??'')!==''?'Online':''));
}

function eventAddress(array $event): string {
 return implode(', ',array_unique(array_filter([$event['address']??'',eventLocation($event)],fn($value)=>$value!=='')));
}

function eventDescription(array $event): string {
 return $event['description_html']??nl2br(h($event['description']),false);
}

function mapsEmbedInput(string $input): string {
 if($input==='')return '';
 if(str_starts_with($input,'<')){
  $document=new DOMDocument();
  $document->loadHTML($input,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
  $input=$document->getElementsByTagName('iframe')->item(0)?->getAttribute('src')??'';
 }
 $parts=parse_url($input);
 if(!campaignHttps($input)||($parts['host']??'')!=='www.google.com'||($parts['path']??'')!=='/maps/embed'||
  isset($parts['port'])||isset($parts['fragment'])||!str_starts_with($parts['query']??'','pb='))
  throw new DomainException('Incolla il link di incorporamento di Google Maps oppure il codice ottenuto con Copia HTML.');
 return $input;
}

function eventMap(array $event): string {
 if($event['locality']===''&&$event['venue']===''&&$event['address']===''&&$event['maps_embed']==='')return '';
 $query=eventAddress($event);
 if($query==='')return '';
 $target='https://www.google.com/maps/search/?api=1&query='.rawurlencode($query);
 $html='<section id=luogo class="surface event-location"><div><h2>Dove si svolge</h2>';
 if($event['venue']!==''&&$event['venue']!==eventLocation($event))
  $html.='<p><strong>'.h($event['venue']).'</strong></p>';
 $html.='<address>'.h($query).'</address><p><a href="'.h($target).'" target=_blank rel=noopener>Apri in Google Maps</a></p></div>';
 if($event['address']!==''||$event['maps_embed']!==''){
  $embed=$event['maps_embed']?:'https://www.google.com/maps?q='.rawurlencode($query).'&output=embed';
  header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; img-src 'self' data:; object-src 'none'; frame-src https://www.google.com");
  $html.='<iframe title="Mappa della sede dell’evento" src="'.h($embed).'" loading=lazy referrerpolicy=no-referrer width=840 height=340></iframe>';
 }
 return $html.'</section>';
}

function dateEventInput(string $value): string {
 $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new DateTimeZone('Europe/Rome'));
 if(!$date||$date->format('Y-m-d\TH:i')!==$value)throw new DomainException('Controlla data e ora dell’evento.');
 return $date->format(DATE_ATOM);
}

function sessionizeEndpointId(string $value): string {
 if($value===''||preg_match('/\A[a-z0-9]{1,40}\z/i',$value))return $value;
 if(preg_match('~\Ahttps://sessionize\.com/api/v2/([a-z0-9]{1,40})/view/All/?\z~i',$value,$match))return $match[1];
 throw new DomainException('Usa l’ID oppure l’URL della vista JSON All data di Sessionize.');
}

final class EventEditorFieldError extends DomainException {
 public function __construct(public readonly string $field,string $message){parent::__construct($message);}
}

function eventEditorValidate(string $name,callable $validate): mixed {
 try{return $validate();}catch(DomainException $ex){throw new EventEditorFieldError($name,$ex->getMessage());}
}

function eventEditorField(string $name,int $limit=500): string {
 $value=$_POST[$name]??'';
 if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||str_contains($value,"\0"))
  throw new EventEditorFieldError($name,'Inserisci un testo valido per questo campo.');
 // Native maxlength counts UTF-16 units and textarea line endings as one unit.
 $value=str_replace(["\r\n","\r"],"\n",$value);
 if(strlen(mb_convert_encoding($value,'UTF-16LE','UTF-8'))>2*$limit)
  throw new EventEditorFieldError($name,'Riduci questo campo a un massimo di '.$limit.' caratteri.');
 return trim($value);
}

const EVENT_KOFI_DEFAULT_CODE='U0C32CAR2A';

function eventKofiCode(string $value): string {
 if($value==='')return EVENT_KOFI_DEFAULT_CODE;
 if(preg_match('/\A[A-Za-z0-9]{1,64}\z/',$value))return $value;
 // Read only the account code from the Ko-fi button, never execute the pasted script.
 if(preg_match(<<<'REGEX'
 ~\bkofiwidget2\.init\(\s*(['"]).*?\1\s*,\s*(['"])#[0-9a-fA-F]{6}\2\s*,\s*(['"])([A-Za-z0-9]{1,64})\3\s*\)~s
 REGEX,$value,$match))return $match[4];
 throw new EventEditorFieldError('kofi_code','Inserisci il codice del pulsante Ko-fi o incolla lo snippet Widget_2.');
}

function eventDraftValue(?array $draft,string $name,string $default=''): string {
 return $draft===null?$default:(is_string($draft[$name]??null)?$draft[$name]:'');
}

function eventEditorError(?DomainException $failure,string $name): string {
 return $failure instanceof EventEditorFieldError&&$failure->field===$name?
  '<p class=event-field-error id=event-error-'.h($name).'>'.h($failure->getMessage()).'</p>':'';
}

function eventEditorErrorAttrs(?DomainException $failure,string $name,string $help=''): string {
 if($failure instanceof EventEditorFieldError&&$failure->field===$name){
  $help=trim($help.' event-error-'.$name);
  return ' id=event-field-'.h($name).' aria-invalid=true aria-describedby="'.h($help).'"';
 }
 return $help!==''?' aria-describedby="'.h($help).'"':'';
}

function eventEditor(int $id,bool $saving): void {
 $event=$id?adminScopedEvent($id):[];
 $archived=$id&&flag($event['archived']);
 $editable=!$id||(!$archived&&!flag($event['test_only']));
 $failure=null;
 $draft=null;
 if($saving){
  if(!$editable)throw new DomainException('Questo evento non è modificabile.');
  try{saveEventEditor($id);}
  catch(DomainException $ex){$failure=$ex;http_response_code(422);}
  $draft=$_POST;
 }
 $GLOBALS['event_assets']=true;
 $globalAdmin=flag(me()['admin']);
 $body=heading($id?$event['title']:'Nuovo evento',$globalAdmin?'Amministrazione':'Organizer');
 $tab=adminEventTab($saving?($_POST['editor_tab']??null):($_GET['scheda']??null));
 if($id){
  $params=['e'=>$id];
  $body.='<div data-event-editor-tabs="'.h($tab).'">';
  $body.='<div data-event-panel=pubblicazione><div class="toolbar event-editor-toolbar">'.
   a('admin-event-preview','Anteprima pubblica',$params,'button secondary').
   (publicEventVisible($event)?a('event','Apri pagina pubblica',$params):'').'</div>'.
   eventPublicationChecklist($event).'</div>';
  $overview=adminEventOverview($id)[0]??null;
  if($overview)$body.='<section class="surface event-maintenance" data-event-panel=iscrizioni><h2>Gestisci partecipanti</h2>'.
   '<div class=row>'.a('admin-registrations','Elenco iscritti · '.(int)$overview['registrations'],$params,'button').
   a('admin-event-waitlist','Gestisci lista d’attesa',$params,'button secondary').
   a('admin-participants','Presenti · '.(int)$overview['arrivals'],$params,'button secondary').
   a('admin-cancelled','Cancellati · '.(int)$overview['cancellations'],$params,'button secondary').'</div>'.
   '<details><summary>Report, esportazioni e comunicazioni</summary><div class=row>'.
   a('admin-event-report','Report evento',['e'=>$id],'button secondary').
   a('admin-registrations-csv','Scarica CSV completo iscritti',['e'=>$id],'button secondary').
   ($globalAdmin&&!$archived&&!flag($event['test_only'])?a('admin-campaign','Scrivi agli iscritti',['e'=>$id],'button secondary'):'').
   '</div></details></section>';
  $body.='<section class="surface event-maintenance" data-event-panel=agenda><h2>Programma</h2>'.
   a('admin-agenda','Anteprima e sincronizzazione',$params,'button secondary').'</section>'.
   '<section class="surface event-maintenance" data-event-panel=panoramica><h2>Postazioni Desk</h2>'.
   a('admin-desk-stations','Stato postazioni',$params,'button secondary').'</section>'.
   ($globalAdmin&&!flag($event['test_only'])?
    '<section class="surface event-maintenance" data-event-panel=panoramica><h2>Gamification</h2>'.
    a('admin-gamification','Configura Gamification',$params,'button secondary').'</section>':'').
   (($archived||flag($event['desk_open']))&&!flag($event['test_only'])?
    '<section class="surface event-maintenance" data-event-panel=desk><h2>Postazioni</h2>'.
    a('desk',$archived?'Consulta Desk':'Apri Desk',$params,'button').'</section>':'').
   '<section class="surface event-maintenance" data-event-panel=sponsor><h2>Stand sponsor</h2><div class=row>'.
   a('admin-sponsors',$archived?'Consulta sponsor':'Gestisci sponsor',$params,'button secondary').
   (flag($event['sponsors_open'])&&!$archived&&!flag($event['test_only'])?a('sponsor-event','Link sponsor',$params):'').
   '</div></section>';
  if(!$editable)$body.='<p class=muted>Le impostazioni di questo evento non sono modificabili.</p>';
 }
 if($editable)$body.=eventEditorForm($id,$event,$globalAdmin,$tab,$draft,$failure,$id?eventSocialImage($id):null);
 if($id&&$editable)$body.='<div data-event-panel=iscrizioni>'.adminRegistrationLinks($event).'</div>';
 if($id){
  $body.='<section class="surface event-maintenance" data-event-panel=pubblicazione><h2>Gestione evento</h2>';
  if(eventCompleted($event))$body.='<p class=pill>Evento concluso</p>';
  $manual=flag($event['manually_completed']);
  if(!$archived&&($manual||!eventCompleted($event)))$body.=post('admin-complete',$params).
   '<input type=hidden name=completed value="'.($manual?'0':'1').'">'.
   button($manual?'Rimuovi conclusione manuale':'Segna come concluso','secondary').'</form>';
  if($globalAdmin)$body.=($archived?
   '<p>Evento archiviato: non è visibile sul sito. Rimuovilo dall’archivio per riabilitarlo.</p>':
   '<p>L’archivio nasconde l’evento dal sito e conserva i dati per i ruoli autorizzati.</p>').
   '<div class=toolbar>'.post('admin-archive',$params).'<input type=hidden name=archived value="'.($archived?'0':'1').'">'.
   button($archived?'Rimuovi dall’archivio':'Archivia evento','secondary').'</form>'.
   post('admin-duplicate',$params).button('Duplica come bozza','secondary').'</form>'.
   a('admin-delete','Elimina evento',$params,'button danger').'</div>';
  $body.='</section>';
 }
 if($id)$body.='</div>';
 page('Evento',$body);
}

function eventDeletionPage(array $event,int $adminId,string $error=''): void {
 $params=['e'=>$event['id']];
 $code=eventDeletionChallenge((int)$event['id'],$adminId);
 page('Elimina evento',heading('Elimina evento',$event['title']).'<section class="surface setup">'.
  '<p class=alert>L’eliminazione è definitiva: iscrizioni, presenze, badge, contatti e gli altri dati dell’evento saranno rimossi. '.
  'Gli account globali restano disponibili. Le email già inviate non possono essere ritirate.</p>'.
  ($error!==''?'<p class=alert role=alert>'.h($error).'</p>':'').
  post('admin-delete',$params).
  in('Digita il codice di 8 cifre: '.$code,'confirm_code','','text',true,'inputmode=numeric pattern="[0-9]{8}" maxlength=8 autocomplete=off').
  '<div class=row>'.a('admin-event','Annulla',$params+['scheda'=>'pubblicazione'],'button secondary').
  button('Elimina definitivamente','danger').'</div></form></section>');
}

function eventEditorRecovery(int $id): void {
 http_response_code(503);
 header('X-Robots-Tag: noindex, nofollow');
 $title='Recupero modifiche evento';
 $failure=new DomainException('Un errore del database ha impedito di confermare il salvataggio. Le modifiche inviate sono in questo modulo. Prima di riprovare, verifica lo stato dell’evento in un’altra scheda quando il portale è disponibile.');
 $GLOBALS['event_assets']=true;
 $body=eventEditorForm($id,[],isset($_POST['featured']),adminEventTab($_POST['editor_tab']??null),$_POST,$failure,null,true);
 echo '<!doctype html><html lang=it><head><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><title>'.
  h($title).'</title>'.portalStylesheet().portalEditorAssets().'</head><body class=area-admin><main class=wrap>'.
  heading($title).$body.'</main></body></html>';
}

function eventEditorForm(int $id,array $event,bool $globalAdmin,string $tab,?array $draft,?DomainException $failure,
 ?array $social,bool $offline=false): string {
  $date=fn($v)=>$v?(new DateTimeImmutable($v))->setTimezone(new DateTimeZone('Europe/Rome'))->format('Y-m-d\TH:i'):'';
  $value=fn(string $name,string $default='')=>eventDraftValue($draft,$name,$default);
  $input=function(string $label,string $name,string $default='',string $type='text',bool $required=true,string $attrs='')use($value,$failure){
   $control=in($label,$name,$value($name,$default),$type,$required,$attrs.eventEditorErrorAttrs($failure,$name));
   $error=eventEditorError($failure,$name);
   return $error===''?$control:'<div>'.$control.$error.'</div>';
  };
  $toggle=fn(string $label,string $name,bool $on=false)=>check($label,$name,$draft===null?$on:isset($draft[$name]));
  $contact=$event['contact_email']??'';
  $reminderEndpoint=$id&&!$offline&&!flag($event['archived']??false)&&!flag($event['test_only']??false)?
   url('admin-reminder-test',['e'=>$id]):'';
  $mailSettings=$reminderEndpoint?participantMailSettings():[];
  $reminderRecipient=mailMode($mailSettings)==='graph'&&filter_var($contact,FILTER_VALIDATE_EMAIL)?$contact:'';
  $savedReminderBody=$event['reminder_body']??'';
  $reminderBody=$value('reminder_body',$savedReminderBody);
  $customReminder=match($value('reminder_template')){'custom'=>true,'standard'=>false,default=>$reminderBody!==''};
  $reminderDays=$value('reminder_days',(string)($event['reminder_days']??''));
  $body='<form class="event-editor" method=post enctype="multipart/form-data"'.($failure?' data-event-recovered':'').
   ' action="'.h(url('admin-event',$id?['e'=>$id]:[])).'">'.csrf();
  if($failure){
   $message=h($failure->getMessage());
   if($failure instanceof EventEditorFieldError)
    $message='<a href="#event-field-'.h($failure->field).'" data-event-error-link>'.$message.'</a>';
   $body.='<div class=alert role=alert>'.($offline?'':'<strong>Evento non salvato.</strong> ').$message;
   if($offline)$body.=' <a href="'.h($id?url('admin-event',['e'=>$id]):url('admin')).
    '" target=_blank rel=noopener>Controlla lo stato dell’evento</a>.';
   foreach(['cover','social_image'] as $file){
    if(($_FILES[$file]['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
     $body.=' Seleziona di nuovo le immagini che avevi scelto.';break;
    }
   }
   $body.='</div>';
  }
  $body.=
   '<input type=hidden name=editor_tab value="'.h($tab).'"><section class=surface data-event-panel=panoramica><h2>Informazioni</h2><div class=split>'.
   $input('Nome evento','title',$event['title']??'','text',true,'maxlength=160').
   $input('Nome univoco nell’URL','slug',$event['slug']??'','text',true,'maxlength=90 pattern="[a-z0-9]+(-[a-z0-9]+)*" autocomplete=off').
   '</div><p class=muted>'.h(PRODUCT_URL).'/eventi/<span data-slug-preview>'.h($value('slug',$event['slug']??'')?:'nome-evento').'</span></p>'.
   $input('Email pubblica di contatto (facoltativa)','contact_email',$event['contact_email']??'','email',false,'maxlength=254').
   '<p class=muted>Mostra il pulsante Contatti e riceve le notifiche di iscrizione e di annullamento da parte dei partecipanti.</p>'.
   eventRichEditor($event,$draft,$failure).'</section><section class=surface data-event-panel=pubblicazione><h2>SEO - Immagine in evidenza</h2><div class=split>'.
   $input('Titolo SEO (facoltativo)','seo_title',$event['seo_title']??'','text',false,'maxlength=180').
   $input('Descrizione SEO (facoltativa)','seo_description',$event['seo_description']??'','text',false,'maxlength=450').
   '</div><label>Tag dell’evento, uno per riga<textarea name=public_tags rows=3 maxlength=1800'.eventEditorErrorAttrs($failure,'public_tags').'>'.
   h($value('public_tags',$event['public_tags']??'')).'</textarea></label>'.eventEditorError($failure,'public_tags').
   '<div class=event-social-editor><h3>Immagine social e in evidenza</h3>';
  if($social)$body.='<img class="event-cover-preview event-social-preview" src="'.h(url('admin-social-preview',['e'=>$id])).'" alt="Anteprima social e in evidenza">';
  if($social||($offline&&isset($draft['remove_social_image'])))
   $body.=$toggle('Rimuovi l’immagine social e in evidenza','remove_social_image');
  $body.='<label>Immagine condivisa<input type=file name=social_image accept="image/jpeg,image/png,image/webp"'.
   eventEditorErrorAttrs($failure,'social_image','event-social-help').'></label>'.eventEditorError($failure,'social_image').
   '<p class=muted id=event-social-help>Dimensioni consigliate: 1200 × 630 pixel. JPG, PNG o WebP fino a 4 MB. '.
   'La stessa immagine è usata per le condivisioni social, In evidenza, I nostri eventi, I miei eventi e la scheda evento da mobile. Se omessa, viene usata l’intestazione dell’evento, se disponibile.</p>'.
   $input('Testo alternativo dell’immagine social','social_alt',$social['alt']??'','text',false,'maxlength=180').
   '</div></section><section class=surface data-event-panel=pubblicazione><h2>Immagine di intestazione</h2>';
  $hasCover=$id&&!$offline&&eventHasCover($event);
  if($hasCover)$body.='<img class=event-cover-preview src="'.h(url('admin-cover-preview',['e'=>$id])).'" alt="Intestazione attuale">';
  if($hasCover||($offline&&isset($draft['remove_cover'])))$body.=$toggle('Rimuovi l’immagine attuale','remove_cover');
  $body.='<label>Immagine orizzontale<input type=file name=cover accept="image/jpeg,image/png,image/webp"'.
   eventEditorErrorAttrs($failure,'cover','event-cover-help').'></label>'.eventEditorError($failure,'cover').
   '<p class=muted id=event-cover-help>Dimensioni consigliate: 1200 × 400 pixel (rapporto 3:1). JPG, PNG o WebP fino a 4 MB.</p></section>'.
   '<section class=surface data-event-panel=panoramica><h2>Luogo e date</h2><div class=split>'.
   $input('Località per eventi in presenza','locality',$event['locality']??'','text',false,'maxlength=120 placeholder=Treviso').
   $input('Nome della sede (facoltativo)','venue',$event['venue']??'','text',false,'maxlength=180').'</div>'.
   $input('Indirizzo','address',$event['address']??'','text',false,'maxlength=220 autocomplete=street-address').
   $input('Link pubblico per partecipare online (facoltativo)','online_url',$event['online_url']??'','url',false,'maxlength=1500').
   '<label>Link di incorporamento Google Maps (facoltativo)<textarea name=maps_embed rows=2 maxlength=4000'.
   eventEditorErrorAttrs($failure,'maps_embed').'>'.h($value('maps_embed',$event['maps_embed']??'')).'</textarea></label>'.eventEditorError($failure,'maps_embed').
   '<p class=muted>Lascia il campo vuoto per ricavare la mappa dall’indirizzo. Per scegliere un punto preciso incolla l’URL o il codice da Condividi → Incorpora una mappa.</p><div class=split>'.
   $input('Inizio, ora italiana','start',$date($event['start_at']??null),'datetime-local').
   $input('Fine, ora italiana','end',$date($event['end_at']??null),'datetime-local').'</div></section>'.
   '<section class=surface data-event-panel=agenda><h2>Agenda Sessionize</h2>'.
   $input('ID o URL della vista JSON All data','sessionize',$event['sessionize_id']??'','text',false,'maxlength=120').
   ($id&&!empty($event['sessionize_id'])?'<p>'.a('admin-agenda','Apri anteprima e sincronizzazione',['e'=>$id]).'</p>':'').'</section>'.
   '<section class=surface data-event-panel=iscrizioni><h2>Impostazioni iscrizione</h2><div class=split>'.
   $input('Apertura iscrizioni, ora italiana','registrations_open',$date($event['registrations_open_at']??null),'datetime-local',false).
   $input('Chiusura iscrizioni, ora italiana','registrations_close',$date($event['registrations_close_at']??null),'datetime-local',false).
   '</div><p class=muted>Con le date vuote, ci si può iscrivere dalla pubblicazione fino alla fine dell’evento.</p><div class=split>'.
   $input('Capienza','capacity',(string)($event['capacity']??500),'number',true,'min=1 max=100000').'</div>'.
   $toggle('Abilita lista d’attesa alla capienza massima','waitlist_enabled',flag($event['waitlist_enabled']??false)).
   $input('Ore per confermare un posto riservato','waitlist_offer_hours',(string)($event['waitlist_offer_hours']??24),'number',true,'min=1 max=168').
   '<p class=muted>Per le nuove offerte, la scadenza non supera la chiusura delle iscrizioni o l’inizio dell’evento.</p>'.
   '<hr>'.adminRegistrationFields($event,$input,$toggle).'</section>'.
   '<section class=surface data-event-panel=iscrizioni data-reminder-has-custom="'.($id&&$savedReminderBody!==''?'1':'0').'"><h2>Promemoria</h2>'.
   '<p>Destinatari: iscritti che non hanno ancora effettuato il check-in.</p>'.
   $input('Giorni prima dell’evento (lascia vuoto per disattivare)','reminder_days',(string)($event['reminder_days']??''),'number',false,'min=1 max=30').
   '<p data-reminder-state role=status>'.($reminderDays===''?'Disattivato':'Attivo').'</p>'.
   emailEditor('reminder_body','Testo del promemoria',$reminderBody,
    errorAttrs:eventEditorErrorAttrs($failure,'reminder_body'),error:eventEditorError($failure,'reminder_body'),
    endpoint:$reminderEndpoint,sender:emailComposerSender($mailSettings),recipient:$reminderRecipient,
    previewNote:'I dati dell’evento sono quelli salvati. Link e QR sono di esempio.',
    messageOptions:'<label>Messaggio<select name=reminder_template><option value=standard>Usa il messaggio standard</option>'.
     '<option value=custom'.($customReminder?' selected':'').'>Personalizza messaggio</option></select></label>').
   ($reminderEndpoint&&!$reminderRecipient?'<p class=muted>Per inviare una prova servono Exchange Online attivo e un indirizzo di contatto salvato.</p>':'').
   (!$id?'<p class=muted>Salva l’evento per aprire l’anteprima completa e inviare una prova.</p>':'').
   '</section><section class=surface data-event-panel=iscrizioni><h2>Feedback evento</h2>'.
   $toggle('Abilita il feedback per chi ha fatto il check-in','feedback_enabled',flag($event['feedback_enabled']??false)).
   $input('Minuti dall’inizio prima di aprire il feedback','feedback_delay_minutes',
    (string)($event['feedback_delay_minutes']??EVENT_FEEDBACK_DEFAULT_DELAY_MINUTES),'number',true,'min=0 max=2147483647 step=1').
   '<p class=muted>Usa 0 per aprire il feedback all’inizio. Se l’evento si conclude prima della soglia, il feedback si apre alla conclusione. '.
   'Il link in «I miei eventi» resta disponibile fino all’archiviazione.</p>'.
   '</section><section class=surface data-event-panel=desk><h2>Impostazioni Desk</h2>'.
   $toggle('Abilita Desk','desk_open',flag($event['desk_open']??false)).
   $input('Tentativi PIN per due minuti','pin_limit',(string)($event['pin_limit']??5),'number',true,'min=1 max=30').
   '</section><section class=surface data-event-panel=sponsor><h2>Area Sponsor</h2>'.
   $toggle('Abilita Area Sponsor','sponsors_open',flag($event['sponsors_open']??false)).
   '</section><div class=event-publication-settings data-event-panel=pubblicazione><section class=surface><h2>Visibilità</h2>'.
   $toggle('Pubblica nel catalogo','published',flag($event['published']??false)).
   ($globalAdmin?$toggle('Metti in evidenza nella home','featured',flag($event['featured']??false)):'').
   '</section><section class=surface><h2>Supportaci</h2>'.
   $toggle('Mostra il pulsante Ko-fi','kofi_enabled',flag($event['kofi_enabled']??false)).
   '<label>Codice del pulsante Ko-fi<textarea name=kofi_code rows=2 maxlength=2000'.
   eventEditorErrorAttrs($failure,'kofi_code','event-kofi-help').'>'.
   h($value('kofi_code',($event['kofi_code']??'')?:EVENT_KOFI_DEFAULT_CODE)).'</textarea></label>'.
   eventEditorError($failure,'kofi_code').
   '<p class=muted id=event-kofi-help>Puoi anche incollare lo snippet Widget_2 di Ko-fi. Lascia vuoto per usare il codice predefinito.</p>'.
   '</section></div><input type=hidden name=event_operations value=1><div class="event-save row">'.button('Salva evento').
   '<strong class=muted role=status data-event-dirty>'.($failure?'Modifiche non salvate':'').'</strong></div></form>';
  return $body;
}

function eventRichEditor(array $event,?array $draft,?DomainException $failure): string {
 $text=eventDraftValue($draft,'description',$event['description']??'');
 $format=$draft!==null&&($draft['description_format']??null)==='html';
 $images=[];
 $content=$draft===null?eventDescription($event+['description'=>'']):
  ($format&&class_exists(DOMDocument::class)?cleanRichText($text,$images,false):nl2br(h($text)));
 $attrs=eventEditorErrorAttrs($failure,'description');
 $id=$attrs===''?'event-description':'event-field-description';
 $tools='';
 foreach(['bold'=>'Grassetto','italic'=>'Corsivo','underline'=>'Sottolineato','heading'=>'Titolo','insertUnorderedList'=>'Elenco',
  'insertOrderedList'=>'Elenco numerato','link'=>'Link'] as $command=>$label)
  $tools.='<button type=button data-event-format="'.$command.'">'.h($label).'</button>';
 $emoji='';
 foreach(['😀','🎉','📍','🗓️','☁️','💻','🤝','🚀','✅'] as $symbol)
  $emoji.='<button type=button data-event-emoji="'.h($symbol).'">'.h($symbol).'</button>';
 return '<div class=event-rich-editor data-event-editor><label id=event-description-label for='.$id.'>Descrizione</label>'.
  '<input type=hidden name=description_format value='.($format?'html':'text').'><textarea'.
  ($attrs?:' id=event-description').' name=description rows=7 maxlength=6000>'.
  h($text).'</textarea><div class="rich-editor-tools event-editor-tools" aria-label="Formattazione descrizione" role=group hidden>'.
  $tools.'<details class=event-emoji><summary>Emoji</summary><div>'.$emoji.'</div></details></div>'.
  '<div class="rich-editor-input event-editor-input" contenteditable=true role=textbox aria-multiline=true aria-labelledby=event-description-label hidden>'.
  $content.'</div>'.eventEditorError($failure,'description').'<p data-editor-status role=status></p></div>';
}

function saveEventEditor(int $id): never {
 $title=eventEditorField('title',160);
 $slug=strtolower(eventEditorField('slug',90));
 $locality=eventEditorField('locality',120);
 $online=eventEditorField('online_url',1500);
 if($online!==''&&!campaignHttps($online))throw new EventEditorFieldError('online_url','Inserisci un link HTTPS valido per l’evento online.');
 if($title==='')throw new EventEditorFieldError('title','Inserisci il nome dell’evento.');
 if(!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',$slug))
  throw new EventEditorFieldError('slug','Usa lettere minuscole, numeri e trattini per il nome nell’URL.');
 if($locality===''&&$online==='')throw new EventEditorFieldError('locality','Indica la località o il link per partecipare online.');
 $contactEmail=eventEditorField('contact_email',254);
 if($contactEmail!==''&&!filter_var($contactEmail,FILTER_VALIDATE_EMAIL))
  throw new EventEditorFieldError('contact_email','Inserisci un indirizzo email valido.');
 $start=eventEditorValidate('start',fn()=>dateEventInput(field('start')));
 $end=eventEditorValidate('end',fn()=>dateEventInput(field('end')));
 if(strtotime($end)<=strtotime($start))throw new EventEditorFieldError('end','La fine deve seguire l’inizio.');
 $window=[];
 foreach(['registrations_open','registrations_close'] as $name){
  if(array_key_exists($name,$_POST)){
   $value=eventEditorField($name,40);
   $window[$name]=$value===''?null:eventEditorValidate($name,fn()=>dateEventInput($value));
  }
 }
 $capacity=filter_var(eventEditorField('capacity'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
 $limit=filter_var(eventEditorField('pin_limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>30]]);
 if(!$capacity)throw new EventEditorFieldError('capacity','Imposta una capienza da 1 a 100000.');
 if(!$limit)throw new EventEditorFieldError('pin_limit','Imposta da 1 a 30 tentativi PIN.');
 $daysValue=eventEditorField('reminder_days',8);
 $days=$daysValue===''?null:filter_var($daysValue,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>30]]);
 if($days===false)throw new EventEditorFieldError('reminder_days','Imposta il promemoria da 1 a 30 giorni prima.');
 $offerHours=isset($_POST['waitlist_offer_hours'])?filter_var(eventEditorField('waitlist_offer_hours',8),FILTER_VALIDATE_INT,
  ['options'=>['min_range'=>1,'max_range'=>168]]):null;
 if($offerHours===false)throw new EventEditorFieldError('waitlist_offer_hours','Imposta da 1 a 168 ore per confermare un posto riservato.');
 $feedbackDelay=array_key_exists('feedback_delay_minutes',$_POST)?
  filter_var(eventEditorField('feedback_delay_minutes',10),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]):null;
 if($feedbackDelay===false)throw new EventEditorFieldError('feedback_delay_minutes','Inserisci un numero intero di minuti non negativo.');
 $reminderBody=null;
 if(array_key_exists('reminder_body',$_POST)){
  $reminderBody=eventEditorValidate('reminder_body','reminderDraftBody');
 }
 $richDescription=field('description_format')==='html';
 $description=$richDescription?eventEditorValidate('description',fn()=>field('description',80000)):eventEditorField('description',6000);
 $html=null;
 if($richDescription){
  if(!class_exists(DOMDocument::class))throw new EventEditorFieldError('description','Abilita PHP DOM per l’editor della descrizione.');
  $images=[];
  $html=cleanRichText($description,$images,false);
  $description=trim(html_entity_decode(strip_tags(preg_replace('~</(?:p|div|li|h[23]|blockquote)>|<br\s*/?>~i',"$0\n",$html)),
   ENT_QUOTES|ENT_HTML5,'UTF-8'));
 }
 if(strlen($description)>24000)throw new EventEditorFieldError('description','Riduci la descrizione dell’evento.');
 $kofiCode=array_key_exists('kofi_code',$_POST)?eventKofiCode(eventEditorField('kofi_code',2000)):null;
 $params=[
  'title'=>$title,'slug'=>$slug,'venue'=>eventEditorField('venue',180),'locality'=>$locality,'address'=>eventEditorField('address',220),
  'maps_embed'=>eventEditorValidate('maps_embed',fn()=>mapsEmbedInput(eventEditorField('maps_embed',4000))),'description'=>$description,'description_html'=>$html,
  'start_at'=>$start,'end_at'=>$end,'capacity'=>$capacity,'pin_limit'=>$limit,
  'sessionize_id'=>eventEditorValidate('sessionize',fn()=>sessionizeEndpointId(eventEditorField('sessionize',120))),
  'seo_title'=>eventEditorField('seo_title',180),'seo_description'=>eventEditorField('seo_description',450),
  'public_tags'=>implode("\n",publicTags(eventEditorField('public_tags',1800))),'online_url'=>$online,'contact_email'=>$contactEmail,
  'kofi_code'=>$kofiCode,'kofi_enabled'=>$kofiCode!==null?(int)isset($_POST['kofi_enabled']):null,
  'published'=>(int)isset($_POST['published']),'desk_open'=>(int)isset($_POST['desk_open']),
  'sponsors_open'=>(int)isset($_POST['sponsors_open']),'featured'=>(int)isset($_POST['featured']),'test_only'=>0,
 ];
 $contents=null;
 if(($_FILES['cover']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE)$contents=eventEditorValidate('cover',eventCoverUpload(...));
 $remove=isset($_POST['remove_cover']);
 $socialImage=null;
 $removeSocial=isset($_POST['remove_social_image']);
 $socialAlt=eventEditorField('social_alt',180);
 if(($_FILES['social_image']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
  $socialImage=eventEditorValidate('social_image',fn()=>portalImageContents(uploadedPortalImage('social_image',4_000_000,400,180,5000,3500)));
  if($removeSocial)throw new EventEditorFieldError('social_image','Scegli se sostituire o rimuovere l’immagine social.');
 }
 if($remove&&$contents!==null)throw new EventEditorFieldError('cover','Scegli se sostituire o rimuovere l’immagine.');
 $enrollmentConflicts=[];
 $id=atomic(function()use($id,$params,$contents,$remove,$socialImage,$removeSocial,$socialAlt,$days,$window,$reminderBody,$offerHours,$feedbackDelay,&$enrollmentConflicts){
  query('SELECT pg_advisory_xact_lock(68170425)');
  query('SELECT pg_advisory_xact_lock(68170434)');
  if(one('SELECT 1 FROM events WHERE slug=? AND id<>?',[$params['slug'],$id]))
   throw new EventEditorFieldError('slug','Il nome univoco è già in uso.');
  $before=$id?one('SELECT e.*,('.ROLE_ASSIGNABLE_EVENT.') AS role_assignable FROM events e WHERE id=? FOR UPDATE',[$id]):null;
  $params['kofi_code']??=$before['kofi_code']??'';
  $params['kofi_enabled']??=(int)flag($before['kofi_enabled']??false);
  $window+=['registrations_open'=>$before['registrations_open_at']??null,'registrations_close'=>$before['registrations_close_at']??null];
  $open=$window['registrations_open'];
  $close=$window['registrations_close'];
  if($close&&strtotime($close)>strtotime($params['end_at']))
   throw new EventEditorFieldError('registrations_close','Chiudi le iscrizioni entro la fine dell’evento.');
  if($open&&strtotime($open)>=strtotime($close??$params['end_at']))
   throw new EventEditorFieldError('registrations_open','Apri le iscrizioni prima della chiusura.');
  $params+=$window;
  if($id){
   if(!$before||flag($before['archived'])||(flag(me()['test_only'])&&!flag($before['test_only'])))throw new DomainException('Ripristina l’evento prima di modificarlo.');
   if(flag($before['test_only']))throw new DomainException('Questo evento storico non è pubblico. Crea una copia per riutilizzarlo.');
   if(!flag(me()['admin']))$params['featured']=(int)flag($before['featured']);
   if($before['sessionize_id']!==$params['sessionize_id'])query(
    'UPDATE events SET agenda=NULL,agenda_updated=NULL,agenda_attempted=NULL,agenda_sync_error=NULL WHERE id=?',[$id]);
   if($before['slug']!==$params['slug']){
    query('INSERT INTO event_slugs_history(slug,event_id) VALUES(?,?)
     ON CONFLICT(slug) DO UPDATE SET event_id=excluded.event_id',[$before['slug'],$id]);
   }
   $params['bump']=(int)((int)flag($before['desk_open'])!==$params['desk_open']);
   $params['id']=$id;
   query('UPDATE events SET title=:title,slug=:slug,venue=:venue,locality=:locality,address=:address,maps_embed=:maps_embed,
    description=:description,description_html=:description_html,start_at=:start_at,end_at=:end_at,capacity=:capacity,pin_limit=:pin_limit,
    sessionize_id=:sessionize_id,published=:published,desk_open=:desk_open,sponsors_open=:sponsors_open,featured=:featured,
    test_only=:test_only,seo_title=:seo_title,seo_description=:seo_description,public_tags=:public_tags,online_url=:online_url,contact_email=:contact_email,
    kofi_code=:kofi_code,kofi_enabled=:kofi_enabled,registrations_open_at=:registrations_open,registrations_close_at=:registrations_close,
    pin_epoch=pin_epoch+:bump WHERE id=:id',$params);
  }else{
   $id=(int)one('INSERT INTO events(title,slug,venue,locality,address,maps_embed,description,description_html,start_at,end_at,
    capacity,pin_limit,sessionize_id,published,desk_open,sponsors_open,featured,test_only,seo_title,seo_description,public_tags,online_url,contact_email,
    kofi_code,kofi_enabled,registrations_open_at,registrations_close_at)
    VALUES(:title,:slug,:venue,:locality,:address,:maps_embed,:description,:description_html,:start_at,:end_at,:capacity,:pin_limit,
     :sessionize_id,:published,:desk_open,:sponsors_open,:featured,:test_only,:seo_title,:seo_description,:public_tags,:online_url,:contact_email,
     :kofi_code,:kofi_enabled,:registrations_open,:registrations_close) RETURNING id',$params)['id'];
  }
  if(!$before||!flag($before['role_assignable']))$enrollmentConflicts=syncAdminEventRegistrations($id);
  query('DELETE FROM event_slugs_history WHERE slug=?',[$params['slug']]);
  if(field('registration_fields_editor',1)==='1')saveRegistrationFields($id,$before??[]);
  if(field('event_operations',1)==='1'){
   $enabled=isset($_POST['waitlist_enabled']);
   $reserved=waitlistHolds($id);
   if($enabled&&$params['published']&&$reserved&&$params['capacity']<(int)($before['capacity']??0)&&
    $params['capacity']<eventFilled($id)+$reserved)
    throw new EventEditorFieldError('capacity','La nuova capienza deve includere i posti già riservati in lista d’attesa.');
   query('UPDATE events SET waitlist_enabled=?,reminder_days=?,feedback_enabled=?,reminder_body=coalesce(?,reminder_body),
    waitlist_offer_hours=coalesce(?,waitlist_offer_hours),feedback_delay_minutes=coalesce(?,feedback_delay_minutes) WHERE id=?',
    [(int)$enabled,$days,(int)isset($_POST['feedback_enabled']),$reminderBody,$offerHours,$feedbackDelay,$id]);
   if(!$enabled||!$params['published'])query('UPDATE event_waitlist SET expired=true
    WHERE event_id=? AND offer_until IS NOT NULL AND NOT expired',[$id]);
  }
  $deadline=min(strtotime($params['start_at']),strtotime($close??$params['end_at']));
  $shortened=rows('UPDATE event_waitlist w SET offer_until=to_timestamp(?),notified_at=NULL
   FROM portal_accounts a WHERE w.account_id=a.id AND w.event_id=? AND NOT w.expired
   AND w.offer_until>to_timestamp(?) RETURNING w.account_id,w.offer_until,a.email,a.email_unverified',
   [$deadline,$id,$deadline]);
  if($shortened&&$deadline>time()){
   $event=one('SELECT * FROM events WHERE id=?',[$id]);
   if(waitlistOpen($event))foreach($shortened as $offer)
    if(waitlistCanNotify($offer))queueWaitlistOffer($event,(int)$offer['account_id'],$offer['email'],$offer['offer_until']);
  }
  if($contents!==null||$remove)storeEventCover($id,$contents);
  if(array_key_exists('social_alt',$_POST)||$socialImage!==null||$removeSocial)saveEventSocialImage($id,$socialImage,$removeSocial,$socialAlt);
  audit('evento salvato',$id);
  return $id;
 });
 flash($enrollmentConflicts?'Evento salvato. Alcune iscrizioni automatiche richiedono una verifica assistita; gli amministratori interessati trovano i dettagli nelle aree operative.':'Evento salvato.');
 amvRedirect('admin-event',['e'=>$id,'scheda'=>adminEventTab($_POST['editor_tab']??null)]);
}

function eventContactButton(string $email): string {
 if($email==='')return '';
 $at=strrpos($email,'@');
 $recipient=rawurlencode(substr($email,0,$at)).'@'.rawurlencode(substr($email,$at+1));
 return '<a class="button secondary" href="mailto:'.h($recipient).'">Contatti</a>';
}

function eventKofiButton(array $event): string {
 if(!flag($event['kofi_enabled']??false))return '';
 $code=($event['kofi_code']??'')?:EVENT_KOFI_DEFAULT_CODE;
 return '<a class="button secondary event-kofi-button" href="https://ko-fi.com/'.rawurlencode($code).
  '" target=_blank rel="noopener noreferrer"><span aria-hidden=true>&#x2661;</span>&nbsp;Supportaci</a>';
}

function publicEventPage(array $event,bool $preview=false,?string $invite=null,bool $sponsors=false): void {
 $GLOBALS['event_assets']=true;
 $id=(int)$event['id'];
 $params=['e'=>$id]+($invite!==null?['invito'=>$invite]:[]);
 $eventHref=$sponsors?h(url('event',$params)):'';
 $social=eventSocialImage($id);
 $cover='';
 if(eventHasCover($event))$cover=$preview?
  '<img class=event-header-image src="'.h(url('admin-cover-preview',['e'=>$id])).'" alt="">':
  publicCoverMarkup($id,'event-header-image','',true);
 if($social){
  $socialUrl=h($preview?url('admin-social-preview',['e'=>$id,'w'=>800]):eventSocialImageUrl($id,$social['hash'],compact:true));
  $socialAlt=h($social['alt']);
  if($cover){
   $cover='<picture><source media="(max-width: 760px)" srcset="'.$socialUrl.'">'.$cover.'</picture>'.
    ($socialAlt!==''?'<span class="sr-only event-header-mobile-only" role=img aria-label="'.$socialAlt.'"></span>':'');
  }else{
   $cover='<img class="event-header-image event-header-mobile-only" src="'.$socialUrl.'" alt="'.$socialAlt.'" loading=lazy decoding=async>';
  }
 }
 $where=eventLocation($event);
 $completed=eventCompleted($event);
 $cta=$preview?($completed?'':'<span class=pill>'.h(eventRegistrationMessage($event)?:'Iscrizioni aperte').'</span>'):
  eventBookingAction($event,$invite);
 $meta=$preview||$sponsors?['noindex'=>true]:eventSeo($event,$social);
 $body=($preview?'<div class="surface event-maintenance"><strong>Anteprima riservata</strong><p>'.
  a('admin-event','Torna alla modifica',['e'=>$id]).'</p></div>':'').'<article class=event-public>'.$cover.'<header class=event-intro>'.
  (flag($event['test_only'])?'<p class=kicker>Evento di prova</p>':'').
  '<h1>'.h($event['title']).'</h1><p class=event-intro-location>'.h($where).'</p>'.
  '<p class=event-dates>'.($completed?'Evento concluso':
   '<time datetime="'.h(date(DATE_ATOM,strtotime($event['start_at']))).'">'.h(formatEventTime($event['start_at'])).'</time>'.
   ' <span aria-hidden=true>–</span> <time datetime="'.h(date(DATE_ATOM,strtotime($event['end_at']))).'">'.h(formatEventTime($event['end_at'])).'</time>').'</p>'.
  '<div class="toolbar event-main-actions"><div class=event-main-cta>'.$cta.'</div>'.
  '<nav class=event-secondary-actions aria-label="Strumenti dell’evento"><a class="button secondary" href="'.$eventHref.'#agenda">Agenda</a>'.
  ($preview?'':($sponsors?'<a class="button secondary" href="#sponsor" aria-current="page">Sponsor</a>':
   a('event-sponsors','Sponsor',$params,'button secondary')).a('calendar','Calendario',['e'=>$id],'button secondary').
   '<a class="button secondary" href="'.$eventHref.'#condividi">Share</a>'.eventContactButton($event['contact_email']).
   eventKofiButton($event)).'</nav></div>'.
  (!$preview&&eventRegistrationStatus($event)==='open'&&eventRegistrationMessage($event)!==''?
   '<p>'.h(eventRegistrationMessage($event)).'</p>':'').'</header>';
 $body.=($sponsors?renderEventSponsors($id):publicEventDetails($event,$preview)).'</article>';
 page(($preview?'Anteprima · ':($sponsors?'Sponsor · ':'')).$event['title'],$body,$meta);
}

function publicEventDetails(array $event,bool $preview): string {
 $description=eventDescription($event);
 return ($description!==''?'<section class="surface event-description"><h2>Informazioni sull’evento</h2><div class=event-prose>'.$description.'</div></section>':'').
  ($event['online_url']!==''?'<section class=surface><h2>Partecipa online</h2><p><a href="'.h($event['online_url']).
   '" rel="noopener noreferrer">Apri il collegamento dell’evento</a></p></section>':'').
  eventMap($event).renderAgenda($event).($preview?'':eventShareControls($event));
}

function eventAccountBooking(int $id,array $account): bool {
 return one('SELECT 1 FROM people WHERE event_id=? AND eligible AND registered AND
  (portal_account_id=? OR (NOT CAST(? AS boolean) AND portal_account_id IS NULL AND lower(btrim(email))=?)) LIMIT 1',
  [$id,$account['id'],(int)flag($account['email_unverified']),$account['identity_email']])!==null;
}

function eventArrivalForBooking(int $id,array $account): ?array {
 return one('SELECT id FROM people WHERE event_id=? AND checked_in IS NOT NULL
  AND (portal_account_id=? OR (NOT CAST(? AS boolean) AND portal_account_id IS NULL AND lower(btrim(email))=?)) LIMIT 1',
  [$id,$account['id'],(int)flag($account['email_unverified']),$account['identity_email']]);
}

function eventBookingAction(array $event,?string $invite=null): string {
 $id=(int)$event['id'];
 $identity=activeParticipant();
 if($identity&&participantHasEventBooking($event,$identity))
  return a('participant-event','Vedi iscrizione',['e'=>$id],'button');
 if(eventCompleted($event))return '';
 if(eventRegistrationStatus($event)!=='open')return '<span class=pill>'.h(eventRegistrationMessage($event)).'</span>';
 if($invite!==null)return a('participant-enrol','Iscriviti',['e'=>$id,'invito'=>$invite],'button');
 $account=$identity?participantEventAccount($identity,false):null;
 $waitlist=waitlistOpen($event);
 $entry=$account&&$waitlist?waitlistEntry($id,(int)$account['id']):null;
 if($entry&&flag($entry['offered']))
  return '<div class=event-offer-cta>'.a('participant-enrol','Conferma il tuo posto',['e'=>$id],'button').
   '<span class=pill>Riservato fino al '.h(formatEventTime($entry['offer_until'])).'</span></div>';
 if(waitlistMayBook($event,$account,$account?eventArrivalForBooking($id,$account):null))
  return a('participant-enrol','Iscriviti',['e'=>$id],'button');
 if(!$waitlist)return '<span class=pill>Posti esauriti</span>';
 return a('participant-enrol',$entry&&!flag($entry['expired'])&&$entry['offer_until']===null?
  'Gestisci lista d’attesa':'Entra in lista d’attesa',['e'=>$id],'button');
}

function bookEvent(int $id,array $account,array $details,bool $selfService,?string $invite=null): bool {
 return atomic(function()use($id,$account,$details,$selfService,$invite){
  $event=one('SELECT * FROM events WHERE id=? FOR UPDATE',[$id]);
  if(!$event||flag($event['archived'])||flag($event['test_only'])!==flag($account['test_only']))
   throw new DomainException('Scegli un evento compatibile con il tipo di account.');
  if($selfService&&(!publicEventVisible($event)||eventRegistrationStatus($event)!=='open'))
   throw new DomainException('Le iscrizioni a questo evento sono chiuse.');
  requireVerifiedLegacyBooking($id,$account);
  $kind=eventRegistrationKind($id,$invite);
  $person=one('SELECT id,portal_account_id,registered,eligible,cancelled_at FROM people WHERE event_id=? AND (eligible OR cancelled_at IS NOT NULL) AND
   (portal_account_id=? OR (NOT CAST(? AS boolean) AND portal_account_id IS NULL AND lower(btrim(email))=?))
   ORDER BY (portal_account_id IS NOT NULL) DESC,eligible DESC,registered DESC,id LIMIT 1 FOR UPDATE',
   [$id,$account['id'],(int)flag($account['email_unverified']),$account['identity_email']]);
  $active=$person&&flag($person['eligible'])&&flag($person['registered']);
  if($active&&(int)$person['portal_account_id']===(int)$account['id'])return true;
  if($selfService){
   $current=one('SELECT identity_email,first_name,last_name,company,job,email_unverified FROM portal_accounts WHERE id=? FOR UPDATE',[$account['id']]);
   if(!$current||$current['identity_email']!==$account['identity_email']||
    $current['first_name']!==$account['first_name']||$current['last_name']!==$account['last_name']||
    $current['company']!==$account['company']||$current['job']!==$account['job']||
    flag($current['email_unverified'])!==flag($account['email_unverified']))
    throw new DomainException('Il profilo è cambiato. Riapri la pagina di iscrizione.');
  }
  if(!$active&&$kind==='participant'){
   promoteWaitlist($event);
   if(($selfService||waitlistOpen($event))&&!waitlistMayBook($event,$account,$person))return false;
  }
  $answers=$selfService&&!$active?submittedEventAnswers($event,$kind):null;
  $inviteOverCapacity=false;
  if(!$active&&$kind!=='participant'){
   $filled=eventFilled($id,(int)($person['id']??0));
   $inviteOverCapacity=(!$person||$filled===eventFilled($id))&&
    $filled+(waitlistOpen($event)?waitlistHolds($id,(int)$account['id']):0)>=(int)$event['capacity'];
  }
  [$first,$last,$company,$job]=[$details['first_name'],$details['last_name'],$details['company'],$details['job']];
  if($person&&$person['cancelled_at']!==null){
   $arrival=flag($account['email_unverified'])?null:one('SELECT min(checked_in) AS time FROM people
    WHERE event_id=? AND portal_account_id IS NULL AND lower(btrim(email))=?',
    [$id,$account['identity_email']])['time'];
   query('UPDATE people SET eligible=true,registered=true,cancelled_at=NULL,portal_account_id=?,first_name=?,
    last_name=?,company=?,job=?,badge=?,sharing=true,sharing_registrants=false,
    checked_in=coalesce(checked_in,CAST(? AS timestamptz)),
    badge_pdf=CASE WHEN checked_in IS NULL THEN NULL ELSE badge_pdf END,
    print_owner=CASE WHEN checked_in IS NULL THEN NULL ELSE print_owner END,
    printed=CASE WHEN checked_in IS NULL THEN NULL ELSE printed END,
    delivered=CASE WHEN checked_in IS NULL THEN NULL ELSE delivered END WHERE id=?',
    [$account['id'],$first,$last,$company,$job,bin2hex(random_bytes(16)),$arrival,$person['id']]);
  }elseif($person&&$selfService){
   query('UPDATE people SET portal_account_id=?,registered=true,sharing=sharing OR NOT registered,
    sharing_registrants=sharing_registrants AND registered,first_name=?,last_name=?,company=?,job=? WHERE id=?',
    [$account['id'],$first,$last,$company,$job,$person['id']]);
  }elseif($person){
   query("UPDATE people SET portal_account_id=?,registered=true,sharing=sharing OR NOT registered,
    sharing_registrants=sharing_registrants AND registered,company=coalesce(nullif(company,''),?),
    job=coalesce(nullif(job,''),?) WHERE id=?",[$account['id'],$company,$job,$person['id']]);
  }else{
   if($first===''||$last==='')throw new DomainException('Per l’iscrizione servono nome e cognome.');
   query('INSERT INTO people(event_id,first_name,last_name,email,company,job,badge,portal_account_id,registered,sharing)
    VALUES(?,?,?,?,?,?,?,?,true,true) ON CONFLICT(event_id,portal_account_id) DO UPDATE SET eligible=true,registered=true,
      sharing=people.sharing OR NOT (people.eligible AND people.registered),
      sharing_registrants=people.sharing_registrants AND people.eligible AND people.registered,
      first_name=excluded.first_name,last_name=excluded.last_name,company=excluded.company,job=excluded.job',
    [$id,$first,$last,$account['email'],$company,$job,bin2hex(random_bytes(16)),$account['id']]);
  }
  if($selfService){
   if($answers!==null)query('UPDATE people SET registration_kind=?,
    registration_answers=jsonb_strip_nulls(registration_answers || CAST(? AS jsonb))
    WHERE event_id=? AND portal_account_id=?',[$kind,$answers,$id,$account['id']]);
   saveParticipantDetails((int)$account['id'],$details);
   if(!$active)
    query('UPDATE portal_accounts SET announcements=true,preference_at=clock_timestamp()
     WHERE id=? AND NOT announcements AND NOT test_only AND NOT email_unverified',[$account['id']]);
   if(!$active&&($person['cancelled_at']??null)===null)claimEventReferral($id,(int)$account['id']);
  }elseif($first!==''&&$last!==''&&($account['first_name']===''||$account['last_name']==='')){
   query("UPDATE portal_accounts SET first_name=coalesce(nullif(first_name,''),?),
    last_name=coalesce(nullif(last_name,''),?) WHERE id=?",[$first,$last,$account['id']]);
  }
  if(!$active&&!flag($account['email_unverified'])){
   $booking=one('SELECT badge,first_name,last_name FROM people WHERE event_id=? AND portal_account_id=? AND eligible AND registered',
    [$id,$account['id']]);
   queueRegistrationNotice($event,$booking+$account,$booking['badge']);
  }
  query('DELETE FROM event_waitlist WHERE event_id=? AND account_id=?',[$id,$account['id']]);
  if($inviteOverCapacity)queueEventAdminAlert($event,'Iscrizione su invito oltre capienza',
   'Una persona si è iscritta oltre capienza tramite il link '.EVENT_REGISTRATION_KINDS[$kind].'.');
  audit('account iscritto a un evento',$id);
  return true;
 });
}

function eventEnrolment(int $id,?string $identity,bool $isPost): void {
 $event=event($id);
 if(!publicEventVisible($event))error(404,'Evento non disponibile.');
 $invite=$_GET['invito']??null;
 if($invite!==null&&(!is_string($invite)||!preg_match('/\A(?:[A-Za-z0-9]{5}|[0-9a-f]{64})\z/',$invite)))
  error(404,'Link di invito non valido.');
 $kind=eventRegistrationKind($id,$invite,true);
 $params=['e'=>$id]+($invite===null?[]:['invito'=>$invite]);
 $test=flag($event['test_only']);
 $account=$identity?participantEventAccount($identity,$test):null;
 if($identity&&participantHasEventBooking($event,$identity))amvRedirect('participant-event',['e'=>$id]);
 if(eventRegistrationStatus($event)!=='open')error(409,eventRegistrationMessage($event).'.');
 if(!$account){
  if($invite===null&&!waitlistOpen($event)&&!waitlistMayBook($event,null)){
   page('Posti esauriti',heading('Posti esauriti',$event['title']).'<section class="surface setup">'.
    '<p>I posti disponibili sono esauriti e la lista d’attesa non è attiva.</p>'.
    a('event','Torna all’evento',['e'=>$id],'button secondary').'</section>');
   return;
  }
  if($isPost&&field('action')==='change-account'){
   clearParticipantSession();
   clearStaffSession();
   session_regenerate_id(true);
   amvRedirect('participant-enrol',$params);
  }
  $_SESSION['participant_return_event']=$id;
  $_SESSION['participant_return_route']='participant-enrol';
  $_SESSION['participant_return_invite']=$invite;
  if(!$identity)amvRedirect('participant-login');
  page('Cambia account',heading('Cambia account',$event['title']).'<section class="surface setup">'.
   '<p>Accedi con un account partecipante per iscriverti a questo evento.</p>'.
   post('participant-enrol',$params).'<input type=hidden name=action value=change-account>'.
   button('Accedi con un’altra email','participant-form-submit').'</form><p>'.a('event','Torna all’evento',['e'=>$id]).'</p></section>');
  return;
 }
 unset($_SESSION['participant_return_event'],$_SESSION['participant_return_route'],$_SESSION['participant_return_invite']);
 $needsProfile=$account['first_name']===''||$account['last_name']==='';
 if($isPost){
  $action=field('action');
  if(in_array($action,['join-waitlist','leave-waitlist'],true)){
   if($invite!==null)error(405,'La lista d’attesa non si usa con un link riservato.');
   changeWaitlist($id,$account,$action==='join-waitlist');
   amvRedirect('participant-enrol',$params);
  }
  if(bookEvent($id,$account,$needsProfile?participantDetailInput():$account,true,$invite)){
   flash('Iscrizione confermata.');
   amvRedirect('participant-event',['e'=>$id]);
  }
  amvRedirect('participant-enrol',$params);
 }
 $available=$invite!==null||waitlistMayBook($event,$account,eventArrivalForBooking($id,$account));
 $title=$available?'Conferma iscrizione':(waitlistOpen($event)?'Lista d’attesa':'Posti esauriti');
 page($title,heading($title,$event['title']).'<section class="surface setup">'.
  '<p>'.h(formatEventTime($event['start_at']).' · '.eventLocation($event)).'</p><p>'.h($account['email']).'</p>'.
  '<p>Categoria di iscrizione: <strong>'.h(EVENT_REGISTRATION_KINDS[$kind]).'</strong></p>'.
  ($invite===null?waitlistPageSection($event,$account,$available):'').
  ($available?post('participant-enrol',$params).($needsProfile?participantDetailFields($account):'').eventRegistrationExtraFields($event,$kind).
   button('Conferma iscrizione','participant-form-submit').'</form>':'').
  '<p>'.a('event','Torna all’evento',['e'=>$id]).'</p></section>');
}
