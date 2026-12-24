<?php
if(PHP_SAPI!=='cli')exit;
// Isolated routing test. Provider exchange and database are simulated.
define('AMV',true);
require dirname(__DIR__).'/app/participant-oidc-email.php';
require dirname(__DIR__).'/app/participant-oidc.php';
function atomic($f){return $f();}
function one($q,$args){
 global $case,$provider;
 if(str_contains($q,'DELETE FROM'))return ['state_hash'=>$args[0],'browser_binding'=>'test','provider'=>$provider,'expires_at'=>'+5 minutes','action'=>'login','source_route'=>'participant-login','return_context'=>['event_id'=>7]];
 if(str_contains($q,'FROM users'))return $case==='operator'?[1]:null;
 if(str_contains($q,'portal_external_identities'))return $case==='second'?[1]:null;
 throw new LogicException($q);
}
function participantOidcFeatureEnabled(){return true;}
function participantOidcProviderReady(){return true;}
function participantOidcProviderConfiguration(){return ['test'];}
function participantOidcClient(){return new class{
 function exchangeAuthorizationCode(){return (object)['iss'=>'test','sub'=>'id','email'=>'a@example.org'];}
 function registrationNameClaims(){return ['first_name'=>'','last_name'=>''];}
};}
function participantOidcSignIn(){return $GLOBALS['case']==='linked'?['id'=>1]:null;}
function participantOidcStaffAccount(){return null;}
function completeParticipantSignIn(){throw new RuntimeException('signed');}
function participantOidcIdentityAccount(){return null;}
function portalAccount(){return $GLOBALS['case']==='new'?null:['id'=>1,'test_only'=>false];}
function flag($v){return (bool)$v;}
function flash($s){}
function participantOidcRegistrationEnabled(){return true;}
function amvRedirect($r,$params=[]){
 if($r==='participant-oidc-merge'&&!isset($_SESSION['participant_oidc_merge_proposals'][$params['ref']]))throw new LogicException();
 throw new RuntimeException($r);
}
$_GET=['state'=>str_repeat('a',48),'code'=>'test'];
$fail=0;
foreach(['google','microsoft'] as $provider)
foreach(['existing'=>'participant-oidc-merge','second'=>'participant-login','new'=>'participant-oidc-register','linked'=>'signed','operator'=>'participant-login'] as $case=>$expected){
 $_SESSION=['participant_oidc_binding'=>'test'];
 try{participantOidcCallback($provider,false);}catch(RuntimeException $e){
 if($expected!==$e->getMessage()){echo "$provider $case: ".$e->getMessage()."\n";$fail++;}
 }}
echo "$fail failures / 10\n";exit($fail);
