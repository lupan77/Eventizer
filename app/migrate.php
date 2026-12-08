<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/migrations.php';

try{
 $cfg=is_file(STATE)?require STATE:null;
 if(!($cfg['complete']??false))throw new DomainException('Completa prima l’installazione del portale.');
 $db=db($cfg);
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $changed=migratePortalSchema();
 fwrite(STDOUT,'Schema '.($changed?'aggiornato':'già aggiornato').' (versione '.PORTAL_SCHEMA_VERSION.").\n");
}catch(DomainException $exception){
 fwrite(STDERR,'Migrazione non riuscita: '.$exception->getMessage()."\n");
 exit(1);
}catch(Throwable $exception){
 $code=$exception instanceof PDOException?' SQLSTATE '.$exception->getCode():'';
 fwrite(STDERR,'Migrazione non riuscita ('.$exception::class.$code.', '.basename($exception->getFile()).':'.$exception->getLine().").\n");
 exit(1);
}
