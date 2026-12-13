<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);

function checkMailTransport(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$root=sys_get_temp_dir().'/eventizer-mail-transport-'.bin2hex(random_bytes(8));
checkMailTransport(mkdir($root,0700),'Could not create test directory.');
try{
 checkMailTransport(mkdir($root.'/app',0700)&&mkdir($root.'/storage',0700)&&
  copy(__DIR__.'/../app/base.php',$root.'/app/base.php'),'Could not isolate test credentials.');
 require $root.'/app/base.php';
 require __DIR__.'/../app/install.php';
 require __DIR__.'/../app/mail-transport.php';
 $cfg=['secret'=>random_bytes(32)];
 generateMailCertificate();
 $settings=['tenant'=>'tenant','client'=>'client','mailbox'=>'portale@example.test'];
 $messages=[];
 $request=static function(string $url,string $data,array $headers)use(&$messages): array {
  if(str_ends_with($url,'/oauth2/v2.0/token'))
   return ['status'=>200,'body'=>'{"access_token":"test-token","expires_in":3600}'];
  checkMailTransport(str_ends_with($url,'/users/portale%40example.test/sendMail')&&
   in_array('Content-Type: application/json',$headers,true),'The send must use the existing Graph JSON endpoint.');
  $messages[]=json_decode($data,true,flags:JSON_THROW_ON_ERROR);
  return ['status'=>202,'body'=>''];
 };
 sendGraphMail($settings,'destinatario@example.test','Il tuo codice','Prova in italiano',$request);
 sendGraphMail($settings,'destinatario@example.test','Il tuo biglietto','<img src="cid:ticket">',$request,true,
  ['ticket'=>['name'=>'biglietto.png','type'=>'image/png','data'=>'ticket']]);
 foreach($messages as $payload)
  checkMailTransport($payload['message']['singleValueExtendedProperties']===
   [['id'=>'Integer 0x3FF1','value'=>'1040']],'Every send must specify the Italian message locale.');
 checkMailTransport(count($messages)===2&&$messages[0]['message']['body']['contentType']==='Text'&&
  $messages[1]['message']['body']['contentType']==='HTML'&&$messages[1]['message']['attachments'][0]['contentId']==='ticket'&&
  $messages[1]['saveToSentItems']===true,'The mail locale must preserve the format, inline image, and Sent Items behavior.');
}finally{
 if(is_file($root.'/storage/mail-certificate.php'))unlink($root.'/storage/mail-certificate.php');
 if(is_file($root.'/app/base.php'))unlink($root.'/app/base.php');
 if(is_dir($root.'/storage'))rmdir($root.'/storage');
 if(is_dir($root.'/app'))rmdir($root.'/app');
 rmdir($root);
}
echo "Mail transport checks passed.\n";
