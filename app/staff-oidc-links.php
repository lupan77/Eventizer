<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/event-registration-roles.php';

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
