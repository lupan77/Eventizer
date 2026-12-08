<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/campaign-schema.php';
require __DIR__.'/account-schema.php';

try{
 if($argc!==2)throw new DomainException('Uso: php app/reset-admin-password.php EMAIL (nuova password da standard input).');
 $password=fgets(STDIN,76);
 if($password===false)throw new DomainException('Fornisci la nuova password su standard input.');
 $_POST=['email'=>$argv[1],'password'=>rtrim($password,"\r\n")];
 $address=email();
 $hash=makePassword('password');
 $cfg=is_file(STATE)?require STATE:null;
 if(!($cfg['complete']??false))throw new DomainException('Completa prima l’installazione del portale.');
 $db=db($cfg);
 $db->exec('SET search_path TO amv_web, pg_catalog');
 ensureAccountSchema();
 atomic(function()use($address,$hash){
  query('SELECT pg_advisory_xact_lock(68170425)');
  $matches=rows('SELECT id FROM users WHERE identity_email=? AND active AND admin AND NOT test_only LIMIT 2 FOR UPDATE',[$address]);
  if(count($matches)!==1)throw new DomainException('L’indirizzo deve identificare un solo amministratore attivo.');
  query('UPDATE users SET password_hash=?,version=version+1 WHERE id=?',[$hash,$matches[0]['id']]);
  audit('password amministratore reimpostata da CLI');
 });
 fwrite(STDOUT,"Password dell’amministratore aggiornata. Le sessioni precedenti non sono più valide.\n");
}catch(DomainException $exception){
 fwrite(STDERR,$exception->getMessage()."\n");
 exit(1);
}catch(Throwable $exception){
 fwrite(STDERR,"AMV: reset di emergenza non riuscito (".$exception::class.").\n");
 exit(1);
}
