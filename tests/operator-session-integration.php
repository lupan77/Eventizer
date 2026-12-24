<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/../app/base.php';
require __DIR__.'/../app/migrations.php';
require __DIR__.'/../app/mail-transport.php';
require __DIR__.'/../app/email-codes.php';
require __DIR__.'/../app/access.php';
require __DIR__.'/../app/admin-mfa.php';
require __DIR__.'/../app/gamification.php';

function expectOperator(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

function operatorQueuedCode(string $address): string {
 $mail=one("SELECT payload FROM mail_outbox WHERE recipient=? AND kind='code' ORDER BY id DESC LIMIT 1",[$address]);
 expectOperator(isset($mail['payload']),'Expected an email code in the test outbox.');
 $body=json_decode(openMailData($mail['payload'],'message'),true,flags:JSON_THROW_ON_ERROR)['body'];
 expectOperator(preg_match('/\b([0-9]{6})\b/',$body,$match)===1,'Expected six digits in the email.');
 return $match[1];
}

$config=getenv('EVENTIZER_TEST_OPERATOR_CONFIG');
expectOperator(is_string($config),'Set EVENTIZER_TEST_OPERATOR_CONFIG to JSON connection settings for an empty PostgreSQL database.');
if(($argv[1]??null)==='--mailbox-email'){
 $cfg=require STATE;
 expectOperator(($cfg['operator_test_fixture']??false)===true,'The mailbox is only available in the test fixture.');
 $db=db(json_decode($config,true,flags:JSON_THROW_ON_ERROR));
 $db->exec('SET search_path TO amv_web, pg_catalog');
 echo operatorQueuedCode($argv[2]);
 exit;
}
expectOperator(!file_exists(STATE)&&!file_exists(PARTICIPANT_MAIL),'Run from a disposable checkout without local configuration.');
$cfg=json_decode($config,true,flags:JSON_THROW_ON_ERROR);
$cfg['complete']=true;$cfg['secret']=bin2hex(random_bytes(32));$cfg['operator_test_fixture']=true;
$db=db($cfg);
expectOperator(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'Use an empty PostgreSQL database.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$password='TestPassword1!';
$hash=password_hash($password,PASSWORD_DEFAULT);
query("INSERT INTO users(name,email,password_hash,admin) VALUES
 ('Desk','desk@example.test',?,false),('Other Desk','other@example.test',?,false),
 ('Sponsor','sponsor@example.test',?,false),('Admin','admin@example.test',?,true)",[$hash,$hash,$hash,$hash]);
query("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('desk@example.test','Desk','Operator',true)");
$versionBeforeMfa=(int)one('SELECT version FROM users WHERE id=4')['version'];
query("INSERT INTO events(title,slug,venue,description,start_at,end_at,desk_open,sponsors_open,published) VALUES
 ('Event','event','Venue','',now(),now()+interval '1 day',true,true,true),
 ('Other','other-event','Venue','',now(),now()+interval '1 day',true,true,true)");
query('INSERT INTO desks(user_id,event_id,pin_hash) VALUES(1,1,NULL),(2,1,NULL),(1,2,NULL),(4,1,?)',
 [hash_hmac('sha256','1:1234',$cfg['secret'])]);
query("INSERT INTO sponsors(event_id,name) VALUES(1,'Stand one'),(1,'Stand two'),(2,'Other stand')");
query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(3,1),(3,2),(3,3)');
$badge=str_repeat('a',32);
query("INSERT INTO people(event_id,first_name,last_name,email,badge,registered) VALUES(1,'Test','Participant','person@example.test',?,true)",[$badge]);
query("INSERT INTO portal_accounts(email,password_hash) VALUES('legacy-password@example.test',?)",[$hash]);
query('DROP TABLE operator_tokens,admin_mfa');
query('UPDATE portal_schema_version SET version=8');
expectOperator(migratePortalSchema()&&!migratePortalSchema(),'The migration from v8 must be repeatable.');
expectOperator((int)one('SELECT count(*) AS n FROM users')['n']===4&&
 (int)one('SELECT version FROM users WHERE id=4')['version']===$versionBeforeMfa+1&&
 flag(one('SELECT registered FROM people WHERE badge=?',[$badge])['registered'])&&
 one("SELECT password_hash,password_version FROM portal_accounts WHERE email='legacy-password@example.test'")===
 ['password_hash'=>null,'password_version'=>1],
 'Migration must remove legacy participant passwords and revoke their sessions without removing profiles or registrations.');
pauseMailDispatch(3600);

$sessionDir=sys_get_temp_dir().'/eventizer-operator-'.bin2hex(random_bytes(8));
expectOperator(mkdir($sessionDir,0700),'Cannot create session directory.');
$server=null;
$oidcServer=null;
$oidcWebRoot=$sessionDir.'/oidc-web';
try{
 $socket=stream_socket_server('tcp://127.0.0.1:0');
 expectOperator(is_resource($socket),'Cannot reserve a local port.');
 $address=stream_socket_get_name($socket,false);
 fclose($socket);
 expectOperator(file_put_contents(STATE,'<?php return '.var_export($cfg,true).';',LOCK_EX)!==false,'Cannot write test config.');
 expectOperator(file_put_contents(PARTICIPANT_MAIL,"<?php return ['mode'=>'graph'];",LOCK_EX)!==false,'Cannot write test mail mode.');
 chmod(STATE,0600);
 $oidcConfig=$sessionDir.'/oidc.php';
 $oidcFixture=['public_base_url'=>'https://eventizer.example.test',
  'providers'=>['microsoft'=>['client_id'=>'fixture-client','client_secret'=>'fixture-secret'],
   'google'=>['client_id'=>'fixture-client','client_secret'=>'fixture-secret'],
   'linkedin'=>['client_id'=>'fixture-client','client_secret'=>'fixture-secret','pkce_s256_enabled'=>true]]];
 expectOperator(file_put_contents($oidcConfig,'<?php return '.var_export($oidcFixture,true).';',LOCK_EX)!==false&&
  chmod($oidcConfig,0600),'Cannot write protected OIDC test configuration.');
 $args=[PHP_BINARY];
 if($ini=php_ini_loaded_file())$args=[...$args,'-c',$ini];
 $server=proc_open([...$args,'-d','opcache.enable=0','-d','session.save_path='.$sessionDir,'-d','session.gc_maxlifetime=1440',
  '-d','session.gc_probability=1','-d','session.gc_divisor=1','-S',$address,'-t',dirname(__DIR__)],
  [0=>['file','/dev/null','r'],1=>['file',$sessionDir.'/server.log','a'],2=>['file',$sessionDir.'/server.log','a']],
  $pipes,null,array_merge(getenv(),['EVENTIZER_OIDC_CONFIG_FILE'=>$oidcConfig,'EVENTIZER_OIDC_DISABLE'=>'0']));
 expectOperator(is_resource($server),'Cannot start HTTP test server.');
 $ready=false;
 for($i=0;$i<100;$i++){
  if($connection=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1)){fclose($connection);$ready=true;break;}
  usleep(20000);
 }
 expectOperator($ready,'HTTP test server did not start.');
 $cookies=[];
 $request=static function(string $path,?array $post=null,?string $serverAddress=null)use($address,&$cookies): array {
  $headers=['Cookie: '.implode('; ',array_map(fn($name,$value)=>"$name=$value",array_keys($cookies),$cookies))];
  if($post!==null)$headers[]='Content-Type: application/x-www-form-urlencoded';
  $stream=fopen('http://'.($serverAddress??$address).$path,'rb',false,stream_context_create(['http'=>[
   'method'=>$post===null?'GET':'POST','header'=>$headers,'content'=>$post===null?'':http_build_query($post),
   'ignore_errors'=>true,'follow_location'=>0,'timeout'=>5,
  ]]));
  expectOperator(is_resource($stream),'Cannot request '.$path);
  $fields=stream_get_meta_data($stream)['wrapper_data'];
  $body=stream_get_contents($stream);
  fclose($stream);
  foreach($fields as $field){
   if(preg_match('/^Set-Cookie: ([^=]+)=([^;]*);/i',$field,$match)){
    if($match[2]==='deleted')unset($cookies[$match[1]]);
    else $cookies[$match[1]]=$match[2];
   }
  }
  return [(int)explode(' ',$fields[0])[1],$body,$fields];
 };
 foreach(['/accedi','/accedi/registrati','/accedi/profilo','/','/amministrazione/accedi','/desk/event/accedi'] as $path){
  $response=$request($path);
  $policies=array_values(array_filter($response[2],
   static fn(string $header): bool=>str_starts_with($header,'Content-Security-Policy:')));
  $formAction=in_array($path,['/accedi','/accedi/registrati','/accedi/profilo'],true)?
   "'self' https://login.microsoftonline.com https://login.live.com https://accounts.google.com https://www.linkedin.com":"'self'";
  expectOperator($policies===["Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action ".$formAction."; img-src 'self' data:; object-src 'none'"],
   'Only participant login, registration and profile may allow Microsoft form redirects; other CSP directives must remain unchanged.');
 }
 $csrf=static function(array $response): string {
  expectOperator($response[0]===200&&preg_match('/name=csrf value="([a-f0-9]{48})"/',$response[1],$match)===1,'Expected HTML form with CSRF.');
  return $match[1];
 };
 $removeSession=static function()use(&$cookies,$sessionDir): void {
  $file=$sessionDir.'/sess_'.$cookies['amv_portale'];
  expectOperator(unlink($file),'Cannot remove PHP session file.');
 };
 $redirectsTo=static fn(array $response,string $path): bool=>$response[0]===303&&in_array('Location: '.$path,$response[2],true);
 $enterEmail=static fn(string $path,string $email): array=>$request($path,['csrf'=>$csrf($request($path)),'email'=>$email]);
 $verify='/accedi/codice';
 $codeLogin=static function(string $path,string $email)use($enterEmail,$request,$csrf,$redirectsTo,$verify): array {
  expectOperator($redirectsTo($enterEmail($path,$email),$verify),'The sign-in form must request an email code.');
  return $request($verify,['csrf'=>$csrf($request($verify)),'code'=>operatorQueuedCode($email)]);
 };
 $deskLogin=static fn(string $name): array=>$codeLogin('/desk/event/accedi?torna=desk-fast',$name.'@example.test');
 $deskStatus=fn()=>$request('/desk/event/sessione');
 $statusToken=static function(array $response): array {
  expectOperator($response[0]===200,'Session status did not restore access.');
  return json_decode($response[1],true,flags:JSON_THROW_ON_ERROR);
 };
 $tokenHash=static function()use(&$cookies): string {return hash('sha256',$cookies['amv_operatore']);};
 $login=$deskLogin('desk');
 $headers=implode("\n",$login[2]);
 expectOperator($login[0]===303&&str_contains($headers,'Location: /desk/event/scansione-rapida')&&
  preg_match('/Set-Cookie: amv_operatore=[a-f0-9]{64};[^\n]*Max-Age=86[0-9]{3}; path=\/; secure; HttpOnly; SameSite=Lax/i',$headers)===1,
  'Desk login must return to the scanner and set a secure persistent cookie.');
 expectOperator(one("SELECT 1 FROM portal_accounts WHERE identity_email='desk@example.test' AND NOT email_unverified AND verified_at IS NOT NULL")!==null,
  'A successful Desk email-code login must verify the existing operator profile.');
 $token=$tokenHash();
 expectOperator(one("SELECT 1 FROM operator_tokens WHERE token_hash=? AND area='desk' AND event_id=1
  AND expires_at BETWEEN clock_timestamp()+interval '86395 seconds' AND clock_timestamp()+interval '24 hours'",[$token])!==null,
  'Only the hash of the issued cookie must identify the token, which should last 24 hours.');
 $oldCsrf=$csrf($request('/desk/event/scansione-rapida'));
 $oldSession=$cookies['amv_portale'];
 query("UPDATE operator_tokens SET expires_at=expires_at-interval '12 hours' WHERE token_hash=?",[$token]);
 $expiry=one('SELECT expires_at FROM operator_tokens WHERE token_hash=?',[$token])['expires_at'];
 $removeSession();
 $scan=['key'=>str_repeat('b',32),'hash'=>hash('sha256',$badge),'person'=>'1'];
 $sync=['csrf'=>$oldCsrf,'station'=>str_repeat('c',32),'pending'=>1,'scans'=>json_encode([$scan],JSON_THROW_ON_ERROR)];
 expectOperator($request('/desk/event/sincronizza',$sync)[0]===400,'A stale CSRF must not be accepted for a write.');
 $restored=$statusToken($deskStatus());
 expectOperator($restored['csrf']!==$oldCsrf&&$oldSession!==$cookies['amv_portale']&&$restored['operator']==='1'&&
  one('SELECT expires_at FROM operator_tokens WHERE token_hash=?',[$token])['expires_at']===$expiry,
  'After twelve hours, restore with a new session ID and CSRF without renewing expiry.');
 expectOperator($request('/amministrazione')[0]===303&&$request('/desk/other-event/sessione')[0]===401&&
  $request('/sponsor/event/sessione')[0]===401,'A restored operator must remain scoped to its operational event and area.');
 $sync['csrf']=$restored['csrf'];
 $futureScan=array_replace($scan,['key'=>str_repeat('0',32),'at'=>(int)floor(microtime(true)*1000)+60000]);
 [$status,$body]=$request('/desk/event/sincronizza',array_replace($sync,['scans'=>json_encode([$futureScan],JSON_THROW_ON_ERROR)]));
 expectOperator($status===200&&json_decode($body,true,flags:JSON_THROW_ON_ERROR)['outcomes']===[
  ['key'=>$futureScan['key'],'outcome'=>'invalid_time']]&&one('SELECT checked_in FROM people WHERE id=1')['checked_in']===null,
  'A scan too far ahead of the server must not mark the participant present.');
 $scan['at']=(int)floor(microtime(true)*1000)+3000;
 $sync['scans']=json_encode([$scan],JSON_THROW_ON_ERROR);
 foreach([1,2] as $attempt){
  [$status,$body]=$request('/desk/event/sincronizza',$sync);
  expectOperator($status===200&&json_decode($body,true,flags:JSON_THROW_ON_ERROR)['outcomes']===[['key'=>$scan['key'],'outcome'=>'recorded']],
   'A scan three seconds ahead must succeed and replay the same receipt.');
 }
 expectOperator((int)one("SELECT count(*) AS n FROM audit WHERE action='desk-checkin'")['n']===1&&
  (int)one('SELECT count(*) AS n FROM desk_scan_receipts')['n']===2&&
  one('SELECT (extract(epoch FROM checked_in)*1000)::bigint AS at FROM people WHERE id=1')['at']===$scan['at'],
  'The offline scan must be registered exactly once at the device time.');

 query("UPDATE operator_tokens SET expires_at=clock_timestamp()-interval '1 second' WHERE token_hash=?",[$token]);
 expectOperator($deskStatus()[0]===401,'At 24 hours the restored PHP session must stop authorizing access.');
 $removeSession();
 expectOperator($deskStatus()[0]===401,'At 24 hours a missing PHP session cannot be restored.');
 expectOperator($deskLogin('desk')[0]===303&&!one('SELECT 1 FROM operator_tokens WHERE token_hash=?',[$token]),
  'A new login must remove expired tokens.');
 $token=$tokenHash();$raw=$cookies['amv_operatore'];
 expectOperator($request('/area-operativa/esci?area=desk&e=1',['csrf'=>$statusToken($deskStatus())['csrf']])[0]===303&&
  !isset($cookies['amv_operatore'])&&!one('SELECT 1 FROM operator_tokens WHERE token_hash=?',[$token]),'Logout must revoke and clear the token.');
 $cookies['amv_operatore']=$raw;
 expectOperator($deskStatus()[0]===401,'Replaying a logged-out cookie must not restore access.');

 expectOperator($deskLogin('other')[0]===303,'Assigned Desk operator must be able to log in.');
 query('DELETE FROM desks WHERE user_id=2 AND event_id=1');
 $removeSession();
 expectOperator($deskStatus()[0]===401,'Desk assignment revocation must prevent restoration.');
 query('INSERT INTO desks(user_id,event_id) VALUES(2,1)');
 expectOperator($deskLogin('other')[0]===303,'Reassigned Desk operator must be able to log in.');
 query('UPDATE users SET active=false WHERE id=2');
 $removeSession();
 expectOperator($deskStatus()[0]===401,'Inactive accounts must not restore.');
 query('UPDATE users SET active=true,version=version+1 WHERE id=2');
 expectOperator($deskStatus()[0]===401,'An account version change must invalidate the token.');

 $pinPath='/desk/event/pin?torna=desk-fast';
 $pinLogin=fn()=>$request($pinPath,['csrf'=>$csrf($request($pinPath)),'pin'=>'1234']);
 expectOperator($pinLogin()[0]===303,'PIN login must issue the persistent access.');
 $removeSession();
 expectOperator($deskStatus()[0]===200,'A valid PIN scope must restore.');
 query('UPDATE desks SET version=version+1,pin_hash=? WHERE event_id=1 AND user_id=4',
  [hash_hmac('sha256','1:5678',$cfg['secret'])]);
 $removeSession();
 expectOperator($deskStatus()[0]===401,'Replacing the PIN must invalidate its token, even for an administrator.');
 expectOperator($request($pinPath,['csrf'=>$csrf($request($pinPath)),'pin'=>'5678'])[0]===303,
  'The replacement PIN should still work.');
 query('UPDATE events SET pin_epoch=pin_epoch+1 WHERE id=1');
 $removeSession();
 expectOperator($deskStatus()[0]===401,'A Desk enablement version change must invalidate the PIN token.');
 expectOperator($deskLogin('desk')[0]===303,'Desk email login must still work after the PIN version changes.');
 query('UPDATE events SET desk_open=false,pin_epoch=pin_epoch+1 WHERE id=1');
 $closedCsrf=$statusToken($deskStatus())['csrf'];
 $closedSync=array_replace($sync,['csrf'=>$closedCsrf,'roster'=>'1']);
 [$status,$body]=$request('/desk/event/sincronizza',$closedSync);
 expectOperator($status===200&&json_decode($body,true,flags:JSON_THROW_ON_ERROR)===
  ['outcomes'=>[['key'=>$scan['key'],'outcome'=>'recorded']],'recovery'=>true]&&
  $request('/desk/event/sincronizza',array_replace($closedSync,['station'=>str_repeat('d',32)]))[0]===403,
  'A closed Desk must replay receipts only for the original station and must not return a roster.');
 $scanAt=(int)floor(microtime(true)*1000);
 query('INSERT INTO gamification_settings(event_id,enabled) VALUES(1,true)');
 query('UPDATE events SET archived=true,desk_open=false,archived_at=clock_timestamp() WHERE id=1');
 $removeSession();
 $archiveDesk=$request('/desk/event');
 $recoveryPage=$request('/desk/event/scansione-rapida');
 expectOperator($archiveDesk[0]===200&&str_contains($archiveDesk[1],'Sola lettura')&&
  $recoveryPage[0]===200&&str_contains($recoveryPage[1],'data-recovery="1"')&&
  !str_contains($recoveryPage[1],'/assets/scanner.js'),'An archived Desk must expose only the offline queue on the recovery page.');
 expectOperator($deskLogin('other')[0]===303,'An assigned operator can sign in for recovery after archive.');
 $otherRecovery=array_replace($closedSync,['csrf'=>$statusToken($deskStatus())['csrf']]);
 expectOperator($request('/desk/event/sincronizza',$otherRecovery)[0]===403,
  'Another operator cannot submit scans under the original station.');
 expectOperator($deskLogin('desk')[0]===303,'The original operator can sign in again after archive.');
 $offlineBadge=str_repeat('8',32);
 $offlinePerson=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
  VALUES(1,'Offline','Recovery','offline-recovery@example.test',?,true) RETURNING id",[$offlineBadge])['id'];
 $offlineScan=['key'=>str_repeat('e',32),'hash'=>hash('sha256',$offlineBadge),'person'=>(string)$offlinePerson,'at'=>$scanAt];
 $archivedSync=array_replace($closedSync,['csrf'=>$statusToken($deskStatus())['csrf'],
  'scans'=>json_encode([$offlineScan],JSON_THROW_ON_ERROR)]);
 [$status,$body]=$request('/desk/event/sincronizza',$archivedSync);
 expectOperator($status===200&&json_decode($body,true,flags:JSON_THROW_ON_ERROR)===
  ['outcomes'=>[['key'=>$offlineScan['key'],'outcome'=>'recorded']],'recovery'=>true]&&
  one("SELECT (extract(epoch FROM p.checked_in)*1000)::bigint AS at,g.points,g.earned_at=p.checked_in AS same_time
   FROM people p JOIN gamification_points g ON g.person_id=p.id AND g.kind='checkin' WHERE p.id=?",[$offlinePerson])===
  ['at'=>$scanAt,'points'=>5,'same_time'=>true],
  'A queued scan must preserve attendance time and check-in points after archive without exposing a roster.');
 $afterArchive=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
  VALUES(1,'Late','Recovery','late-recovery@example.test',?,true) RETURNING id",[str_repeat('7',32)])['id'];
 $lateScan=['key'=>str_repeat('f',32),'hash'=>hash('sha256',str_repeat('7',32)),
  'person'=>(string)$afterArchive,'at'=>(int)floor(microtime(true)*1000)];
 $lateSync=array_replace($archivedSync,['scans'=>json_encode([$lateScan],JSON_THROW_ON_ERROR)]);
 [$status,$body]=$request('/desk/event/sincronizza',$lateSync);
 expectOperator($status===200&&json_decode($body,true,flags:JSON_THROW_ON_ERROR)['outcomes'][0]['outcome']==='invalid_time'&&
  one('SELECT checked_in FROM people WHERE id=?',[$afterArchive])['checked_in']===null,
  'A scan after archival must not mark the participant present.');
 query('UPDATE events SET archived=false,desk_open=true,archived_at=NULL WHERE id=1');

 $path='/sponsor/event?torna-stand=2&scaduta=1';
 $sponsorLogin=$codeLogin($path,'sponsor@example.test');
 expectOperator($sponsorLogin[0]===303&&in_array('Location: /sponsor/event/stand/2',$sponsorLogin[2],true),
  'Sponsor login must return to the requested authorized stand.');
 $manualPath='/sponsor/event/stand/2/contatto/aggiungi';
 $manualPage=$request($manualPath);
 $manualResults=$request($manualPath.'?partial=1&q=Test%20Part');
 expectOperator($manualPage[0]===200&&str_contains($manualPage[1],'id=stand-contact-search')&&
  $manualResults[0]===200&&str_contains($manualResults[1],'Test Participant')&&
  $request($manualPath,['member'=>'1'])[0]===400&&
  str_contains($request($manualPath,['member'=>'1','csrf'=>$csrf($manualPage)])[1],'Conferma contatto'),
  'The manual route must serve live results and require CSRF before opening the capture form.');
 $removeSession();
 expectOperator($request('/sponsor/event/stand/2')[0]===200&&$request('/sponsor/other-event/sessione?s=3')[0]===401&&
  $request('/index.php?r=stand&e=1&s=3')[0]===403,'Sponsor restoration must not cross event boundaries.');
 $configPath='/sponsor/event/stand/2/configurazione';
 $sponsorConfig=$request($configPath);
 $sponsorEvents=$request('/sponsor');
 expectOperator($sponsorConfig[0]===200&&str_contains($sponsorConfig[1],'Eventi Sponsor')&&
  str_contains($sponsorConfig[1],'Stand dell’evento')&&str_contains($sponsorConfig[1],'Configurazione')&&
  $sponsorEvents[0]===200&&str_contains($sponsorEvents[1],'/sponsor/event')&&!str_contains($sponsorEvents[1],'/sponsor/other-event')&&
  $request('/sponsor/other-event/stand/3/configurazione')[0]===303,
  'The sponsor navigation and configuration must remain limited to the scoped event.');
 $badWebsite=$request($configPath,['csrf'=>$csrf($sponsorConfig),'action'=>'profile','website'=>'javascript:alert(1)']);
 expectOperator($badWebsite[0]===400&&str_contains($badWebsite[1],
  '<div class=operation-error><div class="surface alert" role=alert>Inserisci un indirizzo completo del sito web (https:// o http://).</div>'.
  '<a class="" href="/sponsor/event">Sponsor</a></div>'),
  'The sponsor validation error and its return link must share the centered error layout.');
 expectOperator($request($configPath,['csrf'=>$csrf($sponsorConfig),'action'=>'profile','website'=>'https://sponsor.example.test'])[0]===303&&
  str_contains($request('/sponsor/event/stand/2')[1],'href="https://sponsor.example.test"')&&
  one('SELECT website FROM sponsors WHERE id=1')['website']==='',
  'The website must accept HTTP(S) only and be saved on the configured stand.');
 $profile=one("INSERT INTO portal_accounts(email) VALUES('new-sponsor@example.test') RETURNING id");
 $newSponsor=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,registration_kind,portal_account_id)
  VALUES(1,'New','Sponsor','new-sponsor@example.test',?,true,'sponsor',?) RETURNING id",[str_repeat('f',32),$profile['id']]);
 expectOperator($request($configPath,['csrf'=>$csrf($sponsorConfig),'action'=>'add-user','member'=>$newSponsor['id']])[0]===303&&
  one("SELECT u.password_hash,u.admin FROM users u JOIN sponsor_users m ON m.user_id=u.id
   WHERE u.email='new-sponsor@example.test' AND m.sponsor_id=2")===['password_hash'=>null,'admin'=>false],
  'A verified sponsor profile can receive stand access without a password or admin privileges.');
 query('DELETE FROM sponsor_users WHERE user_id=3 AND sponsor_id=2');
 expectOperator($request('/sponsor/event/sessione?s=2')[0]===401&&$request('/sponsor/event/sessione?s=1')[0]===200,
  'Revoking a stand must block its session even if another stand remains assigned.');
 query('UPDATE events SET archived=true,desk_open=false WHERE id=1');
 $archive=$request('/sponsor/event/stand/1');
 expectOperator($archive[0]===200&&str_contains($archive[1],'Sola lettura')&&
  $request('/sponsor/event/stand/1/contatto',['csrf'=>$statusToken($request('/sponsor/event/sessione?s=1'))['csrf']])[0]===409,
  'An archived stand must remain readable but reject writes.');
 $adminPath='/amministrazione/accedi';
 $mfaPath='/amministrazione/verifica';
 $adminLogin=static function(string $path)use($request,$csrf,$password,$enterEmail,$redirectsTo,$adminPath): array {
  if($path===$adminPath)
   return $request($path,['csrf'=>$csrf($request($path)),'email'=>'admin@example.test','password'=>$password]);
  expectOperator($redirectsTo($enterEmail($path,'admin@example.test'),'/accedi/password'),'Admin must be asked for a password.');
  return $request('/accedi/password',['csrf'=>$csrf($request('/accedi/password')),'password'=>$password]);
 };
 $submitMfa=static function(array $fields)use($request,$csrf,$mfaPath): array {
  return $request($mfaPath,['csrf'=>$csrf($request($mfaPath))]+$fields);
 };
 $provisionedCode=static function()use($request,$mfaPath): string {
  $form=$request($mfaPath);
  expectOperator($form[0]===200&&str_contains($form[1],'data:image/png;base64,')&&
   preg_match('/<code>([A-Z2-7]{32})<\/code>/',$form[1],$match)===1,'The setup form must provide a local QR and a manual key.');
  $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  $binary='';
  foreach(str_split($match[1]) as $char)$binary.=str_pad(decbin(strpos($alphabet,$char)),5,'0',STR_PAD_LEFT);
  $secret=implode('',array_map(static fn(string $byte)=>chr(bindec($byte)),str_split($binary,8)));
  return adminMfaTotp($secret,intdiv(time(),30));
 };
 expectOperator(in_array('Location: '.$mfaPath,$adminLogin('/area-operativa/accedi')[2],true)&&
  $request('/amministrazione')[0]===303&&!isset($cookies['amv_operatore']),
  'An unenrolled admin using the general staff login must not obtain privileged access.');
 $firstCode=$provisionedCode();
 $setup=$submitMfa(['code'=>$firstCode]);
 expectOperator($setup[0]===200&&preg_match_all('/<code>([A-F0-9-]{29})<\/code>/',$setup[1],$match)===8&&
  $request('/amministrazione')[0]===303,'Enrollment must display eight recovery codes before completing sign-in.');
 $recoveryCodes=$match[1];
 expectOperator(!str_contains($request($mfaPath)[1],$recoveryCodes[0])&&$submitMfa([])[0]===303&&
  $request('/amministrazione')[0]===200,'The recovery codes must be shown once and the verified admin can continue.');
 $stations=$request('/amministrazione/evento/postazioni-desk?e=1');
 expectOperator($stations[0]===200&&str_contains($stations[1],'0 possibili duplicati · 2 rifiutate'),
  'The station summary must count both invalid-time receipts as rejected, not as duplicates.');
 expectOperator(in_array('Location: '.$mfaPath,$adminLogin($adminPath)[2],true)&&
  $submitMfa(['code'=>$firstCode])[0]===403&&$submitMfa(['code'=>$recoveryCodes[0]])[0]===303&&
  $request('/amministrazione')[0]===200,'A used TOTP must fail; a recovery code must complete login.');
 expectOperator(in_array('Location: '.$mfaPath,$adminLogin($adminPath)[2],true)&&
  $submitMfa(['code'=>$recoveryCodes[0]])[0]===403&&$submitMfa(['code'=>$recoveryCodes[1]])[0]===303,
  'Recovery codes must be single-use.');
 $args=[PHP_BINARY];
 if($ini=php_ini_loaded_file())$args=[...$args,'-c',$ini];
 $reset=proc_open([...$args,dirname(__DIR__).'/app/reset-admin-mfa.php','admin@example.test'],
  [1=>['pipe','w'],2=>['pipe','w']],$resetPipes);
 expectOperator(is_resource($reset),'Cannot start the CLI reset.');
 $output=stream_get_contents($resetPipes[1]);fclose($resetPipes[1]);
 $errors=stream_get_contents($resetPipes[2]);fclose($resetPipes[2]);
 expectOperator(proc_close($reset)===0&&preg_match('/^([A-F0-9-]{39})$/m',$output,$match)===1,
  'The CLI must issue a reactivation code: '.$errors);
 $reactivation=$match[1];
 expectOperator($request('/amministrazione')[0]===303&&in_array('Location: '.$mfaPath,$adminLogin($adminPath)[2],true),
  'A CLI reset must revoke the admin session, not grant a bypass.');
 $newCode=$provisionedCode();
 expectOperator($submitMfa(['code'=>$newCode,'reset_code'=>$recoveryCodes[2]])[0]===403,
  'A previous recovery code cannot authorize reactivation.');
 $setup=$submitMfa(['code'=>$newCode,'reset_code'=>$reactivation]);
 expectOperator($setup[0]===200&&preg_match_all('/<code>([A-F0-9-]{29})<\/code>/',$setup[1],$match)===8&&
  $submitMfa([])[0]===303&&
  $request('/amministrazione')[0]===200&&adminMfaState(4)['reset_hash']===null,
  'Reset must require the reactivation code and a new TOTP, then consume the reactivation code.');
 $recoveryCodes=$match[1];
 $gamePath='/amministrazione/evento/gamification?e=2';
 $gameForm=$request($gamePath);
 expectOperator($gameForm[0]===200&&str_contains($gameForm[1],'name="points[checkin]" value="5"')&&
  str_contains($gameForm[1],'name="points[all_rooms]" value="20"'),
  'An unconfigured event must show the default scoring fields.');
 $gameSettings=['csrf'=>$csrf($gameForm),'source'=>'','enabled'=>'1',
  'points'=>['checkin'=>'8','sponsor'=>'10','feedback'=>'0','explore'=>'15','tracks'=>'30',
   'afternoon'=>'15','passport'=>'15','all_rooms'=>'1000']];
 $invalidGameSettings=$gameSettings;
 $invalidGameSettings['points']['all_rooms']='1001';
 expectOperator($request($gamePath,$invalidGameSettings)[0]===400&&gamificationSettings(2)===null,
  'Reject out-of-range scores without updating event settings.');
 $savedGameSettings=$request($gamePath,$gameSettings);
 expectOperator($savedGameSettings[0]===303&&in_array('Location: '.$gamePath,$savedGameSettings[2],true)&&
  str_contains($request($gamePath)[1],'name="points[tracks]" value="30"')&&
  gamificationScores(gamificationSettings(2))['feedback']===0,
  'Persist valid custom scores, including zero.');
 $delayEvent=one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
  VALUES('Feedback delay','feedback-delay','Venue','',now(),now()+interval '1 day') RETURNING id");
 $editorPath='/amministrazione/evento?e='.$delayEvent['id'];
 $editor=$request($editorPath);
 expectOperator(str_contains($editor[1],'name="feedback_delay_minutes" value="120"'),
  'The event editor must show the two-hour default.');
 $eventDraft=['csrf'=>$csrf($editor),'editor_tab'=>'iscrizioni','title'=>'Feedback delay','slug'=>'feedback-delay','locality'=>'Treviso',
  'start'=>'2030-03-02T12:00','end'=>'2030-03-02T18:00','capacity'=>'10','pin_limit'=>'5','event_operations'=>'1','feedback_enabled'=>'1'];
 $invalidDelay=$request($editorPath,$eventDraft+['feedback_delay_minutes'=>'-1']);
 expectOperator(str_contains($invalidDelay[1],'Inserisci un numero intero di minuti non negativo')&&
  $request($editorPath,$eventDraft+['feedback_delay_minutes'=>'30'])[0]===303&&
  str_contains($request($editorPath)[1],'name="feedback_delay_minutes" value="30"'),
  'The event editor must reject negative delays and retain a custom delay.');
 $cookies=[];
 query('UPDATE events SET archived=false,desk_open=true WHERE id=1');
 expectOperator(in_array('Location: '.$mfaPath,$adminLogin('/desk/event/accedi')[2],true)&&
  $deskStatus()[0]===401,'The admin Desk password flow must also require MFA.');
 $secret=openAdminMfaSecret(4,adminMfaState(4)['secret']);
 $freshCode=adminMfaTotp($secret,intdiv(time(),30)+1);
 expectOperator($submitMfa(['code'=>$freshCode])[0]===303&&$deskStatus()[0]===200,
  'A fresh TOTP must sign the admin in to the intended Desk.');
 $removeSession();
 expectOperator($deskStatus()[0]===401&&$request('/amministrazione')[0]===303,
  'A Desk cookie alone must not restore an admin login.');
 $cookies=[];
 $entry='/accedi';$passwordStep='/accedi/password';
 expectOperator(in_array('Location: '.$passwordStep,$request($entry,[
   'csrf'=>$csrf($request($entry)),'email'=>'admin@example.test'])[2],true)&&
  in_array('Location: '.$mfaPath,$request($passwordStep,[
   'csrf'=>$csrf($request($passwordStep)),'password'=>$password])[2],true)&&
  $request('/amministrazione')[0]===303,
  'The public portal password form must not create a privileged admin session without MFA.');
 expectOperator($submitMfa(['code'=>$recoveryCodes[0]])[0]===303&&$request('/amministrazione')[0]===200,
  'Completing MFA from the public portal must restore the authorized admin session.');
 $mailPath='/amministrazione/email-iscritti';
 $mailForm=$request($mailPath);
 $settingsPost=['csrf'=>$csrf($mailForm),'action'=>'save-code-duration'];
 expectOperator(str_contains($mailForm[1],'name="code_minutes" value="7"')&&
  $request($mailPath,$settingsPost+['code_minutes'=>'11'])[0]===400,
  'The email settings must show the default and reject out-of-range durations.');
 expectOperator($request($mailPath,$settingsPost+['code_minutes'=>'9'])[0]===303&&
  (participantMailSettings()['code_minutes']??null)===9&&mailMode(participantMailSettings())==='graph',
  'Saving the code duration must persist it without changing the email transport.');

 query('UPDATE events SET archived=false,desk_open=true WHERE id=1');
 $staffEvents=rows("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,registration_fields)
  VALUES('First Staff','staff-first','Venue','',now()+interval '1 day',now()+interval '2 days',true,CAST(? AS jsonb)),
  ('Second Staff','staff-second','Venue','',now()+interval '2 days',now()+interval '3 days',true,CAST(? AS jsonb))
  RETURNING id,slug",array_fill(0,2,'{"field_1":{"enabled":true,"label":"Staff question","kinds":["staff"]}}'));
 foreach($staffEvents as $staffEvent)
  query("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,assigned_staff,staff_questions_pending)
   VALUES(?,'Staff','Tester','other@example.test',?,true,true,true)",[$staffEvent['id'],bin2hex(random_bytes(16))]);
 query("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
  VALUES(1,'Staff','Tester','other@example.test',?,true)",[bin2hex(random_bytes(16))]);
 query("INSERT INTO event_registration_links(event_id,kind,token) VALUES(2,'speaker','spk12')");
 foreach(['/eventi/other-event/iscriviti?invito=spk12','/i-miei-eventi/event/annulla','/i-miei-eventi/event/biglietto'] as $target){
  $cookies=[];
  query("UPDATE people SET staff_questions_pending=true WHERE assigned_staff AND email='other@example.test'");
  expectOperator($redirectsTo($request($target),'/accedi'),'A logged-out participant must be sent to login.');
  $answer=$codeLogin('/accedi','other@example.test');
  foreach($staffEvents as $staffEvent){
   $questions='/i-miei-eventi/'.$staffEvent['slug'].'/domande-iscrizione';
   expectOperator($redirectsTo($answer,$questions),'Pending Staff forms must be served in event order.');
   $form=$request($questions);
   expectOperator(str_contains($form[1],'wrap account-entry')&&
    str_contains($form[1],'<button class="participant-form-submit">Continua</button>'),
    'Event registration questions must use the participant form layout and centered action.');
   expectOperator(preg_match('/name=registration_fields_version value="([^"]+)"/',$form[1],$match)===1,'Expected Staff form version.');
   $answer=$request($questions,['csrf'=>$csrf($form),'registration_fields_version'=>$match[1]]);
  }
  expectOperator($redirectsTo($answer,$target),'After the last Staff form, restore the requested URL including any invite.');
 }

 $target='/eventi/other-event/iscriviti?invito=spk12';
 query("INSERT INTO event_slugs_history(slug,event_id) VALUES('old-other-event',2)");
 $oldInvite=$request('/eventi/old-other-event/iscriviti?invito=spk12&e=1');
 expectOperator($oldInvite[0]===302&&in_array('Location: '.$target,$oldInvite[2],true),
  'An old registration link must preserve the invite and use the historical event, not the query ID.');
 query("INSERT INTO event_slugs_history(slug,event_id) VALUES('old-event',1)");
 foreach(['annulla','biglietto'] as $action){
  $oldLink=$request('/i-miei-eventi/old-event/'.$action);
  expectOperator($oldLink[0]===302&&in_array('Location: /i-miei-eventi/event/'.$action,$oldLink[2],true),
   'An old participant email link must redirect to the same action for its event.');
 }

 [$first,$second]=$staffEvents;
 $firstQuestions='/i-miei-eventi/'.$first['slug'].'/domande-iscrizione';
 $secondQuestions='/i-miei-eventi/'.$second['slug'].'/domande-iscrizione';
 $cookies=[];
 query("UPDATE people SET staff_questions_pending=true WHERE assigned_staff AND email='other@example.test'");
 $request($target);
 $answer=$codeLogin('/accedi','other@example.test');
 expectOperator($redirectsTo($answer,$firstQuestions),'The first Staff form must be pending after login.');
 query('UPDATE events SET archived=true WHERE id=?',[$first['id']]);
 expectOperator($redirectsTo($request($firstQuestions),$secondQuestions),'An archived Staff form must be skipped.');
 $form=$request($secondQuestions);
 $formCsrf=$csrf($form);
 query('UPDATE people SET registered=false WHERE event_id=? AND assigned_staff',[$second['id']]);
 expectOperator($redirectsTo($request($secondQuestions,['csrf'=>$formCsrf]),$target),
  'A Staff registration cancelled after rendering its form must not discard the original invitation.');

 $cookies=[];
 $account=one("INSERT INTO portal_accounts(email,password_hash,email_unverified,verified_at)
  VALUES('verify@example.test',?,true,now()-interval '1 day') RETURNING id,email,password_version,verified_at",[$hash]);
 session_save_path($sessionDir);
 expectOperator($redirectsTo($codeLogin('/accedi',$account['email']),'/i-miei-eventi')&&
  one("SELECT 1 FROM portal_accounts WHERE id=? AND NOT email_unverified AND verified_at>clock_timestamp()-interval '1 minute'",
   [$account['id']])!==null,'Verifying a password account by code must replace the old verification timestamp.');

 $logout='/esci';
 $home='/i-miei-eventi';
 $expired='stale-form-token';
 $standalone=$request($home);
 expectOperator($redirectsTo($request($logout,['csrf'=>$expired]),$logout)&&$request($home)[0]===200,
  'An invalid logout token must lead to a fresh confirmation without ending the active session.');
 $confirmation=$request($logout);
 expectOperator(str_contains($confirmation[1],'Conferma uscita')&&$request($home)[0]===200,
  'Opening the logout confirmation must not change the active session.');
 expectOperator($redirectsTo($request($logout,['csrf'=>$csrf($confirmation)]),'/')&&
  $redirectsTo($request($home),'/accedi'),'A fresh logout form must end the session.');
 expectOperator($redirectsTo($request($logout,['csrf'=>$csrf($standalone)]),$logout)&&
  $redirectsTo($request($logout),'/'),'Submitting an old logout form after logout must return to the homepage.');
 expectOperator($request('/accedi/profilo',['csrf'=>$expired])[0]===400,
  'Stale tokens on other POST requests must still be rejected.');

 $cookies=[];
 $entryEmail='unified-entry@example.test';
 $entryTarget='/eventi/other-event/iscriviti?invito=spk12';
 expectOperator($redirectsTo($request($entryTarget),'/accedi')&&
  $redirectsTo($enterEmail('/accedi',$entryEmail),'/accedi/registrati'),
  'Submitting an unknown email at the unified entry must continue to registration.');
 $entrySignup=$request('/accedi/registrati');
 expectOperator(str_contains($entrySignup[1],'value="'.$entryEmail.'"')&&
  str_contains($entrySignup[1],'<button class="participant-form-submit">Crea account e continua</button>')&&
  !str_contains($entrySignup[1],'Hai già un account?')&&
  preg_match('/name=signup_context value="([^"]+)"/',$entrySignup[1],$entryContext)===1&&
  $entryContext[1]===hash('sha256',json_encode([2,'spk12'],JSON_THROW_ON_ERROR))&&
  one('SELECT 1 FROM portal_accounts WHERE identity_email=?',[$entryEmail])===null,
  'New email routing must prefill the address, preserve event/invite and not create an unverified profile.');
 expectOperator($redirectsTo($request('/accedi/registrati',[
  'csrf'=>$csrf($entrySignup),'signup_context'=>$entryContext[1],
  'email'=>$entryEmail,'first_name'=>'Unified','last_name'=>'Entry',
 ]),$verify)&&
  $redirectsTo($request($verify,[
   'csrf'=>$csrf($request($verify)),'code'=>operatorQueuedCode($entryEmail),
  ]),$entryTarget)&&
  one('SELECT 1 FROM portal_accounts WHERE identity_email=? AND NOT email_unverified',[$entryEmail])!==null,
  'The unified entry must complete ordinary registration through OTP and return to the original event invitation.');
 $enrolment=$request($entryTarget);
 expectOperator(str_contains($enrolment[1],'<button class="participant-form-submit">Conferma iscrizione</button>')&&
  preg_match('/name=registration_fields_version value="([^"]+)"/',$enrolment[1],$enrolVersion)===1&&
  $redirectsTo($request($entryTarget,[
   'csrf'=>$csrf($enrolment),'registration_fields_version'=>$enrolVersion[1],
  ]),'/i-miei-eventi/other-event'),
  'Confirming event enrolment must open the registered event detail.');

 $cookies=[];
 $ordinarySignup=$request('/accedi/registrati');
 expectOperator(str_contains($ordinarySignup[1],'<button class="participant-form-submit">Registrati</button>')&&
  !str_contains($ordinarySignup[1],'Hai già un account?'),
  'Portal registration must center its submit action without the redundant login link.');

 foreach([[0,'/eventi'],[1,'/eventi/event/iscriviti']] as [$eventId,$destination]){
  $cookies=[];
  $request('/accedi/registrati');
  $challenge=emailCodeChallenge('access','signup-'.$eventId.'@example.test',['code_minutes'=>9]);
  $code=$challenge['code'];
  $challenge['outbox_id']=queueEmailCode(['mode'=>'graph'],$challenge,'Verification test','Test code');
  unset($challenge['code']);
  session_id($cookies['amv_portale']);
  session_start();
  $_SESSION['participant_challenge']=$challenge+['first_name'=>'New','last_name'=>'Participant',
   'registration'=>['event_id'=>$eventId,'invite'=>null]];
  session_write_close();
  $form=$request($verify);
  $response=$request($verify,['csrf'=>$csrf($form),'code'=>$code]);
  expectOperator(str_contains($form[1],'valido per 9 minuti')&&
   $redirectsTo($response,$destination),
   'Verified signups must show the issued duration and return to '.$destination.': '.implode(' ', $response[2]));
 }
 $cookies=[];
 $ordinaryEmail='ordinary-signup@example.test';
 expectOperator($redirectsTo($enterEmail('/accedi',$ordinaryEmail),'/accedi/registrati'),
  'An unknown email must continue to portal registration.');
 $form=$request('/accedi/registrati');
 expectOperator($redirectsTo($request('/accedi/registrati',[
  'csrf'=>$csrf($form),'email'=>$ordinaryEmail,'first_name'=>'New','last_name'=>'Participant',
 ]),$verify)&&$redirectsTo($request($verify,[
  'csrf'=>$csrf($request($verify)),'code'=>operatorQueuedCode($ordinaryEmail),
 ]),'/eventi'),'A new portal account must land on the events catalog after verification.');
 $cookies=[];
 expectOperator($redirectsTo($codeLogin('/accedi',$ordinaryEmail),'/i-miei-eventi'),
  'An existing account must retain its normal login destination.');
 query('UPDATE portal_oidc_settings SET enabled=true,allow_registration=true WHERE singleton');
 query("UPDATE portal_oidc_provider_settings SET enabled=true WHERE provider='microsoft'");
 query("UPDATE portal_oidc_provider_settings SET enabled=true WHERE provider='google'");
 query("UPDATE portal_oidc_provider_settings SET enabled=true WHERE provider='linkedin'");
 expectOperator(mkdir($oidcWebRoot,0700)&&
  symlink(dirname(__DIR__).'/app',$oidcWebRoot.'/app')&&
  symlink(__DIR__.'/fixtures/oidc-http-client.php',$oidcWebRoot.'/oidc-client.php'),
  'Cannot prepare isolated callback HTTP fixture.');
 $index=(string)file_get_contents(dirname(__DIR__).'/index.php');
 $clientRequire="require __DIR__.'/app/participant-oidc-client.php';";
 expectOperator(substr_count($index,$clientRequire)===1&&
  file_put_contents($oidcWebRoot.'/index.php',str_replace($clientRequire,
   "require __DIR__.'/oidc-client.php';",$index),LOCK_EX)!==false,
  'Cannot prepare the callback test entry point.');
 $socket=stream_socket_server('tcp://127.0.0.1:0');
 expectOperator(is_resource($socket),'Cannot reserve a callback test port.');
 $oidcAddress=stream_socket_get_name($socket,false);
 fclose($socket);
 $oidcServer=proc_open([...$args,'-d','opcache.enable=0','-d','session.save_path='.$sessionDir,
  '-S',$oidcAddress,'-t',$oidcWebRoot],
  [0=>['file','/dev/null','r'],1=>['file',$sessionDir.'/oidc-server.log','a'],
   2=>['file',$sessionDir.'/oidc-server.log','a']],$pipes,null,
  array_merge(getenv(),['EVENTIZER_OIDC_CONFIG_FILE'=>$oidcConfig,'EVENTIZER_OIDC_DISABLE'=>'0']));
 expectOperator(is_resource($oidcServer),'Cannot start callback HTTP fixture.');
 $ready=false;
 for($i=0;$i<100;$i++){
  if($connection=@stream_socket_client('tcp://'.$oidcAddress,$errno,$errstr,0.1)){
   fclose($connection);$ready=true;break;
  }
  usleep(20000);
 }
 expectOperator($ready,'Callback HTTP fixture did not start.');
 $callbackFlow=static function(string $provider,string $code,?string $eventPath=null)use($request,$csrf,$oidcAddress,&$cookies): array {
  $cookies=[];
  if($eventPath!==null)$request($eventPath,null,$oidcAddress);
  $login=$request('/accedi',null,$oidcAddress);
  $start=$request('/accedi/social/inizia',[
   'csrf'=>$csrf($login),'provider'=>$provider,'action'=>'login','source'=>'participant-login',
  ],$oidcAddress);
  $locations=array_values(array_filter($start[2],static fn($header)=>str_starts_with($header,'Location: ')));
  expectOperator($start[0]===302&&count($locations)===1,'The OIDC flow must start with an authorization redirect.');
  parse_str((string)parse_url(substr($locations[0],10),PHP_URL_QUERY),$authorization);
  expectOperator(is_string($authorization['state']??null),'The OIDC attempt must carry a state.');
  return $request('/accedi/social/'.$provider.'/callback?'.http_build_query([
   'state'=>$authorization['state'],'code'=>$code,
  ]),null,$oidcAddress);
 };
 foreach(['callback-first@example.test','callback-decline@example.test','callback-linked@example.test',
  'callback-second@example.test'] as $fixtureEmail)
  query("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
   VALUES(?,'Fixture','Participant',false)",[$fixtureEmail]);
 foreach(['linked','second'] as $fixtureIdentity)
  query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
   SELECT id,'microsoft','https://login.microsoftonline.com/tenant/v2.0',? FROM portal_accounts WHERE identity_email=?",
   ['fixture-'.$fixtureIdentity,'callback-'.$fixtureIdentity.'@example.test']);
 $callback=$callbackFlow('microsoft','first');
 $locations=array_values(array_filter($callback[2],static fn($header)=>str_starts_with($header,'Location: ')));
 expectOperator($callback[0]===303&&count($locations)===1&&
  preg_match('~^Location: (/accedi/social/collega-account\?ref=[a-f0-9]{48})$~',$locations[0],$mergeLocation)===1,
  'A real callback must create the login-time link proposal for an existing profile without a provider.');
 $proposalPath=$mergeLocation[1];
 parse_str((string)parse_url($proposalPath,PHP_URL_QUERY),$proposalQuery);
 $proposal=$request($proposalPath);
 expectOperator($redirectsTo($request($proposalPath,[
  'csrf'=>$csrf($proposal),'reference'=>$proposalQuery['ref'],'action'=>'confirm',
 ]),'/accedi')&&$redirectsTo($enterEmail('/accedi','callback-first@example.test'),$verify),
  'A callback-created proposal must require consent and the email OTP.');
 $correctCode=operatorQueuedCode('callback-first@example.test');
 $wrongCode=$correctCode==='000000'?'000001':'000000';
 expectOperator($request($verify,['csrf'=>$csrf($request($verify)),'code'=>$wrongCode])[0]===403&&
  one("SELECT 1 FROM portal_external_identities WHERE subject='fixture-first'")===null,
  'A wrong OTP must not attach a callback-created proposal.');
 expectOperator($redirectsTo($request($verify,[
   'csrf'=>$csrf($request($verify)),'code'=>$correctCode,
  ]),'/i-miei-eventi')&&
  one("SELECT 1 FROM portal_external_identities WHERE subject='fixture-first'")!==null,
  'A callback-created proposal must link only after consent and the email OTP.');
 $callback=$callbackFlow('google','decline');
 $locations=array_values(array_filter($callback[2],static fn($header)=>str_starts_with($header,'Location: ')));
 expectOperator($callback[0]===303&&count($locations)===1&&
  preg_match('~^Location: (/accedi/social/collega-account\?ref=[a-f0-9]{48})$~',$locations[0],$mergeLocation)===1,
  'A Google callback must also offer an existing profile for linking.');
 $proposalPath=$mergeLocation[1];
 parse_str((string)parse_url($proposalPath,PHP_URL_QUERY),$proposalQuery);
 $proposal=$request($proposalPath);
 expectOperator($redirectsTo($request($proposalPath,[
  'csrf'=>$csrf($proposal),'reference'=>$proposalQuery['ref'],'action'=>'cancel',
 ]),'/accedi')&&one("SELECT 1 FROM portal_external_identities WHERE subject='fixture-decline'")===null,
  'Declining the callback-created proposal must not attach an identity.');
 expectOperator($redirectsTo($callbackFlow('microsoft','linked'),'/i-miei-eventi')&&
  one("SELECT 1 FROM mail_outbox WHERE recipient='callback-linked@example.test' AND kind='code'")===null,
  'A callback for an already linked provider must sign in without an additional email OTP.');
 expectOperator($redirectsTo($callbackFlow('google','second'),'/accedi')&&
  (int)one("SELECT count(*) AS n FROM portal_accounts WHERE identity_email='callback-second@example.test'")['n']===1&&
  (int)one("SELECT count(*) AS n FROM portal_external_identities i JOIN portal_accounts a ON a.id=i.portal_account_id
   WHERE a.identity_email='callback-second@example.test'")['n']===1,
  'A second provider with the same email must not create another account or association.');
 foreach(['microsoft','google','linkedin'] as $provider){
  foreach(['names-full','names-partial','names-absent','names-failed'] as $case){
   $callback=$callbackFlow($provider,$case);
   $locations=array_values(array_filter($callback[2],static fn($header)=>str_starts_with($header,'Location: ')));
   expectOperator($callback[0]===303&&count($locations)===1&&
    preg_match('~^Location: (/accedi/social/registrati\?ref=([a-f0-9]{48}))$~',$locations[0],$nameLocation)===1,
    'A new provider login must display profile completion.');
   $form=$request($nameLocation[1],null,$oidcAddress);
   $first=$case==='names-absent'?'':'Maria Luisa';
   $last=$case==='names-full'?'De Rossi':'';
   expectOperator(str_contains($form[1],'name="first_name" value="'.$first.'"')&&
    str_contains($form[1],'name="last_name" value="'.$last.'"')&&
    !str_contains($form[1],'value="Display Name"'),
    $provider.' must prefill only available separate names for '.$case.'.');
   $address=$provider.'-'.$case.'@example.test';
   if($case!=='names-full'){
    $invalid=$request($nameLocation[1],['csrf'=>$csrf($form),'pending_id'=>$nameLocation[2],
     'email'=>$address,'first_name'=>$first,'last_name'=>$last],$oidcAddress);
    expectOperator($invalid[0]===400,'Missing names must still fail registration validation.');
   }
   $saved=$request($nameLocation[1],['csrf'=>$csrf($form),'pending_id'=>$nameLocation[2],
    'email'=>$address,'first_name'=>'Nome corretto','last_name'=>'Cognome corretto'],$oidcAddress);
   $account=one('SELECT id,first_name,last_name FROM portal_accounts WHERE identity_email=?',[$address]);
   expectOperator($redirectsTo($saved,'/eventi')&&$account&&$account['first_name']==='Nome corretto'&&
    $account['last_name']==='Cognome corretto','User-corrected names must be saved.');
   $profile=$request('/accedi/profilo',null,$oidcAddress);
   expectOperator($redirectsTo($request('/accedi/profilo',[
    'csrf'=>$csrf($profile),'action'=>'profile','first_name'=>'Nome modificato','last_name'=>'Cognome modificato',
    'company'=>'','job'=>'','linkedin'=>'',
   ],$oidcAddress),'/accedi/profilo'),'The participant must be able to edit their profile.');
   expectOperator($redirectsTo($callbackFlow($provider,$case),'/i-miei-eventi')&&
    one('SELECT id,first_name,last_name FROM portal_accounts WHERE identity_email=?',[$address])===
    ['id'=>$account['id'],'first_name'=>'Nome modificato','last_name'=>'Cognome modificato'],
    'A later federated login must preserve the account ID and manually edited names.');
  }
 }
 $callback=$callbackFlow('google','new');
 $locations=array_values(array_filter($callback[2],static fn($header)=>str_starts_with($header,'Location: ')));
 expectOperator($callback[0]===303&&count($locations)===1&&
  preg_match('~^Location: (/accedi/social/registrati\?ref=([a-f0-9]{48}))$~',$locations[0],$registerLocation)===1,
  'A callback for a new social user must reach profile completion.');
 $register=$request($registerLocation[1]);
 expectOperator($redirectsTo($request($registerLocation[1],[
  'csrf'=>$csrf($register),'pending_id'=>$registerLocation[2],
  'email'=>'callback-new@example.test','first_name'=>'Fixture','last_name'=>'Participant',
 ]),'/eventi')&&
  one("SELECT 1 FROM portal_external_identities WHERE subject='fixture-new'")!==null&&
  one("SELECT 1 FROM mail_outbox WHERE recipient='callback-new@example.test' AND kind='code'")===null,
  'A new social account with unchanged provider email must register without an email OTP.');
 foreach([['google','changed','callback-changed@example.test'],['linkedin','missing','callback-missing@example.test'],
  ['linkedin','linkedin','callback-linkedin@example.test'],
  ['microsoft','new-microsoft','callback-new-microsoft@example.test']] as [$provider,$code,$email]){
  $callback=$callbackFlow($provider,$code);
  $locations=array_values(array_filter($callback[2],static fn($header)=>str_starts_with($header,'Location: ')));
  expectOperator($callback[0]===303&&count($locations)===1&&
   preg_match('~^Location: (/accedi/social/registrati\?ref=([a-f0-9]{48}))$~',$locations[0],$registerLocation)===1,
   'A new social callback must lead to profile completion.');
  $form=$request($registerLocation[1]);
  $result=$request($registerLocation[1],[
   'csrf'=>$csrf($form),'pending_id'=>$registerLocation[2],
   'email'=>$email,'first_name'=>'Fixture','last_name'=>'Participant',
  ]);
  if(in_array($code,['changed','missing'],true)){
   expectOperator($redirectsTo($result,$verify)&&
    one('SELECT 1 FROM portal_external_identities WHERE subject=?',['fixture-'.$code])===null,
    'An absent or changed provider email must require OTP before account creation.');
   $result=$request($verify,['csrf'=>$csrf($request($verify)),'code'=>operatorQueuedCode($email)]);
  }
  expectOperator($redirectsTo($result,'/eventi')&&
   one('SELECT 1 FROM portal_external_identities WHERE subject=?',['fixture-'.$code])!==null,
   'Profile completion must attach the social identity after any required OTP.');
  if(in_array($code,['linkedin','new-microsoft'],true))
   expectOperator(one("SELECT 1 FROM mail_outbox WHERE recipient=? AND kind='code'",[$email])===null,
    'A new social account with unchanged provider email must not require OTP.');
 }
 foreach([[0,false],[0,true],[2,false],[2,true]] as [$eventId,$changedEmail]){
  $cookies=[];
  $request('/accedi');
  $reference=bin2hex(random_bytes(24));
  $address='social-'.$eventId.'-'.(int)$changedEmail.'@example.test';
  $providerEmail=$changedEmail?'suggested-'.$address:$address;
  session_id($cookies['amv_portale']);
  session_start();
  $_SESSION['participant_oidc_registrations'][$reference]=[
   'provider'=>'microsoft','issuer'=>'https://login.microsoftonline.com/tenant/v2.0',
   'subject'=>'social-'.$reference,'provider_email'=>$providerEmail,'first_name'=>'','last_name'=>'',
   'context'=>['event_id'=>$eventId,'route'=>'participant-enrol','invite'=>$eventId?'spk12':null,'room'=>null],
   'expires_at'=>time()+600,
  ];
  session_write_close();
  $path='/accedi/social/registrati?ref='.$reference;
  $socialForm=$request($path);
  $result=$request($path,[
   'csrf'=>$csrf($socialForm),'pending_id'=>$reference,'email'=>$address,
   'first_name'=>'Social','last_name'=>'Participant',
  ]);
  if($changedEmail){
   expectOperator($redirectsTo($result,$verify),'A changed social email must be verified before account creation.');
   $result=$request($verify,['csrf'=>$csrf($request($verify)),'code'=>operatorQueuedCode($address)]);
  }
  $destination=$eventId?'/eventi/other-event/iscriviti?invito=spk12':'/eventi';
  expectOperator($redirectsTo($result,$destination),
   'New social accounts must go to the catalog or preserve the event registration and invitation.');
 }
 $existingSocial=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('social-existing@example.test','Existing','Participant',false) RETURNING id");
 $cookies=[];
 $request('/accedi');
 $reference=bin2hex(random_bytes(24));
 session_id($cookies['amv_portale']);
 session_start();
 $_SESSION['participant_oidc_registrations'][$reference]=[
  'provider'=>'microsoft','issuer'=>'https://login.microsoftonline.com/tenant/v2.0',
  'subject'=>'social-existing-subject','provider_email'=>'other-social@example.test','first_name'=>'','last_name'=>'',
  'context'=>['event_id'=>2,'route'=>'participant-enrol','invite'=>'spk12','room'=>null],
  'expires_at'=>time()+600,
 ];
 session_write_close();
 $path='/accedi/social/registrati?ref='.$reference;
 $form=$request($path);
 expectOperator($redirectsTo($request($path,[
  'csrf'=>$csrf($form),'pending_id'=>$reference,'email'=>'social-existing@example.test',
  'first_name'=>'Existing','last_name'=>'Participant',
 ]),$verify)&&one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=?',[$existingSocial['id']])===null,
  'An existing account selected during social registration must require its email code before linking.');
 $verifiedSocial=$request($verify,['csrf'=>$csrf($request($verify)),'code'=>operatorQueuedCode('social-existing@example.test')]);
 $location=array_values(array_filter($verifiedSocial[2],static fn($header)=>str_starts_with($header,'Location: ')));
 expectOperator($verifiedSocial[0]===303&&count($location)===1&&
  preg_match('~^Location: (/accedi/social/conferma\?ref=([a-f0-9]{48}))$~',$location[0],$confirmation)===1&&
  one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=?',[$existingSocial['id']])===null,
  'Verified ownership must lead to explicit confirmation, not directly attach the social identity.');
 $confirmPage=$request($confirmation[1]);
 expectOperator($redirectsTo($request($confirmation[1],[
  'csrf'=>$csrf($confirmPage),'reference'=>$confirmation[2],'action'=>'confirm',
 ]),'/eventi/other-event/iscriviti?invito=spk12')&&
  one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=? AND subject=?',
   [$existingSocial['id'],'social-existing-subject'])!==null,
  'Confirmation after OTP must link the identity and preserve the original event invitation.');
 $profile=$request('/accedi/profilo');
 expectOperator($profile[0]===200&&!str_contains($profile[1],'Metodi di accesso'),
  'The participant profile must not display social access management.');
 foreach(['/accedi/profilo/metodi/collega','/accedi/profilo/metodi/conferma','/accedi/profilo/metodi/scollega'] as $disabledPath){
  expectOperator($request($disabledPath)[0]===404&&$request($disabledPath,[
   'csrf'=>$csrf($profile),'provider'=>'microsoft','action'=>'confirm',
  ])[0]===404,'Profile provider management endpoints must reject GET and POST.');
 }
 expectOperator($request('/accedi/social/inizia',[
  'csrf'=>$csrf($profile),'provider'=>'microsoft','action'=>'link','source'=>'participant-profile',
 ])[0]===400,'The social login endpoint must also reject the former profile-link action.');
 expectOperator(one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=? AND subject=?',
  [$existingSocial['id'],'social-existing-subject'])!==null,
  'Disabled self-service endpoints must not alter linked identities.');
 $legacyState=str_repeat('1',64);
 $legacyBinding=str_repeat('2',64);
 session_id($cookies['amv_portale']);
 session_start();
 $_SESSION['participant_oidc_binding']=$legacyBinding;
 session_write_close();
 query("INSERT INTO portal_oidc_attempts(state_hash,browser_binding,provider,action,source_route,nonce,code_verifier,
  portal_account_id,account_version,expires_at)
  VALUES(?,?,'microsoft','link','participant-profile','nonce','verifier',?,0,clock_timestamp()+interval '10 minutes')",
  [hash('sha256',$legacyState),$legacyBinding,$existingSocial['id']]);
 expectOperator($redirectsTo($request('/accedi/social/microsoft/callback?state='.$legacyState.'&code=unused'),'/accedi')&&
  one('SELECT 1 FROM portal_oidc_attempts WHERE state_hash=?',[hash('sha256',$legacyState)])===null&&
  (int)one('SELECT count(*) AS n FROM portal_external_identities WHERE portal_account_id=?',[$existingSocial['id']])['n']===1,
  'Legacy profile-link attempts started before deployment must be consumed and rejected.');
 $cookies=[];
 $request('/accedi');
 $reference=bin2hex(random_bytes(24));
 session_id($cookies['amv_portale']);
 session_start();
 $_SESSION['participant_oidc_registrations'][$reference]=[
  'provider'=>'microsoft','issuer'=>'https://login.microsoftonline.com/tenant/v2.0',
  'subject'=>'another-social-subject','provider_email'=>'other-social@example.test','first_name'=>'','last_name'=>'',
  'context'=>['event_id'=>0,'route'=>'participant-enrol','invite'=>null,'room'=>null],
  'expires_at'=>time()+600,
 ];
 session_write_close();
 $path='/accedi/social/registrati?ref='.$reference;
 $form=$request($path);
 expectOperator($redirectsTo($request($path,[
  'csrf'=>$csrf($form),'pending_id'=>$reference,'email'=>'social-existing@example.test',
  'first_name'=>'Existing','last_name'=>'Participant',
 ]),$verify)&&$redirectsTo($request($verify,[
  'csrf'=>$csrf($request($verify)),'code'=>operatorQueuedCode('social-existing@example.test'),
 ]),'/accedi')&&
  (int)one('SELECT count(*) AS n FROM portal_external_identities WHERE portal_account_id=?',[$existingSocial['id']])['n']===1,
  'Even a verified email must not permit linking a second social identity.');

 $mergeAccount=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('merge-flow@example.test','Merge','Participant',false) RETURNING id");
 $cookies=[];
 $request('/accedi');
 $reference=bin2hex(random_bytes(24));
 session_id($cookies['amv_portale']);
 session_start();
 $_SESSION['participant_oidc_merge_proposals'][$reference]=[
  'provider'=>'microsoft','issuer'=>'https://login.microsoftonline.com/tenant/v2.0',
  'subject'=>'merge-flow-subject','email'=>'merge-flow@example.test',
  'context'=>['event_id'=>2,'route'=>'participant-enrol','invite'=>'spk12','room'=>null],
  'expires_at'=>time()+600,
 ];
 session_write_close();
 $proposalPath='/accedi/social/collega-account?ref='.$reference;
 $proposal=$request($proposalPath);
 expectOperator($redirectsTo($request($proposalPath,[
  'csrf'=>$csrf($proposal),'reference'=>$reference,'action'=>'confirm',
 ]),'/accedi')&&$redirectsTo($enterEmail('/accedi','merge-flow@example.test'),$verify),
  'A login-time link must require both explicit consent and email verification.');
 $correctCode=operatorQueuedCode('merge-flow@example.test');
 $invalidCode=$correctCode==='000000'?'000001':'000000';
 expectOperator($request($verify,['csrf'=>$csrf($request($verify)),'code'=>$invalidCode])[0]===403&&
  one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=?',[$mergeAccount['id']])===null,
  'A wrong code must never link a provider.');
 expectOperator($redirectsTo($request($verify,[
  'csrf'=>$csrf($request($verify)),'code'=>$correctCode,
 ]),'/eventi/other-event/iscriviti?invito=spk12')&&
  one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=? AND subject=?',
   [$mergeAccount['id'],'merge-flow-subject'])!==null,
  'A correct code must link the first provider and preserve the event invitation.');

 $socialAdmin=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('staff-new@example.test','Social','Admin',false) RETURNING id");
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'microsoft','https://login.microsoftonline.com/tenant/v2.0','fixture-staff-new')",[$socialAdmin['id']]);
 $socialBooking=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,portal_account_id)
  VALUES(1,'Social','Admin','staff-new@example.test',?,true,?) RETURNING id",
  [str_repeat('e',32),$socialAdmin['id']]);
 $cookies=[];
 expectOperator($redirectsTo($adminLogin($adminPath),$mfaPath)&&
  $submitMfa(['code'=>$recoveryCodes[1]])[0]===303,'An authorized admin must promote the social participant.');
 $rolePath='/amministrazione/utente?a='.$socialAdmin['id'];
 $roleForm=$request($rolePath);
 $promotion=$request($rolePath,[
  'csrf'=>$csrf($roleForm),'active'=>'1','admin'=>'1','password'=>'',
  'role_account_id'=>(string)$socialAdmin['id'],
 ]);
 $newStaff=one("SELECT id,password_hash FROM users WHERE identity_email='staff-new@example.test'");
 expectOperator($promotion[0]===303&&$newStaff&&$newStaff['password_hash']===null&&
  one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=? AND user_id=?',
   [$socialAdmin['id'],$newStaff['id']])!==null,'Promotion must bind the explicit profile without creating a password.');
 expectOperator($redirectsTo($callbackFlow('microsoft','staff-new'),$mfaPath)&&
  $request('/amministrazione')[0]===303&&$request('/amministrazione/backup/stato')[0]===303,
  'A new federated admin must not reach pages or APIs before local MFA.');
 query('DELETE FROM staff_portal_links WHERE user_id=?',[$newStaff['id']]);
 expectOperator($request($mfaPath)[0]===303&&$request('/amministrazione')[0]===303,
  'Revoking the link during MFA must cancel the pending privileged login.');
 $cookies=[];
 expectOperator($redirectsTo($callbackFlow('microsoft','staff-new'),'/i-miei-eventi')&&
  $request('/i-miei-eventi')[0]===200&&$request('/amministrazione')[0]===303&&
  $request('/area-operativa')[0]===303&&!one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$newStaff['id']]),
  'An unlinked operator with an existing social identity keeps only participant access.');
 $cookies=[];
 query('INSERT INTO staff_portal_links(portal_account_id,user_id) VALUES(?,?)',[$socialAdmin['id'],$newStaff['id']]);
 expectOperator($redirectsTo($callbackFlow('microsoft','staff-new'),$mfaPath),
  'A new provider login must be required after the link changes.');
 $request($mfaPath);
 $cookies=[];
 expectOperator($redirectsTo($callbackFlow('microsoft','staff-new'),$mfaPath)&&
  !one('SELECT 1 FROM admin_mfa WHERE user_id=?',[$newStaff['id']])&&$request('/amministrazione')[0]===303,
  'Abandoning initial enrollment must not enable an MFA factor or administrative access.');
 $setup=$submitMfa(['code'=>$provisionedCode()]);
 expectOperator($setup[0]===200&&$request('/amministrazione')[0]===303&&
  $submitMfa([])[0]===303&&$request('/amministrazione')[0]===200&&
  one('SELECT 1 FROM people WHERE id=? AND portal_account_id=?',[$socialBooking['id'],$socialAdmin['id']])!==null,
  'Federated MFA enrollment must enable the existing account without changing its booking.');

 $socialOperators=[];
 foreach([
  ['staff-desk','google','https://accounts.google.com','desks','1'],
  ['staff-sponsor','linkedin','https://www.linkedin.com/oauth','stands','1'],
 ] as [$code,$provider,$issuer,$roleField,$roleId]){
  $account=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
   VALUES(?,'Social','Operator',false) RETURNING id",[$code.'@example.test']);
  query('INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject) VALUES(?,?,?,?)',
   [$account['id'],$provider,$issuer,'fixture-'.$code]);
  $path='/amministrazione/utente?a='.$account['id'];
  $result=$request($path,[
   'csrf'=>$csrf($request($path)),'active'=>'1','password'=>'',
   'role_account_id'=>(string)$account['id'],$roleField=>[$roleId],
  ]);
  $staff=one('SELECT u.id,u.password_hash FROM users u JOIN staff_portal_links l ON l.user_id=u.id
   WHERE l.portal_account_id=?',[$account['id']]);
  expectOperator($result[0]===303&&$staff&&$staff['password_hash']===null,
   'An explicit social '.$roleField.' assignment must atomically create the passwordless operator and link.');
  $socialOperators[]=[$code,$provider,$roleField,(int)$staff['id']];
 }
 $privilegedOperators=[];
 foreach([
  ['promote-microsoft','microsoft','https://login.microsoftonline.com/tenant/v2.0','organizer_events'],
  ['promote-google','google','https://accounts.google.com','admin'],
  ['promote-linkedin','linkedin','https://www.linkedin.com/oauth','organizer_events'],
 ] as [$code,$provider,$issuer,$roleField]){
  $account=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
   VALUES(?,'Social','Privileged',false) RETURNING id",[$code.'@example.test']);
  query('INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject) VALUES(?,?,?,?)',
   [$account['id'],$provider,$issuer,'fixture-'.$code]);
  $path='/amministrazione/utente?a='.$account['id'];
  $result=$request($path,[
   'csrf'=>$csrf($request($path)),'active'=>'1','password'=>'','role_account_id'=>(string)$account['id'],
   $roleField=>$roleField==='admin'?'1':['1'],
  ]);
  $staff=one('SELECT u.id,u.password_hash FROM users u JOIN staff_portal_links l ON l.user_id=u.id
   WHERE l.portal_account_id=?',[$account['id']]);
  expectOperator($result[0]===303&&$staff&&$staff['password_hash']===null,
   'Explicit '.$provider.' promotion must create a linked operator without a password.');
  $privilegedOperators[]=[$code,$provider,$roleField];
 }
 foreach($socialOperators as [$code,$provider,$roleField,$staffId]){
  expectOperator($redirectsTo($callbackFlow($provider,$code),'/i-miei-eventi')&&
   $request('/area-operativa')[0]===200&&$request('/amministrazione')[0]===403,
   'A linked '.$roleField.' operator must use the provider without administrative privileges or MFA enrollment.');
  if($roleField==='desks'){
   query('UPDATE users SET version=version+1 WHERE id=?',[$staffId]);
   query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,1)',[$staffId]);
   expectOperator($request('/area-operativa')[0]===303&&$redirectsTo($callbackFlow($provider,$code),$mfaPath)&&
    $request('/amministrazione/backup/stato')[0]===303,
    'Promotion from Desk to Organizer must invalidate the old session and require MFA enrollment.');
   expectOperator($submitMfa(['code'=>$provisionedCode()])[0]===200&&$submitMfa([])[0]===303&&
    $request('/area-operativa')[0]===200,'The linked Desk operator must enroll MFA without a password.');
   query('DELETE FROM event_organizers WHERE user_id=?',[$staffId]);
  }
  if($roleField==='desks')query('DELETE FROM desks WHERE user_id=?',[$staffId]);
  else query('DELETE FROM sponsor_users WHERE user_id=?',[$staffId]);
  expectOperator($request('/area-operativa')[0]===303,
   'Revoking the last operational role must invalidate the federated operator session.');
 }
 foreach($privilegedOperators as [$code,$provider,$roleField]){
  expectOperator($redirectsTo($callbackFlow($provider,$code),$mfaPath)&&$request('/area-operativa')[0]===303,
   'A newly promoted '.$provider.' operator must be blocked before local MFA.');
  expectOperator($submitMfa(['code'=>'invalid'])[0]===403&&
   $request('/amministrazione/backup/stato')[0]===303,'Invalid initial MFA must not grant administrative API access.');
  $retryCode=$provisionedCode();
  expectOperator($submitMfa(['code'=>$retryCode])[0]===200&&$submitMfa([])[0]===303&&
   $request('/area-operativa')[0]===200&&$request('/amministrazione')[0]===($roleField==='admin'?200:403),
   'The promoted '.$provider.' operator must configure MFA without a password and receive only assigned privileges.');
  $promotedUser=(int)one('SELECT u.id FROM users u JOIN staff_portal_links l ON l.user_id=u.id
   JOIN portal_accounts a ON a.id=l.portal_account_id WHERE a.identity_email=?',[$code.'@example.test'])['id'];
  $promotedSecret=openAdminMfaSecret($promotedUser,adminMfaState($promotedUser)['secret']);
  expectOperator($redirectsTo($callbackFlow($provider,$code),$mfaPath)&&
   !str_contains($request($mfaPath)[1],'data:image/png;base64,')&&
   $submitMfa(['code'=>adminMfaTotp($promotedSecret,intdiv(time(),30)+1)])[0]===303,
   'Later provider logins must reuse the configured factor without enrolling again.');
 }
 $resetCode=resetAdminMfa('promote-google@example.test');
 expectOperator($redirectsTo($callbackFlow('google','promote-google'),$mfaPath)&&
  str_contains($request($mfaPath)[1],'Codice di riattivazione')&&$request('/amministrazione')[0]===303,
  'A previously reset factor must require its recovery procedure, not be treated as first enrollment.');
 $resetTotp=$provisionedCode();
 expectOperator($submitMfa(['code'=>$resetTotp,'reset_code'=>'incorrect'])[0]===403&&
  $request('/amministrazione')[0]===303&&
  $submitMfa(['code'=>$resetTotp,'reset_code'=>$resetCode])[0]===200&&$submitMfa([])[0]===303&&
  $request('/amministrazione')[0]===200,'Only the reset code may authorize replacement of a previously configured factor.');

 $approver=(int)one("INSERT INTO users(name,email,password_hash,admin,active)
  VALUES('Reconciliation Approver','reconciliation-approver@example.test',?,true,true) RETURNING id",[$hash])['id'];
 $targetUser=(int)one("INSERT INTO users(name,email,password_hash,admin,active)
  VALUES('Historical Operator','reconciliation-operator@example.test',NULL,true,true) RETURNING id")['id'];
 $sameEmailUser=(int)one("INSERT INTO users(name,email,active) VALUES('Different Person','reconciliation@example.test',true) RETURNING id")['id'];
 $reconAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('reconciliation@example.test','Synthetic','Participant',false) RETURNING id")['id'];
 $otherAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('Reconciliation@example.test','Different','Participant',false) RETURNING id")['id'];
 $reconIdentity=(int)one("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://accounts.google.com','fixture-reconciliation') RETURNING id",[$reconAccount])['id'];
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://accounts.google.com','fixture-reconciliation-wrong')",[$otherAccount]);
 $reconBooking=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,portal_account_id)
  VALUES(1,'Synthetic','Participant','reconciliation@example.test',?,true,?) RETURNING id",
  [bin2hex(random_bytes(16)),$reconAccount])['id'];
 $approverCodes=['ACED-1111-2222-3333-4444-0001','ACED-1111-2222-3333-4444-0002'];
 $targetCode='FACE-1111-2222-3333-4444-0001';
 foreach([[$approver,$approverCodes],[$targetUser,[$targetCode]]] as [$id,$codes])
  query('INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes) VALUES(?,?,0,CAST(? AS jsonb))',
   [$id,sealAdminMfaSecret($id,str_repeat($id===$approver?'a':'b',20)),
    json_encode(array_map('adminMfaTokenHash',$codes),JSON_THROW_ON_ERROR)]);
 $originalFactor=one('SELECT secret FROM admin_mfa WHERE user_id=?',[$targetUser])['secret'];
 $cookies=[];
 expectOperator($redirectsTo($request($adminPath,['csrf'=>$csrf($request($adminPath)),
  'email'=>'reconciliation-approver@example.test','password'=>$password]),$mfaPath)&&
  $submitMfa(['code'=>$approverCodes[0]])[0]===303,'Approver must sign in with local MFA.');
 $directoryId=(int)one("SELECT id FROM portal_identities WHERE email='reconciliation@example.test'")['id'];
 $selection='/amministrazione/utente?i='.$directoryId;
 $candidateSearch=$request($selection,['csrf'=>$csrf($request($selection)),'action'=>'find-reconciliation-operator',
  'candidate_user_id'=>(string)$targetUser]);
 $candidatePath=$selection.'&candidato='.$targetUser;
 expectOperator($redirectsTo($candidateSearch,$candidatePath),'Different-email historical operators must be explicitly discoverable.');
 $selectionForm=$request($candidatePath);
 expectOperator(str_contains($selectionForm[1],'Operatore #'.$targetUser)&&str_contains($selectionForm[1],'Profilo #'.$reconAccount),
  'The proposal form must show the selected records and their identifiers.');
 $proposed=$request($candidatePath,['csrf'=>$csrf($selectionForm),'action'=>'propose-reconciliation',
  'external_identity_id'=>(string)$reconIdentity,'operator_id'=>(string)$targetUser,'verified_history'=>'1',
  'verification_reference'=>'synthetic independent verification','mfa_code'=>$approverCodes[1]]);
 $proposal=one("SELECT id,status FROM staff_reconciliation_proposals WHERE user_id=?",[$targetUser]);
 expectOperator($proposed[0]===303&&$proposal&&$proposal['status']==='pending'&&
  !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$targetUser]),
  'An approved proposal must not itself grant operational access.');
 expectOperator($redirectsTo($callbackFlow('google','reconciliation'),'/i-miei-eventi')&&
  $request('/i-miei-eventi')[0]===200&&$request('/amministrazione')[0]===303,
  'The unlinked OIDC participant must remain signed in without operational privileges.');
 $reconciliationPath='/accedi/social/riconcilia-operatore';
 $reconcileCallback=static function(string $code)use($request,$csrf,$oidcAddress,$reconciliationPath): array {
  $page=$request($reconciliationPath,null,$oidcAddress);
  expectOperator(preg_match('/name=reference value="([a-f0-9]{48})"/',$page[1],$match)===1,
   'A pending proposal must offer a flow-bound provider reauthentication.');
  $start=$request('/accedi/social/inizia',['csrf'=>$csrf($page),'provider'=>'google','action'=>'reconcile',
   'source'=>'participant-oidc-reconcile','reference'=>$match[1]],$oidcAddress);
  $locations=array_values(array_filter($start[2],static fn($h)=>str_starts_with($h,'Location: ')));
  expectOperator($start[0]===302&&count($locations)===1,'Reconciliation must start a new provider attempt.');
  parse_str((string)parse_url(substr($locations[0],10),PHP_URL_QUERY),$params);
  expectOperator(($params['prompt']??null)==='login'&&($params['max_age']??null)==='0'&&
   json_decode($params['claims']??'',true)===['id_token'=>['auth_time'=>['essential'=>true]]],
   'Reconciliation must request a fresh provider authentication and auth_time.');
  $callback='/accedi/social/google/callback?'.http_build_query(['state'=>$params['state'],'code'=>$code]);
  return [$request($callback,null,$oidcAddress),$callback];
 };
 foreach(['reconciliation-stale','reconciliation-missing','reconciliation-malformed','reconciliation-future','reconciliation-wrong'] as $badCode){
  [$rejected]=$reconcileCallback($badCode);
  expectOperator($redirectsTo($rejected,'/i-miei-eventi')&&$request('/i-miei-eventi')[0]===200&&
   $request('/amministrazione')[0]===303&&!one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$targetUser])&&
   one('SELECT status FROM staff_reconciliation_proposals WHERE id=?',[$proposal['id']])['status']==='pending',
   'Invalid recent authentication or a different identity must preserve participant access and prevent linking.');
 }
 [$fresh,$replayedCallback]=$reconcileCallback('reconciliation');
 expectOperator($redirectsTo($fresh,$reconciliationPath)&&$request('/amministrazione')[0]===303,
  'Fresh provider authentication alone must not grant an operational session.');
 expectOperator($request($reconciliationPath,['csrf'=>'invalid','action'=>'verify','code'=>$targetCode])[0]===400&&
  !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$targetUser]),
  'Reconciliation MFA submission must require CSRF protection.');
 $verifyForm=$request($reconciliationPath);
 expectOperator($request($reconciliationPath,['csrf'=>$csrf($verifyForm),'action'=>'verify','code'=>'000000'])[0]===403&&
  $request('/i-miei-eventi')[0]===200&&!one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$targetUser]),
  'An incorrect existing MFA factor must leave the participant signed in without a link.');
 $verified=$request($reconciliationPath,['csrf'=>$csrf($request($reconciliationPath)),'action'=>'verify','code'=>$targetCode]);
 expectOperator($redirectsTo($verified,'/area-operativa')&&$request('/amministrazione')[0]===200&&
  one('SELECT 1 FROM staff_portal_links WHERE user_id=? AND portal_account_id=?',[$targetUser,$reconAccount])&&
  !one('SELECT 1 FROM staff_portal_links WHERE user_id=? OR portal_account_id=?',[$sameEmailUser,$otherAccount])&&
  one('SELECT status FROM staff_reconciliation_proposals WHERE id=?',[$proposal['id']])['status']==='completed'&&
  one('SELECT secret FROM admin_mfa WHERE user_id=?',[$targetUser])['secret']===$originalFactor&&
  one('SELECT password_hash FROM users WHERE id=?',[$targetUser])['password_hash']===null&&
  flag(one('SELECT admin_staff FROM people WHERE id=?',[$reconBooking])['admin_staff']),
  'Existing MFA must complete the correct passwordless link once, preserve the factor and recover the owned registration.');
 expectOperator($request($replayedCallback,null,$oidcAddress)[0]!==200&&
  (int)one('SELECT count(*) AS n FROM staff_portal_links WHERE user_id=?',[$targetUser])['n']===1,
  'A consumed provider callback must not repeat reconciliation.');
 query('DELETE FROM login_limits WHERE key=?',[hash('sha256','participant-oidc-ip|127.0.0.1')]);

 foreach([
  ['auto-history','microsoft',false],['auto-google','google',true],['auto-linkedin','linkedin',false],
  ['auto-pending','microsoft',false],['auto-expired','microsoft',false]
 ] as [$case,$provider,$isAdmin]){
  $autoUid=(int)one("INSERT INTO users(name,email,active,admin) VALUES('Auto',?,true,?) RETURNING id",
   [$case.'@example.test',(int)$isAdmin])['id'];
  query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,1)',[$autoUid]);
  $autoId=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
   VALUES(?,'Auto','History',false) RETURNING id",[$case.'@example.test'])['id'];
  $issuer=match($provider){
   'google'=>'https://accounts.google.com',
   'linkedin'=>'https://www.linkedin.com/oauth',
   default=>'https://login.microsoftonline.com/tenant/v2.0',
  };
  query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
   VALUES(?,?,?,?)",[$autoId,$provider,$issuer,'fixture-'.$case]);
  $autoSecret=random_bytes(20);
  query("INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes) VALUES(?,?,0,'[]')",
   [$autoUid,sealAdminMfaSecret($autoUid,$autoSecret)]);
  if($case!=='auto-history'){
   query("INSERT INTO staff_reconciliation_proposals(account_id,identity_id,user_id,approver_id,approver_version,
    user_version,account_version,provider,issuer,subject,user_factor_hash,approver_factor_hash,roles,verification_reference,expires_at)
    SELECT a.id,i.id,u.id,b.id,b.version,u.version,a.password_version,i.provider,i.issuer,i.subject,?,?,CAST(? AS jsonb),
    'fixture',clock_timestamp()+CAST(? AS interval) FROM portal_accounts a JOIN portal_external_identities i ON i.portal_account_id=a.id
    JOIN users u ON u.identity_email=a.identity_email CROSS JOIN users b WHERE a.id=? AND b.id=?",
    [hash('sha256',one('SELECT secret FROM admin_mfa WHERE user_id=?',[$autoUid])['secret']),
     hash('sha256',one('SELECT secret FROM admin_mfa WHERE user_id=?',[$approver])['secret']),
     json_encode(['admin'=>false,'organizer'=>[1],'desk'=>[],'sponsor'=>[]]),$case==='auto-pending'?'1 hour':'-1 hour',$autoId,$approver]);
  }
  $autoPath='/accedi/social/riconcilia-operatore';
  expectOperator($redirectsTo($callbackFlow($provider,$case),$autoPath),
   'An existing '.$provider.' operator must proceed directly to the existing MFA without a proposal.');
  $autoForm=$request($autoPath);
  if($case==='auto-pending')
   expectOperator(str_contains($autoForm[1],'name=action value=verify'),
    'A matching pending proposal must not force another provider authentication step.');
  expectOperator($request($autoPath,['csrf'=>$csrf($autoForm),'action'=>'verify','code'=>'bad'])[0]===403&&
   !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$autoUid]),'Invalid MFA must not bind an operator.');
  $autoResult=$request($autoPath,['csrf'=>$csrf($request($autoPath)),'action'=>'verify',
   'code'=>adminMfaTotp($autoSecret,intdiv(time(),30))]);
  expectOperator($redirectsTo($autoResult,'/area-operativa')&&$request('/area-operativa')[0]===200&&
   $request('/amministrazione')[0]===($isAdmin?200:403)&&one('SELECT 1 FROM staff_portal_links WHERE user_id=? AND portal_account_id=?',[$autoUid,$autoId])&&
   $redirectsTo($callbackFlow($provider,$case),$mfaPath),'The first valid MFA must bind once and preserve the operator scope.');
  if($case==='auto-pending')
   expectOperator(one("SELECT status,status_reason FROM staff_reconciliation_proposals WHERE user_id=?",[$autoUid])===
    ['status'=>'completed','status_reason'=>'automatic_verified'],'Automatic verification must resolve a matching pending proposal.');

 }
 $noAuthUser=(int)one("INSERT INTO users(name,email,active,admin)
  VALUES('No Auth Time','auto-no-auth@example.test',true,true) RETURNING id")['id'];
 $noAuthAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('auto-no-auth@example.test','No','AuthTime',false) RETURNING id")['id'];
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://accounts.google.com','fixture-auto-no-auth')",[$noAuthAccount]);
 $noAuthSecret=random_bytes(20);
 query("INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes) VALUES(?,?,0,'[]')",
  [$noAuthUser,sealAdminMfaSecret($noAuthUser,$noAuthSecret)]);
 $authorization=$callbackFlow('google','auto-no-auth','/eventi/event/iscriviti');
 $locations=array_values(array_filter($authorization[2],static fn($h)=>str_starts_with($h,'Location: ')));
 expectOperator($authorization[0]===302&&count($locations)===1,'A missing auth_time must request a fresh authentication.');
 parse_str((string)parse_url(substr($locations[0],10),PHP_URL_QUERY),$freshParams);
 expectOperator(($freshParams['prompt']??null)==='login'&&($freshParams['max_age']??null)==='0',
  'The retry must explicitly request fresh provider authentication.');
 $refused=$request('/accedi/social/google/callback?'.http_build_query([
  'state'=>$freshParams['state'],'code'=>'auto-no-auth']),null,$oidcAddress);
 expectOperator($redirectsTo($refused,'/eventi/event/iscriviti')&&$request('/i-miei-eventi')[0]===200&&
  $request('/amministrazione')[0]===303&&!one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$noAuthUser]),
  'A provider without auth_time must retain participant access without linking or privileges.');
 expectOperator($redirectsTo($callbackFlow('google','auto-no-auth-fresh','/eventi/event/iscriviti'),'/accedi/social/riconcilia-operatore'),
  'A subsequent fresh provider login must allow retrying the existing MFA.');
 $continueForm=$request('/accedi/social/riconcilia-operatore');
 expectOperator($redirectsTo($request('/accedi/social/riconcilia-operatore',[
  'csrf'=>$csrf($continueForm),'action'=>'continue']),'/eventi/event/iscriviti')&&
  !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$noAuthUser]),
  'Skipping operator verification must preserve the event registration destination without granting a link.');
 expectOperator($redirectsTo($callbackFlow('google','auto-no-auth-fresh'),'/accedi/social/riconcilia-operatore'),
  'The participant must be able to retry operator verification later.');
 expectOperator($redirectsTo($request('/accedi/social/riconcilia-operatore',[
  'csrf'=>$csrf($request('/accedi/social/riconcilia-operatore')),'action'=>'verify',
  'code'=>adminMfaTotp($noAuthSecret,intdiv(time(),30))]),'/area-operativa'),
  'A fresh authentication and existing factor must link without a password.');
 query('DELETE FROM login_limits WHERE key=?',[hash('sha256','participant-oidc-ip|127.0.0.1')]);
 $localDesk=(int)one("INSERT INTO users(name,email,active,password_hash)
  VALUES('Session Desk','session-desk@example.test',true,NULL) RETURNING id")['id'];
 query('INSERT INTO desks(user_id,event_id) VALUES(?,1)',[$localDesk]);
 $deskAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('session-desk@example.test','Session','Desk',false) RETURNING id")['id'];
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://accounts.google.com','fixture-session-desk')",[$deskAccount]);
 $cookies=[];
 expectOperator($redirectsTo($codeLogin('/area-operativa/accedi','session-desk@example.test'),'/area-operativa'),
  'A Desk user must be able to authenticate locally without creating a password.');
 session_id($cookies['amv_portale']);session_start();
 $_SESSION['staff_authenticated_at']=time()-ADMIN_MFA_LIFETIME-1;
 session_write_close();
 $sessionLink='/accedi/social/collega-operatore';
 expectOperator($request($sessionLink)[0]===403&&!one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$localDesk]),
  'An old local session must not prove control of an operator.');
 $cookies=[];
 expectOperator($redirectsTo($codeLogin('/area-operativa/accedi','session-desk@example.test'),'/area-operativa'),
  'The operator must be able to renew a local session.');
 $sessionPage=$request($sessionLink,null,$oidcAddress);
 expectOperator($sessionPage[0]===200&&!str_contains($sessionPage[1],'name="password"')&&
  preg_match('/name=reference value="([a-f0-9]{48})"/',$sessionPage[1],$match)===1,
  'A recent local Desk session must allow provider linking without a password.');
 $sessionStart=$request('/accedi/social/inizia',['csrf'=>$csrf($sessionPage),'provider'=>'google','action'=>'staff-link',
  'source'=>'participant-oidc-staff-link','reference'=>$match[1]],$oidcAddress);
 $sessionLocations=array_values(array_filter($sessionStart[2],static fn($h)=>str_starts_with($h,'Location: ')));
 expectOperator($sessionStart[0]===302&&count($sessionLocations)===1,'The Desk link must start provider authorization.');
 parse_str((string)parse_url(substr($sessionLocations[0],10),PHP_URL_QUERY),$sessionParams);
 expectOperator(($sessionParams['prompt']??null)==='login'&&($sessionParams['max_age']??null)==='0',
  'An existing local session must still require recent provider authentication.');
 $sessionCallback=$request('/accedi/social/google/callback?'.http_build_query([
  'state'=>$sessionParams['state'],'code'=>'session-desk']),null,$oidcAddress);
 expectOperator($redirectsTo($sessionCallback,'/area-operativa')&&
  one('SELECT 1 FROM staff_portal_links WHERE user_id=? AND portal_account_id=?',[$localDesk,$deskAccount])&&
  one('SELECT password_hash FROM users WHERE id=?',[$localDesk])['password_hash']===null,
  'The recent independently authenticated Desk session and provider must bind the existing IDs without a password.');
 query('DELETE FROM login_limits WHERE key=?',[hash('sha256','participant-oidc-ip|127.0.0.1')]);
 query('DELETE FROM login_limits WHERE key=?',[hash('sha256','admin-mfa-ip|127.0.0.1')]);
 $historical=one("INSERT INTO users(name,email,password_hash,admin,active)
  VALUES('Historical Admin','staff-history@example.test',?,true,true) RETURNING id",[$hash]);
 $historicalAccount=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('historical-profile@example.test','Historical','Admin',false) RETURNING id");
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://accounts.google.com','fixture-staff-history')",[$historicalAccount['id']]);
 $historicalBooking=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,portal_account_id)
  VALUES(1,'Historical','Admin','historical-profile@example.test',?,true,?) RETURNING id",
  [str_repeat('d',32),$historicalAccount['id']]);
 $legacyBooking=one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
  VALUES(2,'Legacy','Person','historical-profile@example.test',?,true) RETURNING id",
  [bin2hex(random_bytes(16))]);
 $recovery=[];
 for($i=0;$i<15;$i++)$recovery[]=sprintf('ABCD-EF01-2345-6789-ABCD-EF%02X',$i);
 query('INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes)
  VALUES(?,?,0,CAST(? AS jsonb))',[$historical['id'],sealAdminMfaSecret((int)$historical['id'],str_repeat('s',20)),
   json_encode(array_map('adminMfaTokenHash',$recovery),JSON_THROW_ON_ERROR)]);
 $cookies=[];
 $historyLogin=$request($adminPath,['csrf'=>$csrf($request($adminPath)),
  'email'=>'staff-history@example.test','password'=>$password]);
 expectOperator($redirectsTo($historyLogin,$mfaPath)&&$submitMfa(['code'=>$recovery[0]])[0]===303,
  'An existing local admin must still log in with password and MFA.');
 expectOperator(str_contains($request('/area-operativa')[1],'in attesa di un profilo partecipante verificato'),
  'An unlinked administrator must see that automatic registrations are pending.');
 $linkPath='/accedi/social/collega-operatore';
 $wrongPassword=$request($linkPath);
 expectOperator($request($linkPath,['csrf'=>$csrf($wrongPassword),'password'=>'wrong password'])[0]===403&&
  one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$historical['id']])===null,
  'An incorrect operator password must not start linking.');
 $reauth=static function(string $recoveryCode)use($request,$csrf,$redirectsTo,$linkPath,$mfaPath,$password): void {
  $page=$request($linkPath);
  expectOperator($redirectsTo($request($linkPath,['csrf'=>$csrf($page),'password'=>$password]),$mfaPath)&&
   $request('/amministrazione')[0]===303,'Linking must require a fresh password and block admin access during MFA.');
  $form=$request($mfaPath);
  expectOperator($redirectsTo($request($mfaPath,['csrf'=>$csrf($form),'code'=>$recoveryCode]),$linkPath),
   'Fresh MFA must precede the provider-link attempt.');
 };
 $startLink=static function(string $code,string $provider='google')use($request,$csrf,$oidcAddress,$linkPath): array {
  $page=$request($linkPath,null,$oidcAddress);
  expectOperator(preg_match('/name=reference value="([a-f0-9]{48})"/',$page[1],$match)===1,
   'The link form must contain the flow-bound reference.');
  $start=$request('/accedi/social/inizia',['csrf'=>$csrf($page),'provider'=>$provider,'action'=>'staff-link',
   'source'=>'participant-oidc-staff-link','reference'=>$match[1]],$oidcAddress);
  $locations=array_values(array_filter($start[2],static fn($h)=>str_starts_with($h,'Location: ')));
  expectOperator($start[0]===302&&count($locations)===1,'The link flow must start provider authorization.');
  parse_str((string)parse_url(substr($locations[0],10),PHP_URL_QUERY),$params);
  expectOperator(($params['prompt']??null)==='login'&&($params['max_age']??null)==='0',
   'The link flow must request fresh provider authentication.');
  expectOperator($provider==='google'?
   json_decode($params['claims']??'',true)===['id_token'=>['auth_time'=>['essential'=>true]]]:
   !isset($params['claims']),'Only Google staff-link requests must explicitly request auth_time.');
  if($code==='staff-missing-context')
   query("UPDATE portal_oidc_attempts SET return_context=return_context-'started_at' WHERE state_hash=?",
    [hash('sha256',$params['state'])]);
  $response=$code==='staff-request-error'?
   ['state'=>$params['state'],'error'=>'invalid_request','error_description'=>'synthetic-secret']:
   ['state'=>$params['state'],'code'=>$code==='staff-missing-context'?'staff-history':$code];
  $path='/accedi/social/'.$provider.'/callback?'.http_build_query($response);
  return [$request($path,null,$oidcAddress),$path];
 };
 $beforePeople=(int)one('SELECT count(*) AS n FROM people WHERE portal_account_id=?',[$historicalAccount['id']])['n'];
 $beforeTokens=(int)one('SELECT count(*) AS n FROM operator_tokens')['n'];
 foreach([['google','staff-stale','auth_time_stale',1],['google','staff-missing','auth_time_missing',8],
  ['google','staff-malformed','auth_time_invalid_type',9],['google','staff-future','auth_time_future',10],
  ['microsoft','staff-missing','auth_time_missing',11],['linkedin','staff-missing','auth_time_missing',12],
  ['google','staff-missing-context','invalid_link_context',14]]
  as [$provider,$code,$reason,$recoveryIndex]){
  query('DELETE FROM login_limits WHERE key=?',[hash('sha256','admin-mfa-account|'.$historical['id'])]);
  $reauth($recovery[$recoveryIndex]);
  [$rejected]=$startLink($code,$provider);
  session_id($cookies['amv_portale']);
  session_start();
  $localSession=(int)($_SESSION['uid']??0)===(int)$historical['id']&&
   !isset($_SESSION['staff_oidc'])&&!isset($_SESSION['participant'])&&!isset($_SESSION['admin_mfa_pending']);
  session_write_close();
  expectOperator($rejected[0]===403&&str_contains($rejected[1],'verifica assistita')&&$localSession&&
   one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$historical['id']])===null&&
   (int)one('SELECT count(*) AS n FROM people WHERE portal_account_id=?',[$historicalAccount['id']])['n']===$beforePeople&&
   (int)one('SELECT count(*) AS n FROM operator_tokens')['n']===$beforeTokens,
   'Invalid auth_time must not create links, federated sessions or registrations, and must preserve local access.');
  expectOperator(str_contains((string)file_get_contents($sessionDir.'/oidc-server.log'),
   'AMV OIDC staff link: provider='.$provider.' outcome=rejected reason='.$reason),
   'The callback must log only a sanitized rejection reason.');
 }
 query('DELETE FROM login_limits WHERE key=?',[hash('sha256','admin-mfa-account|'.$historical['id'])]);
 $reauth($recovery[13]);
 [$requestError]=$startLink('staff-request-error');
 $diagnostics=array_filter(explode("\n",(string)file_get_contents($sessionDir.'/oidc-server.log')),
  static fn(string $line): bool=>str_contains($line,'AMV OIDC staff link:'));
 expectOperator($redirectsTo($requestError,'/area-operativa')&&
  str_contains($request('/area-operativa')[1],'verifica assistita')&&
  one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$historical['id']])===null&&
  (int)one('SELECT count(*) AS n FROM people WHERE portal_account_id=?',[$historicalAccount['id']])['n']===$beforePeople&&
  str_contains(implode("\n",$diagnostics),'provider=google outcome=rejected reason=authorization_invalid_request')&&
  !str_contains(implode("\n",$diagnostics),'synthetic-secret'),
  'Provider authorization errors must preserve accounts, offer help and log no provider-supplied descriptions.');
 session_id($cookies['amv_portale']);
 session_start();
 $binding=$_SESSION['participant_oidc_binding'];
 session_write_close();
 query('DELETE FROM login_limits WHERE key=?',[hash('sha256','participant-oidc-session|'.$binding)]);
 query('DELETE FROM login_limits WHERE key=?',[hash('sha256','admin-mfa-account|'.$historical['id'])]);
 $reauth($recovery[2]);
 [$linked,$replay]=$startLink('staff-history');
 expectOperator($redirectsTo($linked,'/area-operativa')&&
  one('SELECT 1 FROM staff_portal_links WHERE user_id=? AND portal_account_id=?',
   [$historical['id'],$historicalAccount['id']])!==null&&
  flag(one('SELECT admin_staff FROM people WHERE id=?',[$historicalBooking['id']])['admin_staff'])&&
  one('SELECT portal_account_id FROM people WHERE id=?',[$legacyBooking['id']])['portal_account_id']===null,
  'Fresh password, local MFA and provider authentication must bind both existing IDs.');
 $areas=$request('/area-operativa');
 expectOperator(str_contains($areas[1],'verifica assistita')&&str_contains($areas[1],'Other')&&
  str_contains($areas[1],'Riprova iscrizioni automatiche'),
  'A conflicting legacy booking must remain visible and retryable after linking.');
 expectOperator($redirectsTo($request('/area-operativa',[
  'csrf'=>$csrf($areas),'action'=>'retry-admin-enrollments',
 ]),'/area-operativa')&&one('SELECT portal_account_id FROM people WHERE id=?',[$legacyBooking['id']])['portal_account_id']===null,
  'Retrying an unresolved conflict must preserve the legacy booking.');
 query("UPDATE people SET email='resolved-legacy@example.test' WHERE id=?",[$legacyBooking['id']]);
 $areas=$request('/area-operativa');
 expectOperator($redirectsTo($request('/area-operativa',[
  'csrf'=>$csrf($areas),'action'=>'retry-admin-enrollments',
 ]),'/area-operativa')&&one('SELECT 1 FROM people WHERE event_id=2 AND portal_account_id=? AND admin_staff',
  [$historicalAccount['id']])!==null,
  'Retrying after assisted resolution must recover the missing registration.');
 expectOperator($request($replay,null,$oidcAddress)[0]===303&&
  (int)one('SELECT count(*) AS n FROM staff_portal_links WHERE user_id=?',[$historical['id']])['n']===1,
  'Replaying a callback must not create another link.');
 $originalLink=one('SELECT id FROM staff_portal_links WHERE user_id=?',[$historical['id']])['id'];
 $reauth($recovery[3]);
 [$repeated]=$startLink('staff-history');
 expectOperator($redirectsTo($repeated,'/area-operativa')&&
  one('SELECT id FROM staff_portal_links WHERE user_id=?',[$historical['id']])['id']===$originalLink,
  'Repeating a verified link must preserve the existing relationship.');
 $otherStaff=one("INSERT INTO users(name,email,password_hash,admin,active)
  VALUES('Other Admin','other-staff@example.test',?,true,true) RETURNING id",[$hash]);
 $otherAccount=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('staff-conflict@example.test','Other','Person',false) RETURNING id");
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://accounts.google.com','fixture-staff-conflict')",[$otherAccount['id']]);
 query('INSERT INTO staff_portal_links(portal_account_id,user_id) VALUES(?,?)',[$otherAccount['id'],$otherStaff['id']]);
 $reauth($recovery[4]);
 [$conflict]=$startLink('staff-conflict');
 expectOperator($conflict[0]===400&&
  one('SELECT id FROM staff_portal_links WHERE user_id=?',[$historical['id']])['id']===$originalLink&&
  one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=? AND user_id=?',[$otherAccount['id'],$otherStaff['id']])!==null,
  'A profile already linked elsewhere must leave both existing links unchanged.');
 expectOperator($redirectsTo($callbackFlow('google','staff-history-no-auth'),$mfaPath)&&
  $request('/amministrazione')[0]===303&&$request('/amministrazione/backup/stato')[0]===303&&
  $submitMfa(['code'=>$recovery[5]])[0]===303&&$request('/amministrazione')[0]===200&&
  str_contains($request('/i-miei-eventi')[1],'href="/amministrazione"')&&
  one('SELECT 1 FROM people WHERE id=? AND portal_account_id=?',[$historicalBooking['id'],$historicalAccount['id']])!==null&&
  password_verify($password,one('SELECT password_hash FROM users WHERE id=?',[$historical['id']])['password_hash']),
  'A linked historical admin must keep both IDs, password and booking, and complete local MFA even without auth_time.');
 query('DELETE FROM staff_portal_links WHERE user_id=?',[$historical['id']]);
 expectOperator($request('/amministrazione')[0]===303&&$request('/amministrazione/backup/stato')[0]===303,
  'Revoking the explicit link must immediately end federated admin access.');
 query('INSERT INTO staff_portal_links(portal_account_id,user_id) VALUES(?,?)',[$historicalAccount['id'],$historical['id']]);
 expectOperator($redirectsTo($callbackFlow('google','staff-history'),$mfaPath)&&
  $submitMfa(['code'=>$recovery[6]])[0]===303&&$request('/amministrazione')[0]===200,
  'A re-established link requires a new provider login and local MFA.');
 query('UPDATE users SET admin=false WHERE id=?',[$historical['id']]);
 expectOperator($request('/amministrazione')[0]===303&&$request('/amministrazione/backup/stato')[0]===303,
  'Revoking the role must immediately end federated admin access.');
 query('UPDATE users SET admin=true WHERE id=?',[$historical['id']]);
 expectOperator($request('/amministrazione')[0]===303,
  'Restoring a role must not revive the invalidated federated session.');
 $linkedinAccount=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('staff-linkedin@example.test','LinkedIn','Admin',false) RETURNING id");
 $linkedinStaff=one("INSERT INTO users(name,email,admin,active)
  VALUES('LinkedIn Admin','staff-linkedin@example.test',true,true) RETURNING id");
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'linkedin','https://www.linkedin.com/oauth','fixture-staff-linkedin')",[$linkedinAccount['id']]);
 query('INSERT INTO staff_portal_links(portal_account_id,user_id) VALUES(?,?)',[$linkedinAccount['id'],$linkedinStaff['id']]);
 query('INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes)
  VALUES(?,?,0,CAST(? AS jsonb))',[$linkedinStaff['id'],sealAdminMfaSecret((int)$linkedinStaff['id'],str_repeat('l',20)),
   json_encode([adminMfaTokenHash($recovery[7])],JSON_THROW_ON_ERROR)]);
 expectOperator($redirectsTo($callbackFlow('linkedin','staff-linkedin'),$mfaPath)&&
  $request('/amministrazione/backup/stato')[0]===303&&
  $submitMfa(['code'=>$recovery[7]])[0]===303&&$request('/amministrazione')[0]===200,
  'LinkedIn staff must also complete local MFA before administrative access.');
 $dryRun=proc_open([PHP_BINARY,__DIR__.'/../app/reconcile-staff-dry-run.php'],
  [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$dryPipes);
 expectOperator(is_resource($dryRun),'The reconciliation dry-run must start.');
 $dryOutput=stream_get_contents($dryPipes[1]);fclose($dryPipes[1]);
 $dryError=stream_get_contents($dryPipes[2]);fclose($dryPipes[2]);
 $dryStatus=proc_close($dryRun);
 $dryReport=json_decode($dryOutput,true);
 expectOperator($dryStatus===0&&is_array($dryReport)&&($dryReport['schema_version']??null)===29&&
  ($dryReport['counts']['automatic']??null)===0&&($dryReport['counts']['linked']??0)>0,
  'The configured dry-run must return a read-only schema-27 report: '.$dryError);
 query('UPDATE portal_oidc_settings SET enabled=false,allow_registration=false WHERE singleton');
 query("UPDATE portal_oidc_provider_settings SET enabled=false WHERE provider='microsoft'");
 $cookies=[];
 expectOperator($redirectsTo($codeLogin('/accedi','merge-flow@example.test'),'/i-miei-eventi'),
  'An account linked to a social provider must still be able to sign in with email and OTP.');
 $cookies=[];
 expectOperator(file_put_contents(PARTICIPANT_MAIL,"<?php return ['mode'=>'off'];",LOCK_EX)!==false,'Cannot disable email in test.');
 $signup='/accedi/registrati';
 $form=$request($signup);
 $portalSignup=$request($signup,[
  'csrf'=>$csrf($form),'email'=>'collaudo-portal@example.test','first_name'=>'New',
  'last_name'=>'Participant','password'=>$password,
 ]);
 expectOperator($redirectsTo($portalSignup,'/eventi'),'A new portal account in Collaudo must land on the events catalog: '.json_encode($portalSignup[2]));
 $cookies=[];
 $directEmail='direct-signup@example.test';
 $enrol='/eventi/event/iscriviti';
 expectOperator($redirectsTo($request($enrol),'/accedi'),'A new participant must start from event sign-in.');
 $form=$request($signup);
 expectOperator(preg_match('/name=signup_context value="([^"]+)"/',$form[1],$signupContext)===1&&
  str_contains($form[1],'name="password"'),'Collaudo signup must ask for a password and keep the event context.');
 $details=['csrf'=>$csrf($form),'signup_context'=>$signupContext[1],
  'password'=>$password,'first_name'=>'New','last_name'=>'Participant'];
 expectOperator($redirectsTo($request($signup,$details+['email'=>'verify@example.test']),'/accedi')&&
  $enterEmail('/accedi','verify@example.test')[0]===503&&
  $enterEmail('/desk/event/accedi','desk@example.test')[0]===503,
  'Collaudo must not grant a password to existing email-only participants or operators.');
 $form=$request($signup);
 expectOperator($redirectsTo($request($signup,['csrf'=>$csrf($form)]+$details+['email'=>$directEmail]),$enrol),
  'A new participant must be able to create a Collaudo account from an event without a code.');
 $form=$request($enrol);
 expectOperator(preg_match('/name=registration_fields_version value="([^"]+)"/',$form[1],$version)===1&&
  $redirectsTo($request($enrol,['csrf'=>$csrf($form),'registration_fields_version'=>$version[1]]),'/i-miei-eventi/event'),
  'The Collaudo participant must be able to confirm the event booking.');
 $directAccount=one('SELECT id,password_hash,email_unverified FROM portal_accounts WHERE identity_email=?',[$directEmail]);
 $booking=one('SELECT id,badge FROM people WHERE event_id=1 AND portal_account_id=? AND registered',[$directAccount['id']]);
 expectOperator(flag($directAccount['email_unverified'])&&password_verify($password,$directAccount['password_hash'])&&
  $booking!==null&&!one('SELECT 1 FROM mail_outbox WHERE recipient=?',[$directEmail]),
  'Cleartext credentials must not be stored and no email may be queued for the new unverified participant.');
 $cookies=[];
 expectOperator($redirectsTo($enterEmail('/accedi',$directEmail),$passwordStep)&&
  $request($passwordStep,['csrf'=>$csrf($request($passwordStep)),'password'=>'Incorrect1!'])[0]===403&&
  $redirectsTo($request($passwordStep,['csrf'=>$csrf($request($passwordStep)),'password'=>$password]),$home),
  'Only the correct Collaudo password must allow a new session while email is off.');
 $directCookies=$cookies;
 $cookies=[];
 $organizerEmail='organizer@example.test';
 $organizer=one("INSERT INTO users(name,email,password_hash) VALUES('Organizer',?,?) RETURNING id",[$organizerEmail,$hash]);
 query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,1)',[$organizer['id']]);
 $organizerLogin='/area-operativa/accedi';
 $organizerArea='/area-operativa/eventi';
 expectOperator($redirectsTo($enterEmail($organizerLogin,$organizerEmail),$passwordStep)&&
  $redirectsTo($request($passwordStep,['csrf'=>$csrf($request($passwordStep)),'password'=>$password]),$mfaPath)&&
  $request($organizerArea)[0]===303,
  'With Exchange off, an Organizer can use a password but must complete MFA before accessing assigned events.');
 $setup=$submitMfa(['code'=>$provisionedCode()]);
 expectOperator($setup[0]===200&&str_contains($setup[1],'Verifica configurata')&&
  $submitMfa([])[0]===303&&$request($organizerArea)[0]===200&&$request('/amministrazione')[0]===403,
  'Enrolling the authenticator must grant Organizer access without granting platform administration.');
 $cookies=[];
 expectOperator(file_put_contents(PARTICIPANT_MAIL,"<?php return ['mode'=>'graph'];",LOCK_EX)!==false,'Cannot restore test mail mode.');
 $cookies=$directCookies;
 expectOperator($redirectsTo($request($home),'/accedi')&&
  $redirectsTo($codeLogin('/accedi',$directEmail),$home)&&
  one('SELECT email_unverified,password_hash FROM portal_accounts WHERE id=?',[$directAccount['id']])===
  ['email_unverified'=>false,'password_hash'=>null]&&
  one('SELECT id,badge FROM people WHERE event_id=1 AND portal_account_id=? AND registered',[$directAccount['id']])===$booking,
  'Exchange must require only the code, retire the temporary password and preserve the original booking and badge.');
 $cookies=[];
 expectOperator($redirectsTo($enterEmail('/accedi','verify@example.test'),$verify),'The participant must be sent to the code form.');
 query("UPDATE mail_outbox SET state='failed',payload=NULL WHERE recipient='verify@example.test' AND kind='code'");
 $failedMail=$request($verify);
 expectOperator($failedMail[0]===503&&str_contains($failedMail[1],'Richiedi un nuovo codice')&&
  !str_contains($failedMail[1],'name="password"'),'Failed delivery must offer a new code, not a password.');

 $passwordSetup='/accedi/password/operativa';
 $passwordSetupCode=$passwordSetup.'/codice';
 $enrol='/eventi/other-event/iscriviti?invito=spk12';
 foreach([
  'desk'=>['/desk/event/accedi?torna=desk-fast','/desk/event/scansione-rapida',null],
  'stand'=>['/sponsor/event?torna-stand=1','/sponsor/event/stand/1',null],
  'enrol'=>['/accedi',$enrol,null],
  'enrol-archived'=>['/accedi',$home,'non è più disponibile'],
  'enrol-closed'=>['/accedi',$home,'Iscrizioni chiuse'],
  'enrol-replaced'=>['/accedi',$home,'è stato sostituito'],
  'revoked'=>['/sponsor/event?torna-stand=1','/area-operativa',null],
  'other-account'=>['/desk/event/accedi?torna=desk-fast','/area-operativa',null],
 ] as $scenario=>[$entryPoint,$destination,$notice]){
  $cookies=[];
  $email='first-password-'.$scenario.'@example.test';
  $operator=one("INSERT INTO users(name,email) VALUES('Pending Organizer',?) RETURNING id",[$email]);
  query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,1)',[$operator['id']]);
  if(in_array($scenario,['stand','revoked'],true))
   query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,1)',[$operator['id']]);
  if(str_starts_with($scenario,'enrol'))
   expectOperator($redirectsTo($request($enrol),$entryPoint),'The invitation must start participant sign-in.');
  expectOperator($redirectsTo($enterEmail($entryPoint,$email),$passwordSetup)&&
   $redirectsTo($enterEmail($passwordSetup,$email),$passwordSetupCode),
   'A pending Organizer must be asked to verify their email before setting a password.');
  $configured=$request($passwordSetupCode,['csrf'=>$csrf($request($passwordSetupCode)),
   'code'=>operatorQueuedCode($email),'password'=>$password]);
  $loginEmail=$email;
  if($scenario==='other-account'){
   $loginEmail='different-organizer@example.test';
   $different=one("INSERT INTO users(name,email,password_hash) VALUES('Different Organizer',?,?) RETURNING id",[$loginEmail,$hash]);
   query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,1)',[$different['id']]);
  }
  expectOperator($redirectsTo($configured,$organizerLogin)&&!isset($cookies['amv_operatore'])&&
   $redirectsTo($enterEmail($organizerLogin,$loginEmail),$passwordStep)&&
   $redirectsTo($request($passwordStep,['csrf'=>$csrf($request($passwordStep)),'password'=>$password]),$mfaPath)&&
   !isset($cookies['amv_operatore']),
   'First password setup must still require the generic login, new password and Authenticator.');
  if($scenario==='revoked')query('DELETE FROM sponsor_users WHERE user_id=?',[$operator['id']]);
  expectOperator($submitMfa(['code'=>$provisionedCode()])[0]===200,'The operator must complete Authenticator setup.');
  match($scenario){
   'enrol-archived'=>query('UPDATE events SET archived=true WHERE id=2'),
   'enrol-closed'=>query("UPDATE events SET registrations_close_at=now()-interval '1 minute' WHERE id=2"),
   'enrol-replaced'=>query("UPDATE event_registration_links SET token='spk34' WHERE event_id=2 AND token='spk12'"),
   default=>null,
  };
  expectOperator($redirectsTo($submitMfa([]),$destination),
   'After MFA, resume '.$scenario.' only for the same account and an authorized destination.');
  if($notice!==null){
   $landing=$request($home);
   expectOperator($landing[0]===200&&str_contains($landing[1],$notice)&&
    !str_contains($request($home)[1],$notice),'My events must explain once why '.$scenario.' could not resume.');
  }
  match($scenario){
   'enrol-archived'=>query('UPDATE events SET archived=false WHERE id=2'),
   'enrol-closed'=>query('UPDATE events SET registrations_close_at=NULL WHERE id=2'),
   'enrol-replaced'=>query("UPDATE event_registration_links SET token='spk12' WHERE event_id=2 AND token='spk34'"),
   default=>null,
  };
 }

 $cookies=[];
 $agenda=json_encode(['rooms'=>[['id'=>1,'name'=>'Sala Cloud']]],JSON_THROW_ON_ERROR);
 $roomEvent=one("INSERT INTO events(title,slug,venue,description,start_at,end_at,sessionize_id,agenda)
  VALUES('Room QR','room-qr','Venue','',now(),now()+interval '1 day','source',CAST(? AS jsonb)) RETURNING *",[$agenda]);
 $roomEventId=(int)$roomEvent['id'];
 query("INSERT INTO gamification_settings(event_id,enabled,room_source,room_ids) VALUES(?,true,'source','[\"1\"]')",[$roomEventId]);
 $roomEmail='room-participant@example.test';
 $roomAccount=one('INSERT INTO portal_accounts(email,password_hash) VALUES(?,?) RETURNING id',[$roomEmail,$hash]);
 query("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,checked_in,portal_account_id)
  VALUES(?,'Room','Participant',?,?,true,now(),?)",[$roomEventId,$roomEmail,bin2hex(random_bytes(16)),$roomAccount['id']]);
 $roomPath='/i-miei-eventi/partecipazione/sala?'.http_build_query(['e'=>$roomEventId,'sala'=>gamificationRoomCode($roomEvent,'1')]);
 $roomBalance='/i-miei-eventi/room-qr/saldo-punti';
 $beforeSignIn=time();
 expectOperator($redirectsTo($request($roomPath),'/accedi')&&
  $redirectsTo($codeLogin('/accedi',$roomEmail),$roomPath),
  'Opening a room QR while logged out must restore the exact room URL after sign-in.');
 $afterSignIn=time();
 session_id($cookies['amv_portale']);
 session_start();
 $expiry=$_SESSION['participant']['expires'];
 expectOperator($expiry>=$beforeSignIn+43200&&$expiry<=$afterSignIn+43200,'Attendee sign-in starts a 12-hour window.');
 $_SESSION['participant']['expires']=time()+60;
 session_write_close();
 expectOperator(touch($sessionDir.'/sess_'.$cookies['amv_portale'],time()-43140),'Cannot age the session file.');
 $beforeActivity=time();
 $roomForm=$request($roomPath);
 $afterActivity=time();
 session_start();
 $expiry=$_SESSION['participant']['expires'];
 session_write_close();
 expectOperator($expiry>=$beforeActivity+43200&&$expiry<=$afterActivity+43200,
  'Opening a room QR while signed in must preserve an almost 12-hour-old PHP session and renew its expiry.');
 expectOperator(str_contains($roomForm[1],'Sala Cloud')&&
  $redirectsTo($request($roomPath,['csrf'=>$csrf($roomForm)]),$roomBalance)&&
  str_contains($request($roomBalance)[1],'Tutte per uno')&&
  one("SELECT 1 FROM gamification_points WHERE event_id=? AND kind='mission' AND target='all_rooms'",[$roomEventId])!==null,
  'The room confirmation must record the visit and redirect to the updated balance.');
 $leaderboard=$request($roomBalance.'/classifica');
 expectOperator(substr_count($leaderboard[1],'href="'.$roomBalance.'"')===1&&
  str_contains($leaderboard[1],'href="'.$roomBalance.'" aria-current=page>Saldo punti</a>'),
  'The points tab must be the only link back to the balance from the leaderboard.');
 expectOperator($leaderboard[0]===200&&str_contains($leaderboard[1],'Room Participant (tu)')&&
  !str_contains($leaderboard[1],'name=join')&&!str_contains($leaderboard[1],'La partecipazione alla classifica')&&
  !str_contains($leaderboard[1],'Chi ottiene punti entra automaticamente in classifica')&&
  $request($roomBalance.'/classifica',['csrf'=>$csrf($roomForm),'join'=>'0'])[0]===405,
  'The leaderboard lists the participant automatically and does not accept opt-out requests.');
 session_start();
 $_SESSION['participant']['expires']=time();
 session_write_close();
 expectOperator($redirectsTo($request($roomPath),'/accedi'),'Activity must not revive an expired attendee session.');
 expectOperator($redirectsTo($codeLogin('/accedi',$roomEmail),$roomPath),
  'Sign in again before checking event feedback.');

 $feedbackPath='/i-miei-eventi/room-qr/feedback';
 expectOperator(!str_contains($request('/i-miei-eventi')[1],$feedbackPath),'Disabled feedback must not appear in My events.');
 query("UPDATE events SET feedback_enabled=true,start_at=now()-interval '119 minutes' WHERE id=?",[$roomEventId]);
 expectOperator(!str_contains($request('/i-miei-eventi')[1],$feedbackPath)&&$request($feedbackPath)[0]===404,
  'The link and direct page must remain unavailable before the two-hour default threshold.');
 query("UPDATE events SET start_at=now()-interval '2 hours' WHERE id=?",[$roomEventId]);
 expectOperator($request($feedbackPath)[0]===200,'Feedback must open at the default threshold while the event is in progress.');
 query("UPDATE events SET feedback_delay_minutes=30,start_at=now()-interval '29 minutes' WHERE id=?",[$roomEventId]);
 expectOperator($request($feedbackPath)[0]===404,'A custom delay must defer access until its own threshold.');
 query("UPDATE events SET start_at=now()-interval '30 minutes' WHERE id=?",[$roomEventId]);
 query('UPDATE people SET checked_in=NULL WHERE event_id=?',[$roomEventId]);
 expectOperator(!str_contains($request('/i-miei-eventi')[1],$feedbackPath),'Participants without check-in must not see the feedback link.');
 query('UPDATE people SET checked_in=now() WHERE event_id=?',[$roomEventId]);
 expectOperator(str_contains($request('/i-miei-eventi')[1],$feedbackPath.'">Lascia un feedback')&&
  str_contains($request('/i-miei-eventi/room-qr')[1],$feedbackPath.'">Lascia un feedback'),
  'Checked-in attendees can open feedback directly from the event list and booking details.');
 $feedbackPage=$request($feedbackPath);
 $feedbackFields=['csrf'=>$csrf($feedbackPage),'location_rating'=>'5','organization_rating'=>'3','sessions_rating'=>'2'];
 expectOperator(!str_contains($feedbackPage[1],'name="rating"')&&str_contains($feedbackPage[1],'Catering e servizio')&&
  $request($feedbackPath,$feedbackFields)[0]===400&&
  $request($feedbackPath,$feedbackFields+['catering_rating'=>'6'])[0]===400,
  'Every feedback dimension is required and must be rated from 1 to 5.');
 expectOperator($redirectsTo($request($feedbackPath,$feedbackFields+['catering_rating'=>'1']),$feedbackPath)&&
  $redirectsTo($request($feedbackPath,$feedbackFields+['catering_rating'=>'4','comment'=>'Updated']),$feedbackPath),
  'Participants can save and update the four category ratings during an event.');
 $feedback=one('SELECT rating,location_rating,organization_rating,sessions_rating,catering_rating,comment FROM event_feedback WHERE event_id=?',[$roomEventId]);
 expectOperator($feedback['rating']===null&&(int)$feedback['location_rating']===5&&(int)$feedback['organization_rating']===3&&
  (int)$feedback['sessions_rating']===2&&(int)$feedback['catering_rating']===4&&$feedback['comment']==='Updated'&&
  preg_match('~<select name="catering_rating" required>[^<]*(?:<option[^>]*>[^<]*</option>)*<option selected>4</option>~',
   $request($feedbackPath)[1])===1&&
  (int)one("SELECT sum(points) AS total FROM gamification_points WHERE event_id=? AND kind='feedback'",[$roomEventId])['total']===10,
  'The saved ratings are displayed on return and updating them does not grant another feedback award.');
 query("UPDATE events SET feedback_delay_minutes=120,end_at=now()-interval '1 minute' WHERE id=?",[$roomEventId]);
 expectOperator($request($feedbackPath)[0]===200,'Feedback stays available when a short event ends before its threshold.');

 if(getenv('EVENTIZER_TEST_BROWSER')==='1'){
  $browserBadges=[str_repeat('d',32),str_repeat('e',32),str_repeat('9',32)];
  foreach($browserBadges as $browserBadge)
   query("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
    VALUES(1,'Mobile','Participant',?,?,true)",[$browserBadge.'@example.test',$browserBadge]);
  $browser=proc_open(['node',__DIR__.'/operator-session-mobile.cjs','http://'.$address,$sessionDir,PHP_BINARY,...$browserBadges],
   [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes);
  expectOperator(is_resource($browser)&&proc_close($browser)===0,'Mobile browser check failed.');
  expectOperator((int)one("SELECT count(*) AS n FROM audit WHERE action='desk-checkin'")['n']===5&&
   (int)one("SELECT count(*) AS n FROM desk_scan_receipts WHERE outcome<>'invalid_time'")['n']===5,'All mobile scans must be recorded once, by the original operator.');
 }
 echo "Operator HTTP integration checks passed.\n";
}catch(Throwable $error){
 if(is_file($sessionDir.'/server.log'))fwrite(STDERR,file_get_contents($sessionDir.'/server.log'));
 throw $error;
}finally{
 if(is_resource($oidcServer)){proc_terminate($oidcServer);proc_close($oidcServer);}
 if(is_resource($server)){proc_terminate($server);proc_close($server);}
 if(is_file(STATE))unlink(STATE);
 if(is_file(PARTICIPANT_MAIL))unlink(PARTICIPANT_MAIL);
 if(is_dir($oidcWebRoot)){
  foreach(['index.php','app','oidc-client.php'] as $fixture)
   if(file_exists($oidcWebRoot.'/'.$fixture)||is_link($oidcWebRoot.'/'.$fixture))unlink($oidcWebRoot.'/'.$fixture);
  rmdir($oidcWebRoot);
 }
 foreach(new FilesystemIterator($sessionDir) as $entry)unlink($entry->getPathname());
 rmdir($sessionDir);
}
