<?php
declare(strict_types=1);
defined('AMV') || exit;

const OPERATOR_COOKIE='amv_operatore';

function operatorCookieHash(): ?string {
 $token=$_COOKIE[OPERATOR_COOKIE]??null;
 return is_string($token)&&preg_match('/\A[a-f0-9]{64}\z/',$token)?hash('sha256',$token):null;
}

function setOperatorCookie(string $token,int $expires): void {
 if(!setcookie(OPERATOR_COOKIE,$token,['expires'=>$expires,'path'=>portalBase().'/',
  'secure'=>true,'httponly'=>true,'samesite'=>'Lax']))
  throw new RuntimeException('Cannot write operator cookie.');
}

function revokeOperatorToken(): void {
 $cookie=operatorCookieHash();
 $session=$_SESSION['operator_scope'][2]??null;
 if($cookie!==null||$session!==null)
  query('DELETE FROM operator_tokens WHERE token_hash IN (?,?)',[$cookie,$session]);
 if(isset($_COOKIE[OPERATOR_COOKIE])){
  setOperatorCookie('',1);
  unset($_COOKIE[OPERATOR_COOKIE]);
 }
}

function startOperatorSession(array $user,string $area,int $eventId,array $pin=[],bool $adminMfaVerified=false): void {
 $token=bin2hex(random_bytes(32));
 $hash=hash('sha256',$token);
 $previous=operatorCookieHash();
 $expiry=atomic(function()use($user,$area,$eventId,$pin,$hash,$previous){
  query('DELETE FROM operator_tokens WHERE expires_at<=CURRENT_TIMESTAMP');
  if($previous!==null)query('DELETE FROM operator_tokens WHERE token_hash=?',[$previous]);
  return one("INSERT INTO operator_tokens(token_hash,user_id,account_version,event_id,area,pin_epoch,pin_version,expires_at)
   VALUES(?,?,?,?,?,?,?,clock_timestamp()+interval '24 hours') RETURNING floor(extract(epoch FROM expires_at)) AS expiry",
   [$hash,$user['id'],$user['version'],$eventId,$area,$pin['pin_epoch']??null,$pin['pin_version']??null])['expiry'];
 });
 clearParticipantSession();
 signIn($user,['operator_scope'=>[$area,$eventId,$hash],'admin_mfa_verified'=>$adminMfaVerified]+$pin);
 setOperatorCookie($token,(int)$expiry);
}

function validateOperatorSession(string $area,int $eventId,bool $isPost): void {
 if(!$eventId||!in_array($area,['desk','sponsor'],true))return;
 $scope=$_SESSION['operator_scope']??null;
 if($scope===null&&(isset($_SESSION['uid'])||$isPost))return;
 $hash=operatorCookieHash();
 if($hash===null||($scope!==null&&$scope!==[$area,$eventId,$hash]))return;
 $token=one('SELECT user_id,account_version,pin_epoch,pin_version FROM operator_tokens
  WHERE token_hash=? AND area=? AND event_id=? AND expires_at>clock_timestamp()',[$hash,$area,$eventId]);
 if(!$token)return;
 $uid=(int)$token['user_id'];$version=(int)$token['account_version'];
 $user=activeStaff($uid,$version);
 if(!$user)return;
 $pin=$token['pin_epoch']===null?[]:['pin_event'=>$eventId,'pin_epoch'=>(int)$token['pin_epoch'],
  'pin_version'=>(int)$token['pin_version']];
 if(!$pin&&flag($user['admin'])&&($scope===null||($_SESSION['admin_mfa_verified']??false)!==true))return;
 if($area==='desk'){
  $route=$GLOBALS['route']??'';
  if(!deskOperatorAllowed($user,$eventId,$pin,in_array($route,['desk-fast','desk-sync','desk-session'],true)))return;
 }elseif(!assignedStands($uid,$eventId))return;
 if($scope===null)signIn($user+['version'=>$version],['operator_scope'=>[$area,$eventId,$hash]]+$pin);
 $GLOBALS['operatorScopeValid']=true;
}

function deskOperatorAllowed(array $user,int $eventId,array $session,bool $allowRecovery=false): bool {
 $event=one('SELECT id,desk_open,archived,test_only,pin_epoch FROM events WHERE id=? AND NOT test_only',[$eventId]);
 if($allowRecovery&&$event&&deskRecoveryMode($event))
  return !isset($session['pin_event'])&&deskAssignmentAllows($user,$event,$session);
 return $event&&(flag($event['archived'])?!isset($session['pin_event']):flag($event['desk_open']))&&
  deskAssignmentAllows($user,$event,$session);
}

function deskLoginParams(int $eventId,string $route): array {
 return ['e'=>$eventId]+(in_array($route,['desk-fast','desk-scan','desk-totem'],true)?['torna'=>$route]:[]);
}

function deskLoginDestination(): string {
 $return=$_GET['torna']??'';
 return in_array($return,['desk-fast','desk-scan','desk-totem'],true)?$return:'desk';
}

function operatorExpiredNotice(): string {
 return ($_GET['scaduta']??null)==='1'?
  '<p class=alert role=alert>Sessione scaduta o accesso non disponibile. Accedi di nuovo per continuare.</p>':'';
}

function operatorSessionStatus(string $area,int $eventId,int $standId): never {
 $user=me();
 $valid=false;
 if($user&&$eventId){
  if($area==='desk'){
   $valid=deskOperatorAllowed($user,$eventId,$_SESSION,true);
  }elseif(standard()){
   $valid=$standId?(int)(sponsorAssignment((int)$user['id'],$standId)['event_id']??0)===$eventId:
    assignedStands((int)$user['id'],$eventId)!==[];
  }
 }
 if(!$valid)http_response_code(401);
 header('Content-Type: application/json; charset=UTF-8');
 echo json_encode($valid?['operator'=>(string)$user['id'],'csrf'=>csrfToken()]:['error'=>'session'],JSON_THROW_ON_ERROR);
 exit;
}

function operatorSessionAssets(array $user): string {
 global $area,$route;
 $eventId=id('e');
 if(!$eventId||!in_array($area,['desk','sponsor'],true)||in_array($route,['desk-login','desk-pin','desk-account'],true)||
  ($route==='sponsor-event'&&($_GET['scaduta']??null)==='1'))return '';
 $standId=$area==='sponsor'?id('s'):0;
 $login=$area==='desk'?url('desk-login',deskLoginParams($eventId,$route)+['scaduta'=>1]):
  url('sponsor-event',['e'=>$eventId,'torna-stand'=>$standId,'scaduta'=>1]);
 return '<div id=operator-session class="surface alert" role=status hidden data-operator="'.h($user['id']).
  '" data-status="'.h(url($area.'-session',['e'=>$eventId]+($standId?['s'=>$standId]:[]))).
  '"><span>Sessione scaduta o accesso cambiato. </span><a href="'.h($login).'">Accedi di nuovo</a></div>';
}
