<?php
declare(strict_types=1);
defined('AMV') || exit;

const ROLE_ASSIGNABLE_EVENT='NOT e.archived AND NOT e.test_only AND NOT e.manually_completed AND e.end_at>CURRENT_TIMESTAMP';

function eventRegistrationIdentity(): string {
 return 'coalesce(a.identity_email,lower(btrim(p.email)))';
}

function registerEventStaff(array $event,array $user,bool $automatic): void {
 registerEventRole($event,$user,$automatic?'admin':'staff');
}

function eventRoleLegacyEligible(): string {
 return "(p.portal_account_id IS NOT NULL OR NOT EXISTS(SELECT 1 FROM portal_accounts pending
  WHERE pending.identity_email=lower(btrim(p.email)) AND NOT pending.test_only AND pending.email_unverified))";
}

function eventRolePersonPredicate(): string {
 return 'id IN (SELECT p.id FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND '.eventRegistrationIdentity().'=? AND '.eventRoleLegacyEligible().')';
}

function registerEventRole(array $event,array $user,string $role,bool $notify=true): void {
 $column=match($role){
  'admin'=>'admin_staff','staff'=>'assigned_staff','desk-organizer'=>'operational_staff','sponsor'=>'assigned_sponsor'
 };
 $questions=in_array($role,['staff','desk-organizer'],true);
 $automatic=$role==='admin';
 $address=$user['identity_email'];
 $identity=eventRegistrationIdentity();
 $account=one('SELECT id,identity_email,first_name,last_name,company,job,email_unverified FROM portal_accounts
  WHERE identity_email=? AND NOT test_only',[$address]);
 if(!$account){
  query('INSERT INTO portal_accounts(email,email_unverified) VALUES(?,true) ON CONFLICT(email,test_only) DO NOTHING',[$address]);
  $account=one('SELECT id,identity_email,first_name,last_name,company,job,email_unverified FROM portal_accounts
   WHERE identity_email=? AND NOT test_only',[$address])??throw new DomainException('Impossibile creare il profilo operativo.');
 }
 requireVerifiedLegacyBooking((int)$event['id'],$account);
 $unverified=flag($account['email_unverified']);
 $owner=$unverified?'p.portal_account_id=?':"$identity=?";
 $registrations=rows("SELECT p.id,p.registered,p.eligible FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND $owner ORDER BY (p.registered AND p.eligible) DESC,
  (p.portal_account_id IS NOT NULL) DESC,p.id FOR UPDATE OF p",[$event['id'],$unverified?$account['id']:$address]);
 $person=$registrations[0]??null;
 $registered=$person&&flag($person['eligible'])&&flag($person['registered']);
 if(!$registered){
  if($person){
   $person=one("UPDATE people SET registered=true,eligible=true,cancelled_at=NULL,sharing=true,sharing_registrants=false,
    badge=CASE WHEN cancelled_at IS NOT NULL AND checked_in IS NULL THEN ? ELSE badge END,
    staff_questions_pending=?,admin_auto_enrolled=? WHERE id=? RETURNING *",
    [bin2hex(random_bytes(16)),(int)$questions,(int)$automatic,$person['id']]);
  }else{
   $complete=$account['first_name']!==''&&$account['last_name']!=='';
   $first=$complete?$account['first_name']:($user['first_name']??$user['name']);
   $last=$complete?$account['last_name']:($user['last_name']??'');
   $person=one('INSERT INTO people(event_id,first_name,last_name,email,company,job,badge,portal_account_id,
    registered,sharing,staff_questions_pending,admin_auto_enrolled) VALUES(?,?,?,?,?,?,?,?,true,true,?,?) RETURNING *',
    [$event['id'],$first,$last,
     $address,$account['company'],$account['job'],bin2hex(random_bytes(16)),$account['id'],
     (int)$questions,(int)$automatic]);
  }
 }
 if($unverified)query("UPDATE people SET $column=true WHERE NOT $column AND id=?",[$person['id']]);
 else query("UPDATE people SET $column=true WHERE NOT $column AND ".eventRolePersonPredicate(),[$event['id'],$address]);
 if(!$registered){
  query('DELETE FROM event_waitlist WHERE event_id=? AND account_id IN
   (SELECT id FROM portal_accounts WHERE identity_email=? AND NOT test_only)',[$event['id'],$address]);
  if(!$automatic&&$notify){
   $mail=queueRegistrationNotice($event,['email'=>$address,'first_name'=>$person['first_name'],'last_name'=>$person['last_name']],$person['badge']);
   if($unverified)query('UPDATE mail_outbox SET last_result=? WHERE id=?',[MAIL_AWAITING_VERIFICATION,$mail]);
  }
 }
}

// Admin and event writes take the same advisory lock before provisioning to cover events created concurrently.
function syncAdminEventRegistrations(?int $eventId=null,?int $userId=null): void {
 $admins=rows('SELECT name,identity_email FROM users WHERE admin AND active AND NOT test_only'.
  ($userId===null?'':' AND id=?').' ORDER BY id',$userId===null?[]:[$userId]);
 if(!$admins)return;
 $events=rows('SELECT e.* FROM events e WHERE '.ROLE_ASSIGNABLE_EVENT.($eventId===null?'':' AND e.id=?').
  ' ORDER BY id FOR UPDATE',$eventId===null?[]:[$eventId]);
 foreach($events as $event)foreach($admins as $admin)registerEventStaff($event,$admin,true);
}

function changeEventArchive(int $eventId,bool $archived): bool {
 return atomic(function()use($eventId,$archived){
  if(!$archived)query('SELECT pg_advisory_xact_lock(68170425)');
  $changed=query('UPDATE events SET archived=?,archived_at=CASE WHEN CAST(? AS boolean) THEN clock_timestamp() END,
   desk_open=false,pin_epoch=pin_epoch+1 WHERE id=? AND archived<>CAST(? AS boolean)',
   [(int)$archived,(int)$archived,$eventId,(int)$archived])->rowCount()===1;
  if($changed&&!$archived)syncAdminEventRegistrations($eventId);
  return $changed;
 });
}

function revokeAdminEventRegistrations(string $address): void {
 $identity=eventRegistrationIdentity();
 query("UPDATE people target SET admin_staff=false,admin_auto_enrolled=false,
  registration_kind=CASE WHEN admin_auto_enrolled AND source.keep THEN 'staff' ELSE target.registration_kind END,
  registered=CASE WHEN admin_auto_enrolled AND NOT source.keep THEN false ELSE target.registered END,
  eligible=CASE WHEN admin_auto_enrolled AND NOT source.keep THEN false ELSE target.eligible END
  FROM (SELECT p.id,(p.checked_in IS NOT NULL OR e.archived OR e.manually_completed OR e.end_at<=CURRENT_TIMESTAMP) AS keep
   FROM people p JOIN events e ON e.id=p.event_id LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
   WHERE p.admin_staff AND $identity=? AND ".eventRoleLegacyEligible().") source WHERE target.id=source.id",[$address]);
}

function saveStaffEventAssignments(array $user,array $selected,array $previous): void {
 $ids=array_keys($selected+$previous);
 sort($ids,SORT_NUMERIC);
 foreach($ids as $id){
  $event=one('SELECT e.* FROM events e WHERE id=? AND '.ROLE_ASSIGNABLE_EVENT.' FOR UPDATE',[$id]);
  if(!$event)throw new DomainException('Un evento Staff non è più disponibile.');
  if(isset($selected[$id]))registerEventStaff($event,$user,false);
  else query("UPDATE people SET assigned_staff=false,registration_kind=CASE WHEN registration_kind='staff' THEN 'participant' ELSE registration_kind END,
    staff_questions_pending=staff_questions_pending AND operational_staff WHERE ".eventRolePersonPredicate(),[$id,$user['identity_email']]);
 }
}

function saveOperationalStaffEvents(array $user,array $selected,array $events,bool $admin): void {
 $identity=eventRegistrationIdentity();
 $existing=array_column(rows("SELECT DISTINCT p.event_id FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.operational_staff AND $identity=? AND ".eventRoleLegacyEligible(),[$user['identity_email']]),'event_id','event_id');
 foreach($events as $option){
  $id=(int)$option['id'];
  if(isset($selected[$id])){
   if($admin)continue;
   $event=one('SELECT e.* FROM events e WHERE id=? AND '.ROLE_ASSIGNABLE_EVENT.' FOR UPDATE',[$id]);
   if(!$event)throw new DomainException('Un evento operativo non è più disponibile.');
   registerEventRole($event,$user,'desk-organizer');
  }elseif(isset($existing[$id])){
   query("UPDATE people SET operational_staff=false,
    staff_questions_pending=staff_questions_pending AND (assigned_staff OR registration_kind='staff')
    WHERE ".eventRolePersonPredicate(),[$id,$user['identity_email']]);
  }
 }
}

function backfillEventRoleCategories(): void {
 $assignments=rows("SELECT user_id,event_id,'desk-organizer' AS role FROM desks
  UNION SELECT user_id,event_id,'desk-organizer' FROM event_organizers
  UNION SELECT m.user_id,s.event_id,'sponsor' FROM sponsor_users m JOIN sponsors s ON s.id=m.sponsor_id
  ORDER BY event_id,user_id,role");
 foreach($assignments as $assignment){
  $user=one('SELECT name,identity_email,admin FROM users WHERE id=? AND NOT test_only',[$assignment['user_id']]);
  if(!$user)continue;
  $event=one('SELECT * FROM events WHERE id=? AND NOT test_only',[$assignment['event_id']]);
  if(!$event)continue;
  if(eventCompleted($event)||flag($event['archived'])||flag($user['admin'])){
   $column=$assignment['role']==='sponsor'?'assigned_sponsor':'operational_staff';
   query("UPDATE people SET $column=true WHERE NOT $column AND ".eventRolePersonPredicate(),[$event['id'],$user['identity_email']]);
  }else registerEventRole($event,$user,$assignment['role'],false);
 }
}
