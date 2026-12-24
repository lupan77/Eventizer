<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','account-schema','migrations','mail-transport','mail-queue','event-registration-roles','manage'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkStaffLink(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}
function rejectStaffLink(callable $fn,string $message): void {
 try{atomic($fn);}catch(DomainException){return;}
 throw new RuntimeException($message);
}
function linkAccount(string $email,bool $unverified=false,bool $test=false): int {
 return (int)one('INSERT INTO portal_accounts(email,first_name,last_name,email_unverified,test_only)
  VALUES(?,?,?,?,?) RETURNING id',[$email,'Test','Persona',(int)$unverified,(int)$test])['id'];
}
function linkUser(string $email,bool $active=true,bool $test=false,bool $admin=false): int {
 return (int)one('INSERT INTO users(name,email,active,test_only,admin) VALUES(?,?,?,?,?) RETURNING id',
  ['Test Operatore',$email,(int)$active,(int)$test,(int)$admin])['id'];
}
function linkSocial(int $account,string $subject): void {
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://example.test',?)",[$account,$subject]);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkStaffLink(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to an empty disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$GLOBALS['db']=$db;
if(($argv[1]??'')==='--promotion'){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $cfg=['secret'=>str_repeat('a',64)];
 $_SESSION=['uid'=>(int)$argv[2],'version'=>0,'admin_mfa_verified'=>true];
 $_GET=[];
 $_POST=['role_account_id'=>$argv[4],'admin'=>'1','active'=>'1'];
 try{manageUser(0,true,(int)$argv[3]);}
 catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(2);}
 exit;
}
checkStaffLink(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'Use an empty PostgreSQL database.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
checkStaffLink(migratePortalSchema()&&PORTAL_SCHEMA_VERSION===29,'Clean installation must migrate to version 29.');
$db->exec('DROP TABLE staff_portal_links');
query('UPDATE portal_schema_version SET version=26');
$account=linkAccount('same@example.test');
$otherAccount=linkAccount('SAME@example.test');
$user=linkUser('same@example.test');
$otherUser=linkUser('SAME@example.test');
linkSocial($account,'subject-one');
linkSocial($otherAccount,'subject-two');
checkStaffLink(migratePortalSchema()&&!migratePortalSchema(),'Migration must be repeatable.');
checkStaffLink((int)one('SELECT count(*) AS n FROM staff_portal_links')['n']===0,'Migration must not backfill by email.');
try{staffOidcBind($account,$user);throw new RuntimeException('An active transaction is required.');}
catch(LogicException){}
$link=atomic(fn()=>staffOidcBind($account,$user));
checkStaffLink($link===atomic(fn()=>staffOidcBind($account,$user)),'Binding the same pair must be idempotent.');
rejectStaffLink(fn()=>staffOidcBind($account,$otherUser),'Account conflicts must be rejected.');
rejectStaffLink(fn()=>staffOidcBind($otherAccount,$user),'User conflicts must be rejected.');
$otherLink=atomic(fn()=>staffOidcBind($otherAccount,$otherUser));
checkStaffLink($link!==$otherLink,'Distinct accounts sharing email must retain independent links.');
$unverified=linkAccount('unverified@example.test',true);
$testAccount=linkAccount('test-account@example.test',false,true);
$noSocial=linkAccount('no-social@example.test');
$inactive=linkUser('inactive@example.test',false);
$testUser=linkUser('test-user@example.test',true,true);
linkSocial($unverified,'subject-unverified');
linkSocial($testAccount,'subject-test');
foreach([[$unverified,$inactive],[$testAccount,$otherUser],[$noSocial,$inactive],
 [$account,$inactive],[$account,$testUser],[-1,$user],[$account,-1]] as [$a,$u])
 rejectStaffLink(fn()=>staffOidcBind($a,$u),'Ineligible account or user must be rejected.');
$eligible=linkUser('eligible@example.test');
rejectStaffLink(fn()=>staffOidcBind($noSocial,$eligible),'A social identity is required.');

$raceAccount=linkAccount('race@example.test');
$raceUser=linkUser('race-user@example.test');
$raceOther=linkUser('race-other@example.test');
linkSocial($raceAccount,'subject-race');
$first=$db;
$second=new PDO($dsn,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$second->exec("SET search_path TO amv_web, pg_catalog; SET lock_timeout='100ms'");
$first->beginTransaction();
staffOidcBind($raceAccount,$raceUser);
$db=$second;
try{
 atomic(fn()=>staffOidcBind($raceAccount,$raceOther));
 throw new RuntimeException('Concurrent binding must wait for the account lock.');
}catch(PDOException $e){
 checkStaffLink($e->getCode()==='55P03','Concurrent binding must fail on lock timeout.');
}finally{$db=$first;}
$first->commit();
rejectStaffLink(fn()=>staffOidcBind($raceAccount,$raceOther),'Concurrent conflict must remain rejected after commit.');

$admin=linkUser('admin@example.test',true,false,true);
$_SESSION=['uid'=>$admin,'version'=>0];
try{revokeManagedStaffLink($link,$account,$user,$eligible,0);throw new RuntimeException('Non-admin revocation must be rejected.');}
catch(DomainException){}
try{revokeManagedStaffLink($link,$otherAccount,$user,$admin,0);throw new RuntimeException('Wrong profile must be rejected.');}
catch(DomainException){}
try{revokeManagedStaffLink($link,$account,$user,$admin,1);throw new RuntimeException('Stale admin session must be rejected.');}
catch(DomainException){}
checkStaffLink(one('SELECT id FROM staff_portal_links WHERE id=?',[$link])!==null,'Rejected revocation must not delete link.');
$before=one('SELECT password_hash,version FROM users WHERE id=?',[$user]);
revokeManagedStaffLink($link,$account,$user,$admin,0);
checkStaffLink(!one('SELECT id FROM staff_portal_links WHERE id=?',[$link])&&
 staffAutomaticRevocationBlocks($account,$user)&&
 one('SELECT id FROM portal_accounts WHERE id=?',[$account])&&
 one('SELECT id FROM portal_external_identities WHERE portal_account_id=?',[$account])&&
 one('SELECT password_hash,version FROM users WHERE id=?',[$user])===$before&&
 one('SELECT id FROM audit WHERE user_id=? AND action=?',[$admin,'collegamento social operativo revocato #'.$link]),
 'Revocation must be audited without modifying profiles or credentials.');
$newLink=atomic(fn()=>staffOidcBind($account,$user));
checkStaffLink($newLink!==$link,'A recreated link must have a new session-revocation ID.');
query('DELETE FROM users WHERE id=?',[$user]);
checkStaffLink(!one('SELECT id FROM staff_portal_links WHERE id=?',[$newLink]),'User deletion must cascade to the link.');
query('DELETE FROM portal_accounts WHERE id=?',[$otherAccount]);
checkStaffLink(!one('SELECT id FROM staff_portal_links WHERE id=?',[$otherLink]),'Profile deletion must cascade to the link.');

$promoted=linkAccount('promotion@example.test');
linkSocial($promoted,'subject-promotion');
$participantVersion=one('SELECT password_version FROM portal_accounts WHERE id=?',[$promoted])['password_version'];
$promotionEvent=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
 VALUES('Promotion event','promotion-event','Venue','',now()+interval '1 day',now()+interval '2 days') RETURNING id")['id'];
$promotionConflict=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
 VALUES('Promotion conflict','promotion-conflict','Venue','',now()+interval '1 day',now()+interval '2 days') RETURNING id")['id'];
$promotionOrphan=(int)one("INSERT INTO people(event_id,first_name,last_name,email,badge,registered)
 VALUES(?,'Unknown','Owner','promotion@example.test',?,true) RETURNING id",[$promotionConflict,bin2hex(random_bytes(16))])['id'];
$runPromotion=static function(int $actor,int $account,string $selection): array {
 $process=proc_open([PHP_BINARY,__FILE__,'--promotion',(string)$actor,(string)$account,$selection],
  [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkStaffLink(is_resource($process),'Cannot start isolated role assignment.');
 $out=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $err=stream_get_contents($pipes[2]);fclose($pipes[2]);
 return [proc_close($process),$out,$err];
};
[$status]=$runPromotion($admin,$promoted,'999999');
checkStaffLink($status!==0&&!one('SELECT id FROM users WHERE identity_email=?',['promotion@example.test']),
 'An incorrect explicit profile selection must not create an operator.');
[$status,,$error]=$runPromotion($admin,$promoted,(string)$promoted);
checkStaffLink($status===0,'Social promotion must succeed without local password or Exchange: '.$error);
$promotion=one('SELECT u.id,u.password_hash,u.admin,u.active,l.id AS link_id FROM users u
 JOIN staff_portal_links l ON l.user_id=u.id WHERE l.portal_account_id=?',[$promoted]);
checkStaffLink($promotion&&$promotion['password_hash']===null&&flag($promotion['admin'])&&flag($promotion['active']),
 'A new active social administrator must be atomically linked without a password.');
checkStaffLink(one('SELECT password_version FROM portal_accounts WHERE id=?',[$promoted])['password_version']===$participantVersion,
 'An explicit social promotion must not revoke the existing participant session.');
$deskProfile=linkAccount('desk-promotion@example.test');
linkSocial($deskProfile,'subject-desk-promotion');
$deskUser=linkUser('desk-promotion@example.test');
atomic(fn()=>staffOidcBind($deskProfile,$deskUser));
query('INSERT INTO desks(user_id,event_id) VALUES(?,?)',[$deskUser,$promotionEvent]);
[$deskStatus,,$deskError]=$runPromotion($admin,$deskProfile,(string)$deskProfile);
checkStaffLink($deskStatus===0&&flag(one('SELECT admin FROM users WHERE id=?',[$deskUser])['admin'])&&
 one('SELECT password_hash FROM users WHERE id=?',[$deskUser])['password_hash']===null,
 'A linked social Desk operator must be promotable to admin without requiring a password: '.$deskError);
checkStaffLink(one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=? AND admin_staff',
 [$promotionEvent,$promoted])&&one('SELECT 1 FROM people WHERE id=? AND portal_account_id IS NULL',[$promotionOrphan])&&
 !one('SELECT 1 FROM people WHERE event_id=? AND portal_account_id=?',[$promotionConflict,$promoted])&&
 in_array($promotionConflict,array_map('intval',array_column(adminEnrollmentStatus((int)$promotion['id'])['conflicts'],'id')),true),
 'Promotion must keep its verified link, recover other events, and expose an unresolved booking conflict.');
$legacy=linkAccount('legacy@example.test');
linkSocial($legacy,'subject-legacy');
$legacyUser=linkUser('legacy@example.test');
[$status]=$runPromotion($admin,$legacy,(string)$legacy);
checkStaffLink($status!==0&&!one('SELECT id FROM staff_portal_links WHERE portal_account_id=?',[$legacy])&&
 one('SELECT id FROM users WHERE id=?',[$legacyUser]),
 'An existing operator must not be automatically linked or duplicated.');
$duplicate=linkAccount('duplicate@example.test');
linkAccount('DUPLICATE@example.test');
linkSocial($duplicate,'subject-duplicate');
[$status]=$runPromotion($admin,$duplicate,(string)$duplicate);
checkStaffLink($status!==0&&!one('SELECT id FROM users WHERE identity_email=?',['duplicate@example.test']),
 'Ambiguous profiles must not create an operator.');
[$status]=$runPromotion($eligible,$legacy,(string)$legacy);
checkStaffLink(!one('SELECT id FROM staff_portal_links WHERE portal_account_id=?',[$legacy]),
 'A non-administrator must not grant roles or bind a profile.');
$duplicateUser=linkUser('duplicate@example.test');
$report=atomic(function()use($db){
 $db->exec('SET TRANSACTION READ ONLY');
 return staffOidcReconciliationDryRun();
});
$ids=static fn(array $entries): array=>array_column($entries,'user_id');
checkStaffLink(in_array((int)$promotion['id'],$ids($report['linked']),true)&&
 in_array($legacyUser,$ids($report['manual']),true)&&
 in_array($duplicateUser,$ids($report['conflicts']),true)&&
 in_array($eligible,$ids($report['local_only']),true)&&$report['automatic']===[]&&
 !migratePortalSchema()&&!one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$legacyUser]),
 'The read-only schema-27 report must classify existing links and candidates without inventing evidence or changing data.');
echo "Staff OIDC links integration: OK\n";
