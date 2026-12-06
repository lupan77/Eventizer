<?php
declare(strict_types=1);
defined('AMV') || exit;

function entraGuid(string $value): bool {
 return preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i',$value)===1;
}

function mailModeLabel(string $mode): string {
 return match($mode){'graph'=>'Exchange Online','test'=>'Test',default=>'Disattivata'};
}

function mailStateLabel(string $state): string {
 return match($state){
  'queued'=>'In coda','processing'=>'In invio','accepted'=>'Accettata','simulated'=>'Simulata',
  'failed'=>'Fallita','expired'=>'Scaduta',default=>$state,
 };
}

function mailAdminForm(bool $isPost): void {
 $saved=participantMailSettings();
 $mode=mailMode($saved);
 if($isPost){
  $action=field('action');
  if($action==='send-test'){
   if($mode==='off')throw new DomainException('Attiva prima una modalità email.');
   $to=$mode==='test'?($saved['test_email']??AMV_TEST_ADDRESS):me()['email'];
   $id=queuePortalMail($saved,'probe',$to,'Prova email '.PRODUCT_NAME,'Messaggio di prova inviato da '.PRODUCT_NAME.'.',time()+600);
   if($mode==='test'){
    flash('Messaggio salvato nella casella di prova.');
    amvRedirect('admin-mail-inbox');
   }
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
   if(!entraGuid($tenant)||!entraGuid($client)||(!entraGuid($mailbox)&&!filter_var($mailbox,FILTER_VALIDATE_EMAIL)))
    throw new DomainException('Controlla ID del tenant, ID dell’app e UPN o ID oggetto della casella.');
   $saved['mode']=$mode;
   $saved['graph']=['tenant'=>$tenant,'client'=>$client,'mailbox'=>$mailbox];
   setupWrite($saved,PARTICIPANT_MAIL);
   flash('Impostazioni Exchange salvate.');
  }elseif($action==='save-mode'){
   $requested=field('mail_mode',12);
   if(!in_array($requested,['off','test','graph'],true))
    throw new DomainException('Seleziona una modalità disponibile.');
   if($requested==='graph'&&(empty($saved['graph'])||(mailCertificate()['expires']??0)<=time()))
    throw new DomainException('Salva le impostazioni Exchange e genera un certificato valido prima di attivare l’invio.');
   $testEmail=strtolower(field('test_email',254));
   if($testEmail!==''&&(!filter_var($testEmail,FILTER_VALIDATE_EMAIL)||!str_ends_with($testEmail,'.test')))
    throw new DomainException('Usa un indirizzo di prova con dominio .test, ad esempio partecipante@example.test.');
   $testEmail=$testEmail?:AMV_TEST_ADDRESS;
   if($requested!==$mode||$testEmail!==($saved['test_email']??AMV_TEST_ADDRESS)){
    ensureMailQueue();
    query("UPDATE mail_outbox SET state='expired',payload=NULL WHERE state='simulated'");
   }
   $saved['mode']=$requested;
   $saved['test_email']=$testEmail;
   unset($saved['test_event'],$saved['test_revision'],$saved['host'],$saved['port'],$saved['user'],
    $saved['password'],$saved['tls'],$saved['from'],$saved['name']);
   setupWrite($saved,PARTICIPANT_MAIL);
   flash('Modalità email salvata.');
  }else error(405,'Operazione non disponibile.');
  amvRedirect('admin-mail');
 }
 $certificate=mailCertificate();
 $graph=$saved['graph']??[];
 $select='<label>Modalità email<select name=mail_mode>';
 $modes=['off','test','graph'];
 foreach($modes as $choice)$select.='<option value="'.$choice.'"'.($choice===$mode?' selected':'').'>'.h(mailModeLabel($choice)).'</option>';
 $select.='</select></label>';
 $body=heading('Servizio email','Amministrazione').'<div class=toolbar>'.a('admin','Amministrazione').a('admin-campaigns','Comunicazioni').
  ($mode==='test'?a('admin-mail-inbox','Casella di prova',[],'button secondary'):'').'</div>'.
  '<div class=layout><div><section class=surface><h2>Modalità di invio</h2>'.post('admin-mail').
  '<input type=hidden name=action value=save-mode>'.$select.
  '<fieldset><legend>Messaggio di prova</legend>'.
  in('Indirizzo per il messaggio di prova','test_email',$saved['test_email']??AMV_TEST_ADDRESS,'email',false).
  '<p class=muted>La modalità Test simula solo le prove email e le campagne. Non genera codici di accesso e non cambia i permessi o gli account.</p></fieldset>'.
  button('Salva modalità').'</form>'.
  ($mode!=='off'?'<hr>'.post('admin-mail').'<input type=hidden name=action value=send-test>'.
   button($mode==='test'?'Genera un messaggio di prova':'Invia una prova alla mia email','secondary').'</form>':'').'</section></div>'.
  '<div><section class=surface><h2>Exchange Online</h2>'.post('admin-mail').'<input type=hidden name=action value=save-graph>'.
  in('ID tenant Entra','tenant',$graph['tenant']??'','text',true,'maxlength=36').
  in('ID applicazione Entra','client',$graph['client']??'','text',true,'maxlength=36').
  in('UPN o ID oggetto della casella','mailbox',$graph['mailbox']??'').
  button('Salva impostazioni Exchange').'</form><hr><h3>Certificato applicativo</h3>';
 if($certificate)$body.='<p>Scadenza '.h(date('d/m/Y',$certificate['expires'])).'</p>'.
  a('admin-mail-certificate','Scarica certificato pubblico',[],'button secondary').'<hr>';
 $body.=post('admin-mail').'<input type=hidden name=action value=generate-certificate>'.
  ($certificate?check('Confermo la sostituzione. Per gli invii servirà il nuovo certificato in Entra.','confirm_replace'):'').
  button($certificate?'Sostituisci certificato':'Genera certificato','secondary').'</form></section></div></div>';
 expireQueuedMail();
 $messages=rows('SELECT recipient,state,attempts,last_result,created_at FROM mail_outbox WHERE transport<>\'test\' ORDER BY id DESC LIMIT 20');
 if($messages){
  $body.='<section class=surface><h2>Ultimi invii</h2><ul class=list>';
  foreach($messages as $row){
   $body.='<li><div><strong>'.h($row['recipient']).'</strong><small>'.h(formatEventTime($row['created_at'])).' · '.
    h($row['last_result']).'</small></div><span class=pill>'.h(mailStateLabel($row['state'])).'</span></li>';
  }
  $body.='</ul></section>';
 }
 page('Servizio email',$body);
}

function mailAdminInbox(): void {
 if(mailMode(participantMailSettings())!=='test')error(404,'La simulazione email è disattivata.');
 expireQueuedMail();
 $messages=rows("SELECT recipient,payload,created_at FROM mail_outbox
  WHERE transport='test' AND kind='probe' AND state='simulated' AND expires_at>clock_timestamp() ORDER BY id DESC LIMIT 20");
 $body=heading('Casella di prova','Amministrazione').'<div class=toolbar>'.a('admin-mail','Impostazioni email').a('admin-mail-inbox','Aggiorna casella').'</div>'.
  '<section class=surface><p>I messaggi simulati restano visibili per 10 minuti.</p>';
 if(!$messages)$body.='<p class=muted>Nessun messaggio di prova.</p>';
 foreach($messages as $row){
  $message=json_decode(openMailData($row['payload'],'message'),true,8,JSON_THROW_ON_ERROR);
  $body.='<details><summary>'.h($message['subject']).' · '.h($row['recipient']).' · '.h(formatEventTime($row['created_at'])).'</summary><pre>'.h($message['body']).'</pre></details>';
 }
 page('Casella di prova',$body.'</section>');
}

function downloadMailCertificate(): never {
 $certificate=mailCertificate()??error(404,'Certificato non ancora generato.');
 header('Content-Type: application/x-pem-file');
 header('Content-Disposition: attachment; filename="'.PRODUCT_NAME.'-Exchange-Online.pem"');
 echo $certificate['certificate'];
 exit;
}
