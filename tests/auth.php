<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/../app/base.php';
require __DIR__.'/../app/email-codes.php';

function checkAuth(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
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

echo "Password policy and email code checks passed.\n";
