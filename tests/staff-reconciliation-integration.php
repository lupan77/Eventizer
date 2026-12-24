<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','account-schema','migrations','access','admin-mfa','mail-transport','mail-queue',
 'event-registration-roles','manage'] as $file)require_once __DIR__.'/../app/'.$file.'.php';

function checkReconciliation(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}
function rejectedReconciliation(callable $action,string $message): void {
 try{$action();}catch(DomainException){return;}
 throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkReconciliation(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to an empty disposable PostgreSQL database.');
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$db=new PDO($dsn,null,null,$options);
checkReconciliation(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'Use an empty PostgreSQL database.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$cfg=['secret'=>str_repeat('a',64)];
$_SERVER['REMOTE_ADDR']='127.0.0.1';
$approver=(int)one("INSERT INTO users(name,email,admin) VALUES('Approver','approve@example.test',true) RETURNING id")['id'];
$target=(int)one("INSERT INTO users(name,email,admin) VALUES('Historical','operator@example.test',true) RETURNING id")['id'];
$account=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('profile@example.test','Test','Participant',false) RETURNING id")['id'];
$identity=(int)one("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://accounts.google.com','fixture-subject') RETURNING id",[$account])['id'];
foreach([$approver,$target] as $user)
 query('INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes) VALUES(?,?,0,CAST(? AS jsonb))',
  [$user,sealAdminMfaSecret($user,str_repeat($user===$approver?'a':'b',20)),'[]']);
$before=one('SELECT id,email,admin,password_hash,version FROM users WHERE id=?',[$target]);
$beforeFactor=one('SELECT secret FROM admin_mfa WHERE user_id=?',[$target]);
foreach([
 ['users','reconciliation_user_changed'],['portal_accounts','reconciliation_account_changed'],
 ['portal_external_identities','reconciliation_identity_changed'],['admin_mfa','reconciliation_factor_changed'],
 ['event_organizers','reconciliation_organizer_changed'],['desks','reconciliation_desk_changed'],
 ['sponsor_users','reconciliation_sponsor_changed'],['events','reconciliation_event_scope_changed'],
 ['sponsors','reconciliation_sponsor_scope_changed'],['staff_portal_links','reconciliation_link_changed'],
] as [$table,$trigger])$db->exec('DROP TRIGGER '.$trigger.' ON '.$table);
query('DROP TABLE staff_reconciliation_proposals');
foreach(['audit_reconciliation_invalidation','invalidate_reconciliation_user','invalidate_reconciliation_account',
 'invalidate_reconciliation_identity','invalidate_reconciliation_factor','invalidate_reconciliation_role',
 'invalidate_reconciliation_scope','invalidate_reconciliation_link'] as $function)
 $db->exec('DROP FUNCTION '.$function.'()');
query('UPDATE portal_schema_version SET version=27');
checkReconciliation(migratePortalSchema()&&!migratePortalSchema()&&portalSchemaVersion()===29&&
 one('SELECT id,email,admin,password_hash,version FROM users WHERE id=?',[$target])===$before&&
 one('SELECT secret FROM admin_mfa WHERE user_id=?',[$target])===$beforeFactor&&
 one('SELECT id FROM portal_external_identities WHERE id=?',[$identity])!==null&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$target]),
 'The repeatable v27 upgrade must preserve users, MFA and identities without guessing a link.');
query('DROP TABLE staff_automatic_link_policy');
$legacyAudit=(int)one("INSERT INTO audit(user_id,action) VALUES(NULL,'collegamento social operativo revocato #123') RETURNING id")['id'];
query('UPDATE portal_schema_version SET version=28');
checkReconciliation(migratePortalSchema()&&staffAutomaticLegacyRevocationsUnresolved()&&
 automaticStaffCandidate($account,$identity)===null&&!one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$target]),
 'An unidentifiable pre-upgrade revocation must fail closed without modifying accounts.');
query('DROP TABLE staff_automatic_link_policy');
query('DELETE FROM audit WHERE id=?',[$legacyAudit]);
query('UPDATE portal_schema_version SET version=28');
checkReconciliation(migratePortalSchema()&&!staffAutomaticLegacyRevocationsUnresolved()&&
 automaticStaffCandidate($account,$identity)===null,
 'A clean v28 upgrade must retain its policy without inferring identity from different emails.');
$autoUser=(int)one("INSERT INTO users(name,email,admin) VALUES('Candidate','candidate@example.test',true) RETURNING id")['id'];
$autoAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('candidate@example.test','Candidate','Test',false) RETURNING id")['id'];
$autoIdentity=(int)one("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://accounts.google.com','fixture-auto') RETURNING id",[$autoAccount])['id'];
query("INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes) VALUES(?,?,0,'[]')",
 [$autoUser,sealAdminMfaSecret($autoUser,str_repeat('c',20))]);
$report=staffOidcReconciliationDryRun();
checkReconciliation(in_array(['user_id'=>$autoUser,'candidate_account_ids'=>[$autoAccount]],$report['automatic'],true)&&
 staffTrustedLegacyCandidate($autoAccount,$autoIdentity)===$autoUser&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$autoUser]),
 'The dry run must identify the trusted unique match without modifying the link.');
$otherDb=new PDO($dsn,null,null,$options);
$otherDb->beginTransaction();
$otherDb->exec('SELECT pg_advisory_xact_lock(68170425)');
checkReconciliation(!staffTrustLegacyIdentity('google','https://accounts.google.com','fixture-auto')&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$autoUser]),
 'A busy link lock must defer reconciliation without blocking participant login.');
$otherDb->rollBack();
$duplicate=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('Candidate@example.test','Different','Person',false) RETURNING id")['id'];
checkReconciliation(staffTrustedLegacyCandidate($autoAccount,$autoIdentity)===null,
 'Ambiguous profiles must not receive an automatic link.');
query('DELETE FROM portal_accounts WHERE id=?',[$duplicate]);
query('UPDATE users SET active=false WHERE id=?',[$autoUser]);
checkReconciliation(staffTrustedLegacyCandidate($autoAccount,$autoIdentity)===null,
 'A disabled operator must not receive an automatic link.');
query('UPDATE users SET active=true WHERE id=?',[$autoUser]);
$_SESSION=['uid'=>$approver,'version'=>0];

$newCode=static function()use($approver): string {
 $code=adminMfaToken(12);
 query('UPDATE admin_mfa SET recovery_hashes=CAST(? AS jsonb) WHERE user_id=?',
  [json_encode([adminMfaTokenHash($code)],JSON_THROW_ON_ERROR),$approver]);
 query('DELETE FROM login_limits WHERE key IN (?,?)',
  [hash('sha256','admin-mfa-account|'.$approver),hash('sha256','admin-mfa-ip|127.0.0.1')]);
 return $code;
};
$propose=static fn() =>staffReconciliationCreate($approver,0,$identity,$target,'fixture verification',$newCode());
$revoke=static fn(int $proposal)=>staffReconciliationRevoke($proposal,$approver,0,$newCode());

$revokedAuto=staffReconciliationCreate($approver,0,$autoIdentity,$autoUser,'fixture verification',$newCode());
$revoke($revokedAuto);
checkReconciliation(automaticStaffCandidate($autoAccount,$autoIdentity)===null&&
 staffTrustedLegacyCandidate($autoAccount,$autoIdentity)===null&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$autoUser]),
 'An explicitly revoked proposal must block automatic reconciliation even with a matching email and factor.');

rejectedReconciliation(fn()=>staffReconciliationCreate($approver,0,$identity,$approver,'fixture verification',$newCode()),
 'Self-approval must be rejected.');
query('DELETE FROM admin_mfa WHERE user_id=?',[$target]);
rejectedReconciliation($propose,'An operator without a pre-existing MFA factor must be rejected.');
checkReconciliation(verifyAdminMfa($target,0,'000000',null,'',true)===null,'MFA reconciliation must not enroll a missing factor.');
try{
 verifyAdminMfa($target,0,'000000',str_repeat('a',20),'',true);
 throw new RuntimeException('Initial MFA enrollment must be forbidden for reconciliation.');
}catch(LogicException){}
query('INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes) VALUES(?,?,0,CAST(? AS jsonb))',
 [$target,$beforeFactor['secret'],'[]']);

$proposal=$propose();
checkReconciliation(staffReconciliationValid(staffReconciliationProposal($proposal))&&
 !one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$target]),'A proposal must be valid without granting privileges.');
rejectedReconciliation($propose,'Conflicting pending proposals must not be created.');
$revoke($proposal);
checkReconciliation(one('SELECT status FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status']==='revoked'&&
 !staffReconciliationValid(staffReconciliationProposal($proposal)),'Revocation must invalidate the proposal.');
rejectedReconciliation(fn()=>$revoke($proposal),'A revoked proposal must not be revoked or reused twice.');

$proposal=$propose();
query("UPDATE staff_reconciliation_proposals SET expires_at=clock_timestamp()-interval '1 second' WHERE id=?",[$proposal]);
checkReconciliation(!staffReconciliationValid(staffReconciliationProposal($proposal)),'Expired proposals must not be valid.');
$next=$propose();
checkReconciliation(one('SELECT status FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status']==='expired',
 'An expired proposal must not prevent a new review.');
$revoke($next);

$event=(int)one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
 VALUES('Scope','scope','Venue','',now()+interval '1 day',now()+interval '2 days') RETURNING id")['id'];
$proposal=$propose();
query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?)',[$target,$event]);
checkReconciliation(one('SELECT status_reason FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status_reason']==='role_changed',
 'Adding a role must invalidate its earlier proposal.');
$proposal=$propose();
query('UPDATE events SET archived=true WHERE id=?',[$event]);
checkReconciliation(one('SELECT status_reason FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status_reason']==='role_changed',
 'Changing an event scope must invalidate the proposal.');
$sponsor=(int)one("INSERT INTO sponsors(event_id,name) VALUES(?,'Fixture stand') RETURNING id",[$event])['id'];
query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?)',[$target,$sponsor]);
$proposal=$propose();
query('UPDATE sponsors SET active=false WHERE id=?',[$sponsor]);
checkReconciliation(one('SELECT status_reason FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status_reason']==='role_changed',
 'Changing a sponsor scope must invalidate the proposal.');
$proposal=$propose();
query('UPDATE admin_mfa SET secret=? WHERE user_id=?',[sealAdminMfaSecret($target,str_repeat('c',20)),$target]);
checkReconciliation(one('SELECT status_reason FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status_reason']==='factor_changed',
 'Resetting or replacing the existing factor must invalidate the proposal.');
$proposal=$propose();
query('UPDATE users SET active=false WHERE id=?',[$approver]);
checkReconciliation(one('SELECT status_reason FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status_reason']==='user_changed',
 'Disabling the approver must invalidate the proposal.');
query('UPDATE users SET active=true WHERE id=?',[$approver]);
$proposal=$propose();
query("UPDATE portal_external_identities SET subject='fixture-changed' WHERE id=?",[$identity]);
checkReconciliation(one('SELECT status_reason FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status_reason']==='identity_changed',
 'Changing the external identity must invalidate the proposal.');
$proposal=$propose();
query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'linkedin','https://www.linkedin.com/oauth','fixture-other')",[$account]);
checkReconciliation(one('SELECT status_reason FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status_reason']==='identity_changed'&&
 one('SELECT 1 FROM audit WHERE action=?',['proposta riconciliazione invalidata #'.$proposal.' motivo identity_changed']),
 'Adding another identity must invalidate and audit the pending proposal.');
$proposal=$propose();
atomic(fn()=>staffOidcBind($account,$target));
checkReconciliation(one('SELECT status_reason FROM staff_reconciliation_proposals WHERE id=?',[$proposal])['status_reason']==='link_changed',
 'A competing link must invalidate the pending proposal.');

$raceAccount=(int)one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
 VALUES('race@example.test','Test','Race',false) RETURNING id")['id'];
$raceIdentity=(int)one("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
 VALUES(?,'google','https://accounts.google.com','race-subject') RETURNING id",[$raceAccount])['id'];
$raceUser=(int)one("INSERT INTO users(name,email,admin) VALUES('Race','race-user@example.test',false) RETURNING id")['id'];
$raceMfaCode=adminMfaToken(12);
query('INSERT INTO admin_mfa(user_id,secret,last_counter,recovery_hashes) VALUES(?,?,0,CAST(? AS jsonb))',
 [$raceUser,sealAdminMfaSecret($raceUser,str_repeat('d',20)),json_encode([adminMfaTokenHash($raceMfaCode)],JSON_THROW_ON_ERROR)]);
query('INSERT INTO desks(user_id,event_id) VALUES(?,?)',[$raceUser,$event]);
checkReconciliation(verifyAdminMfa($raceUser,0,$raceMfaCode,null,'')===null&&
 verifyAdminMfa($raceUser,0,$raceMfaCode,null,'',true)===[]&&
 verifyAdminMfa($raceUser,0,$raceMfaCode,null,'',true)===null,
 'A Desk operator may prove an existing factor without changing the normal role policy or replaying a recovery code.');
$raceCode=$newCode();
$first=$db;
$second=new PDO($dsn,null,null,$options);
$second->exec("SET search_path TO amv_web, pg_catalog; SET lock_timeout='100ms'");
$first->beginTransaction();
query('SELECT pg_advisory_xact_lock(68170425)');
$db=$second;
try{
 staffReconciliationCreate($approver,0,$raceIdentity,$raceUser,'fixture verification',$raceCode);
 throw new RuntimeException('Concurrent proposals must wait for the shared lock.');
}catch(PDOException $exception){
 checkReconciliation($exception->getCode()==='55P03','Concurrent proposal must fail on lock timeout.');
}finally{$db=$first;}
$first->commit();
checkReconciliation(!one('SELECT 1 FROM staff_reconciliation_proposals WHERE user_id=?',[$raceUser]),
 'A failed concurrent proposal must not create partial state.');

echo "Staff reconciliation migration, invalidation and concurrency checks passed.\n";
