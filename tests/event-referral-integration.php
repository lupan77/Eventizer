<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','access','account-schema','migrations','event-registration','events','event-operations','event-services',
 'mail-transport','mail-queue','tickets','participants','participant-profile','participant-booking','manage','navigation',
 'appearance','public','pwa','seo'] as $file)require_once __DIR__.'/../app/'.$file.'.php';

function checkReferral(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkReferral(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$cfg=['secret'=>str_repeat('a',64)];
$portalSchemaReady=true;
$_SERVER['SCRIPT_NAME']='/index.php';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['HTTPS']='on';
$_SESSION=[];
if(isset($argv[1])){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 if($argv[1]==='report'){
  $route='admin-event-referral';
  $area='admin';
  $_GET['e']=$argv[2];
  $actor=one('SELECT id,version FROM users WHERE email=?',[$argv[3]]);
  $_SESSION=['uid'=>$actor['id'],'version'=>$actor['version'],'admin_mfa_verified'=>true];
  $mode=$argv[4]??'ranking';
  if($mode==='confirm')$_GET['azzera']='1';
  $isPost=in_array($mode,['unconfirmed','reset'],true);
  if($isPost)$_SERVER['REQUEST_METHOD']='POST';
  if($mode==='reset')$_POST['action']='reset';
  management($route,$isPost);
 }else{
  if($argv[1]==='session-click'){
   session_id($argv[6]);
   session_start();
  }
  $_SERVER['REQUEST_URI']=$argv[2];
  $_SERVER['REMOTE_ADDR']=$argv[3];
  $visit=$argv[5]??'?1';
  if($visit==='?1')$_SERVER['HTTP_SEC_FETCH_USER']='?1';
  if(in_array($visit,['navigation','prefetch','iframe'],true)){
   $_SERVER['HTTP_SEC_FETCH_MODE']='navigate';
   $_SERVER['HTTP_SEC_FETCH_DEST']=$visit==='iframe'?'iframe':'document';
  }
  if($visit==='prefetch')$_SERVER['HTTP_SEC_PURPOSE']='prefetch;prerender';
  $_COOKIE=[EVENT_REFERRAL_COOKIE=>$argv[4]];
  [$route,$params]=requestRoute();
  checkReferral($route==='event-referral','The referral must use the public referral route.');
  bindRoute($params);
  eventReferral(id('e'),$params['ref']);
 }
 exit;
}

function referralRequest(string ...$args): string {
 $process=proc_open([PHP_BINARY,'-d','display_errors=stderr',__FILE__,...$args],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkReferral(is_resource($process),'Starting the referral request failed.');
 $output=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $errors=stream_get_contents($pipes[2]);fclose($pipes[2]);
 checkReferral(proc_close($process)===0&&$errors==='', 'Referral request failed: '.$errors);
 return $output;
}

checkReferral(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$id=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published)
 VALUES('Contest','contest','Venue','',now()+interval '1 day',now()+interval '2 days',true) RETURNING id")['id'];
$other=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published)
 VALUES('Other','other','Venue','',now()+interval '1 day',now()+interval '2 days',true) RETURNING id")['id'];
query("INSERT INTO users(name,email,admin) VALUES
 ('Admin','admin@example.test',true),('Outsider','outsider@example.test',false)");
$first=str_repeat('a',64);
$second=str_repeat('b',64);
$third=str_repeat('c',64);
$fourth=str_repeat('d',64);
$name='Team è <3';
$path=url('event-referral',['e'=>$id,'ref'=>$name]);
checkReferral($path==='/eventi/contest/ref=Team%20%C3%A8%20%3C3','Referral links must encode a single path segment.');
referralRequest('click',$path,'192.0.2.1',$first,'');
checkReferral(eventReferralRanking($id)===[],'A link preview must not count.');
referralRequest('click',$path,'192.0.2.1',$first);
referralRequest('click','/eventi/contest/ref=altro','192.0.2.2',$first);
referralRequest('click','/eventi/contest/ref=altro','::ffff:192.0.2.1',$second);
referralRequest('click','/eventi/contest/ref=altro','2001:db8:1234::1',$third);
referralRequest('click',$path,'2001:db8:1234::987',$fourth);
referralRequest('click','/eventi/other/ref=altro','192.0.2.1',$first);
checkReferral(array_column(eventReferralRanking($id),'clicks','ref')==[$name=>1,'altro'=>1],
 'Repeats across slugs, IPv4-mapped IPv6 and IPv6 privacy addresses must not count.');
checkReferral(count(eventReferralRanking($other))===1,'Deduplication must be scoped to the event.');

$account=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('contestant@example.test','First','Participant',true) RETURNING *");
$secondAccount=one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('another@example.test','Second','Participant') RETURNING *");
$_POST=['registration_fields_version'=>eventRegistrationFieldVersion('participant',[])];
$_COOKIE=[EVENT_REFERRAL_COOKIE=>$first];
checkReferral(bookEvent($id,$account,$account,true)&&array_sum(array_column(eventReferralRanking($id),'total'))===2,
 'An unverified signup must not score yet.');
query('UPDATE portal_accounts SET email_unverified=false WHERE id=?',[$account['id']]);
checkReferral(bookEvent($id,$secondAccount,$secondAccount,true),'A second account must still be able to register normally.');
checkReferral(eventReferralRanking($id)[0]===['ref'=>$name,'clicks'=>1,'registrations'=>1,'total'=>6],
 'One verified signup adds five points and must rank ahead of the other referral.');
$person=one('SELECT id FROM people WHERE event_id=? AND portal_account_id=?',[$id,$account['id']]);
cancelEventBookings($id,[(int)$person['id']]);
checkReferral(array_sum(array_column(eventReferralRanking($id),'total'))===2,
 'Cancelling the credited signup must remove its five points.');

$report=referralRequest('report',(string)$id,'admin@example.test');
checkReferral(str_contains($report,'>Pubblicazione</a><a ')&&str_contains($report,'aria-current=page>Referral</a>')&&
 str_contains($report,'role=columnheader>Iscritti</th>')&&str_contains($report,'Team è &lt;3'),'The report must render its tab and escape the referral text.');
checkReferral(!str_contains(referralRequest('report',(string)$id,'outsider@example.test'),'role=columnheader>Iscritti</th>'),
 'A staff account without event access must not see the ranking.');

// The browser keeps the portal session cookie, but not the separate referral cookie.
$sessionId=bin2hex(random_bytes(16));
referralRequest('session-click','/eventi/other/ref=sessione','192.0.2.3','','?1',$sessionId);
$_COOKIE=[];
$_SERVER['REMOTE_ADDR']='192.0.2.3';
checkReferral(bookEvent($other,$secondAccount,$secondAccount,true),'A browser without the original session must still be able to register.');
checkReferral(array_sum(array_column(eventReferralRanking($other),'registrations'))===0,
 'An IP match without the original browser or session must not credit a conversion.');
session_id($sessionId);
session_start();
session_regenerate_id(true);
$account=portalAccount($account['email'],false);
setParticipantSession($account);
try{
 checkReferral(bookEvent($other,$account,$account,true)&&
  eventReferralRanking($other)[0]===['ref'=>'sessione','clicks'=>1,'registrations'=>1,'total'=>6],
  'The original portal session must carry referral attribution through login without the separate cookie.');
}finally{
 session_destroy();
 $_SESSION=[];
}

$otherRanking=eventReferralRanking($other);
$idRanking=eventReferralRanking($id);
$report=referralRequest('report',(string)$other,'admin@example.test');
$resetUrl=url('admin-event-referral',['e'=>$other,'azzera'=>1]);
checkReferral(str_contains($report,'</section><div class=profile-preference><a class="" href="'.h($resetUrl).
 '">Azzera statistiche Referral</a>'),'The reset link must use the profile preference style below the report.');
$confirm=referralRequest('report',(string)$other,'admin@example.test','confirm');
checkReferral(str_contains($confirm,'name=csrf')&&str_contains($confirm,'name=action value=reset')&&str_contains($confirm,'>Annulla</a>'),
 'Opening the reset link must show a protected confirmation form with a cancel link.');
referralRequest('report',(string)$other,'admin@example.test','unconfirmed');
referralRequest('report',(string)$other,'outsider@example.test','reset');
checkReferral(eventReferralRanking($other)===$otherRanking,'Viewing confirmation or submitting without confirmation or access must not reset the ranking.');
referralRequest('report',(string)$other,'admin@example.test','reset');
checkReferral(eventReferralRanking($other)===[]&&eventReferralRanking($id)===$idRanking,
 'A confirmed reset must clear only the selected event ranking.');
checkReferral(one('SELECT id FROM people WHERE event_id=? AND portal_account_id=? AND registered',[$other,$account['id']])!==null,
 'Resetting the ranking must preserve event registrations.');
$path=url('event-referral',['e'=>$other,'ref'=>'altro']);
referralRequest('click',$path,'192.0.2.1',$first,'prefetch');
referralRequest('click',$path,'192.0.2.1',$first,'iframe');
checkReferral(eventReferralRanking($other)===[],'Speculative and framed navigations must not count.');
$body=referralRequest('click',$path,'192.0.2.1',$first,'navigation');
referralRequest('click',$path,'192.0.2.1',$first,'navigation');
checkReferral($body==='','Opening a referral from the address bar must not render an intermediate page.');
checkReferral(eventReferralRanking($other)===[['ref'=>'altro','clicks'=>1,'registrations'=>0,'total'=>1]],
 'An address-bar visit must score one new click from the same browser and network without crediting an existing registration.');
$newAccount=one("INSERT INTO portal_accounts(email,first_name,last_name)
 VALUES('new@example.test','New','Participant') RETURNING *");
$_COOKIE=[EVENT_REFERRAL_COOKIE=>$first];
checkReferral(bookEvent($other,$newAccount,$newAccount,true)&&
 eventReferralRanking($other)===[['ref'=>'altro','clicks'=>1,'registrations'=>1,'total'=>6]],
 'A new verified registration from the same browser must be credited after the address-bar visit.');
echo "Event referral integration passed.\n";
