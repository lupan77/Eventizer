<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/migrations.php';
require __DIR__.'/backup.php';

try{
 $cfg=is_file(STATE)?require STATE:null;
 if(!($cfg['complete']??false))throw new DomainException('Completa prima l’installazione del portale.');
 umask(0077);
 $db=db($cfg);
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $db->exec('SELECT pg_advisory_lock_shared(68170437)');
 requirePortalSchema();
 if(runBackupWorker($cfg))fwrite(STDOUT,"Backup completo pronto.\n");
}catch(Throwable $exception){
 $detail=$exception instanceof DomainException?$exception->getMessage():$exception::class.' alla riga '.$exception->getLine();
 fwrite(STDERR,"Backup Eventizer: ".$detail."\n");
 exit(1);
}
