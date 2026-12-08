<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/../app/base.php';
require __DIR__.'/../app/campaign-content.php';
require __DIR__.'/../app/campaign-admin.php';
require __DIR__.'/../app/events.php';

function checkEditor(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$_POST=[
 'title'=>'Titolo modificato','slug'=>'modificato','locality'=>'Treviso',
 'start'=>'2030-03-02T12:00','end'=>'2030-03-02T11:00',
];
try{
 saveEventEditor(0);
 throw new RuntimeException('An event with an end before its start was accepted.');
}catch(EventEditorFieldError $error){
 checkEditor($error->field==='end','The date error must identify the end field.');
}

$submitted='<p><strong>Modifica</strong><img src=x onerror=alert(1)><script>alert(2)</script></p>';
$draft=['description'=>$submitted,'description_format'=>'html'];
$description=eventRichEditor(['description'=>'Salvata'],$draft,null);
$reminder=emailEditor('reminder_body','Promemoria',$submitted,preview:true);
foreach([$description,$reminder] as $editor){
 checkEditor(str_contains($editor,'<strong>Modifica</strong>'),'Draft formatting must be restored.');
 checkEditor(!str_contains($editor,'<script>')&&!str_contains($editor,'<img'),'Submitted HTML must be sanitized before rendering.');
 checkEditor(str_contains($editor,h($submitted)),'The textarea fallback must retain the escaped draft.');
}
echo "Event editor checks passed.\n";
