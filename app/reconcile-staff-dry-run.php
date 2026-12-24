<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/migrations.php';
require __DIR__.'/staff-oidc-links.php';

try{
 $cfg=is_file(STATE)?require STATE:null;
 if(!($cfg['complete']??false))throw new DomainException('Completa prima l’installazione del portale.');
 $db=db($cfg);
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $report=atomic(function()use($db){
  $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
  requirePortalSchema();
  return staffOidcReconciliationDryRun();
 });
 $counts=array_map('count',$report);
 fwrite(STDOUT,json_encode(['schema_version'=>PORTAL_SCHEMA_VERSION,'counts'=>$counts,'accounts'=>$report],
  JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n");
}catch(Throwable $exception){
 $code=$exception instanceof PDOException?' SQLSTATE '.$exception->getCode():'';
 fwrite(STDERR,'Analisi non riuscita ('.$exception::class.$code.").\n");
 exit(1);
}
