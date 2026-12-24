<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/staff-oidc-links.php';
require_once __DIR__.'/staff-reconciliation.php';

function eventDeletionChallenge(int $eventId,int $adminId): string {
 $code=(string)random_int(10000000,99999999);
 $_SESSION['event_deletion']=[$eventId,$adminId,$code,time()+600];
 return $code;
}

function confirmEventDeletion(int $eventId,int $adminId,mixed $code): bool {
 $challenge=$_SESSION['event_deletion']??null;
 unset($_SESSION['event_deletion']);
 return $challenge&&$challenge[0]===$eventId&&$challenge[1]===$adminId&&$challenge[3]>time()&&
  is_string($code)&&preg_match('/\A[0-9]{8}\z/',$code)&&hash_equals($challenge[2],$code);
}

function deleteEventData(int $eventId): void {
 atomic(function()use($eventId){
  if(!one('SELECT id FROM events WHERE id=? FOR UPDATE',[$eventId]))
   throw new DomainException('Evento non disponibile.');
  query('SELECT id FROM mail_campaigns WHERE event_id=? FOR UPDATE',[$eventId]);
  query('INSERT INTO mail_campaign_image_cleanup(token)
   SELECT i.token FROM mail_campaign_images i JOIN mail_campaigns c ON c.id=i.campaign WHERE c.event_id=?
   ON CONFLICT DO NOTHING',[$eventId]);
  query('DELETE FROM events WHERE id=?',[$eventId]);
  $path=coverPath($eventId);
  if(is_file($path)&&!unlink($path))throw new DomainException('Impossibile eliminare la copertina dal server.');
 });
 unset($_SESSION['badges'][$eventId]);
}

function roleAssignmentIds(string $field,array $options): array {
 $values=$_POST[$field]??[];
 if(!is_array($values))throw new DomainException('Controlla le assegnazioni dei ruoli.');
 $allowed=array_fill_keys(array_column($options,'id'),true);
 $ids=[];
 foreach($values as $value){
  $id=is_string($value)?filter_var($value,FILTER_VALIDATE_INT):false;
  if($id===false||!isset($allowed[$id]))throw new DomainException('Un evento o stand selezionato non è più disponibile per l’assegnazione.');
  $ids[$id]=true;
 }
 return $ids;
}

function roleAssignmentMenu(string $label,string $choices,string $empty): string {
 return $choices===''?'<p class=muted>'.h($empty).'</p>':
  '<details class=role-picker><summary>'.h($label).'<span class=muted data-role-count></span></summary>'.
  '<div class=role-options>'.$choices.'</div></details>';
}

function revokeManagedStaffLink(int $linkId,int $accountId,int $userId,int $actorId,int $actorVersion): void {
 atomic(function()use($linkId,$accountId,$userId,$actorId,$actorVersion){
  query('SELECT pg_advisory_xact_lock(68170425)');
  if(!one('SELECT id FROM users WHERE id=? AND version=? AND admin AND active AND NOT test_only FOR UPDATE',[$actorId,$actorVersion]))
   throw new DomainException('Sessione amministratore non più autorizzata.');
  $link=one('DELETE FROM staff_portal_links WHERE id=? AND portal_account_id=? AND user_id=? RETURNING id',
   [$linkId,$accountId,$userId]);
  if(!$link)throw new DomainException('Collegamento non più disponibile. Richiedi una verifica assistita.');
  audit('blocco associazione automatica operatore #'.$userId);
  audit('blocco associazione automatica profilo #'.$accountId);
  audit('collegamento social operativo revocato #'.$linkId);
 });
}

function managedTrustedSocialIdentity(int $accountId,int $userId): ?array {
 foreach(rows('SELECT id,provider,issuer,subject FROM portal_external_identities WHERE portal_account_id=? ORDER BY id',
  [$accountId]) as $identity)
  if(staffTrustedLegacyCandidate($accountId,(int)$identity['id'])===$userId)return $identity;
 return null;
}

function bindManagedTrustedSocialIdentity(int $accountId,int $userId): void {
 if(!$GLOBALS['db']->inTransaction())throw new LogicException('Il collegamento deve essere atomico.');
 if(one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=? AND user_id=? FOR UPDATE',[$accountId,$userId]))return;
 $identity=managedTrustedSocialIdentity($accountId,$userId);
 if(!$identity)throw new DomainException('Il profilo è cambiato. Riapri la scheda utente.');
 query("UPDATE staff_reconciliation_proposals SET status='completed',status_reason='automatic_trusted',
  completed_at=clock_timestamp() WHERE account_id=? AND identity_id=? AND user_id=? AND status='pending'",
  [$accountId,$identity['id'],$userId]);
 staffOidcBind($accountId,$userId);
 audit('collegamento automatico account storico');
}

function manageUser(int $uid,bool $saving,int $accountId=0,int $identityId=0): void {
 global $cfg;
 $actor=admin();
 $testAdmin=flag($actor['test_only']);
 $listPage=$identityId?id('pagina'):0;
 $listParams=$listPage?['pagina'=>$listPage]:[];
 $candidate=$identityId?id('candidato'):0;
 if($candidate)$listParams['candidato']=$candidate;
 $identityTabs='';
 if($identityId){
  $identity=one('SELECT email FROM portal_identities WHERE id=?',[$identityId])??error(404,'Utente non trovato.');
  if(!$accountId&&!$uid){
   $profiles=rows("SELECT a.id,a.first_name,a.last_name,a.test_only,a.email_unverified,
    (SELECT string_agg(i.provider,', ' ORDER BY i.provider) FROM portal_external_identities i WHERE i.portal_account_id=a.id) AS providers,
    (SELECT l.user_id FROM staff_portal_links l WHERE l.portal_account_id=a.id) AS linked_user,
    EXISTS(SELECT 1 FROM people p WHERE p.portal_account_id=a.id AND p.registered AND p.eligible
     AND (p.assigned_staff OR p.registration_kind='staff')) AS staff
    FROM portal_accounts a WHERE a.identity_email=? AND (NOT CAST(? AS boolean) OR a.test_only) ORDER BY a.id",
    [$identity['email'],(int)$testAdmin]);
   $operators=rows('SELECT u.id,u.name,u.identity_email,u.test_only,u.admin,u.active,
    (SELECT l.portal_account_id FROM staff_portal_links l WHERE l.user_id=u.id) AS linked_account,
    EXISTS(SELECT 1 FROM admin_mfa m WHERE m.user_id=u.id AND m.secret IS NOT NULL) AS mfa,
    EXISTS(SELECT 1 FROM event_organizers o WHERE o.user_id=u.id) AS organizer,
    EXISTS(SELECT 1 FROM desks d WHERE d.user_id=u.id) AS desk,
    EXISTS(SELECT 1 FROM sponsor_users s WHERE s.user_id=u.id) AS sponsor
    FROM users u WHERE (u.identity_email=? OR u.id=?) AND (NOT CAST(? AS boolean) OR u.test_only) ORDER BY u.id',
    [$identity['email'],$candidate,(int)$testAdmin]);
   $context=$_GET['contesto']??null;
   if($context==='reale'||$context==='prova'){
    $scope=$context==='prova';
    $profiles=array_values(array_filter($profiles,static fn($item)=>flag($item['test_only'])===$scope));
    $operators=array_values(array_filter($operators,static fn($item)=>flag($item['test_only'])===$scope));
   }
   if(count($profiles)+count($operators)===1){
    if($profiles)$accountId=(int)$profiles[0]['id'];
    else $uid=(int)$operators[0]['id'];
   }elseif(count($profiles)===1&&count($operators)===1&&
     (one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=? AND user_id=?',
      [$profiles[0]['id'],$operators[0]['id']])||
      managedTrustedSocialIdentity((int)$profiles[0]['id'],(int)$operators[0]['id']))){
    $accountId=(int)$profiles[0]['id'];
    $uid=(int)$operators[0]['id'];
   }else{
   if($saving){
    $action=field('action');
    if($action==='find-reconciliation-operator'){
     $candidateId=filter_var($_POST['candidate_user_id']??null,FILTER_VALIDATE_INT);
     if(!$candidateId||!one('SELECT 1 FROM users WHERE id=? AND NOT test_only',[$candidateId]))
      throw new DomainException('Operatore non disponibile.');
     amvRedirect('admin-user',['i'=>$identityId,'candidato'=>$candidateId]+($listPage?['pagina'=>$listPage]:[]));
    }elseif($action==='propose-reconciliation'){
     throw new DomainException('Le proposte manuali non sono più disponibili: i casi compatibili vengono collegati al login social.');
    }elseif($action==='revoke-reconciliation'){
     if(isset($_SESSION['staff_oidc']))
      throw new DomainException('Per revocare una proposta precedente usa una sessione amministrativa locale.');
     $proposalId=filter_var($_POST['proposal_id']??null,FILTER_VALIDATE_INT);
     if(!$proposalId||!one('SELECT 1 FROM staff_reconciliation_proposals p
      WHERE p.id=? AND (EXISTS(SELECT 1 FROM portal_accounts a WHERE a.id=p.account_id AND a.identity_email=?)
       OR EXISTS(SELECT 1 FROM users u WHERE u.id=p.user_id AND u.identity_email=?))',
      [$proposalId,$identity['email'],$identity['email']]))
      throw new DomainException('Proposta non disponibile.');
     staffReconciliationRevoke((int)$proposalId,(int)$actor['id'],(int)($_SESSION['version']??-1),field('mfa_code',64));
     flash('Proposta revocata.');
    }else error(403,'Seleziona esplicitamente un profilo o un utente operativo.');
    amvRedirect('admin-user',['i'=>$identityId]+$listParams);
   }
   $choices='<p>Gli account storici con corrispondenza univoca o proposta compatibile vengono collegati automaticamente durante l’accesso social o nella sessione social attiva. Revoche e conflitti impediscono il collegamento.</p>';
   if(staffAutomaticLegacyRevocationsUnresolved())
    $choices.='<p class=alert>Le revoche storiche non identificano entrambi gli account: non creare nuovi collegamenti senza una procedura verificata.</p>';
   $choices.='<ul class=list>';
   foreach($profiles as $item){
    $choices.='<li>'.a('admin-user','Profilo #'.$item['id'].' · '.$item['first_name'].' '.$item['last_name'].
     (flag($item['test_only'])?' · Test':''),['i'=>$identityId,'a'=>$item['id']]+$listParams).
     '<small>'.h('Provider: '.($item['providers']??'nessuno').' · '.
      (flag($item['email_unverified'])?'Profilo non verificato':'Profilo verificato').' · '.
      (flag($item['staff'])?'Staff assegnato · ':'').
      ($item['linked_user']?'Collegato all’operatore #'.$item['linked_user']:'Nessun operatore associato')).'</small></li>';
   }
   foreach($operators as $item){
    $roles=[];
    foreach(['admin'=>'Administrator','organizer'=>'Organizer','desk'=>'Desk','sponsor'=>'Sponsor'] as $key=>$label)
     if(flag($item[$key]))$roles[]=$label;
    $choices.='<li>'.a('admin-user','Operatore #'.$item['id'].' · '.$item['name'].
     (flag($item['test_only'])?' · Test':''),($item['identity_email']===$identity['email']?['i'=>$identityId]:[])+['u'=>$item['id']]+$listParams).
     '<small>'.h('Ruoli: '.($roles?implode(', ',$roles):'nessuno').' · '.
      (flag($item['active'])?'Attivo':'Disattivato').' · MFA '.
      (flag($item['mfa'])?'configurata':'non configurata').' · '.
      ($item['linked_account']?'Collegato al profilo #'.$item['linked_account']:'Nessun profilo associato')).'</small></li>';
   }
   $choices.='</ul>';
   $choices.='<details><summary>Gestisci eccezioni e proposte precedenti</summary>';
   if($profiles&&!$testAdmin)
    $choices.='<p>Se l’operatore storico ha un indirizzo diverso, cerca esplicitamente il suo ID; la ricerca non prova il collegamento.</p>'.
     post('admin-user',['i'=>$identityId]+$listParams).'<input type=hidden name=action value=find-reconciliation-operator>'.
     in('ID operatore storico','candidate_user_id','','number',true,'min=1').button('Cerca operatore','secondary').'</form>';
   $proposals=rows("SELECT p.id,p.account_id,p.user_id,p.provider,p.roles,p.verification_reference,p.expires_at,p.status,p.status_reason,
    p.expires_at>clock_timestamp() AS unexpired
    FROM staff_reconciliation_proposals p WHERE
    (EXISTS(SELECT 1 FROM portal_accounts a WHERE a.id=p.account_id AND a.identity_email=?)
     OR EXISTS(SELECT 1 FROM users u WHERE u.id=p.user_id AND u.identity_email=?)) ORDER BY p.id DESC LIMIT 20",
    [$identity['email'],$identity['email']]);
   foreach($proposals as $proposal){
    $roles=json_decode($proposal['roles'],true,flags:JSON_THROW_ON_ERROR);
    $displayStatus=$proposal['status']==='pending'&&!flag($proposal['unexpired'])?'expired':$proposal['status'];
    $reasons=['user_changed'=>'operatore o approvatore modificato','account_changed'=>'profilo modificato',
     'identity_changed'=>'identità modificata','factor_changed'=>'fattore MFA modificato',
     'role_changed'=>'ruoli modificati','link_changed'=>'collegamento modificato',
     'requirements_changed'=>'requisiti non più soddisfatti','expired'=>'scaduta','admin_revoked'=>'revocata'];
    $choices.='<section><h2>Proposta #'.h($proposal['id']).'</h2><p>'.h('Profilo #'.$proposal['account_id'].
     ' · Operatore #'.$proposal['user_id'].' · '.$proposal['provider'].' · '.staffReconciliationRolesText($roles).
     ' · Riferimento: '.$proposal['verification_reference'].' · Scadenza: '.$proposal['expires_at'].
     ' · Stato: '.$displayStatus.(isset($reasons[$proposal['status_reason']??''])?' · '.$reasons[$proposal['status_reason']]:'')).'</p>';
    if($displayStatus==='pending'&&!isset($_SESSION['staff_oidc']))$choices.=
     post('admin-user',['i'=>$identityId]+$listParams).'<input type=hidden name=action value=revoke-reconciliation>'.
     '<input type=hidden name=proposal_id value="'.h($proposal['id']).'">'.
     in('Codice MFA amministratore','mfa_code','','text',true,'autocomplete=one-time-code maxlength=64').
     button('Revoca proposta','secondary').'</form>';
    $choices.='</section>';
   }
   $choices.='</details>';
   page('Seleziona account',heading('Seleziona account','Amministrazione').'<section class=surface>'.$choices.'</section>');
   return;
   }
  }
 }
 $account=$accountId?(one('SELECT * FROM portal_accounts WHERE id=?',[$accountId])??error(404,'Account non trovato.')):null;
 $u=$uid?one('SELECT * FROM users WHERE id=?',[$uid]):($account?
  one('SELECT u.* FROM users u JOIN staff_portal_links l ON l.user_id=u.id WHERE l.portal_account_id=?',[$accountId]):null);
 if($uid&&!$u)error(404,'Utente non trovato.');
 if($identityId&&($accountId?($account&&$account['identity_email']!==$identity['email']):
   ($u&&$u['identity_email']!==$identity['email'])))
  error(404,'Account non trovato.');
 $trustedPending=null;
 if($account&&$u&&!one('SELECT 1 FROM staff_portal_links WHERE portal_account_id=? AND user_id=?',[$account['id'],$u['id']])){
  $trustedPending=managedTrustedSocialIdentity((int)$account['id'],(int)$u['id']);
  if(!$trustedPending)error(404,'Account non trovato.');
 }
 if(!$account&&$u)$account=one('SELECT a.* FROM portal_accounts a JOIN staff_portal_links l ON l.portal_account_id=a.id WHERE l.user_id=?',[$u['id']]);
 $uid=(int)($u['id']??0);
 $profileCanAssign=$account&&!flag($account['email_unverified']);
 $test=flag($account['test_only']??$u['test_only']??$testAdmin);
 if($testAdmin&&!$test)error(404,'Utente non trovato.');
 $params=($identityId?['i'=>$identityId]+$listParams:[])+
  ($accountId?(['a'=>$accountId]+($trustedPending?['u'=>$uid]:[])):($uid?['u'=>$uid]:[]));
 $targetEmail=$account['identity_email']??$u['identity_email']??null;
 $staffName=$u['name']??trim(($account['first_name']??'').' '.($account['last_name']??''));
 $target=($targetEmail!==null)?one('SELECT id,email FROM portal_identities WHERE email=?',[$targetEmail]):null;
 if($saving&&field('action')==='delete-user'){
  if(!$target||$testAdmin)error(403,'Eliminazione non disponibile.');
  deleteGlobalUser((int)$target['id'],(int)me()['id'],$listPage);
 }
 $events=$test?[]:rows('SELECT e.id,e.title,e.start_at FROM events e WHERE '.ROLE_ASSIGNABLE_EVENT.' ORDER BY e.start_at,e.id');
 $stands=$test?[]:rows('SELECT s.id,s.name,s.event_id,e.title FROM sponsors s JOIN events e ON e.id=s.event_id
  WHERE '.ROLE_ASSIGNABLE_EVENT.' ORDER BY e.start_at,e.id,s.name,s.id');
 $assignedDesk=$uid?array_column(rows('SELECT event_id,pin_hash FROM desks WHERE user_id=?',[$uid]),'pin_hash','event_id'):[];
 $assignedStand=$uid?array_column(rows('SELECT sponsor_id FROM sponsor_users WHERE user_id=?',[$uid]),'sponsor_id','sponsor_id'):[];
 $assignedOrganizer=$uid?array_column(rows('SELECT event_id FROM event_organizers WHERE user_id=?',[$uid]),'event_id','event_id'):[];
 $assignedStaff=$profileCanAssign&&!$test&&!flag($u['admin']??false)?array_column(rows("SELECT DISTINCT p.event_id FROM people p
  JOIN events e ON e.id=p.event_id WHERE p.portal_account_id=? AND p.registered AND p.eligible
  AND (p.assigned_staff OR p.registration_kind='staff') AND ".ROLE_ASSIGNABLE_EVENT,
  [$account['id']]),'event_id','event_id'):[];
 $assignmentId=id('assegna');
 $assignment=null;
 if($assignmentId){
  $assignment=one('SELECT s.id,s.name,s.event_id FROM sponsors s JOIN events e ON e.id=s.event_id
   WHERE s.id=? AND '.ROLE_ASSIGNABLE_EVENT,[$assignmentId]);
  if($test||!$assignment||(!$account&&!$u))error(404,'Sponsor non disponibile.');
  $params['assegna']=$assignmentId;
  $assignedStand[$assignmentId]=$assignmentId;
 }
 if($saving){
  if($test)error(403,'Le abilitazioni di prova non possono essere riattivate.');
  $action=field('action');
  if($action==='revoke-staff-link'){
   $linkId=filter_var($_POST['staff_link_id']??null,FILTER_VALIDATE_INT);
   if(!$account||!$uid||$linkId===false||$linkId===null||$linkId<1)
    throw new DomainException('Collegamento non disponibile. Richiedi una verifica assistita.');
   revokeManagedStaffLink($linkId,(int)$account['id'],$uid,(int)$actor['id'],(int)($_SESSION['version']??-1));
   flash('Collegamento revocato.');
   amvRedirect('admin-user',['u'=>$uid]+$listParams);
  }
  if(!$account&&$u&&$action==='save-operator-profile'){
   $name=nameField('operator_name');
   $email=email();
   $version=filter_var($_POST['operator_version']??null,FILTER_VALIDATE_INT);
   if($name===''||$version===false||$version===null)
    throw new DomainException('Controlla il profilo operativo e riapri la scheda.');
   $changed=atomic(function()use($uid,$u,$name,$email,$version,$actor){
    query('SELECT pg_advisory_xact_lock(68170425)');
    if(!one('SELECT id FROM users WHERE id=? AND version=? AND admin AND active AND NOT test_only FOR UPDATE',
     [(int)$actor['id'],(int)($_SESSION['version']??-1)]))
     throw new DomainException('Sessione amministratore non più autorizzata.');
    $previous=$u['identity_email'];
    $addresses=array_unique([$previous,$email]);sort($addresses,SORT_STRING);
    foreach($addresses as $address)query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
    $current=one('SELECT id,identity_email,version FROM users WHERE id=? AND NOT test_only FOR UPDATE',[$uid]);
    if(!$current||(int)$current['version']!==$version||$current['identity_email']!==$previous||
       one('SELECT 1 FROM staff_portal_links WHERE user_id=?',[$uid]))
     throw new DomainException('Il profilo è cambiato. Riapri la scheda utente.');
    if($email!==$previous&&(one('SELECT 1 FROM portal_identities WHERE email=?',[$email])||
       one('SELECT 1 FROM participant_applications WHERE email=?
        UNION ALL SELECT 1 FROM people WHERE portal_account_id IS NULL AND lower(btrim(email))=? LIMIT 1',[$email,$email])))
     throw new DomainException('Indirizzo già utilizzato. Richiedi una verifica assistita.');
    query('UPDATE users SET name=?,email=?,version=version+1 WHERE id=?',[$name,$email,$uid]);
    audit('profilo operativo aggiornato');
    return $email!==$previous;
   });
   if($uid===(int)$_SESSION['uid'])$_SESSION['version']=(int)one('SELECT version FROM users WHERE id=?',[$uid])['version'];
   flash('Profilo operativo salvato.');
   amvRedirect('admin-user',($changed?['u'=>$uid]:$params));
  }
  if($account&&$action==='enrol')enrolPortalAccount($account,$params);
  if($account&&$target&&$action==='save-profile'){
   $first=nameField('first_name');
   $last=nameField('last_name');
   if($first===''||$last==='')throw new DomainException('Inserisci nome e cognome della persona.');
   $emailChanged=saveManagedPortalProfile($account,$target,email(),$first,$last,$uid,(int)me()['id'],
    isset($_POST['update_future_registrations']),field('profile_version',64));
   if($emailChanged&&$uid===(int)$_SESSION['uid']){
    $_SESSION['version']=(int)one('SELECT version FROM users WHERE id=?',[$uid])['version'];
    clearParticipantSession();
   }
   flash('Profilo salvato.');
   amvRedirect('admin-user',$params);
  }
  if($action!=='')error(405,'Operazione non disponibile.');
  $email=$u['email']??$account['identity_email']??email();
  if(!$uid&&!$account){
   $duplicate=one('SELECT id FROM portal_identities WHERE email=?',[$email]);
   if($duplicate){
    if($testAdmin&&!one('SELECT 1 FROM portal_accounts WHERE identity_email=? AND test_only UNION ALL
     SELECT 1 FROM users WHERE identity_email=? AND test_only LIMIT 1',[$email,$email]))
     throw new DomainException('Questo indirizzo è già associato a un account.');
    flash('L’utente esiste già. Puoi assegnargli le abilitazioni da questa scheda.');
    amvRedirect('admin-user',['i'=>$duplicate['id']]);
   }
  }
  $operatorFirst=(!$account&&!$uid)?nameField('first_name'):'';
  $operatorLast=(!$account&&!$uid)?nameField('last_name'):'';
  if(!$account&&!$uid&&($operatorFirst===''||$operatorLast===''))throw new DomainException('Inserisci nome e cognome della persona.');
  $name=($account||$uid)?$staffName:trim($operatorFirst.' '.$operatorLast);$password=inputPassword('password');
  if($name===''){
   if($account&&one('SELECT id FROM users WHERE identity_email=? AND NOT test_only LIMIT 1',[$account['identity_email']]))
    throw new DomainException('È già presente un operatore con questa email. Richiedi una verifica assistita.');
   throw new DomainException($account?'Inserisci il nome nel profilo prima di salvare i ruoli.':'Inserisci il nome della persona.');
  }
  $hash=$password!==''?makePassword('password'):null;
  $isAdmin=isset($_POST['admin']);$active=isset($_POST['active']);
  $organizerIds=roleAssignmentIds('organizer_events',$events);
  $staffIds=roleAssignmentIds('staff_events',$events);
  $deskIds=roleAssignmentIds('desks',$events);
  $standIds=roleAssignmentIds('stands',$stands);
  $pins=is_array($_POST['pins']??null)?$_POST['pins']:[];
  $saveOperator=$uid||!$account||$active||$isAdmin||$hash!==null||$organizerIds||$deskIds||$standIds;
  $selectedAccount=field('role_account_id');
  if($account&&$selectedAccount!==''&&$selectedAccount!==(string)$account['id'])
   throw new DomainException('Seleziona nuovamente il profilo esplicito prima di salvare i ruoli.');
  $actorId=(int)$actor['id'];$actorVersion=(int)($_SESSION['version']??-1);
  $enrollmentConflicts=[];
  atomic(function()use(&$uid,$name,$email,$hash,$isAdmin,$active,$events,$stands,$deskIds,$standIds,$pins,$cfg,$test,$organizerIds,$staffIds,$assignedStaff,$saveOperator,$account,$operatorFirst,$operatorLast,$actorId,$actorVersion,$selectedAccount,$trustedPending,&$enrollmentConflicts){
   $identityEmail=strtolower(trim($email));
   $staff=['name'=>$name,'identity_email'=>$identityEmail];
   if(!$account)$staff+=['first_name'=>$operatorFirst,'last_name'=>$operatorLast];
   query('SELECT pg_advisory_xact_lock(68170425)');
   query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$identityEmail]);
   if(!one('SELECT id FROM users WHERE id=? AND version=? AND admin AND active AND NOT test_only FOR UPDATE',[$actorId,$actorVersion]))
    throw new DomainException('Sessione amministratore non più autorizzata.');
   if($trustedPending)bindManagedTrustedSocialIdentity((int)$account['id'],$uid);
   if(!$uid&&!$account&&(one('SELECT id FROM portal_accounts WHERE identity_email=? AND NOT test_only LIMIT 1',[$identityEmail])||
      one('SELECT id FROM users WHERE identity_email=? AND NOT test_only LIMIT 1',[$identityEmail])))
    throw new DomainException('Account o operatori già presenti. Richiedi una verifica assistita.');
   if(!$account&&!$uid&&!one('SELECT id FROM portal_accounts WHERE identity_email=? AND NOT test_only LIMIT 1',[$identityEmail]))
    query('INSERT INTO portal_accounts(email,first_name,last_name,email_unverified) VALUES(?,?,?,true)',
     [$email,$operatorFirst,$operatorLast]);
   $lockedAccount=$account?one('SELECT id,identity_email,email_unverified FROM portal_accounts
    WHERE id=? AND NOT test_only FOR UPDATE',[$account['id']]):null;
   if($account&&!$lockedAccount)throw new DomainException('Profilo non disponibile. Richiedi una verifica assistita.');
   $profileRoles=$lockedAccount&&!flag($lockedAccount['email_unverified']);
   if($profileRoles)$staff['role_account_id']=(int)$lockedAccount['id'];
   if($account&&!$uid&&!$profileRoles&&$saveOperator)
    throw new DomainException('Il profilo deve essere verificato. Richiedi una verifica assistita.');
   if(!$profileRoles&&$staffIds)
    throw new DomainException('Per assegnare lo Staff seleziona un profilo verificato. Richiedi una verifica assistita.');
   if($profileRoles&&((int)one('SELECT count(*) AS n FROM portal_accounts WHERE identity_email=? AND NOT test_only',[$lockedAccount['identity_email']])['n']!==1||
      ($uid&&(int)one('SELECT count(*) AS n FROM users WHERE identity_email=? AND NOT test_only',[$identityEmail])['n']!==1)||
      (!$uid&&one('SELECT id FROM users WHERE identity_email=? AND NOT test_only LIMIT 1',[$identityEmail]))))
    throw new DomainException('Account o operatori duplicati. Richiedi una verifica assistita.');
   if(!$saveOperator){
    if($profileRoles)saveStaffEventAssignments($staff,$staffIds,$assignedStaff);
    audit('utente salvato');
    return;
   }
   $current=$uid?(one('SELECT admin,active,password_hash FROM users WHERE id=? FOR UPDATE',[$uid])??
    throw new DomainException('Utente non più disponibile.')):null;
   if($uid&&$account&&!one('SELECT id FROM staff_portal_links WHERE portal_account_id=? AND user_id=? FOR UPDATE',
    [$account['id'],$uid]))
    throw new DomainException('Collegamento non più disponibile. Richiedi una verifica assistita.');
   $socialPromotion=false;
   if(!$uid&&$account){
    if((int)one('SELECT count(*) AS n FROM portal_accounts WHERE identity_email=? AND NOT test_only',[$identityEmail])['n']!==1||
       one('SELECT id FROM users WHERE identity_email=? AND NOT test_only LIMIT 1',[$identityEmail]))
     throw new DomainException('Account o operatori duplicati. Richiedi una verifica assistita.');
    $socialPromotion=!flag($lockedAccount['email_unverified'])&&$active&&($isAdmin||$organizerIds||$deskIds||$standIds)&&
     one('SELECT id FROM portal_external_identities WHERE portal_account_id=? LIMIT 1 FOR SHARE',[$account['id']])!==null;
    if($socialPromotion&&$selectedAccount!==(string)$account['id'])
     throw new DomainException('Seleziona nuovamente il profilo esplicito prima di salvare i ruoli.');
   }elseif($uid&&$profileRoles&&$active&&($isAdmin||$organizerIds||$deskIds||$standIds)){
    $socialPromotion=one('SELECT id FROM portal_external_identities WHERE portal_account_id=? LIMIT 1 FOR SHARE',
     [$account['id']])!==null;
    if($socialPromotion&&$selectedAccount!==(string)$account['id'])
     throw new DomainException('Seleziona nuovamente il profilo esplicito prima di salvare i ruoli.');
   }
   $activating=$active&&(!$current||!flag($current['active']));
   $alreadyPrivileged=$current&&flag($current['active'])&&
    (flag($current['admin'])||one('SELECT 1 FROM event_organizers WHERE user_id=? LIMIT 1',[$uid]));
   if($active&&($isAdmin||$organizerIds)&&!$socialPromotion&&!$alreadyPrivileged&&$hash===null&&($current['password_hash']??null)===null&&mailMode(participantMailSettings())!=='graph')
    throw new DomainException('Per lasciare all’utente la scelta della password operativa, attiva Exchange Online.');
   if($uid){
    if(!$test&&(!$isAdmin||!$active)&&flag($current['admin'])&&flag($current['active'])&&
       $current['password_hash']!==null&&
       !one('SELECT id FROM users WHERE admin AND active AND password_hash IS NOT NULL AND NOT test_only AND id<>? LIMIT 1',[$uid]))
      throw new DomainException('Mantieni almeno un amministratore attivo con una password operativa.');
    query('UPDATE users SET name=?,email=?,password_hash=COALESCE(?,password_hash),admin=?,active=?,version=version+1 WHERE id=?',
      [$name,$email,$hash,(int)$isAdmin,(int)$active,$uid]);
   }else{
    $uid=(int)one('INSERT INTO users(name,email,password_hash,admin,active,test_only) VALUES(?,?,?,?,?,?) RETURNING id',
      [$name,$email,$hash,(int)$isAdmin,(int)$active,(int)$test])['id'];
    if($socialPromotion)staffOidcBind((int)$account['id'],$uid);
   }
   $staff['id']=$uid;
   if($activating&&$account&&!$socialPromotion)
    query('UPDATE portal_accounts SET password_version=password_version+1 WHERE id=?',[$account['id']]);
   if($profileRoles&&$isAdmin&&$active)$enrollmentConflicts=syncAdminEventRegistrations(userId:$uid);
   elseif($lockedAccount&&flag($current['admin']??false)&&flag($current['active']??false))
    revokeAdminEventRegistrations($identityEmail,(int)$account['id']);
   if($profileRoles)saveOperationalStaffEvents($staff,$organizerIds+$deskIds,$events,$isAdmin&&$active);
   if($profileRoles&&!$isAdmin)saveStaffEventAssignments($staff,$staffIds,$assignedStaff);
   foreach($events as $e){
    $id=(int)$e['id'];
    if(isset($organizerIds[$id]))
     query('INSERT INTO event_organizers(user_id,event_id) VALUES(?,?) ON CONFLICT DO NOTHING',[$uid,$id]);
    else query('DELETE FROM event_organizers WHERE user_id=? AND event_id=?',[$uid,$id]);
    if(!isset($deskIds[$id])){query('DELETE FROM desks WHERE user_id=? AND event_id=?',[$uid,$id]);continue;}
    $pin=$pins[$id]??'';
    if(!is_string($pin)||($pin!==''&&!preg_match('/\A[0-9]{4}\z/',$pin)))throw new DomainException('Il PIN è composto da quattro cifre.');
    $digest=$pin!==''?hash_hmac('sha256',$id.':'.$pin,$cfg['secret']):null;
    query('INSERT INTO desks(user_id,event_id,pin_hash) VALUES(?,?,?) ON CONFLICT(user_id,event_id)
       DO UPDATE SET pin_hash=coalesce(excluded.pin_hash,desks.pin_hash),version=desks.version+1',[$uid,$id,$digest]);
   }
   foreach($stands as $s){
    $id=(int)$s['id'];
    if(isset($standIds[$id])){
     if(query('INSERT INTO sponsor_users VALUES(?,?) ON CONFLICT DO NOTHING',[$uid,$id])->rowCount()){
      $event=one('SELECT e.* FROM events e WHERE id=? AND '.ROLE_ASSIGNABLE_EVENT.' FOR UPDATE',[$s['event_id']]);
      if(!$event)throw new DomainException('L’evento dello stand non è più disponibile.');
      if($profileRoles)registerEventRole($event,$staff,'sponsor');
     }
    }
    else query('DELETE FROM sponsor_users WHERE user_id=? AND sponsor_id=?',[$uid,$id]);
   }
   audit('utente salvato');
  });
  if($uid===(int)$_SESSION['uid'])$_SESSION['version']=(int)one('SELECT version FROM users WHERE id=?',[$uid])['version'];
  flash($enrollmentConflicts?'Utente e assegnazioni salvati. Alcune iscrizioni automatiche richiedono una verifica assistita nelle aree operative.':'Utente e assegnazioni salvati.');
  if($assignment)amvRedirect('admin-sponsors',['e'=>$assignment['event_id'],'s'=>$assignment['id']]);
  amvRedirect($listPage?'admin-users-all':'admin-users',$listParams);
 }
 $body=heading($account?'Gestisci account':($uid?'Modifica utente':'Nuovo utente'),'Amministrazione').
  '<div class=toolbar>'.($assignment?
  a('admin-sponsors','Torna allo sponsor',['e'=>$assignment['event_id'],'s'=>$assignment['id']]):
  a($listPage?'admin-users-all':'admin-users','Torna agli utenti',$listParams)).'</div>'.$identityTabs;
 $delete='';
 if($target&&!$testAdmin&&strtolower(trim(me()['email']))!==$target['email']){
  $delete='<section class=surface><details><summary>Elimina utente globale</summary>'.
   globalUserDeletionForm('admin-user',['i'=>$target['id']]+($accountId?['a'=>$accountId]:['u'=>$uid])+$listParams,$target['email']).
   '</details></section>';
 }
 if($test){
  page('Profilo storico',$body.'<section class=surface><p>'.h($account['email']??$u['email']).
   '</p><p>Le vecchie abilitazioni di prova non sono utilizzabili. Per riutilizzare l’indirizzo, verifica l’account tramite la normale procedura di registrazione.</p></section>'.$delete);
  return;
 }
 if($account){
  $body.='<div class="split managed-profile"><section class=surface><h2>Profilo</h2>'.
   ($account['company']!==''?'<p><strong>Azienda, associazione o community</strong><br>'.h($account['company']).'</p>':'').
   ($account['job']!==''?'<p><strong>Ruolo</strong><br>'.h($account['job']).'</p>':'').
   ($account['linkedin']!==''?'<p><a href="'.h($account['linkedin']).'" rel="noopener noreferrer" target=_blank>Profilo LinkedIn</a></p>':'').
   post('admin-user',$params).'<input type=hidden name=action value=save-profile>'.
   '<input type=hidden name=profile_version value="'.h(managedProfileVersion($account)).'"><div class=split>'.
   in('Nome','first_name',$account['first_name'],'text',true,'autocomplete=given-name maxlength=100').
   in('Cognome','last_name',$account['last_name'],'text',true,'autocomplete=family-name maxlength=100').'</div>'.
   in('Email dell’account','email',$account['email'],'email',true,'maxlength=254').
   check('Aggiorna nome e cognome anche nelle iscrizioni agli eventi futuri','update_future_registrations').
   '<p class=muted>La scelta riguarda solo gli eventi non ancora iniziati, non archiviati e non conclusi. Le iscrizioni senza collegamento al profilo sono aggiornate solo se l’email è verificata e non cambia. Lo storico e gli eventi in corso restano invariati.</p>'.
   '<p class=muted>Il nuovo indirizzo sarà usato per l’accesso. Biglietti e ruoli non cambiano.</p>'.
   button('Salva').'</form></section>'.
   portalEnrolmentForm($account,rows('SELECT id,title,test_only FROM events WHERE NOT archived ORDER BY start_at DESC'),$params).'</div>';
 }
 $admin=flag($u['admin']??false);
 if($account&&$uid&&($staffLink=one('SELECT id FROM staff_portal_links WHERE portal_account_id=? AND user_id=?',[$account['id'],$uid])))
  $body.='<section class=surface><details><summary>Gestisci accesso social operativo</summary><p>'.
   'La revoca non modifica credenziali o profili. L’accesso federato operativo cesserà: verifica che sia disponibile un accesso alternativo.'.
   (flag($u['admin'])&&flag($u['active'])?' Finché l’amministratore non avrà un profilo verificato collegato, '.
    'le sue iscrizioni automatiche resteranno in attesa; gli eventi resteranno gestibili.':'').'</p>'.
   post('admin-user',$params).'<input type=hidden name=action value=revoke-staff-link>'.
   '<input type=hidden name=staff_link_id value="'.h($staffLink['id']).'">'.button('Revoca collegamento').'</form></details></section>';
 if(!$account&&$u)
  $body.='<section class=surface><h2>Profilo operativo</h2><p class=muted>Questo profilo è indipendente dai profili partecipante con la stessa email. '.
   'Modificare l’indirizzo non trasferisce iscrizioni o badge.</p>'.
   post('admin-user',$params).'<input type=hidden name=action value=save-operator-profile>'.
   '<input type=hidden name=operator_version value="'.h($u['version']).'">'.
   in('Nominativo','operator_name',$staffName,'text',true,'maxlength=100').
   in('Email operativa','email',$u['email'],'email',true,'maxlength=254').
   button('Salva profilo operativo').'</form></section>';
 $body.='<section class=surface>'.($account?'<h2>Ruoli operativi</h2>':'').
 ($assignment&&!$uid?'<p>Salva per abilitare l’accesso allo sponsor <strong>'.h($assignment['name']).'</strong>.</p>':'').
 post('admin-user',$params).($account?'<input type=hidden name=role_account_id value="'.h($account['id']).'">'.
 '<p class=muted>Le abilitazioni sono gestite per '.h($staffName).'.</p>':
 ($uid?'<p class=muted>Le abilitazioni operative sono assegnate all’operatore #'.h($uid).
  '; i profili partecipante con la stessa email non sono collegati automaticamente e i badge non vengono aggiornati.</p>':
 '<div class=split>'.in('Nome','first_name','','text',true,'autocomplete=given-name maxlength=100').
 in('Cognome','last_name','','text',true,'autocomplete=family-name maxlength=100').'</div>'.
 in('Email','email','','email',true,''))).
 newPasswordInput('Nuova password per Admin e Organizer, facoltativa',false).
 (($u['password_hash']??null)===null?'<p class=muted>Con Exchange Online attivo, Admin e Organizer possono scegliere la prima password '.
  'al prossimo accesso, dopo aver verificato l’email. Gli altri utenti accedono con il codice email.</p>':'').
 check('Account operativo attivo','active',$u?flag($u['active']):(!$account||$assignment!==null)).
 check('Amministratore della piattaforma','admin',$admin).
 '<p class=muted>Per i ruoli operativi sono disponibili solo gli eventi in corso o futuri.</p>';
 $organizerChoices=$staffChoices=$deskChoices=$standChoices='';
 foreach($events as $e){
  $i=(int)$e['id'];
  $organizerChoices.='<label class=toggle><input type=checkbox name="organizer_events[]" value="'.$i.'" '.
   (isset($assignedOrganizer[$i])?'checked':'').'>'.h($e['title']).'</label>';
  if(!$admin&&$profileCanAssign)$staffChoices.='<label class=toggle><input type=checkbox name="staff_events[]" value="'.$i.'" '.
   (isset($assignedStaff[$i])?'checked':'').'>'.h($e['title'].' · '.formatEventTime($e['start_at'])).'</label>';
  $deskChoices.='<div data-role-desk><label class=toggle><input type=checkbox name="desks[]" value="'.$i.'" '.
   (array_key_exists($i,$assignedDesk)?'checked':'').'>'.h($e['title']).'</label>'.
   in(!empty($assignedDesk[$i])?'Cambia PIN, facoltativo':'PIN facoltativo','pins['.$i.']','','password',false,
    'autocomplete=new-password inputmode=numeric maxlength=4 pattern="[0-9]{4}"').'</div>';
 }
 foreach($stands as $s){
  $standChoices.='<label class=toggle><input type=checkbox name="stands[]" value="'.h($s['id']).'" '.
   (isset($assignedStand[$s['id']])?'checked':'').'>'.h($s['title'].' — '.$s['name']).'</label>';
 }
 $body.='<div class=split><fieldset><legend>Ruolo Organizer per evento</legend><p class=muted>Consente di gestire solo gli eventi selezionati.</p>'.
  roleAssignmentMenu('Seleziona eventi Organizer',$organizerChoices,'Nessun evento attivo disponibile.').
  '</fieldset><fieldset><legend>Ruolo staff per evento</legend>'.
  ($admin?'<p class=muted>'.($profileCanAssign?
    'Le iscrizioni automatiche usano il profilo collegato; eventuali conflitti sono visibili nelle aree operative dell’amministratore.':
    'Le iscrizioni automatiche sono in attesa di un profilo partecipante verificato e collegato.').'</p>':
   (!$profileCanAssign?'<p class=muted>Per modificare il badge Staff seleziona un profilo partecipante verificato; in caso di dubbio richiedi una verifica assistita.</p>':
   '<p class=muted>Assegna il badge Staff e iscrive chi non è ancora iscritto. Non concede accessi operativi.</p>'.
   roleAssignmentMenu('Seleziona eventi Staff',$staffChoices,'Nessun evento attivo disponibile.'))).
  '</fieldset></div><div class=split><fieldset><legend>Ruolo desk per evento</legend>'.
  roleAssignmentMenu('Seleziona eventi Desk',$deskChoices,'Nessun evento attivo disponibile.').
  '</fieldset><fieldset><legend>Ruolo sponsor per stand</legend>'.
  roleAssignmentMenu('Seleziona stand sponsor',$standChoices,'Nessuno stand disponibile per gli eventi attivi.');
 page('Utente',$body.'</fieldset></div>'.button($account?'Salva ruoli':'Salva utente').'</form></section>'.$delete);
}

function globalUserDeletionForm(string $route,array $params,string $email): string {
 return '<p>Elimina definitivamente il profilo, i ruoli, le iscrizioni e le presenze da tutti gli eventi, anche storici. '.
  'L’indirizzo potrà registrarsi di nuovo. Le email già spedite e le copie già esportate non vengono ritirate.</p>'.
  post($route,$params).'<input type=hidden name=action value=delete-user>'.
  in('Per confermare digita '.$email,'confirm_email','','email',true).
  button('Elimina definitivamente','danger').'</form>';
}

function managedProfileVersion(array $account): string {
 global $cfg;
 return hash_hmac('sha256',json_encode([$account['id'],$account['identity_email'],$account['first_name'],$account['last_name']],
  JSON_THROW_ON_ERROR),$cfg['secret']);
}

function saveManagedPortalProfile(array $account,array $identity,string $email,string $first,string $last,int $uid,int $adminId,bool $updateFuture,string $version): bool {
 $previous=$identity['email'];
 return atomic(function()use($account,$identity,$previous,$email,$first,$last,$uid,$adminId,$updateFuture,$version){
  query('SELECT pg_advisory_xact_lock(68170425)');
  if(!one('SELECT 1 FROM users WHERE id=? AND version=? AND admin AND active AND NOT test_only',
   [$adminId,$_SESSION['version']]))throw new DomainException('Accedi di nuovo come amministratore.');
  $addresses=array_unique([$previous,$email]);
  sort($addresses,SORT_STRING);
  foreach($addresses as $address)query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
  $current=one('SELECT a.id,a.identity_email,a.first_name,a.last_name,a.email_unverified FROM portal_accounts a JOIN portal_identities i ON i.email=a.identity_email
   WHERE a.id=? AND NOT a.test_only AND i.id=? AND i.email=?',[$account['id'],$identity['id'],$previous]);
  if(!$current)
   throw new DomainException('L’account è cambiato. Riapri la scheda utente.');
  if($uid)bindManagedTrustedSocialIdentity((int)$account['id'],$uid);
  $emailChanged=$previous!==$email;
  if(($emailChanged||$updateFuture)&&
     (one('SELECT id FROM portal_accounts WHERE identity_email=? AND id<>? LIMIT 1',[$previous,$account['id']])||
      one('SELECT u.id FROM users u WHERE u.identity_email=? AND NOT EXISTS
       (SELECT 1 FROM staff_portal_links l WHERE l.user_id=u.id AND l.portal_account_id=?) LIMIT 1',[$previous,$account['id']])))
   throw new DomainException('Esistono altri profili o operatori con questa email. Richiedi una verifica assistita.');
  $legacyAllowed=!$emailChanged&&!flag($current['email_unverified']);
  $futureIds=[];
  if($updateFuture){
   $owner='(p.portal_account_id=? OR (CAST(? AS boolean) AND p.portal_account_id IS NULL AND lower(btrim(p.email))=?))';
   $future='NOT e.test_only AND NOT e.archived AND NOT e.manually_completed AND e.start_at>CURRENT_TIMESTAMP';
   $futureIds=array_column(rows("SELECT e.id FROM events e WHERE $future AND EXISTS
    (SELECT 1 FROM people p WHERE p.event_id=e.id AND $owner) ORDER BY e.id FOR UPDATE",
    [$account['id'],(int)$legacyAllowed,$previous]),'id');
  }
  if($emailChanged)replaceManagedPortalEmail($identity,$email);
  $current=one('SELECT id,identity_email,first_name,last_name,email_unverified FROM portal_accounts WHERE id=? FOR UPDATE',[$account['id']]);
  if(!$current||!hash_equals($version,managedProfileVersion(array_replace($current,['identity_email'=>$previous]))))
   throw new DomainException('Il profilo è cambiato. Riapri la scheda utente.');
  $legacyAllowed=$legacyAllowed&&!flag($current['email_unverified']);
  $nameChanged=$current['first_name']!==$first||$current['last_name']!==$last;
  if($nameChanged)
   query('UPDATE portal_accounts SET first_name=?,last_name=? WHERE id=?',[$first,$last,$account['id']]);
  $name=trim($first.' '.$last);
  $operatorChanged=$uid&&query('UPDATE users SET name=? WHERE id=? AND name<>?',
   [$name,$uid,$name])->rowCount()>0;
  if($nameChanged||$operatorChanged)audit('nome utente aggiornato');
  if($updateFuture&&$futureIds){
   $marks=implode(',',array_fill(0,count($futureIds),'?'));
   query("UPDATE people p SET first_name=?,last_name=? FROM events e
    WHERE e.id=p.event_id AND e.id IN ($marks) AND $future AND $owner",
    [$first,$last,...$futureIds,$account['id'],(int)$legacyAllowed,$email]);
   audit('nominativo iscrizioni future aggiornato');
  }
  return $emailChanged;
 });
}

function replaceManagedPortalEmail(array $identity,string $email): void {
 $previous=$identity['email'];
 foreach(['users','portal_accounts'] as $table){
  if(one("SELECT 1 FROM $table WHERE identity_email=? GROUP BY test_only HAVING count(*)>1",[$previous]))
   throw new DomainException('L’indirizzo attuale è associato a più profili nello stesso contesto.');
 }
 if(one('SELECT 1 FROM participant_applications WHERE email=?
  UNION ALL SELECT 1 FROM people WHERE portal_account_id IS NULL AND lower(btrim(email))=? LIMIT 1',[$email,$email])||
  !one('INSERT INTO portal_identities(email) VALUES(?) ON CONFLICT(email) DO NOTHING RETURNING id',[$email]))
  throw new DomainException('Questo indirizzo è già associato a un account o a un’iscrizione.');

 $accounts='SELECT id FROM portal_accounts WHERE identity_email=?';
 $person="(portal_account_id IN ($accounts) OR (portal_account_id IS NULL AND lower(btrim(email))=?
  AND EXISTS(SELECT 1 FROM portal_accounts WHERE identity_email=? AND NOT test_only AND NOT email_unverified)))";
 query("SELECT id FROM events WHERE id IN (SELECT event_id FROM people WHERE $person
  UNION SELECT event_id FROM event_waitlist WHERE account_id IN ($accounts)) ORDER BY id FOR UPDATE",
  [$previous,$previous,$previous,$previous]);
 query("UPDATE people SET email=? WHERE $person",[$email,$previous,$previous,$previous]);
 query('UPDATE portal_accounts SET email=?,email_unverified=true,password_version=password_version+1 WHERE identity_email=?',
  [$email,$previous]);
 query('UPDATE users SET email=?,version=version+1 WHERE identity_email=?',[$email,$previous]);
 // The immediate foreign keys use the email; keep the directory ID after moving their references.
 query('DELETE FROM portal_identities WHERE id=?',[$identity['id']]);
 query('UPDATE portal_identities SET id=? WHERE email=?',[$identity['id'],$email]);
 query('DELETE FROM participant_applications WHERE email=?',[$previous]);
 invalidatePortalMailForAddressChange($previous,$email);
 audit('indirizzo email utente aggiornato');
}

function deleteGlobalUser(int $identityId,int $adminId,int $listPage=0): never {
 $address=strtolower(trim(field('confirm_email',320)));
 $images=atomic(function()use($identityId,$adminId,$address){
  query('SELECT pg_advisory_xact_lock(68170425)');
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$address]);
  $identity=one('SELECT email FROM portal_identities WHERE id=? FOR UPDATE',[$identityId]);
  if(!$identity||$identity['email']!==$address)throw new DomainException('Digita l’indirizzo esatto dell’utente da eliminare.');
  $admin=one('SELECT identity_email FROM users WHERE id=? AND version=? AND admin AND active AND NOT test_only',
   [$adminId,$_SESSION['version']]);
  if(!$admin||$admin['identity_email']===$address)throw new DomainException('Non puoi eliminare l’account con cui stai operando.');

  $profileRows=rows('SELECT id FROM portal_accounts WHERE identity_email=? ORDER BY id FOR UPDATE',[$address]);
  $userRows=rows('SELECT id FROM users WHERE identity_email=? ORDER BY id FOR UPDATE',[$address]);
  $links=rows('SELECT l.portal_account_id,l.user_id,a.identity_email AS account_email,u.identity_email AS user_email
   FROM staff_portal_links l JOIN portal_accounts a ON a.id=l.portal_account_id JOIN users u ON u.id=l.user_id
   WHERE a.identity_email=? OR u.identity_email=? FOR UPDATE OF l,a,u',[$address,$address]);
  $trustedPair=count($profileRows)===1&&count($userRows)===1&&!$links&&
   managedTrustedSocialIdentity((int)$profileRows[0]['id'],(int)$userRows[0]['id']);
  if(count($profileRows)>1||count($userRows)>1||count($links)>1||
     ($profileRows&&$userRows&&!$links&&!$trustedPair)||
     ($links&&(($profileRows&&(int)$profileRows[0]['id']!==(int)$links[0]['portal_account_id'])||
      ($userRows&&(int)$userRows[0]['id']!==(int)$links[0]['user_id']))))
   throw new DomainException('Esistono profili, operatori o iscrizioni non verificati per questa email. Richiedi una verifica assistita.');
  $accountId=(int)($links[0]['portal_account_id']??$profileRows[0]['id']??0);
  $userId=(int)($links[0]['user_id']??$userRows[0]['id']??0);
  if($userId===$adminId)throw new DomainException('Non puoi eliminare l’account con cui stai operando.');
  $addresses=array_values(array_unique(array_filter([$address,$links[0]['account_email']??null,$links[0]['user_email']??null])));
  sort($addresses,SORT_STRING);
  foreach($addresses as $email){
   query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$email]);
   if($email===$admin['identity_email']||
      one('SELECT id FROM portal_accounts WHERE identity_email=? AND id<>? LIMIT 1 FOR UPDATE',[$email,$accountId])||
      one('SELECT id FROM users WHERE identity_email=? AND id<>? LIMIT 1 FOR UPDATE',[$email,$userId])||
      one('SELECT id FROM people WHERE portal_account_id IS NULL AND lower(btrim(email))=? LIMIT 1',[$email]))
    throw new DomainException('Esistono profili, operatori o iscrizioni non verificati per questa email. Richiedi una verifica assistita.');
  }
  $accounts='SELECT id FROM portal_accounts WHERE id='.$accountId;
  $staff='SELECT id FROM users WHERE id='.$userId;
  $person="portal_account_id IN ($accounts)";
  $events=rows("SELECT * FROM events WHERE id IN (
   SELECT event_id FROM people WHERE $person UNION SELECT event_id FROM event_waitlist WHERE account_id IN ($accounts)
  ) ORDER BY id FOR UPDATE");
  query("DELETE FROM desk_scan_receipts WHERE person_id IN (SELECT id FROM people WHERE $person)");
  query("DELETE FROM people WHERE $person");
  foreach($addresses as $email){
   query('DELETE FROM participant_applications WHERE email=?',[$email]);
   query('DELETE FROM mail_campaign_recipients WHERE lower(btrim(recipient))=?',[$email]);
   query('DELETE FROM mail_outbox WHERE lower(btrim(recipient))=?',[$email]);
  }
  // Organizer notices can contain the participant's address without using it as the recipient.
  foreach(query("SELECT id,payload FROM mail_outbox WHERE payload IS NOT NULL AND kind IN ('registration','admin-alert','cancellation')") as $mail){
   $message=json_decode(openMailData($mail['payload'],'message'),true,8,JSON_THROW_ON_ERROR);
   foreach($addresses as $email){
    if(strtolower($message['event_contact']['participant_email']??'')===$email||
     ($message['subject']===ADMIN_CANCELLATION_SUBJECT&&
     (str_ends_with(strtolower($message['body']),"\npartecipante\n".$email)||
      str_ends_with(strtolower($message['body']),'<'.$email.'>')))){
     query('DELETE FROM mail_outbox WHERE id=?',[$mail['id']]);
     break;
    }
   }
  }
  $proposals="(p.account_id IN ($accounts) OR p.identity_id IN
   (SELECT id FROM portal_external_identities WHERE portal_account_id IN ($accounts)) OR p.user_id IN ($staff))";
  query("INSERT INTO audit(action) SELECT DISTINCT 'blocco associazione automatica operatore #'||p.user_id
   FROM staff_reconciliation_proposals p JOIN users u ON u.id=p.user_id
   WHERE $proposals AND u.id<>?",[$userId]);
  query("INSERT INTO audit(action) SELECT DISTINCT 'blocco associazione automatica profilo #'||p.account_id
   FROM staff_reconciliation_proposals p JOIN portal_accounts a ON a.id=p.account_id
   WHERE $proposals AND a.id<>?",[$accountId]);
  query("DELETE FROM staff_reconciliation_proposals p WHERE $proposals");
  query("UPDATE staff_reconciliation_proposals SET
   status=CASE WHEN status='pending' THEN 'cancelled' ELSE status END,
   status_reason=CASE WHEN status='pending' THEN 'user_changed' ELSE status_reason END,
   approver_id=0,approver_version=0,approver_factor_hash='',verification_reference=''
   WHERE approver_id IN ($staff)");
  query("DELETE FROM portal_external_identity_audit WHERE portal_account_id IN ($accounts)");
  query("DELETE FROM audit WHERE action IN
   (SELECT 'blocco associazione automatica profilo #'||id FROM portal_accounts WHERE id=$accountId
    UNION SELECT 'blocco associazione automatica operatore #'||id FROM users WHERE id=$userId)");
  query("UPDATE sponsor_downloads SET actor='Utente eliminato',user_id=NULL WHERE user_id IN ($staff)");
  foreach($addresses as $email)
   query("UPDATE sponsor_downloads SET actor='Utente eliminato',user_id=NULL WHERE lower(btrim(actor))=?",[$email]);
  query("UPDATE audit SET user_id=NULL WHERE user_id IN ($staff)");
  query("UPDATE mail_campaigns SET owner=NULL WHERE owner IN ($staff)");
  $images=rows("DELETE FROM mail_campaign_images WHERE campaign IS NULL AND admin_id IN ($staff) RETURNING token");
  query("UPDATE mail_campaign_images SET admin_id=0 WHERE admin_id IN ($staff)");
  query("DELETE FROM users WHERE id=?",[$userId]);
  query("DELETE FROM portal_accounts WHERE id=?",[$accountId]);
  foreach($addresses as $email)query('DELETE FROM portal_identities WHERE email=?',[$email]);
  foreach($events as $event)promoteWaitlist($event);
  audit('utente globale eliminato');
  return $images;
 });
 $fileError=false;
 foreach($images as $image){
  $path=campaignImagePath($image['token']);
  if(is_file($path)&&!unlink($path)){
   error_log('AMV: rimozione del file immagine di una bozza non riuscita.');
   $fileError=true;
  }
 }
 flash($fileError?'Utente eliminato. Non è stato possibile rimuovere tutti i file immagine delle bozze dal server.':
  'Utente eliminato definitivamente. L’indirizzo può registrarsi di nuovo.');
 amvRedirect($listPage?'admin-users-all':'admin-users',$listPage?['pagina'=>$listPage]:[]);
}

function portalEnrolmentForm(array $account,array $events,array $params): string {
 $enrolled=rows('SELECT e.id,e.title FROM people p JOIN events e ON e.id=p.event_id
  WHERE p.portal_account_id=? AND p.eligible ORDER BY e.start_at DESC',[$account['id']]);
 $ids=array_map('intval',array_column($enrolled,'id'));
 $options='';
 foreach($events as $event){
  if(flag($event['test_only'])!==flag($account['test_only'])||in_array((int)$event['id'],$ids,true))continue;
  $options.='<option value="'.h($event['id']).'">'.h($event['title']).'</option>';
 }
 $body='<section class=surface><h2>Partecipazione agli eventi</h2>';
 if(flag($account['test_only']))$body.='<p class=pill>Account di prova</p>';
 if($enrolled)$body.='<p>Iscritto a '.h(implode(', ',array_column($enrolled,'title'))).'</p>';
 if($options){
  $body.=post('admin-user',$params).'<input type=hidden name=action value=enrol>'.
   '<label>Evento<select name=event_id required><option value="">Scegli l’evento</option>'.$options.'</select></label>';
  if($account['first_name']===''||$account['last_name']===''){
   $body.='<div class=split>'.in('Nome','participant_first',$account['first_name'],'text',true,'maxlength=100').
    in('Cognome','participant_last',$account['last_name'],'text',true,'maxlength=100').'</div>';
  }
  $body.=button('Aggiungi come partecipante').'</form>';
 }
 else $body.='<p>'.(flag($account['test_only'])?'Nessun evento di prova disponibile per una nuova iscrizione.':
  'Nessun evento disponibile per una nuova iscrizione.').'</p>';
 return $body.'</section>';
}

function enrolPortalAccount(array $account,array $params): never {
 $eventId=filter_var(field('event_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 if(!$eventId)throw new DomainException('Scegli un evento.');
 $first=$account['first_name']!==''?$account['first_name']:nameField('participant_first');
 $last=$account['last_name']!==''?$account['last_name']:nameField('participant_last');
 if(!bookEvent($eventId,$account,['first_name'=>$first,'last_name'=>$last,'company'=>$account['company'],'job'=>$account['job']],false))
  throw new DomainException('I posti disponibili sono riservati alla lista d’attesa.');
 flash('Iscrizione all’evento salvata.');amvRedirect('admin-user',$params);
}

function canonicalManagedUserLinks(): string {
 return "SELECT u.identity_email AS operator_email,a.identity_email AS profile_email
  FROM staff_portal_links l JOIN users u ON u.id=l.user_id
  JOIN portal_accounts a ON a.id=l.portal_account_id
  WHERE NOT u.test_only AND NOT a.test_only AND u.identity_email<>a.identity_email
   AND NOT EXISTS(SELECT 1 FROM portal_accounts x WHERE x.identity_email=u.identity_email)
   AND NOT EXISTS(SELECT 1 FROM users x WHERE x.identity_email=u.identity_email AND x.id<>u.id)
   AND NOT EXISTS(SELECT 1 FROM users x WHERE x.identity_email=a.identity_email AND x.id<>u.id)
   AND NOT EXISTS(SELECT 1 FROM portal_accounts x WHERE x.identity_email=a.identity_email AND x.id<>a.id)";
}

function manageUserSearchResults(string $term): string {
 $body='<div id=admin-user-results>';
 if($term==='')return $body.'</div>';
 $scope=(int)flag(me()['test_only']);
 $canonicalLinks=canonicalManagedUserLinks();
 $users=rows("WITH canonical_links AS ($canonicalLinks), search AS (
  SELECT lower(?) AS term,CAST(? AS boolean) AS test_scope
 ), raw_matched AS (
  SELECT identity_email FROM users u CROSS JOIN search
   WHERE (NOT test_scope OR u.test_only) AND strpos(lower(concat_ws(' ',u.name,u.identity_email)),term)>0
  UNION
  SELECT identity_email FROM portal_accounts a CROSS JOIN search
   WHERE (NOT test_scope OR a.test_only) AND
    (strpos(lower(concat_ws(' ',a.first_name,a.last_name,a.identity_email)),term)>0
     OR strpos(lower(concat_ws(' ',a.last_name,a.first_name)),term)>0)
 ), matched AS (
  SELECT DISTINCT coalesce(c.profile_email,r.identity_email) AS identity_email
  FROM raw_matched r LEFT JOIN canonical_links c ON c.operator_email=r.identity_email
 ), staff AS (
  SELECT coalesce(c.profile_email,u.identity_email) AS identity_email,(array_agg(name ORDER BY u.test_only,u.id))[1] AS name,
   bool_or(admin) AS admin,bool_or(active) AS active,
   bool_or(u.test_only) AS has_test,bool_or(NOT u.test_only) AS has_real,
   bool_or(EXISTS(SELECT 1 FROM desks d WHERE d.user_id=u.id)) AS desk,
   bool_or(EXISTS(SELECT 1 FROM event_organizers o WHERE o.user_id=u.id)) AS organizer,
   bool_or(EXISTS(SELECT 1 FROM sponsor_users s WHERE s.user_id=u.id)) AS sponsor_operator
  FROM users u LEFT JOIN canonical_links c ON c.operator_email=u.identity_email
  JOIN matched m ON m.identity_email=coalesce(c.profile_email,u.identity_email) CROSS JOIN search
  WHERE NOT test_scope OR u.test_only GROUP BY coalesce(c.profile_email,u.identity_email)
 ), profiles AS (
  SELECT identity_email,
   max(nullif(btrim(concat_ws(' ',first_name,last_name)),'')) FILTER (WHERE NOT test_only) AS real_name,
   max(nullif(btrim(concat_ws(' ',first_name,last_name)),'')) FILTER (WHERE test_only) AS test_name,
   bool_or(test_only) AS has_test,bool_or(NOT test_only) AS has_real,
   bool_or(EXISTS(SELECT 1 FROM people p WHERE p.portal_account_id=a.id AND p.registered AND p.eligible
    AND p.badge_kind='participant')) AS participant
  FROM portal_accounts a JOIN matched USING(identity_email) CROSS JOIN search
  WHERE NOT test_scope OR test_only GROUP BY identity_email
 ) SELECT i.id,i.email,coalesce(p.real_name,u.name,p.test_name,i.email) AS name,
   u.identity_email IS NOT NULL AS staff,p.identity_email IS NOT NULL AS profile,u.admin,u.active,u.organizer,u.desk,u.sponsor_operator,p.participant,
   coalesce(u.has_test,false) OR coalesce(p.has_test,false) AS has_test,
   coalesce(u.has_real,false) OR coalesce(p.has_real,false) AS has_real
  FROM matched JOIN portal_identities i ON i.email=matched.identity_email
  LEFT JOIN staff u ON u.identity_email=i.email LEFT JOIN profiles p ON p.identity_email=i.email
  ORDER BY name,i.email LIMIT 51",[$term,$scope]);
 if(!$users)return $body.'<p class=muted data-search-message>Nessun account corrisponde alla ricerca.</p></div>';
 if(count($users)>50)$body.='<p class=muted data-search-message>Più di 50 risultati. Specifica meglio la ricerca.</p>';
 $body.='<ul class=list>';
 foreach(array_slice($users,0,50) as $user){
  $roles=implode(' · ',array_keys(array_filter(['Partecipante'=>flag($user['participant']),
   'Admin'=>flag($user['admin']),'Organizer'=>flag($user['organizer']),'Desk'=>flag($user['desk']),
   'Operatore sponsor'=>flag($user['sponsor_operator'])])));
  $state=$roles?: (flag($user['profile'])?'Account portale':'Nessun ruolo');
  if(flag($user['has_test']))$state.=flag($user['has_real'])?' · Anche di prova':' · Test';
  if(flag($user['staff'])&&!flag($user['active']))$state.=' · Accesso operativo disattivo';
  $body.='<li><div><strong>'.h($user['name']).'</strong><small>'.h($user['email']).'</small></div><span class=pill>'.h($state).'</span>'.
   a('admin-user','Gestisci',['i'=>$user['id']]).'</li>';
 }
 return $body.'</ul></div>';
}

function manageUsersList(): void {
 $term=$_GET['q']??'';
 if(!is_string($term)||!preg_match('//u',$term)||str_contains($term,"\0")||mb_strlen($term)>120)
  throw new DomainException('Inserisci un termine di ricerca di massimo 120 caratteri.');
 $term=trim($term);
 $results=manageUserSearchResults($term);
 if(($_GET['partial']??null)==='1'){echo $results;return;}
 $body=heading('Utenti e ruoli','Amministrazione').'<div class=toolbar>'.a('admin-user','Aggiungi utente',[],'button').
  a('admin-users-all','Tutti gli utenti').a('admin','Torna agli eventi').'</div><section class=surface><h2>Account</h2>'.
  '<form id=admin-user-search data-inline-search method=get action="'.h(url('admin-users')).'">'.
  in('Cerca per nome, cognome o email','q',$term,'search',true,'maxlength=120 autocomplete=off aria-controls=admin-user-results').
  button('Cerca','secondary').'</form><p id=admin-user-search-status class=sr-only role=status></p>'.
  $results.'</section>'.manageParticipantApplications(false).'<section class=surface><h2>Iscrizioni e presenze per evento</h2>';
 $events=adminEventOverview();
 if(!$events)$body.='<p class=muted>Nessun evento da mostrare.</p>';
 else{
  $body.='<ul class=list>';
  foreach($events as $event)$body.='<li><div><strong>'.h($event['title']).'</strong><small>'.
   h(formatEventTime($event['start_at'])).(flag($event['test_only'])?' · Test':'').'</small></div>'.adminRosterLinks($event).'</li>';
  $body.='</ul>';
 }
 page('Utenti e ruoli',$body.'</section>');
}

function manageAllUsers(bool $saving): void {
 $admin=me();
 $testAdmin=flag($admin['test_only']);
 $adminEmail=strtolower(trim($admin['email']));
 $page=id('pagina')?:1;
 $params=['pagina'=>$page];
 $targetId=id('elimina');
 if($targetId||$saving){
  if(!$targetId||($saving&&field('action')!=='delete-user'))error(405,'Operazione non disponibile.');
  $target=one('SELECT email FROM portal_identities WHERE id=?',[$targetId])??error(404,'Utente non trovato.');
  if($testAdmin||$target['email']===$adminEmail)error(403,'Eliminazione non disponibile.');
  if($saving)deleteGlobalUser($targetId,(int)$admin['id'],$page);
  page('Elimina utente',heading('Elimina utente','Amministrazione').'<div class=toolbar>'.
   a('admin-users-all','Annulla',$params).'</div><section class=surface>'.
   globalUserDeletionForm('admin-users-all',$params+['elimina'=>$targetId],$target['email']).'</section>');
  return;
 }
 $scope=$testAdmin?' AND test_only':'';
 $canonicalLinks=canonicalManagedUserLinks();
 $linked="FROM portal_identities i WHERE
  (EXISTS(SELECT 1 FROM portal_accounts WHERE identity_email=i.email$scope)
   OR EXISTS(SELECT 1 FROM users WHERE identity_email=i.email$scope))
  AND NOT EXISTS(SELECT 1 FROM canonical_links c WHERE c.operator_email=i.email)";
 $pages=max(1,(int)ceil((int)one("WITH canonical_links AS ($canonicalLinks) SELECT count(*) AS total $linked")['total']/50));
 $page=min($page,$pages);
 $params=['pagina'=>$page];
 $users=rows("WITH canonical_links AS ($canonicalLinks) SELECT i.id,i.email,a.first_name,a.last_name,u.name
  FROM (SELECT i.id,i.email $linked ORDER BY i.email LIMIT 50 OFFSET ?) i
  LEFT JOIN LATERAL (
   SELECT first_name,last_name FROM portal_accounts WHERE identity_email=i.email$scope
   ORDER BY test_only,id LIMIT 1
  ) a ON true
  LEFT JOIN LATERAL (
   SELECT name FROM users WHERE (identity_email=i.email OR identity_email IN
    (SELECT operator_email FROM canonical_links WHERE profile_email=i.email))$scope
   ORDER BY test_only,id LIMIT 1
  ) u ON true
  ORDER BY i.email",[($page-1)*50]);
 $body=heading('Tutti gli utenti','Amministrazione').'<div class=toolbar>'.
  a('admin-users','Torna a Utenti e ruoli').'</div><section class=surface>';
 if(!$users){
  page('Tutti gli utenti',$body.'<p class=muted>Nessun account da mostrare.</p></section>');
  return;
 }
 $editIcon='<path d="m15 5 4 4M4 20l5-1L20 8l-4-4L5 15z"/>';
 $deleteIcon='<path d="M3 6h18M9 6V3h6v3m4 0-1 15H6L5 6m5 4v7m4-7v7"/>';
 $body.='<div class=user-directory-scroll tabindex=0 role=region aria-label="Elenco utenti">'.
  '<table class=user-directory><thead><tr><th scope=col>Nome</th><th scope=col>Cognome</th>'.
  '<th scope=col>Email</th><th scope=col>Azioni</th></tr></thead><tbody>';
 foreach($users as $user){
  $first=$user['first_name']??'';
  $last=$user['last_name']??'';
  if($first===''&&$last==='')$first=$user['name']??'';
  $body.='<tr><td>'.h($first?:'—').'</td><td>'.h($last?:'—').'</td><td>'.h($user['email']).'</td><td>'.
   userDirectoryAction('admin-user',['i'=>$user['id']]+$params,'Modifica',$user['email'],$editIcon).
   (!$testAdmin&&$user['email']!==$adminEmail?
    userDirectoryAction('admin-users-all',$params+['elimina'=>$user['id']],'Elimina',$user['email'],$deleteIcon):'').
   '</td></tr>';
 }
 $body.='</tbody></table></div>';
 if($pages>1)$body.='<nav class=pagination aria-label="Pagine utenti">'.
  ($page>1?a('admin-users-all','Precedente',['pagina'=>$page-1],'button secondary'):'').
  '<span>Pagina '.$page.' di '.$pages.'</span>'.
  ($page<$pages?a('admin-users-all','Successiva',['pagina'=>$page+1],'button secondary'):'').'</nav>';
 page('Tutti gli utenti',$body.'</section>');
}

function userDirectoryAction(string $route,array $params,string $label,string $email,string $icon): string {
 return '<a href="'.h(url($route,$params)).'" aria-label="'.h($label.' '.$email).'" title="'.h($label).'">'.
  '<svg viewBox="0 0 24 24" fill=none stroke=currentColor stroke-width="1.7" stroke-linecap=round stroke-linejoin=round aria-hidden=true>'.
  $icon.'</svg></a>';
}

function management(string $r,bool $p): void {
 $e=id('e');
 $staff=me();
 $globalAdmin=$staff&&standard()&&flag($staff['admin']);
 // Only these routes are delegable; an event parameter never grants access to a global route.
 $eventRoutes=[
  'admin-event','admin-cover','admin-registration-links','admin-sponsors','admin-sponsor-edit',
  'admin-sponsor-logo','admin-sponsor-log','admin-event-preview','admin-event-waitlist','admin-ticket-resend','admin-reminder-test',
  'admin-registrations','admin-participants','admin-cancelled','admin-registrations-csv','admin-attendance','admin-social-preview',
  'admin-event-report','admin-event-referral','admin-desk-stations','admin-cover-preview','admin-agenda','admin-complete',
 ];
 if(!$globalAdmin){
  if($r==='admin-assigned-events'||($e&&in_array($r,$eventRoutes,true))){
   if(!$staff)amvRedirect('login');
   if(!standard())error(403,'Accedi con il tuo account operativo.');
   if($r!=='admin-assigned-events'&&!canManageEvent($staff,$e))error(404,'Evento non disponibile.');
  }else admin();
 }
 if($e&&in_array($r,$eventRoutes,true))$GLOBALS['authorized_management_event']=$e;
 if(str_starts_with($r,'admin-campaign')){campaignAdmin($r,$p);return;}
 switch($r){
 case 'admin-assigned-events':
  if($p)break;
  if($globalAdmin)amvRedirect('admin');
 case 'admin':
  $title=$globalAdmin?'Amministrazione':'Eventi assegnati';
  $body=heading($title).($globalAdmin?'<div class=toolbar>'.a('admin-event','Nuovo evento',[],'button').'</div>':'').'<div class=cards>';
  $items=adminEventOverview();
  if(!$items&&!$globalAdmin)$body.='<p class=muted>Non hai eventi assegnati.</p>';
  foreach($items as $item)
   $body.='<article class=surface><p class=pill>'.(flag($item['archived'])?'Archiviato':(flag($item['published'])?'Pubblicato':'Bozza')).
    (flag($item['test_only'])?' · Test':'').'</p><h2>'.h($item['title']).'</h2><p>'.h(formatEventTime($item['start_at']).' · '.$item['venue']).'</p>'.
    adminRosterLinks($item).a('admin-event','Gestisci evento',['e'=>$item['id']]).'</article>';
  page($title,$body.'</div>');return;
 case 'admin-users':if($p)manageParticipantApplications(true);else manageUsersList();return;
 case 'admin-users-all':manageAllUsers($p);return;
 case 'admin-user':manageUser(id('u'),$p,id('a'),id('i'));return;
 case 'admin-authentication':participantOidcAdminPage($p);return;
 case 'admin-mail':mailAdminForm($p);return;
 case 'admin-mail-inbox':if($p)break;amvRedirect('admin-mail');
 case 'admin-mail-certificate':if($p)break;downloadMailCertificate();
 case 'admin-appearance':manageAppearance($p);return;
 case 'admin-backup':adminBackup($p);return;
 case 'admin-backup-status':if($p)break;adminBackupStatus();
 case 'admin-backup-download':if($p)break;downloadBackup();
 case 'admin-reports':if($p)break;adminReports();return;
 case 'admin-reports-portal-csv':if($p)break;exportAdminPortalProfiles();
 case 'admin-reports-event-csv':
  if($p)break;
  if(!$e)error(400,'Seleziona un evento.');
  exportAdminRoster(adminScopedEvent($e),report:true,registrantsOnly:true);
 case 'admin-cover':manageCover($e,$p);return;
 case 'admin-event':eventEditor($e,$p);return;
 case 'admin-reminder-test':if(!$p||!$e)break;adminReminderComposer($e);
 case 'admin-registration-links':if(!$p)break;generateEventRegistrationLink($e);
 case 'admin-duplicate':
  if(!$p)break;
  $copy=atomic(function()use($e){
   query('SELECT pg_advisory_xact_lock(68170425)');
   $new=one("INSERT INTO events(title,slug,venue,locality,address,maps_embed,description,description_html,start_at,end_at,capacity,pin_limit,test_only,public_tags,online_url,contact_email,registration_fields)
    SELECT title || ' (copia)', ?, venue,locality,address,maps_embed,description,description_html,start_at,end_at,capacity,pin_limit,false,public_tags,online_url,contact_email,registration_fields FROM events WHERE id=? RETURNING id",
    ['evento-'.bin2hex(random_bytes(6)),$e])??error(404,'Evento non trovato.');
   syncAdminEventRegistrations((int)$new['id']);
   audit('evento duplicato',(int)$new['id']);
   return (int)$new['id'];
  });
  flash('Bozza creata. Aggiorna date e collegamenti del nuovo evento.');amvRedirect('admin-event',['e'=>$copy]);
 case 'admin-archive':
  if(!$p)break;
  adminScopedEvent($e);
  $archived=field('archived',1);
  if(!in_array($archived,['0','1'],true))throw new DomainException('Stato archivio non valido.');
  $conflicts=[];
  if(!changeEventArchive($e,$archived==='1',$conflicts))flash('Lo stato dell’archivio è già aggiornato.');
  elseif($archived==='1')flash('Evento archiviato.');
  elseif($conflicts)flash('Evento rimosso dall’archivio. Alcune iscrizioni automatiche richiedono una verifica assistita; gli amministratori interessati trovano i dettagli nelle aree operative.',
   ['admin-event','Apri la scheda Desk',['e'=>$e,'scheda'=>'desk']]);
  else flash('Evento rimosso dall’archivio. Il Desk resta disattivato.',
   ['admin-event','Apri la scheda Desk',['e'=>$e,'scheda'=>'desk']]);
  amvRedirect('admin-event',['e'=>$e,'scheda'=>'pubblicazione']);
 case 'admin-complete':
  if(!$p)break;
  adminScopedEvent($e);
  $completed=field('completed',1);
  if(!in_array($completed,['0','1'],true))throw new DomainException('Stato di conclusione non valido.');
  if(!query('UPDATE events SET manually_completed=? WHERE id=? AND NOT archived',[$completed,$e])->rowCount())
   throw new DomainException('Rimuovi l’evento dall’archivio prima di modificarne lo stato.');
  flash($completed==='1'?'Evento segnato come concluso.':'Conclusione manuale rimossa.');
  amvRedirect('admin-event',['e'=>$e,'scheda'=>'pubblicazione']);
 case 'admin-delete':
  $event=adminScopedEvent($e);
  $adminId=(int)$staff['id'];
  if(!$p){eventDeletionPage($event,$adminId);return;}
  if(!confirmEventDeletion($e,$adminId,$_POST['confirm_code']??null)){
   http_response_code(422);
   eventDeletionPage($event,$adminId,'Codice errato o scaduto. Digita il nuovo codice.');
   return;
  }
  deleteEventData($e);
  flash('Evento eliminato.'.(cleanupCampaignImages()?'':' Alcune immagini restano da rimuovere: riprova da Comunicazioni → Storico.'));
  amvRedirect('admin');
 case 'admin-sponsors':manageSponsors($e,$p);return;
 case 'admin-sponsor-edit':editSponsor($e,$p);return;
 case 'admin-sponsor-logo':if($p)break;adminScopedEvent($e);outputSponsorLogo($e,id('s'));
 case 'admin-sponsor-log':if($p)break;sponsorDownloadLog($e);return;
 case 'admin-event-preview':if($p)break;publicEventPage(adminScopedEvent($e),true);return;
 case 'admin-event-waitlist':adminWaitlist($e,$p);return;
 case 'admin-ticket-resend':if(!$p)break;adminTicketResend($e);
 case 'admin-cancelled':if($p||!$e)break;adminCancelledRoster($e);return;
 case 'admin-registrations':
 case 'admin-participants':
  if($p){adminRosterAction($e,$r);return;}
 case 'admin-registrations-csv':
 case 'admin-attendance':
  if($p||!$e)break;
  adminEventRoster($e,in_array($r,['admin-participants','admin-attendance'],true),in_array($r,['admin-registrations-csv','admin-attendance'],true));
  return;
 case 'admin-social-preview':if($p)break;serveEventSocialImage($e,true);
 case 'admin-event-report':if($p)break;adminEventReport($e);return;
 case 'admin-event-referral':adminEventReferral($e,$p);return;
 case 'admin-desk-stations':if($p)break;adminDeskStations($e);return;
 case 'admin-cover-preview':if($p)break;serveEventCover(adminScopedEvent($e));
 case 'admin-agenda':agendaAdmin($e,$p);return;
 case 'admin-gamification':if($e){adminGamification($e,$p);return;}break;
 case 'admin-gamification-room':if($e&&!$p)outputGamificationRoomQr($e);
  break;
 }
 error(405,'Operazione non disponibile.');
}
