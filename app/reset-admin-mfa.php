<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/migrations.php';
require __DIR__.'/access.php';
require __DIR__.'/admin-mfa.php';

try{
 if($argc!==2)throw new DomainException('Uso: php app/reset-admin-mfa.php EMAIL');
 $_POST=['email'=>$argv[1]];
 $address=email();
 $cfg=is_file(STATE)?require STATE:null;
 if(!($cfg['complete']??false))throw new DomainException('Completa prima l’installazione del portale.');
 $db=db($cfg);
 $db->exec('SET search_path TO amv_web, pg_catalog');
 requirePortalSchema();
 $code=resetAdminMfa($address);
 fwrite(STDOUT,"Fattore e sessioni revocati. Codice di riattivazione valido 15 minuti:\n".$code."\n");
}catch(DomainException $exception){
 fwrite(STDERR,$exception->getMessage()."\n");
 exit(1);
}catch(Throwable $exception){
 fwrite(STDERR,"AMV: reset della verifica non riuscito (".$exception::class.").\n");
 exit(1);
}
