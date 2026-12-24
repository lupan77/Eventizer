<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/staff-oidc-links.php';

const STAFF_RECONCILIATION_SECONDS=86400;

function staffAutomaticLegacyRevocationsUnresolved(): bool {
 $policy=one('SELECT legacy_revocations_unresolved FROM staff_automatic_link_policy WHERE singleton');
 if(!$policy)throw new LogicException('Politica di riconciliazione non disponibile.');
 return flag($policy['legacy_revocations_unresolved']);
}

function staffAutomaticRevocationBlocks(int $accountId,int $userId): bool {
 if(staffAutomaticLegacyRevocationsUnresolved())return true;
 return one('SELECT 1 FROM audit WHERE action IN (?,?)',
  ['blocco associazione automatica operatore #'.$userId,'blocco associazione automatica profilo #'.$accountId])!==null;
}

function staffTrustedLegacyCandidate(int $accountId,int $identityId): ?int {
 $identity=one('SELECT a.id,a.identity_email,i.provider,i.issuer,i.subject
  FROM portal_accounts a JOIN portal_external_identities i ON i.portal_account_id=a.id
  WHERE a.id=? AND i.id=? AND NOT a.test_only AND NOT a.email_unverified',[$accountId,$identityId]);
 if(!$identity||staffAutomaticLegacyRevocationsUnresolved()||
  (int)one('SELECT count(*) AS n FROM portal_accounts WHERE identity_email=? AND NOT test_only',
   [$identity['identity_email']])['n']!==1)return null;
 $users=rows("SELECT id FROM users WHERE identity_email=? AND NOT test_only
  UNION SELECT user_id AS id FROM staff_reconciliation_proposals
   WHERE account_id=? AND identity_id=? AND provider=? AND issuer=? AND subject=?
    AND status IN ('pending','expired')",
  [$identity['identity_email'],$accountId,$identityId,$identity['provider'],$identity['issuer'],$identity['subject']]);
 if(count($users)!==1)return null;
 $userId=(int)$users[0]['id'];
 $user=one('SELECT id,admin FROM users WHERE id=? AND active AND NOT test_only',[$userId]);
 if(!$user||!staffHasOperationalRole($user)||staffAutomaticRevocationBlocks($accountId,$userId)||
  one('SELECT 1 FROM staff_portal_links WHERE user_id=? OR portal_account_id=?',[$userId,$accountId])||
  one("SELECT 1 FROM staff_reconciliation_proposals WHERE (user_id=? OR account_id=?) AND
   (status IN ('revoked','cancelled','completed') OR
    (status='pending' AND (user_id<>? OR account_id<>? OR identity_id<>?)))",
   [$userId,$accountId,$userId,$accountId,$identityId]))return null;
 return $userId;
}

function staffTrustLegacyIdentity(string $provider,string $issuer,string $subject): bool {
 return atomic(function()use($provider,$issuer,$subject){
  if(!flag(one('SELECT pg_try_advisory_xact_lock(68170425) AS acquired')['acquired'])){
   error_log('AMV automatic staff link deferred: lock busy.');
   return false;
  }
  $identity=one('SELECT i.id,a.id AS account_id,a.identity_email FROM portal_external_identities i
   JOIN portal_accounts a ON a.id=i.portal_account_id WHERE i.provider=? AND i.issuer=? AND i.subject=?',
   [$provider,$issuer,$subject]);
  if(!$identity)return false;
  if(!flag(one('SELECT pg_try_advisory_xact_lock(hashtextextended(?,68170432)) AS acquired',
   [$identity['identity_email']])['acquired'])||
   !flag(one('SELECT pg_try_advisory_xact_lock(hashtextextended(?,68170432)) AS acquired',
   ['oidc|'.$provider.'|'.$issuer.'|'.$subject])['acquired'])){
   error_log('AMV automatic staff link deferred: identity lock busy.');
   return false;
  }
  if(!participantOidcFeatureEnabled($provider,true))return false;
  $email=$identity['identity_email'];
  $identity=one('SELECT i.id,a.id AS account_id,a.identity_email FROM portal_external_identities i
   JOIN portal_accounts a ON a.id=i.portal_account_id
   WHERE i.provider=? AND i.issuer=? AND i.subject=? FOR UPDATE OF i,a',[$provider,$issuer,$subject]);
  if(!$identity||$identity['identity_email']!==$email)return false;
  $accountId=(int)$identity['account_id'];
  $identityId=(int)$identity['id'];
  $userId=staffTrustedLegacyCandidate($accountId,$identityId);
  if($userId===null)return false;
  query('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId]);
  if(staffTrustedLegacyCandidate($accountId,$identityId)!==$userId)return false;
  query("UPDATE staff_reconciliation_proposals SET status='completed',status_reason='automatic_trusted',
   completed_at=clock_timestamp() WHERE account_id=? AND identity_id=? AND user_id=? AND status='pending'",
   [$accountId,$identityId,$userId]);
  $link=staffOidcBind($accountId,$userId);
  query('INSERT INTO audit(user_id,action) VALUES(?,?)',[$userId,'collegamento automatico social #'.$link]);
  return true;
 });
}

function staffReconciliationRoles(int $userId): array {
 $user=one('SELECT admin FROM users WHERE id=?',[$userId]);
 if(!$user)throw new DomainException('Operatore non disponibile.');
 return [
  'admin'=>flag($user['admin']),
  'organizer'=>array_map('intval',array_column(rows('SELECT event_id FROM event_organizers WHERE user_id=? ORDER BY event_id',[$userId]),'event_id')),
  'desk'=>array_map('intval',array_column(rows('SELECT event_id FROM desks WHERE user_id=? ORDER BY event_id',[$userId]),'event_id')),
  'sponsor'=>array_map('intval',array_column(rows('SELECT sponsor_id FROM sponsor_users WHERE user_id=? ORDER BY sponsor_id',[$userId]),'sponsor_id')),
 ];
}

function staffReconciliationRolesText(array $roles): string {
 $parts=[];
 if(!empty($roles['admin']))$parts[]='Administrator globale';
 foreach(['organizer'=>'Organizer eventi','desk'=>'Desk eventi','sponsor'=>'Sponsor stand'] as $key=>$label){
  if(!empty($roles[$key]))$parts[]=$label.' #'.implode(', #',array_map('intval',$roles[$key]));
 }
 return $parts?implode(' · ',$parts):'Nessun ruolo operativo';
}

function staffReconciliationFactorHash(int $uid): ?string {
 $row=one('SELECT secret FROM admin_mfa WHERE user_id=?',[$uid]);
 return is_string($row['secret']??null)?hash('sha256',$row['secret']):null;
}

function staffReconciliationVerifyFactor(int $uid,int $version,string $code,bool $allowNonPrivileged=false): bool {
 if(!rateAttempt('admin-mfa-account',(string)$uid,8)||
  !rateAttempt('admin-mfa-ip',$_SERVER['REMOTE_ADDR']??'',60))
  throw new DomainException('Troppi tentativi. Riprova tra dieci minuti.');
 return verifyAdminMfa($uid,$version,$code,null,'',$allowNonPrivileged)!==null;
}

function staffReconciliationCreate(int $actorId,int $actorVersion,int $identityId,int $userId,string $reference,string $code): int {
 if($reference===''||mb_strlen($reference,'UTF-8')>240)
  throw new DomainException('Inserisci il riferimento interno della verifica presso il responsabile.');
 $actorFactor=staffReconciliationFactorHash($actorId);
 if($actorFactor===null||!staffReconciliationVerifyFactor($actorId,$actorVersion,$code))
  throw new DomainException('Verifica amministrativa non valida, scaduta o già utilizzata.');
 return atomic(function()use($actorId,$actorVersion,$identityId,$userId,$reference,$actorFactor){
  query('SELECT pg_advisory_xact_lock(68170425)');
  query("UPDATE staff_reconciliation_proposals SET status='expired',status_reason='expired'
   WHERE status='pending' AND expires_at<=clock_timestamp()");
  $actor=one('SELECT id FROM users WHERE id=? AND version=? AND active AND admin AND NOT test_only FOR UPDATE',
   [$actorId,$actorVersion]);
  $user=one('SELECT id,version,admin FROM users WHERE id=? AND active AND NOT test_only FOR UPDATE',[$userId]);
  $identity=one('SELECT i.id,i.portal_account_id,i.provider,i.issuer,i.subject,a.password_version
   FROM portal_external_identities i JOIN portal_accounts a ON a.id=i.portal_account_id
   WHERE i.id=? AND NOT a.test_only AND NOT a.email_unverified FOR UPDATE OF i,a',[$identityId]);
  if(!$actor||!$user||!$identity||$actorId===$userId||
   staffReconciliationFactorHash($actorId)!==$actorFactor)
   throw new DomainException('Amministratore, operatore o identità non disponibili per la proposta.');
  $factor=staffReconciliationFactorHash($userId);
  if($factor===null)
   throw new DomainException('L’operatore non dispone di una MFA preesistente: la proposta non può essere creata.');
  if(!staffHasOperationalRole($user))
   throw new DomainException('L’operatore non dispone di ruoli operativi attivi.');
  if(one('SELECT 1 FROM staff_portal_links WHERE user_id=? OR portal_account_id=?',
   [$userId,$identity['portal_account_id']]))
   throw new DomainException('Identità o operatore già collegati. Verifica il conflitto.');
  if(one("SELECT 1 FROM staff_reconciliation_proposals WHERE status='pending' AND (user_id=? OR account_id=?)",
   [$userId,$identity['portal_account_id']]))
   throw new DomainException('Esiste già una proposta attiva per uno dei due account.');
  $roles=staffReconciliationRoles($userId);
  $proposal=one("INSERT INTO staff_reconciliation_proposals(account_id,identity_id,user_id,approver_id,approver_version,
   user_version,account_version,provider,issuer,subject,user_factor_hash,approver_factor_hash,roles,verification_reference,expires_at)
   VALUES(?,?,?,?,?,?,?,?,?,?,?,?,CAST(? AS jsonb),?,clock_timestamp()+interval '24 hours') RETURNING id",
   [$identity['portal_account_id'],$identityId,$userId,$actorId,$actorVersion,$user['version'],$identity['password_version'],
    $identity['provider'],$identity['issuer'],$identity['subject'],$factor,$actorFactor,
    json_encode($roles,JSON_THROW_ON_ERROR),$reference]);
  audit('proposta riconciliazione operatore #'.$proposal['id']);
  return (int)$proposal['id'];
 });
}

function staffReconciliationRevoke(int $proposalId,int $actorId,int $actorVersion,string $code): void {
 $actorFactor=staffReconciliationFactorHash($actorId);
 if($actorFactor===null||!staffReconciliationVerifyFactor($actorId,$actorVersion,$code))
  throw new DomainException('Verifica amministrativa non valida, scaduta o già utilizzata.');
 atomic(function()use($proposalId,$actorId,$actorVersion,$actorFactor){
  query('SELECT pg_advisory_xact_lock(68170425)');
  if(!one('SELECT 1 FROM users WHERE id=? AND version=? AND active AND admin AND NOT test_only FOR UPDATE',[$actorId,$actorVersion])||
   staffReconciliationFactorHash($actorId)!==$actorFactor)
   throw new DomainException('Sessione amministratore non più autorizzata.');
  if(!one("UPDATE staff_reconciliation_proposals SET status='revoked',status_reason='admin_revoked' WHERE id=? AND status='pending' RETURNING id",[$proposalId]))
   throw new DomainException('Proposta non più disponibile.');
  audit('proposta riconciliazione revocata #'.$proposalId);
 });
}

function staffReconciliationValid(array $proposal,bool $lock=false): bool {
 if($proposal['status']!=='pending'||!flag($proposal['unexpired']))return false;
 $suffix=$lock?' FOR UPDATE':'';
 $user=one('SELECT id,version,admin FROM users WHERE id=? AND active AND NOT test_only'.$suffix,[$proposal['user_id']]);
 $actor=one('SELECT id,version FROM users WHERE id=? AND active AND admin AND NOT test_only'.$suffix,[$proposal['approver_id']]);
 $account=one('SELECT id,password_version FROM portal_accounts WHERE id=? AND NOT test_only AND NOT email_unverified'.$suffix,
  [$proposal['account_id']]);
 $identity=one('SELECT id,portal_account_id,provider,issuer,subject FROM portal_external_identities WHERE id=?'.$suffix,
  [$proposal['identity_id']]);
 if(!$user||!$actor||!$account||!$identity||(int)$user['id']===(int)$actor['id']||
  (int)$user['version']!==(int)$proposal['user_version']||(int)$actor['version']!==(int)$proposal['approver_version']||
  (int)$account['password_version']!==(int)$proposal['account_version']||
  (int)$identity['portal_account_id']!==(int)$account['id']||
  $identity['provider']!==$proposal['provider']||$identity['issuer']!==$proposal['issuer']||$identity['subject']!==$proposal['subject']||
  staffReconciliationFactorHash((int)$user['id'])!==$proposal['user_factor_hash']||
  staffReconciliationFactorHash((int)$actor['id'])!==$proposal['approver_factor_hash']||
  !staffHasOperationalRole($user)||
  one('SELECT 1 FROM staff_portal_links WHERE user_id=? OR portal_account_id=?',[$user['id'],$account['id']]))return false;
 $roles=json_decode($proposal['roles'],true,flags:JSON_THROW_ON_ERROR);
 return $roles==staffReconciliationRoles((int)$user['id']);
}

function staffReconciliationProposal(int $proposalId,bool $lock=false): ?array {
 return one("SELECT *,expires_at>clock_timestamp() AS unexpired FROM staff_reconciliation_proposals WHERE id=?".
  ($lock?' FOR UPDATE':''),[$proposalId]);
}

function staffReconciliationForParticipant(): ?array {
 $session=$_SESSION['participant']??null;
 if(!is_array($session)||($session['operator']??null)!==null||
  !str_starts_with((string)($session['auth_method']??''),'oidc-')||activeParticipant()===null)return null;
 $automatic=$_SESSION['staff_reconciliation']['automatic']??null;
 if($automatic!==null){
  $current=automaticStaffCandidate((int)$session['account_id'],(int)$session['oidc_identity_id']);
  return $current===$automatic?$current:null;
 }
 $proposal=one("SELECT *,expires_at>clock_timestamp() AS unexpired FROM staff_reconciliation_proposals
  WHERE account_id=? AND identity_id=? AND status='pending' ORDER BY id DESC LIMIT 1",
  [(int)$session['account_id'],(int)($session['oidc_identity_id']??0)]);
 return $proposal&&staffReconciliationValid($proposal)?$proposal:null;
}

function staffReconciliationComplete(int $proposalId,int $accountId,int $identityId): ?array {
 $pending=$_SESSION['staff_reconciliation']??null;
 $session=$_SESSION['participant']??null;
 if(!is_array($pending)||!is_array($session)||($pending['stage']??null)!=='mfa_verified'||
  (int)($pending['proposal_id']??0)!==$proposalId||(int)($pending['account_id']??0)!==$accountId||
  (int)($pending['identity_id']??0)!==$identityId||(int)($pending['expires']??0)<=time()||
  (int)($session['account_id']??0)!==$accountId||(int)($session['oidc_identity_id']??0)!==$identityId||
  ($session['operator']??null)!==null||activeParticipant()===null)return null;
 unset($_SESSION['staff_reconciliation']);
 if(isset($pending['automatic']))return automaticStaffComplete($pending);
 return atomic(function()use($proposalId,$accountId,$identityId){
  query('SELECT pg_advisory_xact_lock(68170425)');
  $proposal=staffReconciliationProposal($proposalId,true);
  if(!$proposal||(int)$proposal['account_id']!==$accountId||(int)$proposal['identity_id']!==$identityId)return null;
  if(!staffReconciliationValid($proposal,true)){
   query("UPDATE staff_reconciliation_proposals SET status=CASE WHEN expires_at<=clock_timestamp() THEN 'expired' ELSE 'cancelled' END,
    status_reason=CASE WHEN expires_at<=clock_timestamp() THEN 'expired' ELSE 'requirements_changed' END
    WHERE id=? AND status='pending'",[$proposalId]);
   return null;
  }
  query("UPDATE staff_reconciliation_proposals SET status='completed',completed_at=clock_timestamp() WHERE id=?",[$proposalId]);
  $link=staffOidcBind($accountId,(int)$proposal['user_id']);
  query('INSERT INTO audit(user_id,action) VALUES(?,?)',[$proposal['user_id'],'riconciliazione social verificata #'.$proposalId]);
  return ['link_id'=>$link,'account_id'=>$accountId,'account_version'=>(int)$proposal['account_version'],
   'identity_id'=>$identityId,'user_id'=>(int)$proposal['user_id'],'user_version'=>(int)$proposal['user_version']];
 });
}

// An email match only selects a challenge. The operator's existing factor is mandatory.
function automaticStaffCandidate(int $accountId,int $identityId,bool $lock=false): ?array {
 if(staffAutomaticLegacyRevocationsUnresolved())return null;
 $candidate=one("SELECT a.id AS account_id,a.password_version AS account_version,
  a.identity_email,i.id AS identity_id,i.provider,i.issuer,i.subject,u.id AS user_id,u.version AS user_version
  FROM portal_accounts a JOIN portal_external_identities i ON i.portal_account_id=a.id
  JOIN users u ON u.identity_email=a.identity_email JOIN admin_mfa m ON m.user_id=u.id
  WHERE a.id=? AND i.id=? AND NOT a.test_only AND NOT a.email_unverified
   AND u.active AND NOT u.test_only AND m.secret IS NOT NULL
   AND NOT EXISTS(SELECT 1 FROM users x WHERE x.identity_email=u.identity_email AND NOT x.test_only AND x.id<>u.id)
   AND NOT EXISTS(SELECT 1 FROM portal_accounts x WHERE x.identity_email=a.identity_email AND NOT x.test_only AND x.id<>a.id)
   AND NOT EXISTS(SELECT 1 FROM staff_portal_links l WHERE l.user_id=u.id OR l.portal_account_id=a.id)".
   ($lock?' FOR UPDATE OF a,i,u,m':''),[$accountId,$identityId]);
 if(!$candidate)return null;
 $uid=(int)$candidate['user_id'];
 $user=activeStaff($uid,(int)$candidate['user_version']);
 if(!$user||!staffHasOperationalRole($user))return null;
 if(one("SELECT 1 FROM staff_reconciliation_proposals WHERE (user_id=? OR account_id=?)
  AND (status IN ('revoked','cancelled','completed') OR
   (status='pending' AND (user_id<>? OR account_id<>? OR identity_id<>?)))",
  [$uid,$accountId,$uid,$accountId,$identityId]))return null;
 if(staffAutomaticRevocationBlocks($accountId,$uid))return null;
 $candidate['roles']=json_encode(staffReconciliationRoles($uid),JSON_THROW_ON_ERROR);
 $candidate['factor_hash']=staffReconciliationFactorHash($uid);
 $candidate['id']=0;
 return $candidate;
}

function automaticStaffComplete(array $pending): ?array {
 return atomic(function()use($pending){
  query('SELECT pg_advisory_xact_lock(68170425)');
  $email=one('SELECT identity_email FROM portal_accounts WHERE id=?',[$pending['account_id']])['identity_email']??null;
  if(!is_string($email))return null;
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$email]);
  $current=automaticStaffCandidate((int)$pending['account_id'],(int)$pending['identity_id'],true);
  if(!$current||$current!==$pending['automatic']||!participantOidcFeatureEnabled($current['provider'],true))return null;
  $uid=(int)$current['user_id'];
  query("UPDATE staff_reconciliation_proposals SET
   status=CASE WHEN expires_at<=clock_timestamp() THEN 'expired' ELSE 'completed' END,
   status_reason=CASE WHEN expires_at<=clock_timestamp() THEN 'expired' ELSE 'automatic_verified' END,
   completed_at=CASE WHEN expires_at>clock_timestamp() THEN clock_timestamp() ELSE NULL END
   WHERE user_id=? AND account_id=? AND identity_id=? AND status='pending'",
   [$uid,$current['account_id'],$current['identity_id']]);
  $link=staffOidcBind((int)$current['account_id'],$uid);
  query('INSERT INTO audit(user_id,action) VALUES(?,?)',[$uid,'collegamento automatico con MFA #'.$link]);
  return ['link_id'=>$link,'account_id'=>(int)$current['account_id'],'identity_id'=>(int)$current['identity_id'],
   'account_version'=>(int)$current['account_version'],'user_id'=>$uid,'user_version'=>(int)$current['user_version']];
 });
}
