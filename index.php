<?php
declare(strict_types=1);
define('AMV',true);
require __DIR__.'/app/base.php';
require __DIR__.'/app/routes.php';
require __DIR__.'/app/navigation.php';
require __DIR__.'/app/seo.php';
require __DIR__.'/app/install.php';
require __DIR__.'/app/migrations.php';
require __DIR__.'/app/backup.php';
require __DIR__.'/app/backup-restore.php';
require __DIR__.'/app/admin-backup.php';
require __DIR__.'/app/access.php';
require __DIR__.'/app/admin-mfa.php';
require __DIR__.'/app/operator-session.php';
require __DIR__.'/app/manage.php';
require __DIR__.'/app/admin-roster.php';
require __DIR__.'/app/admin-reports.php';
require __DIR__.'/app/desk.php';
require __DIR__.'/app/desk-scan.php';
require __DIR__.'/app/desk-offline.php';
require __DIR__.'/app/event-operations.php';
require __DIR__.'/app/event-engagement.php';
require __DIR__.'/app/pwa.php';
require __DIR__.'/app/sponsor.php';
require __DIR__.'/app/public.php';
require __DIR__.'/app/events.php';
require __DIR__.'/app/event-registration.php';
require __DIR__.'/app/agenda.php';
require __DIR__.'/app/gamification.php';
require __DIR__.'/app/covers.php';
require __DIR__.'/app/brand-images.php';
require __DIR__.'/app/event-services.php';
require __DIR__.'/app/appearance.php';
require __DIR__.'/app/mail-transport.php';
require __DIR__.'/app/mail-queue.php';
require __DIR__.'/app/account-schema.php';
require __DIR__.'/app/mail-admin.php';
require __DIR__.'/app/campaign-content.php';
require __DIR__.'/app/campaign-queue.php';
require __DIR__.'/app/campaign-admin.php';
require __DIR__.'/app/participants.php';
require __DIR__.'/app/email-codes.php';
require __DIR__.'/app/password-reset.php';
require __DIR__.'/app/participant-activation.php';
require __DIR__.'/app/participant-profile.php';
require __DIR__.'/app/participant-booking.php';
require __DIR__.'/app/participant-oidc-config.php';
require __DIR__.'/app/participant-oidc-email.php';
require __DIR__.'/app/participant-oidc-client.php';
require __DIR__.'/app/participant-oidc-identity.php';
require_once __DIR__.'/app/staff-oidc-links.php';
require __DIR__.'/app/participant-oidc.php';

$https=!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off';
if(!$https && !(PHP_SAPI==='cli-server' && in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true))){
 http_response_code(403);exit('Apri il portale in HTTPS.');
}
ini_set('display_errors','0');
ini_set('session.use_strict_mode','1');
if((int)ini_get('session.gc_maxlifetime')<PARTICIPANT_SESSION_IDLE_SECONDS)
 ini_set('session.gc_maxlifetime',(string)PARTICIPANT_SESSION_IDLE_SECONDS);
[$route,$routeParams]=requestRoute();
if(in_array($route,['app-manifest','app-icon'],true))serveAppAsset($route);
$area=routeArea($route);
$cfg=is_file(STATE)?require STATE:null;
if(!($cfg['complete']??false))$area='setup';
$oneClick=$route==='participant-unsubscribe-one-click';
if(!$oneClick){
 session_name('amv_portale');
 session_set_cookie_params(['secure'=>$https,'httponly'=>true,'samesite'=>'Lax','path'=>portalBase().'/']);
 session_start();
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$formAction="'self'";
if(in_array($route,['participant-login','participant-register','participant-profile','participant-oidc-staff-link','participant-oidc-reconcile'],true)){
 // Chrome also checks the external redirect after the local OIDC form POST.
 $formAction.=" https://login.microsoftonline.com https://login.live.com https://accounts.google.com https://www.linkedin.com";
}
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action {$formAction}; img-src 'self' data:; object-src 'none'");
$isPost=$_SERVER['REQUEST_METHOD']==='POST';
try{
 if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true))error(405,'Metodo non supportato.');
 if($oneClick){
  header('X-Robots-Tag: noindex, nofollow');
  if(!($cfg['complete']??false)){http_response_code(503);exit;}
 }
 if($isPost&&$route==='setup'&&!$cfg&&!$_POST&&!$_FILES&&setupPostTooLarge())
  error(413,'Il caricamento supera il limite PHP post_max_size. Correggi il limite sul server, poi torna all’installazione e seleziona di nuovo l’archivio.');
 $csrf=$_SESSION[csrfSessionKey()]??null;
 if($isPost && !$oneClick && (!is_string($_POST['csrf']??null) || !is_string($csrf) || !hash_equals($csrf,$_POST['csrf']))){
  if($area==='public'&&$route==='participant-logout')amvRedirect('participant-logout');
  http_response_code(400);
  header('Content-Type: text/plain; charset=UTF-8');
  exit('Modulo scaduto. Ricarica la pagina.');
 }
 if(!($cfg['complete']??false))initialize();
 if($route==='setup')amvRedirect('admin-login');
 $db=db($cfg);$db->exec('SET search_path TO amv_web, pg_catalog');
 if(portalSchemaVersion()!==PORTAL_SCHEMA_VERSION)error(503,'Aggiornamento del portale in corso. Riprova più tardi.');
 $portalSchemaReady=true;
 if($oneClick)campaignOneClickResponse($isPost);
 if(!$isPost&&!str_starts_with($route,'participant-oidc')&&
  !in_array($route,['logout','participant-logout','participant-login','participant-register'],true))
  participantOidcResumeStaffSession();
 bindRoute($routeParams);
 if(str_starts_with($route,'stand')&&!id('e')&&id('s'))
  $_GET['e']=(string)(one('SELECT event_id FROM sponsors WHERE id=?',[id('s')])['event_id']??0);
 $operatorEvent=$route==='sponsor-index'?(int)($_SESSION['operator_scope'][1]??0):id('e');
 validateOperatorSession($area,$operatorEvent,$isPost);
 if(!isPublicProduction()||!in_array($route,['home','catalog','event','cover','social-image','home-social-image','site-logo','robots','sitemap'],true))
  header('X-Robots-Tag: noindex, nofollow');
 if($route==='logout' && $isPost){
  $where=$_GET['area']??'';
  $returnToAdmin=$where==='admin'&&standard()&&flag(me()['admin']??false);
  revokeOperatorToken();
  participantOidcClearAttempts();
  clearStaffSession();
  clearParticipantSession();
  session_regenerate_id(true);
  if($where==='desk'&&id('e'))amvRedirect('desk',['e'=>id('e')]);
  if($where==='sponsor'&&id('e'))amvRedirect('sponsor-event',['e'=>id('e')]);
  amvRedirect($returnToAdmin?'admin-login':'login');
 }
 if(!$isPost&&in_array($route,['desk-session','sponsor-session'],true))
  operatorSessionStatus($area,id('e'),id('s'));
 if($route==='admin-login'||$route==='login'||$route==='desk-account'){
  staffLogin($route,$isPost,$route==='desk-account'?id('e'):0);
  exit;
 }
 if($route==='admin-mfa'){adminMfaPage($isPost);exit;}
 if($route==='areas'){staffAreas($isPost);exit;}
 if($area==='admin'){management($route,$isPost);exit;}
 if($area==='desk'){
  if($route==='desk'&&!$isPost&&!me()){
   if(isset($_SESSION['operator_scope'])||operatorCookieHash()!==null)$_GET['scaduta']='1';
   $route='desk-login';
  }
  if($route==='desk-pin')$route='desk-login';
  reception($route,$isPost);exit;
 }
 if($route==='sponsor-index'||$route==='sponsor-event'){sponsorArea($route,$isPost);exit;}
 if(str_starts_with($route,'stand')){stand($route,$isPost);exit;}
 if(str_starts_with($route,'participant-')){participantPortal($route,$isPost);exit;}
 if(!$isPost&&$route==='event-referral')eventReferral(id('e'),$routeParams['ref']??null);
 if(!$isPost){catalog($route);exit;}
 error(405,'Operazione non disponibile.');
}catch(DomainException $ex){error(400,$ex->getMessage());}
catch(PDOException $ex){
 error_log('AMV SQLSTATE '.$ex->getCode());
 // CSRF has already been checked; this view echoes only the submitted draft, not stored event data.
 if($isPost&&$area==='admin'&&$route==='admin-event'&&isset($_SESSION['uid'],$_SESSION['version'])&&standard()){
  eventEditorRecovery(id('e'));
  exit;
 }
 error($ex->getCode()==='23505'?409:503,$ex->getCode()==='23505'?'Questo valore è già utilizzato.':'Operazione non confermata. Riapri la pagina e verifica lo stato.');
}catch(Throwable $ex){error_log('AMV '.$ex::class.' '.$ex->getFile().':'.$ex->getLine());error(500,'Operazione non confermata.');}
