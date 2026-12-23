<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/../app/base.php';
require __DIR__.'/../app/migrations.php';
require __DIR__.'/../app/access.php';
require __DIR__.'/../app/participants.php';
require __DIR__.'/../app/mail-transport.php';
require __DIR__.'/../app/email-codes.php';
require __DIR__.'/../app/password-reset.php';
require __DIR__.'/../app/admin-mfa.php';

function checkReset(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkReset(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),
 'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database (with PGUSER/PGPASSWORD if needed).');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
checkReset(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>bin2hex(random_bytes(32))];
$settings=['mode'=>'graph','code_minutes'=>9];
$address='participant@example.test';
$admin='global-admin@example.test';
$oldPassword='OldPassword1!';
$oldHash=password_hash($oldPassword,PASSWORD_DEFAULT);
query('INSERT INTO portal_accounts(email,password_hash) VALUES(?,?),(?,?)',[$address,$oldHash,$admin,$oldHash]);
$adminUser=one("INSERT INTO users(name,email,password_hash,admin) VALUES('Global admin',?,?,true) RETURNING id,version",[$admin,$oldHash]);
$organizer='organizer@example.test';
$organizerUser=one("INSERT INTO users(name,email,password_hash) VALUES('Organizer',?,?) RETURNING id,version",[$organizer,$oldHash]);
$event=one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
 VALUES('Conference','conference','Venue','',now(),now()+interval '1 day') RETURNING id");
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$organizerUser['id'],$event['id']]);
checkReset(createPasswordResetChallenge($settings,$address)['account']===null,
 'A legacy participant password cannot request a reset.');
$adminSecret=random_bytes(20);
$adminTotp=adminMfaTotp($adminSecret,intdiv(time(),30));
checkReset(count(verifyAdminMfa((int)$adminUser['id'],(int)$adminUser['version'],$adminTotp,$adminSecret,'')??[])===8,
 'The admin fixture must have an enrolled authenticator.');
$account=portalAccount($address,false);

$sessions=sys_get_temp_dir().'/eventizer-reset-'.bin2hex(random_bytes(8));
checkReset(mkdir($sessions,0700),'Cannot create the temporary session directory.');
try{
 session_save_path($sessions);
 session_start();
 setParticipantSession($account);
 checkReset(activeParticipant()===$address,'The existing session must be valid before the reset.');
 $oldSession=session_id();
 session_write_close();

 session_id('');
 session_start();
 $_SESSION['password_reset']=createPasswordResetChallenge($settings,$organizer);
 $resetSession=session_id();
 session_write_close();

 $deliveries=[];
 $result=processOneMail($settings,transport:static function(string $to,string $subject,string $body)use(&$deliveries){
  $deliveries[]=['to'=>$to,'body'=>$body];
 });
 checkReset(($result['state']??null)==='accepted'&&count($deliveries)===1&&$deliveries[0]['to']===$organizer,
  'The queued reset email must reach the fake transport exactly once.');
 checkReset(preg_match('/\b([0-9]{6})\b/',$deliveries[0]['body'],$matches)===1,'The reset mail must contain a code.');
 checkReset(str_contains($deliveries[0]['body'],'Scade tra 9 minuti'),'The reset email must state the issued code lifetime.');

 session_id($resetSession);
 session_start();
 $challenge=$_SESSION['password_reset'];
 checkReset(abs($challenge['expires']-time()-540)<=5,'The reset code must use the configured lifetime.');
 $_POST=['code'=>'not-a-code','password'=>'NewPassword2!'];
 checkReset(!verifyEmailCode($challenge),'An incorrect code must not verify.');
 $_POST['code']=$matches[1];
 checkReset(emailCodeAvailable($challenge)&&verifyEmailCode($challenge),'The delivered code must verify in the saved session.');
 checkReset(updatePasswordFromCode($challenge,makePassword('password')),'The valid code must update the password.');
 clearParticipantSession();
 session_regenerate_id(true);
 session_write_close();

 $updated=one('SELECT password_hash FROM users WHERE id=?',[$organizerUser['id']]);
 checkReset(password_verify($_POST['password'],$updated['password_hash'])&&!password_verify($oldPassword,$updated['password_hash']),
  'Only the new password must work.');
 checkReset(!updatePasswordFromCode($challenge,$oldHash),'A saved copy of the redeemed challenge must not change the password again.');

 session_id($oldSession);
 session_start();
 checkReset(activeParticipant()===$address&&activeStaff((int)$organizerUser['id'],(int)$organizerUser['version'])===null,
  'Organizer password recovery must invalidate the old operator version and leave unrelated participant sessions intact.');
 session_write_close();

 $adminReset=createPasswordResetChallenge($settings,$admin);
 checkReset(isset($adminReset['outbox_id']),'A global admin must be able to request a reset code.');
 $adminCode='';
 $result=processOneMail($settings,$adminReset['outbox_id'],transport:static function(string $to,string $subject,string $body)use($admin,&$adminCode){
  if($to===$admin&&preg_match('/\b([0-9]{6})\b/',$body,$match))$adminCode=$match[1];
 });
 $_POST=['code'=>$adminCode,'password'=>'NewAdminPassword2!'];
 checkReset(($result['state']??null)==='accepted'&&verifyEmailCode($adminReset),'The global admin must receive a valid reset code.');
 checkReset(updatePasswordFromCode($adminReset,makePassword('password')),'The valid code must reset the global admin password.');
 $adminMatches=staffPasswordMatches($admin,$_POST['password']);
 checkReset(count($adminMatches)===1&&flag($adminMatches[0]['admin'])&&staffPasswordMatches($admin,$oldPassword)===[],
  'Only the new password must work for the global admin, without changing the role.');
 checkReset(openAdminMfaSecret((int)$adminUser['id'],adminMfaState((int)$adminUser['id'])['secret'])===$adminSecret,
  'An email password reset must not clear or replace the enrolled authenticator.');
 checkReset(!updatePasswordFromCode($adminReset,$oldHash)&&password_verify($oldPassword,portalAccount($admin,false)['password_hash']),
  'Admin reset must be single-use and leave the separate participant password unchanged.');

 $pending='pending-admin@example.test';
 query("INSERT INTO users(name,email,admin) VALUES('Pending admin',?,true)",[$pending]);
 query('INSERT INTO portal_accounts(email,password_hash) VALUES(?,?)',[$pending,$oldHash]);
 checkReset(operatingPasswordPending($pending)&&!staffPasswordMatches($pending,$oldPassword),
  'A pending operator cannot use their participant password to sign in.');
 checkReset(createPasswordResetChallenge($settings,$pending)['account']===null,
  'Ordinary password recovery cannot set up a pending operator.');
 checkReset(createPasswordResetChallenge($settings,$admin,true)['account']===null&&
  createPasswordResetChallenge($settings,$address,true)['account']===null,
  'First-time setup cannot reset an existing admin password or change a participant password.');
 $setup=createPasswordResetChallenge($settings,$pending,true);
 checkReset(isset($setup['outbox_id']),'A pending admin must be able to request a first-time setup code.');
 $setupCode='';
 $result=processOneMail($settings,$setup['outbox_id'],transport:static function(string $to,string $subject,string $body)use($pending,&$setupCode){
  if($to===$pending&&preg_match('/\b([0-9]{6})\b/',$body,$match))$setupCode=$match[1];
 });
 $_POST=['code'=>$setupCode,'password'=>'OperatingPassword3!'];
 checkReset(($result['state']??null)==='accepted'&&verifyEmailCode($setup),'The setup code must reach the mailbox and verify.');
 checkReset(!verifyEmailCode(['purpose'=>'reset']+$setup),'The setup code cannot be reused as a reset code.');
 checkReset(updatePasswordFromCode($setup,makePassword('password'))&&!operatingPasswordPending($pending)&&
  count(staffPasswordMatches($pending,$_POST['password']))===1,'Setup must enable password login.');
 checkReset(!updatePasswordFromCode($setup,$oldHash)&&password_verify($oldPassword,portalAccount($pending,false)['password_hash']),
  'Setup must be single-use and leave the separate participant password unchanged.');

 $newAdmin='unverified-admin@example.test';
 query("INSERT INTO users(name,email,admin) VALUES('Unverified admin',?,true)",[$newAdmin]);
 query("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified) VALUES(?,'New','Admin',true)",[$newAdmin]);
 $newSetup=createPasswordResetChallenge($settings,$newAdmin,true);
 $newCode='';
 $result=processOneMail($settings,$newSetup['outbox_id'],transport:static function(string $to,string $subject,string $body)use(&$newCode){
  if(preg_match('/\b([0-9]{6})\b/',$body,$match))$newCode=$match[1];
 });
 $_POST=['code'=>$newCode,'password'=>'OperatingPassword3!'];
 checkReset(($result['state']??null)==='accepted'&&verifyEmailCode($newSetup)&&
  updatePasswordFromCode($newSetup,makePassword('password'))&&
  !flag(portalAccount($newAdmin,false)['email_unverified']),
  'A successful first-password email challenge must also verify the operator profile.');

 $operator='desk@example.test';
 query("INSERT INTO users(name,email,password_hash) VALUES('Desk operator',?,?)",[$operator,$oldHash]);
 checkReset(createPasswordResetChallenge($settings,$operator)['account']===null&&!staffPasswordMatches($operator,$oldPassword),
  'A desk operator cannot use or reset a legacy password.');
 $pendingOrganizer=one("INSERT INTO users(name,email) VALUES('Pending Organizer','pending-organizer@example.test') RETURNING id");
 query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$pendingOrganizer['id'],$event['id']]);
 $outdated=createPasswordResetChallenge($settings,'pending-organizer@example.test',true);
 query('UPDATE users SET password_hash=?,version=version+1 WHERE id=?',[$oldHash,$pendingOrganizer['id']]);
 checkReset(isset($outdated['outbox_id'])&&!updatePasswordFromCode($outdated,makePassword('password'))&&
  count(staffPasswordMatches('pending-organizer@example.test',$oldPassword))===1,
  'Setting the password as admin must invalidate any previously issued setup challenge.');
}finally{
 if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
 foreach(new FilesystemIterator($sessions) as $file)unlink($file->getPathname());
 rmdir($sessions);
}

echo "Password reset integration checks passed.\n";
