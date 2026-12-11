<?php
declare(strict_types=1);
defined('AMV') || exit;

function eventRegistrationIdentity(): string {
 return 'coalesce(a.identity_email,lower(btrim(p.email)))';
}

function registerEventStaff(array $event,array $user,bool $automatic): void {
 $address=$user['identity_email'];
 $identity=eventRegistrationIdentity();
 $registrations=rows("SELECT p.id,p.registered,p.eligible FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND $identity=? ORDER BY (p.registered AND p.eligible) DESC,
  (p.portal_account_id IS NOT NULL) DESC,p.id FOR UPDATE OF p",[$event['id'],$address]);
 $person=$registrations[0]??null;
 $registered=$person&&flag($person['eligible'])&&flag($person['registered']);
 if(!$registered){
  if($person){
   $person=one("UPDATE people SET registered=true,eligible=true,cancelled_at=NULL,
    badge=CASE WHEN cancelled_at IS NOT NULL AND checked_in IS NULL THEN ? ELSE badge END,
    staff_questions_pending=?,admin_auto_enrolled=? WHERE id=? RETURNING *",
    [bin2hex(random_bytes(16)),(int)!$automatic,(int)$automatic,$person['id']]);
  }else{
   $account=one('SELECT id,first_name,last_name,company,job FROM portal_accounts
    WHERE identity_email=? AND NOT test_only AND NOT email_unverified',[$address]);
   $names=preg_split('/\s+/u',trim($user['name']),2);
   $person=one('INSERT INTO people(event_id,first_name,last_name,email,company,job,badge,portal_account_id,
    registered,staff_questions_pending,admin_auto_enrolled) VALUES(?,?,?,?,?,?,?,?,true,?,?) RETURNING *',
    [$event['id'],($account['first_name']??'')?:($names[0]??''),($account['last_name']??'')?:($names[1]??''),
     $address,$account['company']??'',$account['job']??'',bin2hex(random_bytes(16)),$account['id']??null,
     (int)!$automatic,(int)$automatic]);
  }
 }
 query("UPDATE people SET ".($automatic?'admin_staff=true':"registration_kind='staff'")."
  WHERE event_id=? AND id IN (SELECT p.id FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND $identity=? AND ".($automatic?'NOT p.admin_staff':"p.registration_kind<>'staff'").")",
  [$event['id'],$event['id'],$address]);
 if(!$registered){
  query('DELETE FROM event_waitlist WHERE event_id=? AND account_id IN
   (SELECT id FROM portal_accounts WHERE identity_email=? AND NOT test_only)',[$event['id'],$address]);
  if(!$automatic)
   queueRegistrationNotice($event,['email'=>$address,'first_name'=>$person['first_name'],'last_name'=>$person['last_name']],$person['badge']);
 }
}

// Admin and event writes take the same advisory lock before provisioning to cover events created concurrently.
function syncAdminEventRegistrations(?int $eventId=null,?int $userId=null): void {
 $admins=rows('SELECT name,identity_email FROM users WHERE admin AND active AND NOT test_only'.
  ($userId===null?'':' AND id=?').' ORDER BY id',$userId===null?[]:[$userId]);
 if(!$admins)return;
 $events=rows('SELECT * FROM events WHERE NOT test_only'.($eventId===null?'':' AND id=?').
  ' ORDER BY id FOR UPDATE',$eventId===null?[]:[$eventId]);
 foreach($events as $event)foreach($admins as $admin)registerEventStaff($event,$admin,true);
}

function revokeAdminEventRegistrations(string $address): void {
 $identity=eventRegistrationIdentity();
 query("UPDATE people target SET admin_staff=false,admin_auto_enrolled=false,
  registration_kind=CASE WHEN admin_auto_enrolled AND source.keep THEN 'staff' ELSE target.registration_kind END,
  registered=CASE WHEN admin_auto_enrolled AND NOT source.keep THEN false ELSE target.registered END,
  eligible=CASE WHEN admin_auto_enrolled AND NOT source.keep THEN false ELSE target.eligible END
  FROM (SELECT p.id,(p.checked_in IS NOT NULL OR e.archived OR e.manually_completed OR e.end_at<=CURRENT_TIMESTAMP) AS keep
   FROM people p JOIN events e ON e.id=p.event_id LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
   WHERE p.admin_staff AND $identity=?) source WHERE target.id=source.id",[$address]);
}

function saveStaffEventAssignments(array $user,array $selected,array $previous): void {
 $ids=array_keys($selected+$previous);
 sort($ids,SORT_NUMERIC);
 foreach($ids as $id){
  $event=one('SELECT e.* FROM events e WHERE id=? AND '.ROLE_ASSIGNABLE_EVENT.' FOR UPDATE',[$id]);
  if(!$event)throw new DomainException('Un evento Staff non è più disponibile.');
  if(isset($selected[$id]))registerEventStaff($event,$user,false);
  else{
   $identity=eventRegistrationIdentity();
   query("UPDATE people SET registration_kind='participant',staff_questions_pending=false WHERE registration_kind='staff'
    AND id IN (SELECT p.id FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
     WHERE p.event_id=? AND $identity=?)",[$id,$user['identity_email']]);
  }
 }
}
