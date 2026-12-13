<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/../app/base.php';
require __DIR__.'/../app/routes.php';
require __DIR__.'/../app/navigation.php';
require __DIR__.'/../app/campaign-content.php';
require __DIR__.'/../app/campaign-admin.php';
require __DIR__.'/../app/events.php';
require __DIR__.'/../app/event-registration.php';
require __DIR__.'/../app/event-operations.php';
require __DIR__.'/../app/event-services.php';
require __DIR__.'/../app/mail-transport.php';
require __DIR__.'/../app/mail-queue.php';
require __DIR__.'/../app/covers.php';
require __DIR__.'/../app/agenda.php';

function checkEditor(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$agendaEvent=['start_at'=>'2027-04-17T09:00:00+02:00','end_at'=>'2027-04-17T18:00:00+02:00'];
$agenda=['sessions'=>[(object)['id'=>'session','title'=>'Apertura','startsAt'=>'2027-04-16T22:30:00Z','endsAt'=>'2027-04-17T10:00:00+02:00']]];
validateSessionizeAgendaDates($agenda,$agendaEvent);
checkEditor(str_contains(renderAgenda($agendaEvent+['agenda'=>json_encode($agenda,JSON_THROW_ON_ERROR)]),'17/04/2027'),
 'A single-day agenda must show its date in the event time zone.');
foreach(['startsAt'=>'2026-04-17T09:00:00','endsAt'=>'2027-04-18T10:00:00'] as $key=>$value){
 $wrongEdition=$agenda;
 $wrongEdition['sessions'][0]=clone $agenda['sessions'][0];
 $wrongEdition['sessions'][0]->$key=$value;
 try{
  validateSessionizeAgendaDates($wrongEdition,$agendaEvent);
  throw new RuntimeException('An agenda outside the event dates was accepted.');
 }catch(DomainException $exception){
  checkEditor(str_contains($exception->getMessage(),'fuori dalle date'), 'The import must explain the mismatch.');
 }
}

$_POST=[
 'title'=>str_repeat('è',160),'slug'=>'modificato','locality'=>'Treviso',
 'start'=>'2030-03-02T12:00','end'=>'2030-03-02T11:00',
];
try{
 saveEventEditor(0);
 throw new RuntimeException('An event with an end before its start was accepted.');
}catch(EventEditorFieldError $error){
 checkEditor($error->field==='end','The date error must identify the end field.');
}
foreach([str_repeat('è',161),str_repeat('😀',80).'a'] as $tooLong){
 $_POST['title']=$tooLong;
 try{
  saveEventEditor(0);
  throw new RuntimeException('A title exceeding maxlength was accepted.');
 }catch(EventEditorFieldError $error){
  checkEditor($error->field==='title'&&str_contains($error->getMessage(),'160'),'Length errors must identify the field and limit.');
 }
}
$_POST['public_tags']=str_repeat("é\r\n",900);
checkEditor(eventEditorField('public_tags',1800)===trim(str_repeat("é\n",900)),'Textarea CRLF must count as one line break.');
$_POST['title']='Evento';
foreach(['non-valido','uno@example.org,due@example.org'] as $invalidEmail){
 $_POST['contact_email']=$invalidEmail;
 try{
  saveEventEditor(0);
  throw new RuntimeException('An invalid event contact address was accepted.');
 }catch(EventEditorFieldError $error){
  checkEditor($error->field==='contact_email','An invalid email must identify the contact field.');
 }
}
checkEditor(eventContactButton('')==='','Events without a contact address must not show the button.');
checkEditor(str_contains(eventContactButton('info+evento?@example.org'),'href="mailto:info%2Bevento%3F@example.org">Contatti</a>'),
 'The contact button must encode reserved characters in the recipient.');

$kofiSnippet=<<<'HTML'
<script type='text/javascript' src='https://storage.ko-fi.com/cdn/widget/Widget_2.js'></script>
<script type='text/javascript'>kofiwidget2.init('Supportaci', '#78b2de', 'Custom123');kofiwidget2.draw();</script>
HTML;
$kofiCode=eventKofiCode($kofiSnippet);
$kofiButton=eventKofiButton(['kofi_enabled'=>true,'kofi_code'=>$kofiCode]);
checkEditor(eventKofiButton(['kofi_enabled'=>false,'kofi_code'=>$kofiCode])===''&&
 str_contains($kofiButton,'class="button secondary event-kofi-button"')&&
 str_contains($kofiButton,'href="https://ko-fi.com/Custom123"')&&
 str_contains($kofiButton,'><span aria-hidden=true>&#x2661;</span>&nbsp;Supportaci</a>')&&!str_contains($kofiButton,'<script'),
 'Only enabled events must show a secondary Ko-fi link with a decorative heart, visible spacing and no widget script.');
checkEditor(str_contains(eventKofiButton(['kofi_enabled'=>true,'kofi_code'=>eventKofiCode('')]),'https://ko-fi.com/U0C32CAR2A'),
 'An enabled button with no custom code must link to the default Ko-fi account.');
foreach(['<script>alert(1)</script>',"kofiwidget2.init('Supportaci', '#78b2de', 'https://example.test')"] as $invalidKofi){
 try{
  eventKofiCode($invalidKofi);
  throw new RuntimeException('An invalid Ko-fi button code was accepted.');
 }catch(EventEditorFieldError $error){
  checkEditor($error->field==='kofi_code','An invalid Ko-fi code must identify the publishing field.');
 }
}

$registrationFields=[
 'field_1'=>['label'=>'Domanda comune','enabled'=>true],
 'field_2'=>['label'=>'Domanda Sponsor e Speaker','enabled'=>true,'kinds'=>['sponsor','speaker']],
 'field_3'=>['label'=>'Domanda Partecipante','enabled'=>true,'kinds'=>['participant']],
 'field_4'=>['label'=>'Domanda disattivata','enabled'=>false,'kinds'=>['staff']],
 'field_7'=>['label'=>'Domanda storica','enabled'=>true],
];
$registrationEvent=static fn(array $fields): array=>['registration_fields'=>json_encode($fields,JSON_THROW_ON_ERROR)];
$event=$registrationEvent($registrationFields);
$versionFromForm=static function(string $kind,array $expected)use($event): string {
 $form=eventRegistrationExtraFields($event,$kind);
 preg_match_all('/name="registration_(field_[0-9]+)"/',$form,$names);
 checkEditor($names[1]===$expected,'The confirmation form must show only active questions for '.$kind.'.');
 preg_match('/name=registration_fields_version value="([a-f0-9]{64})"/',$form,$version);
 checkEditor(isset($version[1]),'The confirmation form must include its question version.');
 return $version[1];
};
$versionFromForm('participant',['field_1','field_3']);
$version=$versionFromForm('sponsor',['field_1','field_2']);
$versionFromForm('speaker',['field_1','field_2']);
$versionFromForm('staff',['field_1']);
$_POST=['registration_fields_version'=>$version,'registration_field_2'=>'Risposta','registration_field_3'=>['ignored']];
$answers=json_decode(submittedEventAnswers($event,'sponsor'),true,8,JSON_THROW_ON_ERROR);
checkEditor(array_filter($answers,static fn($answer)=>$answer!==null)===['field_2'=>'Risposta'],
 'Submission must save only answers visible to the resolved category.');
$registrationFields['field_2']['kinds']=['speaker'];
foreach([[$event,'speaker'],[$registrationEvent($registrationFields),'sponsor']] as [$current,$kind]){
 try{
  submittedEventAnswers($current,$kind);
  throw new RuntimeException('A form from another category or before a visibility change was accepted.');
 }catch(DomainException $error){
  checkEditor(str_contains($error->getMessage(),'sono cambiate'),'A stale form must ask the user to reopen it.');
 }
}
$_POST=['registration_label_1'=>'Solo su invito','registration_enabled_1'=>'1','registration_kind_1_unknown'=>'1'];
try{
 saveRegistrationFields(42,[]);
 throw new RuntimeException('An enabled question without a supported category was accepted.');
}catch(EventEditorFieldError $error){
 checkEditor($error->field==='registration_label_1'&&str_contains($error->getMessage(),'almeno una categoria'),
  'An enabled question must have at least one supported category.');
}

$submitted='<p><strong>Modifica</strong><img src=x onerror=alert(1)><script>alert(2)</script></p>';
$draft=['description'=>$submitted,'description_format'=>'html'];
$description=eventRichEditor(['description'=>'Salvata'],$draft,null);
$reminder=emailEditor('reminder_body','Promemoria',$submitted);
foreach([$description,$reminder] as $editor){
 checkEditor(str_contains($editor,'<strong>Modifica</strong>'),'Draft formatting must be restored.');
 checkEditor(!str_contains($editor,'<script>')&&!str_contains($editor,'<img'),'Submitted HTML must be sanitized before rendering.');
 checkEditor(str_contains($editor,h($submitted)),'The textarea fallback must retain the escaped draft.');
}

$area='admin';
$_SESSION=['csrf'=>'existing-token','uid'=>7,'version'=>1];
$event=['id'=>42,'title'=>'Evento di prova','start_at'=>'2030-03-02T12:00:00+01:00','end_at'=>'2030-03-02T18:00:00+01:00',
 'venue'=>'Sala <Est>','address'=>'Via Roma','contact_email'=>'info@example.org','reminder_body'=>'',
 'reminder_days'=>null,'archived'=>false,'test_only'=>false,'cover_present'=>false];
$html=eventEditorForm(42,$event,true,'iscrizioni',['contact_email'=>'bozza@example.org'],null,null);
$document=new DOMDocument();
$document->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
$xpath=new DOMXPath($document);
$newEventDocument=new DOMDocument();
$newEventDocument->loadHTML(eventEditorForm(0,[],true,'pubblicazione',null,null,null),LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
$newEventXPath=new DOMXPath($newEventDocument);
$publication='//div[@data-event-panel="pubblicazione"][section//input[@name="published"]]';
checkEditor($newEventXPath->evaluate('string('.$publication.'/section[h2="Supportaci"]//textarea[@name="kofi_code"])')==='U0C32CAR2A'&&
 $newEventXPath->evaluate('count('.$publication.'//input[@name="kofi_enabled" and @checked])')===0.0,
 'Publishing must offer a separate, disabled-by-default Supportaci panel with the default code filled in.');
$composer='//section[@data-event-panel="iscrizioni"][h2="Promemoria"]//*[@data-campaign-editor]';
checkEditor($xpath->evaluate('string('.$composer.'/@data-email-endpoint)')===url('admin-reminder-test',['e'=>42])&&
 $xpath->evaluate('count('.$composer.'//button[@data-email-preview-toggle and @type="button"])')===1.0&&
 $xpath->evaluate('count(//section[@data-event-panel="iscrizioni"][h2="Feedback evento"]//input[@name="feedback_delay_minutes"])')===1.0,
 'The reminder must use the shared composer with preview and separate feedback settings.');
$testControl=emailEditor('reminder_body','Promemoria','',endpoint:url('admin-reminder-test',['e'=>42]),recipient:$event['contact_email']);
checkEditor(str_contains($testControl,'type=button class=secondary data-email-test="info@example.org"')&&
 str_contains($testControl,'La prova usa il testo corrente')&&!str_contains($testControl,'<form'),
 'The shared test must disclose its recipient and must not submit or nest the event form.');
checkEditor(!str_contains(eventEditorForm(0,[],true,'iscrizioni',['contact_email'=>'bozza@example.org'],null,null),'data-email-endpoint'),
 'The reminder endpoint must not be available for an unsaved event.');

[$body,$links,$formatted]=eventReminderMessage($event,true);
checkEditor(str_contains($body,'Ti aspettiamo a Evento di prova.')&&str_contains($body,'02/03/2030 · 12:00')&&
 str_contains($body,'Via Roma, Sala <Est>')&&str_contains($body,'Questa è una prova')&&$formatted===''&&
 array_keys($links)===['Apri la mappa'],'The standard test must keep event details and the map but omit cancellation.');
[,,$formatted]=eventReminderMessage(['reminder_body'=>'<p><strong>A presto</strong></p>']+$event,true);
checkEditor(str_contains($formatted,'<strong>A presto</strong>')&&str_contains($formatted,'Sala &lt;Est&gt;')&&
 str_contains($formatted,'Questa è una prova'),'The test must keep the saved custom HTML and safely render event details.');
foreach([
 [['contact_email'=>'indirizzo-non-valido'],'Salva prima'],
 [['archived'=>true],'non è modificabile'],
 [[], 'Exchange Online'],
] as [$overrides,$message]){
 try{
  queueReminderTest($overrides+$event,['mode'=>'off'],'');
  throw new RuntimeException('An unavailable reminder test was queued.');
 }catch(DomainException $error){
  checkEditor(str_contains($error->getMessage(),$message),'The test must explain why it cannot send.');
 }
}

$cfg=['secret'=>bin2hex(random_bytes(32))];
$db=new class extends PDO {
 public array $queued=[];
 public function __construct(){}
 public function prepare(string $query,array $options=[]): PDOStatement|false {
  checkEditor(str_starts_with($query,'INSERT INTO mail_outbox'),'A test must not query or modify bookings.');
  return new class($this) extends PDOStatement {
   public function __construct(private PDO $database){}
   public function execute(?array $params=null): bool {$this->database->queued[]=$params;return true;}
   public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {
    return ['id'=>1];
   }
  };
 }
};
$_POST=['contact_email'=>'bozza@example.org','reminder_template'=>'custom','reminder_body'=>$submitted];
$current=reminderDraftBody();
$preview=eventReminderPreview(['reminder_body'=>$current]+$event);
checkEditor(str_contains($preview,'<strong>Modifica</strong>')&&str_contains($preview,'Via Roma, Sala &lt;Est&gt;')&&
 str_contains($preview,'Apri la mappa')&&str_contains($preview,'Annulla l’iscrizione')&&str_contains($preview,'data:image/png;base64,')&&
 !str_contains($preview,'<script>'),'The preview must show the sanitized current message and the full reminder with a sample ticket.');
queueReminderTest(['reminder_body'=>'<p>Testo salvato</p>']+$event,['mode'=>'graph'],$current);
checkEditor(count($db->queued)===1,'The test must queue exactly one email.');
[$transport,$kind,$recipient,$payload,$state]=$db->queued[0];
$message=json_decode(openMailData($payload,'message'),true,8,JSON_THROW_ON_ERROR);
checkEditor($transport==='graph'&&$kind==='probe'&&$state==='queued'&&$recipient==='info@example.org'&&
 $message['subject']==='[TEST] Promemoria | Evento di prova'&&!isset($message['ticket'])&&
 str_contains($message['formatted'],'<strong>Modifica</strong>')&&!str_contains($message['formatted'],'Testo salvato')&&
 !isset($message['links']['Annulla l’iscrizione']),
 'Only the saved contact must receive the current sanitized draft, without a live ticket or cancellation link.');
$_POST['reminder_template']='standard';
checkEditor(reminderDraftBody()==='','Selecting the standard template must ignore retained custom text.');

$_POST=$draft+['title'=>'Bozza <da recuperare>','editor_tab'=>'iscrizioni','reminder_body'=>$submitted,
 'published'=>'1','remove_cover'=>'1','registration_label_1'=>'Di cosa ti occupi?','registration_kind_1_sponsor'=>'1',
 'contact_email'=>'info@example.org','kofi_enabled'=>'1','kofi_code'=>$kofiSnippet];
$_FILES=['social_image'=>['error'=>UPLOAD_ERR_OK]];
$db=new class extends PDO {
 public function __construct(){}
 public function prepare(string $query,array $options=[]): PDOStatement|false {
  throw new PDOException('Database unavailable');
 }
};
ob_start();
eventEditorRecovery(42);
$html=ob_get_clean();
checkEditor(http_response_code()===503,'A database recovery page must return 503.');
checkEditor(str_contains($html,h(url('admin-event',['e'=>42])))&&str_contains($html,'value="existing-token"'),
 'Retry must target the same event and keep the session CSRF token.');
checkEditor(str_contains($html,'value="Bozza &lt;da recuperare&gt;"')&&str_contains($html,'value="Di cosa ti occupi?"')&&
 str_contains($html,'name=editor_tab value="iscrizioni"'),'Recovery must render the submitted fields and tab.');
checkEditor(str_contains($html,'name="registration_kind_1_sponsor" value=1 checked')&&
 !str_contains($html,'name="registration_kind_1_participant" value=1 checked'),'Recovery must retain the chosen question categories.');
checkEditor(str_contains($html,'type="email" name="contact_email" value="info@example.org"'),
 'Recovery must retain the submitted contact address.');
checkEditor(str_contains($html,'name="kofi_enabled" value=1 checked')&&str_contains($html,h($kofiSnippet))&&
 !str_contains($html,$kofiSnippet),'Recovery must retain a submitted Ko-fi snippet only as escaped text.');
checkEditor(!str_contains($html,'data-email-endpoint'),'A recovered draft must not be able to send a test.');
checkEditor(str_contains($html,'name="published" value=1 checked')&&str_contains($html,'name="remove_cover" value=1 checked'),
 'Recovery must retain checked settings and explicit image removal.');
checkEditor(substr_count($html,'<strong>Modifica</strong>')===2&&!str_contains($html,'<script>alert(2)</script>')&&
 str_contains($html,'Seleziona di nuovo le immagini'),'Recovery must retain safe rich text and warn about interrupted uploads.');
$recoveryLink=static fn(string $href): string=>'<a href="'.h($href).'" target=_blank rel=noopener>Controlla lo stato dell’evento</a>';
checkEditor(str_contains($html,$recoveryLink(url('admin-event',['e'=>42]))),'Recovery must open the existing event in a separate tab.');
ob_start();
eventEditorRecovery(0);
$html=ob_get_clean();
checkEditor(str_contains($html,$recoveryLink(url('admin'))),'Recovery for a new event must open the event list, not a blank editor.');
echo "Event editor checks passed.\n";
