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

function checkEditor(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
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
checkEditor(str_contains(eventContactButton('info+evento?@example.org'),'href="mailto:info%2Bevento%3F@example.org">Contattaci</a>'),
 'The contact button must encode reserved characters in the recipient.');

$submitted='<p><strong>Modifica</strong><img src=x onerror=alert(1)><script>alert(2)</script></p>';
$draft=['description'=>$submitted,'description_format'=>'html'];
$description=eventRichEditor(['description'=>'Salvata'],$draft,null);
$reminder=emailEditor('reminder_body','Promemoria',$submitted,preview:true);
foreach([$description,$reminder] as $editor){
 checkEditor(str_contains($editor,'<strong>Modifica</strong>'),'Draft formatting must be restored.');
 checkEditor(!str_contains($editor,'<script>')&&!str_contains($editor,'<img'),'Submitted HTML must be sanitized before rendering.');
 checkEditor(str_contains($editor,h($submitted)),'The textarea fallback must retain the escaped draft.');
}

$area='admin';
$_SESSION=['csrf'=>'existing-token','uid'=>7,'version'=>1];
$_POST=$draft+['title'=>'Bozza <da recuperare>','editor_tab'=>'iscrizioni','reminder_body'=>$submitted,
 'published'=>'1','remove_cover'=>'1','registration_label_1'=>'Di cosa ti occupi?','contact_email'=>'info@example.org'];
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
checkEditor(str_contains($html,'type="email" name="contact_email" value="info@example.org"'),
 'Recovery must retain the submitted contact address.');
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
