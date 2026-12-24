<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/event-registration-roles.php';

function staffOidcReconciliationDryRun(): array {
 require_once __DIR__.'/staff-reconciliation.php';
 $report=['linked'=>[],'automatic'=>[],'manual'=>[],'conflicts'=>[],'local_only'=>[]];
 $users=rows('SELECT u.id,u.identity_email,u.active,l.id AS link_id,l.portal_account_id,
  a.email_unverified,a.test_only AS account_test,
  EXISTS(SELECT 1 FROM portal_external_identities i WHERE i.portal_account_id=a.id) AS has_social
  FROM users u LEFT JOIN staff_portal_links l ON l.user_id=u.id
  LEFT JOIN portal_accounts a ON a.id=l.portal_account_id
  WHERE NOT u.test_only ORDER BY u.id');
 foreach($users as $user){
  $id=(int)$user['id'];
  if($user['link_id']!==null){
   $group=!flag($user['email_unverified'])&&!flag($user['account_test'])&&flag($user['has_social'])?'linked':'conflicts';
   $report[$group][]=['user_id'=>$id,'account_id'=>(int)$user['portal_account_id']];
   continue;
  }
  $candidates=rows('SELECT a.id,a.email_unverified,l.user_id AS linked_user
   FROM portal_accounts a
   LEFT JOIN staff_portal_links l ON l.portal_account_id=a.id
   WHERE a.identity_email=? AND NOT a.test_only
    AND EXISTS(SELECT 1 FROM portal_external_identities i WHERE i.portal_account_id=a.id) ORDER BY a.id',
   [$user['identity_email']]);
  if(!$candidates){$report['local_only'][]=['user_id'=>$id];continue;}
  $duplicates=(int)one('SELECT count(*) AS n FROM users WHERE identity_email=? AND NOT test_only',
   [$user['identity_email']])['n']>1||
   (int)one('SELECT count(*) AS n FROM portal_accounts WHERE identity_email=? AND NOT test_only',
    [$user['identity_email']])['n']>1;
  $conflict=$duplicates||count($candidates)!==1||!flag($user['active']);
  foreach($candidates as $candidate)
   $conflict=$conflict||$candidate['linked_user']!==null||flag($candidate['email_unverified']);
  $entry=['user_id'=>$id,'candidate_account_ids'=>array_map('intval',array_column($candidates,'id'))];
  if($conflict){$report['conflicts'][]=$entry;continue;}
  $identityIds=array_map('intval',array_column(rows(
   'SELECT id FROM portal_external_identities WHERE portal_account_id=? ORDER BY id',[$candidates[0]['id']]),'id'));
  $eligible=array_values(array_filter($identityIds,fn($identityId)=>
   automaticStaffCandidate((int)$candidates[0]['id'],$identityId)!==null));
  if($eligible){
   $entry['candidate_identity_ids']=$eligible;
   $report['automatic'][]=$entry;
  }else $report['manual'][]=$entry;
 }
 return $report;
}

function staffOidcBind(int $accountId,int $userId): int {
 if(!$GLOBALS['db']->inTransaction())throw new LogicException('Il collegamento deve essere atomico.');
 query('SELECT pg_advisory_xact_lock(68170425)');
 $account=one('SELECT id FROM portal_accounts WHERE id=? AND NOT email_unverified AND NOT test_only FOR UPDATE',[$accountId]);
 $user=one('SELECT id FROM users WHERE id=? AND active AND NOT test_only FOR UPDATE',[$userId]);
 if(!$account||!$user)
  throw new DomainException('Profilo o utente operativo non disponibile. Richiedi una verifica assistita.');
 if(!one('SELECT id FROM portal_external_identities WHERE portal_account_id=? LIMIT 1 FOR SHARE',[$accountId]))
  throw new DomainException('Il profilo non ha un accesso social. Richiedi una verifica assistita.');
 $links=rows('SELECT id,portal_account_id,user_id FROM staff_portal_links
  WHERE portal_account_id=? OR user_id=? FOR UPDATE',[$accountId,$userId]);
 if($links){
  if(count($links)===1&&(int)$links[0]['portal_account_id']===$accountId&&(int)$links[0]['user_id']===$userId){
   syncAdminEventRegistrations(userId:$userId);
   return (int)$links[0]['id'];
  }
  throw new DomainException('Collegamento già utilizzato. Richiedi una verifica assistita.');
 }
 $linkId=(int)one('INSERT INTO staff_portal_links(portal_account_id,user_id) VALUES(?,?) RETURNING id',[$accountId,$userId])['id'];
 syncAdminEventRegistrations(userId:$userId);
 return $linkId;
}
