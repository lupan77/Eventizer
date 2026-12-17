<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/mail-worker-status.php';

function entraGuid(string $value): bool {
 return preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i',$value)===1;
}

function mailModeLabel(string $mode): string {
 return $mode==='graph'?'Exchange Online':'Collaudo - Disabled';
}

function mailStateLabel(string $state): string {
 return match($state){
  'queued'=>'In coda','processing'=>'In invio','accepted'=>'Accettata','simulated'=>'Simulata',
  'failed'=>'Fallita','expired'=>'Scaduta','uncertain'=>'Esito da verificare',default=>$state,
 };
}

function queueMailServiceTest(array $settings,string $recipient,string $type): int {
 if(mailMode($settings)!=='graph')throw new DomainException('Attiva prima Exchange Online.');
 return match($type){
  'campaign'=>enqueuePortalMail('graph','probe',$recipient,'[TEST] Campagna - '.PRODUCT_NAME,'',time()+600,
   formatted:'<p>Messaggio di prova di una campagna generale. La disiscrizione è fittizia e non modifica le preferenze.</p>',
   unsubscribe:campaignTestUnsubscribeUrl($settings,$recipient)),
  'event'=>queuePortalMail($settings,'probe',$recipient,'[TEST] Evento - '.PRODUCT_NAME,
   'Messaggio di prova di una comunicazione relativa a un evento.',time()+600),
  default=>throw new DomainException('Seleziona Campagna o Evento per inviare il test.'),
 };
}

function mailAdminForm(bool $isPost): void {
 $saved=participantMailSettings();
 $mode=mailMode($saved);
 if($isPost){
  $action=field('action');
  if($action==='send-test'){
   $id=queueMailServiceTest($saved,email(),field('test_type',16));
   $result=processOneMail($saved,$id);
   flash($result['detail']??'Messaggio in coda.');
   amvRedirect('admin-mail');
  }
  if($action==='generate-certificate'){
   if(mailCertificate()&&!isset($_POST['confirm_replace']))throw new DomainException('Conferma la sostituzione del certificato attuale.');
   generateMailCertificate();
   flash('Certificato generato. Scarica la parte pubblica e caricala in Microsoft Entra.');
  }elseif($action==='save-graph'){
   $tenant=strtolower(field('tenant',36));
   $client=strtolower(field('client',36));
   $mailbox=field('mailbox',254);
   $from=field('from_address',254);
   if(!entraGuid($tenant)||!entraGuid($client)||(!entraGuid($mailbox)&&!filter_var($mailbox,FILTER_VALIDATE_EMAIL)))
    throw new DomainException('Controlla ID del tenant, ID dell’app e UPN o ID oggetto della casella.');
   if($from!==''&&!filter_var($from,FILTER_VALIDATE_EMAIL))
    throw new DomainException('Inserisci un indirizzo mittente valido per le campagne.');
   $saved['mode']=$mode;
   $saved['graph']=['tenant'=>$tenant,'client'=>$client,'mailbox'=>$mailbox];
   if($from!=='')$saved['graph']['from_address']=$from;
   setupWrite($saved,PARTICIPANT_MAIL);
   flash('Impostazioni Exchange salvate.');
  }elseif($action==='save-code-duration'){
   $saved['code_minutes']=emailCodeMinutes(['code_minutes'=>field('code_minutes',2)]);
   setupWrite($saved,PARTICIPANT_MAIL);
   flash('Durata dei codici email salvata.');
  }elseif($action==='save-mode'){
   $requested=field('mail_mode',12);
   if(!in_array($requested,['off','graph'],true))
    throw new DomainException('Seleziona una modalità disponibile.');
   if($requested==='graph'&&(empty($saved['graph'])||(mailCertificate()['expires']??0)<=time()))
    throw new DomainException('Salva le impostazioni Exchange e genera un certificato valido prima di attivare l’invio.');
   $saved['mode']=$requested;
   unset($saved['test_email'],$saved['test_event'],$saved['test_revision'],$saved['host'],$saved['port'],$saved['user'],
    $saved['password'],$saved['tls'],$saved['from'],$saved['name']);
   setupWrite($saved,PARTICIPANT_MAIL);
   flash('Modalità email salvata.');
  }else error(405,'Operazione non disponibile.');
  amvRedirect('admin-mail');
 }
 $certificate=mailCertificate();
 $graph=$saved['graph']??[];
 $select='<label>Modalità email<select name=mail_mode>';
 $modes=['off','graph'];
 foreach($modes as $choice)$select.='<option value="'.$choice.'"'.($choice===$mode?' selected':'').'>'.h(mailModeLabel($choice)).'</option>';
 $select.='</select></label>';
 $body=heading('Servizio email','Comunicazioni').campaignNavigation('admin-mail').
  '<div class=layout><div><section class=surface><h2>Modalità di invio</h2>'.post('admin-mail').
  '<input type=hidden name=action value=save-mode>'.$select.
  '<p class=muted>In Collaudo - Disabled non partono email. I nuovi partecipanti scelgono una password senza verifica via email. Quando riattivi Exchange Online, accedono con il solo codice e la password temporanea viene rimossa dopo la verifica.</p>'.
  button('Salva modalità').'</form>'.
  ($mode!=='off'?'<hr>'.post('admin-mail').'<input type=hidden name=action value=send-test><div class="row mail-test-row">'.
   '<input type=email name=email required maxlength=254 autocomplete=email aria-label="Indirizzo email di test" placeholder="Indirizzo email di test">'.
   '<select name=test_type aria-label="Tipo di email di test" required><option value=campaign>Campagna</option>'.
   '<option value=event>Evento</option></select>'.
   button('Invia test','button secondary').'</div></form>':'').'</section>'.
  '<section class=surface><h2>Codici email</h2>'.post('admin-mail').
  '<input type=hidden name=action value=save-code-duration>'.
  in('Validità del codice (minuti)','code_minutes',(string)emailCodeMinutes($saved),'number',true,
   'min='.EMAIL_CODE_MIN_MINUTES.' max='.EMAIL_CODE_MAX_MINUTES.' step=1').
  '<p class=muted>Si applica ai nuovi codici di accesso, verifica e recupero password.</p>'.
  button('Salva durata').'</form></section>';
 expireQueuedMail();
 $body.=mailWorkerStatus();
 $messages=rows('SELECT recipient,state,last_result,created_at FROM mail_outbox WHERE transport<>\'test\' ORDER BY id DESC LIMIT 20');
 if($messages){
  $body.='<section class=surface><h2>Ultimi invii</h2><ul class=list>';
  foreach($messages as $row){
   $body.='<li><div><strong>'.h($row['recipient']).'</strong><small>'.h(formatEventTime($row['created_at'])).' · '.
    h($row['last_result']).'</small></div><span class=pill>'.h(mailStateLabel($row['state'])).'</span></li>';
  }
  $body.='</ul></section>';
 }
 $body.='</div><div><section class=surface><h2>Exchange Online</h2>'.post('admin-mail').'<input type=hidden name=action value=save-graph>'.
  in('ID tenant Entra','tenant',$graph['tenant']??'','text',true,'maxlength=36').
  in('ID applicazione Entra','client',$graph['client']??'','text',true,'maxlength=36').
  in('UPN o ID oggetto della casella','mailbox',$graph['mailbox']??'').
  in('Indirizzo mittente per le campagne','from_address',$graph['from_address']??'','email',false,'maxlength=254').
  '<p class=muted>Indica l’indirizzo SMTP della casella se usi un ID oggetto o se l’UPN è diverso.</p>'.
  button('Salva impostazioni Exchange').'</form><hr><h3>Certificato applicativo</h3>';
 if($certificate)$body.='<p>Scadenza '.h(date('d/m/Y',$certificate['expires'])).'</p>'.
  a('admin-mail-certificate','Scarica certificato pubblico',[],'button secondary').'<hr>';
 $body.=post('admin-mail').'<input type=hidden name=action value=generate-certificate>'.
  ($certificate?check('Confermo la sostituzione. Per gli invii servirà il nuovo certificato in Entra.','confirm_replace'):'').
  button($certificate?'Sostituisci certificato':'Genera certificato','secondary').'</form></section></div></div>';
 page('Servizio email',$body);
}

function downloadMailCertificate(): never {
 $certificate=mailCertificate()??error(404,'Certificato non ancora generato.');
 header('Content-Type: application/x-pem-file');
 header('Content-Disposition: attachment; filename="'.PRODUCT_NAME.'-Exchange-Online.pem"');
 echo $certificate['certificate'];
 exit;
}
