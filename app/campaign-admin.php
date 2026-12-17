<?php
declare(strict_types=1);
defined('AMV') || exit;

const CAMPAIGN_STATES=['draft'=>'Bozza','scheduled'=>'Programmato','running'=>'In elaborazione','completed'=>'Concluso','cancelled'=>'Annullato'];
const CAMPAIGN_RESULTS=['queued'=>'In coda','sending'=>'In invio','accepted'=>'Accettate dal servizio','failed'=>'Non accettate',
 'simulated'=>'Simulate','skipped'=>'Escluse','uncertain'=>'Esito da verificare'];

function campaignAdmin(string $route,bool $isPost): void {
 $admin=admin();
 if($route==='admin-campaign-reactivate'){
  campaignReactivatePage($route,$isPost);
  return;
 }
 $id=id('c');
 if($route==='admin-campaign-count'&&!$isPost){
  $audience=$_GET['audience']??'';
  $eventId=id('e');
  if($audience!=='portal'&&($audience!=='event'||!$eventId))error(400,'Scegli i destinatari.');
  campaignJson(['count'=>count(campaignAddresses(['audience'=>$audience,'event_id'=>$eventId]))]);
 }
 if($route==='admin-campaign-image'){
  if($isPost){
   $source=uploadedPortalImage('image',500000,8,8,2400,2400);
   $info=getimagesize($source);
   if(!in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true))throw new DomainException('Per le email usa JPG o PNG.');
   $token=bin2hex(random_bytes(16));
   savePortalImage($source,campaignImagePath($token));
   try{query('INSERT INTO mail_campaign_images(token,admin_id) VALUES(?,?)',[$token,$admin['id']]);}
   catch(Throwable $exception){unlink(campaignImagePath($token));throw $exception;}
   campaignJson(['token'=>$token,'url'=>campaignImageUrl($token)]);
  }
  $token=$_GET['t']??'';
  if(!is_string($token)||!preg_match('/\A[a-f0-9]{32}\z/',$token)||
   !one('SELECT 1 FROM mail_campaign_images WHERE token=? AND (campaign IS NOT NULL OR admin_id=?)',[$token,$admin['id']]))
   error(404,'Immagine non disponibile.');
  servePortalImage(campaignImagePath($token));
 }
 if($route==='admin-campaign-settings'){
  if($isPost){
   $origin=rtrim(field('origin',512),'/');
   $parts=parse_url($origin);
   if(!campaignHttps($origin)||isset($parts['query'])||isset($parts['fragment']))
    throw new DomainException('Inserisci l’indirizzo HTTPS del portale, con l’eventuale sottocartella.');
   $minute=filter_var(field('minute'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>25]]);
   $day=filter_var(field('day'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>9500]]);
   if(!$minute||!$day)throw new DomainException('Imposta valori nei limiti indicati.');
   query('INSERT INTO mail_campaign_settings(singleton,origin,per_minute,per_day,unsubscribe_link) VALUES(true,?,?,?,?)
    ON CONFLICT(singleton) DO UPDATE SET origin=excluded.origin,per_minute=excluded.per_minute,per_day=excluded.per_day,
    unsubscribe_link=excluded.unsubscribe_link',[$origin,$minute,$day,(int)(field('unsubscribe_link')==='1')]);
   audit('impostazioni comunicazioni aggiornate');
   flash('Impostazioni salvate.');amvRedirect($route);
  }
  $settings=campaignSettings();
  page('Limiti e link',heading('Limiti e link','Comunicazioni').campaignNavigation('admin-campaign-settings').'<section class="surface setup">'.
   '<p>Usa una quota compatibile con il limite tenant e con gli altri invii della casella.</p>'.post($route).
   in('Indirizzo pubblico HTTPS del portale','origin',$settings['origin'],'url',true,'placeholder="'.h(PRODUCT_URL).'"').
   check('Mostra il link di disiscrizione nel testo delle email agli iscritti al portale','unsubscribe_link',flag($settings['unsubscribe_link'])).
   in('Tentativi delle comunicazioni al minuto (1–25)','minute',(string)$settings['per_minute'],'number',true,'min=1 max=25').
   in('Tentativi delle comunicazioni in 24 ore (1–9.500)','day',(string)$settings['per_day'],'number',true,'min=1 max=9500').
   button('Salva impostazioni').'</form></section>');return;
 }
 if($route==='admin-campaign'&&$isPost){
  $action=field('action');
  if($action==='preview'||$action==='send-test')campaignComposerRequest($action,$id,$admin);
  if($action==='save')saveCampaign($id,(int)$admin['id']);
  if(!$id)error(404,'Comunicazione non trovata.');
  if($action==='review'){reviewCampaign($id);return;}
  if($action==='schedule')scheduleCampaign($id);
  if($action==='cancel'){
   if(!query("UPDATE mail_campaigns SET state='cancelled',finished_at=clock_timestamp() WHERE id=? AND state='scheduled'",[$id])->rowCount())
    throw new DomainException('Puoi annullare una comunicazione ancora programmata.');
   audit('comunicazione annullata');flash('Invio annullato.');amvRedirect($route,['c'=>$id]);
  }
  error(405,'Operazione non disponibile.');
 }
 if($route==='admin-campaigns'){
  if($isPost){
   $action=field('action');
   if($action==='retry-image-cleanup'){
    flash(cleanupCampaignImages()?'Pulizia delle immagini completata.':
     'Non è stato possibile rimuovere tutti i file immagine dal server. Puoi riprovare da Gestisci storico.');
    amvRedirect($route);
   }
   if(!in_array($action,['delete-completed','delete-all-completed'],true))error(405,'Operazione non disponibile.');
   if($action==='delete-completed'&&!$id)error(404,'Comunicazione non trovata.');
   if(field('confirm_delete')!=='1')throw new DomainException('Conferma l’eliminazione delle comunicazioni.');
   $expected=null;
   if($action==='delete-all-completed'){
    $expected=filter_var(field('completed_count'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($expected===false)throw new DomainException('Riapri lo storico per verificare il numero di comunicazioni da eliminare.');
   }
   flash(deleteCompletedCampaigns($action==='delete-completed'?$id:null,$expected));
   amvRedirect($route);
  }
  campaignHistory();return;
 }
 if($isPost)error(405,'Operazione non disponibile.');
 $campaign=$id?one('SELECT * FROM mail_campaigns WHERE id=?',[$id]):null;
 if($id&&!$campaign)error(404,'Comunicazione non trovata.');
 if($route==='admin-campaign-status'||$route==='admin-campaign-csv'){
  if(!$campaign)error(404,'Comunicazione non trovata.');
  if($route==='admin-campaign-status')campaignJson(campaignStatus($campaign));
  $report=rows('SELECT recipient,state,attempts,result_at,detail FROM mail_campaign_recipients WHERE campaign=? ORDER BY recipient',[$id]);
  foreach($report as &$row){
   $row['state']=CAMPAIGN_RESULTS[$row['state']];
   if($row['result_at'])$row['result_at']=formatEventTime($row['result_at']);
  }
  unset($row);
  audit('export report comunicazione');
  csv('comunicazione-'.$id.'.csv',['Destinatario','Stato','Tentativi','Ultimo esito (Roma)','Dettaglio'],$report);
 }
 if(!$campaign||$campaign['state']==='draft'){editCampaign($campaign,$admin);return;}
 campaignReport($campaign);
}

function campaignJson(array $data): never {
 header('Content-Type: application/json; charset=utf-8');
 echo json_encode($data,JSON_THROW_ON_ERROR);
 exit;
}

function emailComposerResponse(callable $request): never {
 try{$data=$request();}
 catch(DomainException $error){
  http_response_code(422);
  $data=['error'=>$error->getMessage()];
 }
 campaignJson($data);
}

function campaignComposerRequest(string $action,int $id,array $admin): never {
 emailComposerResponse(function()use($action,$id,$admin){
  if($id&&(one('SELECT state FROM mail_campaigns WHERE id=?',[$id])['state']??null)!=='draft')
   throw new DomainException('La bozza non è più disponibile.');
  $input=campaignDraftInput();
  if($action==='preview'){
   if(!mb_check_encoding($input['subject'],'UTF-8'))throw new DomainException('L’oggetto deve essere in UTF-8.');
   $images=[];
   [$html]=campaignContent(cleanEmailText($input['body'],$images,true),false);
   if($input['audience']==='portal'&&flag(campaignSettings()['unsubscribe_link']))
    $html.=campaignUnsubscribeMarkup('#');
   return ['subject'=>$input['subject'],'html'=>$html];
  }
  if(field('test_recipient',1020)!==$admin['email'])
   throw new DomainException('L’indirizzo della prova è cambiato. Ricarica la pagina.');
  $eventId=null;
  if($input['audience']==='event'&&$input['event_id']!==''){
   $eventId=(int)(one('SELECT id FROM events WHERE id=? AND NOT archived AND NOT test_only',
    [filter_var($input['event_id'],FILTER_VALIDATE_INT)?:0])['id']??0);
   if(!$eventId)throw new DomainException('Scegli un evento non archiviato.');
  }
  $settings=participantMailSettings();
  $outbox=queueCampaignTest($settings,$id,$admin,$input['subject'],$input['body'],$eventId);
  $result=processOneMail($settings,$outbox);
  return ['message'=>'Prova email: '.($result['detail']??'messaggio in coda.')];
 });
}

function campaignNavigation(string $active): string {
 $html='<nav class=section-tabs aria-label="Sezioni di Comunicazioni">';
 foreach(['admin-campaigns'=>'Storico','admin-campaign'=>'Nuova comunicazione',
  'admin-campaign-settings'=>'Limiti e link','admin-mail'=>'Servizio email',
  'admin-campaign-reactivate'=>'Riattiva notifiche'] as $route=>$label)
  $html.='<a href="'.h(url($route)).'"'.($route===$active?' aria-current=page':'').'>'.h($label).'</a>';
 return $html.'</nav>';
}

function campaignReactivatePage(string $route,bool $isPost): void {
 if($isPost){
  flash(queueCampaignReactivation(field('confirm_reactivate')==='1')
   ?'Riattivazione accodata. Puoi chiudere questa pagina.'
   :'Una riattivazione è già in corso.');
  amvRedirect($route);
 }
 $job=campaignReactivationStatus();
 $running=$job!==null&&$job['finished_at']===null;
 $status=$job===null?'':'<p><strong>'.
  ($running?((int)$job['last_account_id']===0?'In coda':'In corso'):'Completata').
  '</strong> · Account riattivati: '.(int)$job['reactivated'].'.</p>';
 $action=$running?a($route,'Aggiorna stato',[],'button secondary'):
  '<p>Vuoi riattivare gli aggiornamenti sugli eventi per tutti gli account che li hanno disattivati tramite email o dal profilo?</p>'.
  post($route).'<div class=toolbar>'.a('admin-mail','Annulla',[],'button secondary').
  '<button name=confirm_reactivate value=1>Conferma riattivazione</button></div></form>';
 page('Riattiva notifiche',heading('Riattiva notifiche','Comunicazioni').campaignNavigation($route).
  '<section class="surface setup"><p>Il worker aggiorna le preferenze a lotti, solo in questa installazione. Non vengono inviate email.</p>'.
  $status.$action.'</section>');
}

function campaignHistory(): void {
 $body=heading('Comunicazioni','Amministrazione').campaignNavigation('admin-campaigns');
 $list=rows('SELECT id,subject,audience,event_title,state FROM mail_campaigns ORDER BY id DESC');
 $completed=0;
 foreach($list as $item){
  $canDelete=$item['state']==='completed';
  if($canDelete)$completed++;
  $body.='<article class=surface><div class=campaign-entry><div><strong>'.h($item['subject']).'</strong><p>'.
   h(campaignAudienceLabel($item).' · '.CAMPAIGN_STATES[$item['state']]).'</p></div>'.
   a('admin-campaign','Apri',['c'=>$item['id']]).'</div>'.
   ($canDelete?campaignDeleteForm((int)$item['id']):'').'</article>';
 }
 if(!$list)$body.='<p>Non ci sono ancora comunicazioni.</p>';
 $cleanupPending=one('SELECT 1 FROM mail_campaign_image_cleanup LIMIT 1')!==null;
 if($completed||$cleanupPending){
  $body.='<section class=surface><h2>Gestisci storico</h2>';
  if($completed)$body.=campaignDeleteForm(null,$completed);
  if($cleanupPending)$body.='<p>Alcune immagini di comunicazioni eliminate sono ancora in attesa di pulizia.</p>'.
   post('admin-campaigns').'<input type=hidden name=action value=retry-image-cleanup>'.
   button('Riprova la pulizia delle immagini','secondary').'</form>';
  $body.='</section>';
 }
 campaignPage('Comunicazioni',$body);
}

function campaignDeleteForm(?int $id,int $completed=1): string {
 $count=$completed===1?'1 comunicazione e 1 report':$completed.' comunicazioni e '.$completed.' report';
 return '<details><summary>'.($id?'Elimina comunicazione':'Elimina tutte le comunicazioni concluse').'</summary>'.
  post('admin-campaigns',$id?['c'=>$id]:[]).
  '<input type=hidden name=action value='.($id?'delete-completed':'delete-all-completed').'>'.
  ($id?'':'<input type=hidden name=completed_count value="'.$completed.'">').
  '<p>L’eliminazione definitiva rimuove '.$count.'. Le email già inviate non vengono ritirate.</p>'.
  '<label class=toggle><input type=checkbox name=confirm_delete value=1 required>Confermo l’eliminazione</label>'.
  button('Elimina definitivamente','danger').'</form></details>';
}

function deleteCompletedCampaigns(?int $id,?int $expected=null): string {
 $count=atomic(function()use($id,$expected){
  // The statement sees the image tokens before the cascade and queues them in the same transaction.
  $count=(int)one("WITH deleted AS (
   DELETE FROM mail_campaigns WHERE state='completed'".($id===null?'':' AND id=?')." RETURNING id
  ), queued AS (
   INSERT INTO mail_campaign_image_cleanup(token)
   SELECT i.token FROM deleted d JOIN mail_campaign_images i ON i.campaign=d.id
  ) SELECT count(*) AS total FROM deleted",$id===null?[]:[$id])['total'];
  if(!$count&&$id!==null)throw new DomainException('Puoi eliminare solo una comunicazione conclusa ancora presente nello storico.');
  if($expected!==null&&$count!==$expected)
   throw new DomainException('Il numero di comunicazioni concluse è cambiato. Riapri lo storico e controlla il nuovo totale.');
  if($count)audit($id===null?'storico comunicazioni concluse eliminato':'comunicazione conclusa eliminata');
  return $count;
 });
 if(!$count)return 'Non ci sono comunicazioni concluse da eliminare.';
 return ($id===null?'Comunicazioni concluse eliminate.':'Comunicazione eliminata.').
  (cleanupCampaignImages()?'':' Non è stato possibile rimuovere tutti i file immagine dal server. Puoi riprovare da Gestisci storico.');
}

function cleanupCampaignImages(): bool {
 $complete=true;
 $entries=null;
 foreach(rows('SELECT token FROM mail_campaign_image_cleanup') as $image){
  $path=campaignImagePath($image['token']);
  if(!@unlink($path)){
   // A missing file is already clean, but an unreadable directory cannot confirm its absence.
   if($entries===null){
    $files=@scandir(dirname($path));
    $entries=$files===false?false:array_fill_keys($files,true);
   }
   if($entries===false||isset($entries[basename($path)])){
    error_log('AMV: rimozione del file immagine di una comunicazione conclusa non riuscita.');
    $complete=false;
    continue;
   }
  }
  query('DELETE FROM mail_campaign_image_cleanup WHERE token=?',[$image['token']]);
 }
 return $complete;
}

function campaignAudienceLabel(array $campaign): string {
 return $campaign['audience']==='portal'?'Iscritti al portale con avvisi attivi':$campaign['event_title'];
}

function campaignStatus(array $campaign): array {
 return [
  'state'=>CAMPAIGN_STATES[$campaign['state']],
  'counts'=>campaignStats((int)$campaign['id']),
  'started'=>$campaign['started_at']?formatEventTime($campaign['started_at']):'',
  'finished'=>$campaign['finished_at']?formatEventTime($campaign['finished_at']):'',
  'paused'=>in_array($campaign['state'],['scheduled','running'],true)&&mailMode(participantMailSettings())!==$campaign['transport'],
 ];
}

function campaignMessage(string $subject,string $raw): array {
 if(!mb_check_encoding($subject,'UTF-8')||mb_strlen($subject)<1||mb_strlen($subject)>255||preg_match('/[\r\n]/',$subject))
  throw new DomainException('Inserisci un oggetto valido fino a 255 caratteri.');
 $images=[];
 $html=cleanEmailText($raw,$images,true);
 if(!trim(html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8'))&&!str_contains($html,'<img '))
  throw new DomainException('Inserisci il contenuto della comunicazione.');
 if(count($images)>3)throw new DomainException('Inserisci fino a tre immagini caricate per messaggio.');
 return [$html,array_keys($images)];
}

function campaignDraftInput(): array {
 return ['audience'=>field('audience'),'event_id'=>field('event_id'),'subject'=>field('subject',1020),'body'=>field('body',80000)];
}

function campaignDraftMatches(array $campaign,array $input): bool {
 if($input['audience']!==$campaign['audience']||$input['subject']!==$campaign['subject']||
  ($input['audience']==='event'&&$input['event_id']!==(string)$campaign['event_id'])||
  !mb_check_encoding($input['body'],'UTF-8')||!class_exists(DOMDocument::class))return false;
 $images=[];
 return cleanRichText($input['body'],$images,true,true)===$campaign['body'];
}

function queueCampaignTest(array $settings,int $id,array $admin,string $subject,string $raw,?int $eventId=null): int {
 if(mailMode($settings)!=='graph')throw new DomainException('Attiva prima Exchange Online.');
 $recipient=$admin['email'];
 if(!filter_var($recipient,FILTER_VALIDATE_EMAIL))throw new DomainException('Il tuo account non ha un indirizzo email valido.');
 [$html,$images]=campaignMessage($subject,$raw);
 return atomic(function()use($settings,$id,$admin,$recipient,$subject,$html,$images,$eventId){
  foreach($images as $token){
   if(!one('SELECT 1 FROM mail_campaign_images WHERE token=? AND (campaign=? OR (campaign IS NULL AND admin_id=?))',
    [$token,$id,$admin['id']])||!is_file(campaignImagePath($token)))throw new DomainException('Un’immagine caricata non è disponibile.');
  }
  $outbox=enqueuePortalMail('graph','probe',$recipient,'[TEST] '.$subject,'',time()+600,formatted:$html,
   campaignImages:(bool)$images,eventId:$eventId,unsubscribe:campaignTestUnsubscribeUrl($settings,$recipient));
  audit('prova comunicazione accodata',$eventId);
  return $outbox;
 });
}

function saveCampaign(int $id,int $adminId): never {
 $audience=field('audience');
 $subject=field('subject',1020);
 [$html,$images]=campaignMessage($subject,field('body',80000));
 $eventId=filter_var(field('event_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 $eventTitle='';
 if($audience==='event'){
  $event=one('SELECT id,title FROM events WHERE id=? AND NOT archived AND NOT test_only',[$eventId?:0]);
  if(!$event)throw new DomainException('Scegli un evento non archiviato.');
  $eventTitle=$event['title'];
 }elseif($audience==='portal')$eventId=null;
 else throw new DomainException('Scegli i destinatari.');
 $id=atomic(function()use($id,$adminId,$audience,$eventId,$eventTitle,$subject,$html,$images){
  $values=[$audience,$eventId,$eventTitle,$subject,$html];
  if($id){
   if(!query("UPDATE mail_campaigns SET audience=?,event_id=?,event_title=?,subject=?,body=? WHERE id=? AND state='draft'",
    [...$values,$id])->rowCount())throw new DomainException('Puoi modificare una bozza.');
  }else{
   $id=(int)one('INSERT INTO mail_campaigns(owner,audience,event_id,event_title,subject,body) VALUES(?,?,?,?,?,?) RETURNING id',
    [$adminId,...$values])['id'];
  }
  foreach($images as $token){
   if(!query('UPDATE mail_campaign_images SET campaign=? WHERE token=? AND (campaign=? OR (campaign IS NULL AND admin_id=?))',
    [$id,$token,$id,$adminId])->rowCount()||!is_file(campaignImagePath($token)))throw new DomainException('Un’immagine caricata non è disponibile.');
  }
  audit('bozza comunicazione salvata',$eventId?:null);
  return $id;
 });
 flash('Bozza salvata.');
 amvRedirect('admin-campaign',['c'=>$id]);
}

function campaignSendTime(): ?string {
 $action=field('when');
 if($action==='now')return null;
 if($action==='later'){
  $value=field('send_at');
  $zone=new DateTimeZone('Europe/Rome');
  $time=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,$zone);
  if(!$time||$time->format('Y-m-d\TH:i')!==$value||$time->getTimestamp()<=time())
   throw new DomainException('Indica una data e ora future nel fuso Europe/Rome.');
  return $time->format(DATE_ATOM);
 }
 throw new DomainException('Scegli quando inviare la comunicazione.');
}

function campaignTestUnsubscribeUrl(array $settings,string $recipient): string {
 [$origin]=campaignUnsubscribeSettings($settings);
 return campaignOneClickUrl($origin,$recipient,true);
}

function campaignUnsubscribeSettings(array $settings): array {
 $origin=campaignSettings()['origin'];
 if($origin==='')throw new DomainException('Indica l’indirizzo pubblico del portale nelle impostazioni Comunicazioni.');
 $sender=graphMimeSender($settings['graph']??[]);
 if($sender==='')throw new DomainException('Configura l’indirizzo mittente per le campagne in Servizio email.');
 return [$origin,$sender];
}

function campaignSendSummary(?array $campaign,array $input,array $settings): array {
 if(!$campaign)throw new DomainException('La comunicazione non è più una bozza.');
 if(!campaignDraftMatches($campaign,$input))
  throw new DomainException('La bozza non corrisponde all’editor. Salva le modifiche prima di inviare.');
 if(mailMode($settings)!=='graph')throw new DomainException('Attiva Exchange Online per inviare comunicazioni.');
 $sender=emailComposerSender($settings);
 if($campaign['audience']==='portal')[,$sender]=campaignUnsubscribeSettings($settings);
 $count=count(campaignAddresses($campaign));
 if(!$count)throw new DomainException('Non ci sono ancora destinatari validi per questo pubblico.');
 return ['count'=>$count,'sender'=>$sender];
}

function reviewCampaign(int $id): void {
 $when=campaignSendTime();
 $input=campaignDraftInput();
 $campaign=one("SELECT * FROM mail_campaigns WHERE id=? AND state='draft'",[$id]);
 $summary=campaignSendSummary($campaign,$input,participantMailSettings());
 $event=$campaign['audience']==='event'?one('SELECT title FROM events WHERE id=?',[$campaign['event_id']]):null;
 $fields=['Oggetto'=>$campaign['subject'],'Evento'=>$event['title']??'Nessun evento specifico',
  'Pubblico'=>$event?'Iscritti all’evento':'Iscritti al portale con avvisi attivi',
  'Destinatari al momento'=>$summary['count'],'Mittente'=>$summary['sender'],
  'Orario (Italia)'=>$when?formatEventTime($when):'Appena il worker elabora la coda'];
 $html=heading('Rivedi e invia','Comunicazioni').campaignNavigation('admin-campaigns').'<section class="surface setup"><dl>';
 foreach($fields as $label=>$value)$html.='<dt>'.h($label).'</dt><dd>'.h($value).'</dd>';
 $html.='</dl><p>Il pubblico viene ricalcolato all’avvio. Il numero di destinatari può cambiare.</p>'.
  post('admin-campaign',['c'=>$id]);
 foreach($input+['when'=>field('when'),'send_at'=>field('send_at'),'review_count'=>$summary['count'],
  'review_sender'=>$summary['sender']] as $name=>$value)
  $html.='<input type=hidden name="'.h($name).'" value="'.h($value).'">';
 campaignPage('Rivedi e invia',$html.'<div class=toolbar><button name=action value=schedule>'.
  ($when?'Conferma programmazione':'Conferma invio').'</button>'.
  a('admin-campaign','Torna alla bozza',['c'=>$id],'button secondary').'</div></form></section>');
}

function scheduleCampaign(int $id): never {
 $when=campaignSendTime();
 atomic(function()use($id,$when){
  $campaign=one("SELECT * FROM mail_campaigns WHERE id=? AND state='draft' FOR UPDATE",[$id]);
  $summary=campaignSendSummary($campaign,campaignDraftInput(),participantMailSettings());
  if(field('review_count')!==(string)$summary['count']||field('review_sender')!==$summary['sender'])
   throw new DomainException('Il riepilogo non è più aggiornato. Riapri la bozza e rivedi l’invio.');
  query("UPDATE mail_campaigns SET state='scheduled',transport='graph',send_at=coalesce(CAST(? AS timestamptz),clock_timestamp()) WHERE id=?",
   [$when,$id]);
  audit('invio comunicazione programmato',$campaign['event_id']?(int)$campaign['event_id']:null);
 });
 flash($when?'Comunicazione programmata.':'Comunicazione in coda.');
 amvRedirect('admin-campaign',['c'=>$id]);
}

function editCampaign(?array $campaign,array $admin): void {
 $params=$campaign?['c'=>$campaign['id']]:[];
 $audience=$campaign['audience']??'event';
 $selectedEvent=(int)($campaign?$campaign['event_id']:id('e'));
 $settings=participantMailSettings();
 $mode=mailMode($settings);
 $recipient=$mode==='graph'&&filter_var($admin['email'],FILTER_VALIDATE_EMAIL)?$admin['email']:'';
 $options='<option value="">Scegli un evento</option>';
 foreach(rows('SELECT id,title,start_at FROM events WHERE NOT archived AND NOT test_only ORDER BY start_at DESC') as $event)
  $options.='<option value="'.h($event['id']).'"'.($selectedEvent===(int)$event['id']?' selected':'').'>'.
   h($event['title'].' · '.formatEventTime($event['start_at'])).'</option>';
 $body=heading($campaign?'Bozza comunicazione':'Nuova comunicazione','Comunicazioni').
  campaignNavigation($campaign?'admin-campaigns':'admin-campaign').post('admin-campaign',$params).
  '<section class="surface campaign-compose" data-campaign-count-url="'.h(url('admin-campaign-count')).'">'.
  '<label>Destinatari<select name=audience data-campaign-audience><option value=event>Iscritti a un evento</option>'.
  '<option value=portal'.($audience==='portal'?' selected':'').'>Iscritti al portale con avvisi attivi</option></select></label>'.
  '<label data-campaign-event>Evento<select name=event_id>'.$options.'</select></label>'.
  '<p class=muted data-campaign-count role=status></p>'.
  emailEditor('body','Messaggio',$campaign['body']??'',true,
   endpoint:url('admin-campaign',$params),sender:emailComposerSender($settings),recipient:$recipient,
   subjectInput:in('Oggetto','subject',$campaign['subject']??'','text',true,'maxlength=255')).
  '<div class=toolbar><button name=action value=save>Salva bozza</button></div>'.
  '</section>';
 if($campaign){
  $body.='<section class=surface><h2>Invio</h2><p>Il pubblico viene ricalcolato all’avvio.</p>'.
   ($mode!=='graph'?'<p>Attiva Exchange Online per programmare l’invio.</p>':
   '<p class=muted data-campaign-unsaved role=status hidden>Salva le modifiche alla bozza prima di inviare.</p>'.
   '<fieldset data-campaign-send><legend>Quando inviare</legend>'.
   '<label><input type=radio name=when value=now checked> Appena possibile</label>'.
   '<label><input type=radio name=when value=later> Programma invio</label>'.
   in('Data e ora in Italia','send_at','','datetime-local',false).
   '<button name=action value=review>Rivedi e invia</button></fieldset>').'</section>';
 }
 campaignPage('Comunicazione',$body.'</form>');
}

function emailComposerSender(array $settings): string {
 return mailMode($settings)==='graph'?($settings['graph']['mailbox']??'Non configurato'):'Non configurato';
}

function emailEditor(string $name,string $label,string $html,bool $withImages=false,
 string $errorAttrs='',string $error='',string $endpoint='',string $sender='',string $recipient='',
 string $subjectInput='',string $previewNote='',string $messageOptions=''): string {
 $GLOBALS['campaign_assets']=true;
 $id='mail-'.$name;
 $images=[];
 $content=class_exists(DOMDocument::class)?cleanRichText($html,$images,$withImages,true):h($html);
 if($withImages)[$content]=campaignContent($content,false);
 $tools=['bold'=>'Grassetto','italic'=>'Corsivo','underline'=>'Sottolineato','font-smaller'=>'Riduci testo',
  'font-larger'=>'Ingrandisci testo','heading'=>'Titolo','insertUnorderedList'=>'Elenco',
  'insertOrderedList'=>'Elenco numerato','link'=>'Link','removeFormat'=>'Rimuovi formattazione'];
 if($withImages)$tools['image']='Immagine';
 $buttons=$extra='';
 foreach($tools as $command=>$text){
  $button='<button type=button data-format="'.h($command).'">'.h($text).'</button>';
  if(in_array($command,['bold','italic','insertUnorderedList','link','image'],true))$buttons.=$button;
  else $extra.=$button;
 }
 return '<div class=campaign-editor data-campaign-editor'.($withImages?' data-upload="'.h(url('admin-campaign-image')).'"':'').
  ($endpoint?' data-email-endpoint="'.h($endpoint).'"':'').'><div>'.$subjectInput.$messageOptions.'<div data-email-content>'.
  '<label id="'.h($id).'-label" for="'.h($errorAttrs===''?$id:'event-field-'.$name).'">'.h($label).'</label>'.
  '<textarea'.($errorAttrs?:' id="'.h($id).'"').' name="'.h($name).'" rows=9>'.h($html).'</textarea>'.
  '<div class="rich-editor-tools campaign-tools" role=group aria-label="Formattazione messaggio" hidden>'.$buttons.
  '<details><summary>Altre opzioni</summary><div class=toolbar>'.$extra.'</div></details>'.
  ($withImages?'<input type=file data-campaign-file accept="image/jpeg,image/png" hidden>':'').'</div>'.
  '<div class="rich-editor-input campaign-rich" contenteditable=true role=textbox aria-multiline=true aria-labelledby="'.h($id).'-label" hidden>'.$content.'</div>'.
  $error.'</div><p class=muted data-editor-status role=status></p>'.
  ($recipient?'<div data-email-test-controls hidden><button type=button class=secondary data-email-test="'.h($recipient).'">Invia prova</button>'.
   '<p class=muted>La prova usa il testo corrente e va solo a <strong>'.h($recipient).'</strong>. Non salva le modifiche.</p>'.
   '<p data-email-test-status role=status></p></div>':'').'</div>'.
  ($endpoint?'<div class=campaign-email-preview data-email-preview hidden>'.
   '<button type=button class=secondary data-email-preview-toggle aria-expanded=false aria-controls="'.h($id).'-preview">Mostra anteprima email</button>'.
   '<div class=campaign-preview-panel id="'.h($id).'-preview"><h3>Anteprima email</h3>'.
   ($previewNote?'<p class=muted>'.h($previewNote).'</p>':'').'<dl class=campaign-envelope><dt>Mittente</dt><dd>'.h($sender).
   '</dd><dt>Oggetto</dt><dd data-email-subject></dd></dl><p data-email-preview-status role=status></p>'.
   '<div class=campaign-rich campaign-preview data-email-body></div></div></div>':'').'</div>';
}

function campaignReport(array $campaign): void {
 $id=(int)$campaign['id'];
 $status=campaignStatus($campaign);
 $body=heading($campaign['subject'],'Comunicazioni').campaignNavigation('admin-campaigns').'<section class=surface>'.
  '<div data-campaign-report="'.h(url('admin-campaign-status',['c'=>$id])).'"><h2 data-campaign-state aria-live=polite>'.
  h($status['state']).'</h2><p>'.h(campaignAudienceLabel($campaign)).' · '.
  h($campaign['transport']==='test'?'Modalità Test':($campaign['transport']==='graph'?'Microsoft Graph':'SMTP')).
  ' · '.h(formatEventTime($campaign['send_at'])).'</p><dl class=campaign-stats>';
 foreach(CAMPAIGN_RESULTS as $key=>$label)$body.='<div><dt>'.h($label).'</dt><dd data-count="'.h($key).'">'.h($status['counts'][$key]).'</dd></div>';
 $body.='</dl><p class=muted data-report-timing>'.h(implode(' · ',array_filter([
  $status['started']?'Avvio '.$status['started']:'',
  $status['finished']?'Fine '.$status['finished']:'',
 ]))).'</p><p class=muted data-report-pause'.($status['paused']?'':' hidden').'>Invio sospeso. Ripristina la modalità email usata quando è stato programmato.</p>'.
  '<p class=muted data-report-connection role=status></p></div>'.
  '<p>Per verificare la consegna o un mancato recapito usa la traccia messaggi di Exchange.</p>'.
  a('admin-campaign-csv','Scarica report CSV',['c'=>$id],'button secondary');
 if($campaign['state']==='scheduled')$body.=post('admin-campaign',['c'=>$id]).
  '<input type=hidden name=action value=cancel>'.button('Annulla invio','secondary').'</form>';
 [$content]=campaignContent($campaign['body'],false);
 $body.='</section><section class=surface><h2>Anteprima del messaggio</h2><div class="campaign-rich campaign-preview">'.$content.'</div></section>';
 campaignPage('Report comunicazione',$body);
}

function campaignPage(string $title,string $body): void {
 $GLOBALS['campaign_assets']=true;
 page($title,$body);
}
