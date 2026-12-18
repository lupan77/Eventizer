<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/../app/base.php';
require __DIR__.'/../app/email-codes.php';
require __DIR__.'/../app/admin-mfa.php';

function checkAuth(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

function queuePortalMail(array $settings,string $kind,string $recipient,string $subject,string $body,int $expires): int {
 global $queuedMail;
 $queuedMail=compact('kind','recipient','subject','body','expires');
 return 1;
}

foreach(['Abcdefg1!','abcdefgh1!','Abcdefghi!','Abcdefgh12','Abcdefgh1/'] as $weak){
 $_POST['password']=$weak;
 try{
  makePassword('password');
  throw new RuntimeException('A weak password was accepted.');
 }catch(DomainException $error){
  checkAuth($error->getMessage()===PASSWORD_RULES,'The password policy was not reported.');
 }
}
foreach(str_split('.,-_!@#?$%&*+;:=') as $special){
 $_POST['password']='Abcdefgh1'.$special;
 checkAuth(password_verify($_POST['password'],makePassword('password')),'An allowed special character was rejected.');
}

$cfg=['secret'=>bin2hex(random_bytes(32))];
$reset=emailCodeChallenge('reset','participant@example.test');
checkAuth(preg_match('/\A[0-9]{6}\z/',$reset['code'])===1,'The code must have exactly six ASCII digits.');
checkAuth(abs($reset['expires']-time()-420)<=1,'The default email code lifetime must be seven minutes.');
$configured=emailCodeChallenge('access','participant@example.test',['code_minutes'=>9]);
checkAuth(abs($configured['expires']-time()-540)<=1,'New email codes must use the configured lifetime.');
$access=emailCodeChallenge('access','participant@example.test');
queueAccessEmailCode([],['code'=>'012345']+$access);
checkAuth($queuedMail===[
 'kind'=>'code','recipient'=>$access['email'],'subject'=>'Eventizer - Il tuo codice di accesso',
 'body'=><<<'TEXT'
Hai richiesto di accedere a Eventizer, il portale
per la gestione degli eventi delle community.

Il tuo codice di verifica è:

012345

Il codice è valido per 7 minuti e può essere
utilizzato una sola volta.

Inseriscilo nella pagina di accesso che hai
aperto nel browser.

Se non hai richiesto tu questo codice, puoi
ignorare questa comunicazione.

Non condividere il codice con altre persone.

Il team di Eventizer
TEXT,
 'expires'=>$access['expires'],
],'The access email must preserve the code, copy, and expiry sent to the queue.');
queueAccessEmailCode(['code_minutes'=>9],$configured);
checkAuth(str_contains($queuedMail['body'],"{$configured['code']}\n\nIl codice è valido per 9 minuti")&&
 $queuedMail['expires']===$configured['expires'],'The access email must report the lifetime of the issued code.');
foreach(['0','11','7.5',''] as $invalid){
 try{
  emailCodeMinutes(['code_minutes'=>$invalid]);
  throw new RuntimeException('An invalid code lifetime was accepted.');
 }catch(DomainException){}
}
checkAuth(!emailCodeAvailable(['expires'=>time()]+$reset),'A code at its expiry must be unavailable.');
checkAuth(!emailCodeAvailable(['attempts'=>5]+$reset),'A code must stop working after five attempts.');
checkAuth($reset['hash']===emailCodeHash($reset,$reset['code']),'The issued code does not match its hash.');
checkAuth($reset['hash']!==emailCodeHash(['purpose'=>'access']+$reset,$reset['code']),'A reset code must be bound to its purpose.');

$secret='12345678901234567890'; // RFC 6238 SHA-1 test key.
checkAuth(adminMfaBase32($secret)==='GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ','Provisioning must encode the exact secret.');
checkAuth(adminMfaTotp($secret,1)==='287082'&&adminMfaTotp($secret,intdiv(1111111109,30))==='081804',
 'TOTP must match the six-digit suffix of the RFC 6238 vectors, including leading zeroes.');
checkAuth(adminMfaCounter($secret,'287082',89)===1&&adminMfaCounter($secret,'287082',90)===null&&
 adminMfaCounter($secret,'287082',59,1)===null,'TOTP must only allow adjacent steps and reject replay.');
$encrypted=sealAdminMfaSecret(1,$secret);
checkAuth(openAdminMfaSecret(1,$encrypted)===$secret,'The encrypted secret must round-trip.');
try{
 openAdminMfaSecret(2,$encrypted);
 throw new LogicException('A different account opened the secret.');
}catch(RuntimeException){}

echo "Password policy, email codes and TOTP checks passed.\n";
