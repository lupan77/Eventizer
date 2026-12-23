<?php
declare(strict_types=1);
defined('AMV') || exit;

function participantDetailFields(array $details): string {
 return '<div class=split>'.
  in('Nome','first_name',$details['first_name'],'text',true,'autocomplete=given-name maxlength=100').
  in('Cognome','last_name',$details['last_name'],'text',true,'autocomplete=family-name maxlength=100').'</div>'.
  '<div class=split>'.
  in('Azienda, associazione o community (facoltativo)','company',$details['company'],'text',false,'autocomplete=organization maxlength=160').
  in('Ruolo (facoltativo)','job',$details['job'],'text',false,'autocomplete=organization-title maxlength=160').'</div>';
}

function participantDetailInput(): array {
 $details=['first_name'=>nameField('first_name'),'last_name'=>nameField('last_name'),'company'=>field('company',160),'job'=>field('job',160)];
 if($details['first_name']===''||$details['last_name']==='')throw new DomainException('Inserisci nome e cognome.');
 return $details;
}

function linkedinProfileUrl(string $value): string {
 if($value==='')return '';
 $parts=parse_url($value);
 if(!campaignHttps($value)||!preg_match('/\A(?:[a-z]{2}\.|www\.)?linkedin\.com\z/i',$parts['host']??'')||
  !preg_match('~\A/in/[^/]+/?\z~',$parts['path']??'')||isset($parts['port']))
  throw new DomainException('Inserisci l’URL HTTPS di un profilo LinkedIn personale, per esempio https://www.linkedin.com/in/nome-cognome/.');
 return 'https://'.strtolower($parts['host']).$parts['path'];
}

function linkedinProfileField(string $value): string {
 return in('Profilo LinkedIn (facoltativo)','linkedin',$value,'url',false,
  'maxlength=512 placeholder="https://www.linkedin.com/in/nome-cognome/"');
}

function saveParticipantDetails(int $id,array $details): void {
 query('UPDATE portal_accounts SET first_name=?,last_name=?,company=?,job=? WHERE id=?',
  [$details['first_name'],$details['last_name'],$details['company'],$details['job'],$id]);
}

function saveParticipantProfileSettings(array $account): never {
 $details=participantDetailInput();
 $linkedin=linkedinProfileUrl(field('linkedin',512));
 $remove=isset($_POST['remove_photo']);
 $hasUpload=($_FILES['photo']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE;
 if($remove&&$hasUpload)throw new DomainException('Scegli se sostituire o rimuovere la foto.');
 $contents=null;
 if($hasUpload){
  $file=uploadedPortalImage('photo',2_000_000,80,80,2400,2400);
  $contents=file_get_contents($file,false,null,0,2_000_001);
  if(!$contents||strlen($contents)>2_000_000)throw new DomainException('Impossibile leggere la foto.');
 }
 atomic(function()use($account,$details,$linkedin,$contents,$remove){
  $id=(int)$account['id'];
  saveParticipantDetails($id,$details);
  query('UPDATE portal_accounts SET linkedin=? WHERE id=?',[$linkedin,$id]);
  if($remove)query('DELETE FROM portal_account_photos WHERE account_id=?',[$id]);
  if($contents!==null)query("INSERT INTO portal_account_photos(account_id,content) VALUES(?,decode(?,'base64'))
   ON CONFLICT(account_id) DO UPDATE SET content=excluded.content",[$id,base64_encode($contents)]);
 });
 flash('Profilo aggiornato.');
 amvRedirect('participant-profile');
}

function serveParticipantPhoto(array $account): never {
 $photo=one("SELECT encode(content,'base64') AS image FROM portal_account_photos WHERE account_id=?",[$account['id']]);
 outputPortalImage($photo?base64_decode($photo['image'],true):false);
}

const PARTICIPANT_EMAIL_DISABLE_WARNING='Attenzione, non riceverai più aggiornamenti sugli eventi.';

function participantEmailPreference(array $account,bool $isPost): void {
 if($isPost){
  $action=field('action');
  if(!in_array($action,['enable','disable'],true))error(400,'Conferma la modifica della preferenza.');
  $enabled=$action==='enable';
  query('UPDATE portal_accounts SET announcements=?,preference_at=clock_timestamp() WHERE id=? AND announcements<>CAST(? AS boolean)',
   [(int)$enabled,$account['id'],(int)$enabled]);
  flash($enabled?'Aggiornamenti sugli eventi riattivati.':'Aggiornamenti sugli eventi disattivati.');
  amvRedirect('participant-profile');
 }
 $enabled=flag($account['announcements']);
 page('Aggiornamento Eventi',heading('Aggiornamento Eventi').'<section class="surface setup">'.
  '<p>'.h($enabled?PARTICIPANT_EMAIL_DISABLE_WARNING:'Gli aggiornamenti sugli eventi sono disattivati.').'</p>'.post('participant-email-preference').
  '<div class=booking-actions>'.a('participant-profile',$enabled?'Mantieni gli aggiornamenti':'Torna al profilo',[],'button secondary').
  ($enabled?'<button class=danger name=action value=disable>Conferma disattivazione</button>':
   '<button name=action value=enable>Riattiva aggiornamenti</button>').'</div></form></section>',['noindex'=>true]);
}

function participantProfile(array $account,bool $isPost): void {
 if($isPost){
  if(field('action')==='profile')saveParticipantProfileSettings($account);
  error(405,'Operazione non disponibile.');
 }
 $photo=one('SELECT 1 FROM portal_account_photos WHERE account_id=?',[$account['id']])!==null;
 $name=trim($account['first_name'].' '.$account['last_name']);
 $label=$name!==''?$name:$account['email'];
 $body='<div class=participant-area><div class=participant-area-header><div><h1>Il mio profilo</h1><p class=muted>'.h($label).
  '</p></div>'.a('participant-home','I miei eventi',[],'button secondary').'</div>'.
  '<section class=surface><h2>Dati personali</h2><h3>Email per le comunicazioni</h3><p class=muted>'.h($account['email']).'</p>'.
  (flag($account['email_unverified'])?'<p class=alert>L’indirizzo email non è ancora verificato. I biglietti delle nuove assegnazioni restano in attesa. '.
   'Per verificarlo, usa il codice email per accedere oppure '.
   a('participant-password-reset','reimposta la password operativa').'.</p>':'').
  '<form method=post enctype="multipart/form-data" action="'.h(url('participant-profile')).'">'.csrf().
  '<input type=hidden name=action value=profile>'.participantDetailFields($account).
  linkedinProfileField($account['linkedin']);
 if($account['linkedin']!=='')
  $body.='<p><a href="'.h($account['linkedin']).'" target=_blank rel="noopener noreferrer">Apri il profilo LinkedIn</a></p>';
 if($photo)$body.='<img class=participant-avatar src="'.h(url('participant-photo')).'" width=100 height=100 alt="La tua foto profilo">';
 $body.='<label>Foto profilo (facoltativa)<input type=file name=photo accept="image/jpeg,image/png,image/webp"></label>'.
  '<p class=muted>JPG, PNG o WebP fino a 2 MB.</p>'.
  ($photo?check('Rimuovi la foto attuale','remove_photo'):'').
  button('Salva profilo').'</form></section>'.participantOidcProfileMethods($account).'<div class=profile-preference>'.
  a('participant-email-preference','Aggiornamento Eventi');
 page('Il mio profilo',$body.' <span aria-hidden=true>|</span> '.
  a('participant-sponsor-preferences','Dati Sponsor').'</div></div>');
}

function participantSponsorPreferences(string $identity): void {
 $items='';
 foreach(participantEvents($identity) as $event){
  if(!participantSponsorPreferenceAvailable($event))continue;
  routeEvent($event);
  $items.='<li>'.a('participant-sharing',$event['title'],['e'=>$event['id']]).'<small class=muted>'.
   h(formatEventTime($event['start_at'])).'</small></li>';
 }
 $title='Dati per gli Sponsor';
 page($title,heading($title,'Profilo').'<section class="surface setup">'.
  ($items===''?'<p>Non ci sono eventi per cui gestire la condivisione con gli sponsor.</p>':
   '<p>Scegli l’evento per gestire la condivisione dei tuoi dati.</p><ul class=list>'.$items.'</ul>').
  '<p>'.a('participant-profile','Torna al profilo').'</p></section>',['noindex'=>true]);
}

function participantEventList(array $events): string {
 if(!$events)return '<section class=surface><p>Non risultano iscrizioni a eventi per questo account.</p></section>';
 $sections=['In programma'=>'','Conclusi'=>'','Storico di prova'=>''];
 $primary=true;
 foreach($events as $event){
  routeEvent($event);
  $params=['e'=>$event['id']];
  $past=eventCompleted($event);
  $historical=flag($event['test_only']);
  $key=$historical?'Storico di prova':($past?'Conclusi':'In programma');
  $qrClass=$primary&&!$historical&&!$past&&!flag($event['archived'])?'button':'button secondary';
  if($qrClass==='button')$primary=false;
  $link=url('participant-event',$params);
  $image=publicEventVisible($event)?(isset($event['social_image_hash'])?
   eventSocialImageUrl((int)$event['id'],$event['social_image_hash'],compact:true):
   (eventHasCover($event)?url('cover',$params+['w'=>600]):null)):null;
  $cover=$image!==null?'<img loading=lazy decoding=async alt="" src="'.h($image).'">':
   '<div class="event-art art-'.(crc32($event['slug'])%4).'" aria-hidden=true></div>';
  $sections[$key].='<li><article class="surface participant-event-row">'.
   '<a class=participant-event-cover href="'.h($link).'" tabindex="-1" aria-hidden=true>'.$cover.'</a>'.
   '<div><p class=participant-event-date>'.h($past?'Evento concluso':formatEventTime($event['start_at'])).'</p>'.
   '<h3>'.a('participant-event',$event['title'],$params).'</h3><p class=muted>'.h(eventLocation($event)).'</p>'.
   (!$historical&&feedbackOpen($event)?'<p>'.a('participant-feedback','Lascia un feedback',$params).'</p>':'').'</div>'.
   '<span class=pill>'.($historical?'Iscrizione storica':(flag($event['attended'])?'Presenza registrata':'Iscrizione confermata')).'</span>'.
   ($historical?a('participant-event','Vedi storico',$params,'button secondary'):a('participant-ticket-view','Mostra QR',$params,$qrClass)).'</article></li>';
 }
 $html='';
 foreach($sections as $title=>$items){
  if($items!=='')$html.='<section class=participant-event-group><h2>'.h($title).'</h2><ul>'.$items.'</ul></section>';
 }
 return $html;
}
