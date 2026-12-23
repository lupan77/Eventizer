<?php
declare(strict_types=1);
defined('AMV') || exit;

function participantOidcBrowserBinding(): string {
 $binding=$_SESSION['participant_oidc_binding']??null;
 if(!is_string($binding)||!preg_match('/\A[a-f0-9]{64}\z/',$binding)){
  $binding=bin2hex(random_bytes(32));
  $_SESSION['participant_oidc_binding']=$binding;
 }
 return $binding;
}

function participantOidcLockIdentity(string $provider,string $issuer,string $subject): void {
 query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',
  ['oidc|'.$provider.'|'.$issuer.'|'.$subject]);
}

function participantOidcFeatureEnabled(string $provider,bool $lock=false): bool {
 if(!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true)||participantOidcEmergencyDisabled())return false;
 $locking=$lock?' FOR SHARE OF g,p':'';
 $row=one('SELECT g.enabled AS global_enabled,p.enabled AS provider_enabled
  FROM portal_oidc_settings g JOIN portal_oidc_provider_settings p ON p.provider=?
  WHERE g.singleton'.$locking,[$provider]);
 return $row!==null&&flag($row['global_enabled'])&&flag($row['provider_enabled']);
}

function participantOidcRegistrationEnabled(bool $lock=false): bool {
 if(participantOidcEmergencyDisabled())return false;
 $row=one('SELECT allow_registration FROM portal_oidc_settings WHERE singleton'.($lock?' FOR SHARE':''));
 return $row!==null&&flag($row['allow_registration']);
}

function participantOidcProviderReady(string $provider): bool {
 $config=participantOidcProviderConfiguration($provider);
 return $config!==null&&participantOidcClientAvailable()&&$config['pkce_s256_enabled'];
}

function participantOidcProviderAvailable(string $provider): bool {
 return participantOidcProviderReady($provider)&&participantOidcFeatureEnabled($provider);
}

function participantOidcCurrentAccount(): ?array {
 $email=activeParticipant();
 if($email===null)return null;
 $session=$_SESSION['participant']??[];
 return one('SELECT * FROM portal_accounts WHERE id=? AND identity_email=? AND password_version=?
  AND NOT test_only',[(int)($session['account_id']??0),$email,(int)($session['password_version']??-1)]);
}

function participantOidcAccountEligible(array $account): bool {
 return !flag($account['test_only']??false)&&!flag($account['email_unverified']??false)&&
  !one('SELECT 1 FROM users WHERE identity_email=? LIMIT 1',[$account['identity_email']]);
}

function participantOidcEmailConflict(string $email): bool {
 return one('SELECT 1 FROM portal_accounts WHERE identity_email=? LIMIT 1',[$email])!==null||
  one('SELECT 1 FROM users WHERE identity_email=? LIMIT 1',[$email])!==null||
  one('SELECT 1 FROM participant_applications WHERE email=? LIMIT 1',[$email])!==null||
  one('SELECT 1 FROM people p JOIN events e ON e.id=p.event_id
   WHERE lower(btrim(p.email))=? AND NOT e.test_only LIMIT 1',[$email])!==null;
}

function participantOidcMergeTargetAvailable(array $merge): bool {
 $email=participantOidcNormalizeEmail($merge['email']??null);
 $provider=$merge['provider']??null;
 $issuer=$merge['issuer']??null;
 $subject=$merge['subject']??null;
 if($email===null||!is_string($provider)||!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true)||
  !is_string($issuer)||$issuer===''||!is_string($subject)||$subject==='')return false;
 $account=one('SELECT id FROM portal_accounts WHERE identity_email=? AND NOT test_only',[$email]);
 return $account!==null&&!one('SELECT 1 FROM users WHERE identity_email=? LIMIT 1',[$email])&&
  !one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=? AND provider=?',
   [$account['id'],$provider])&&
  !one('SELECT 1 FROM portal_external_identities WHERE provider=? AND issuer=? AND subject=?',
   [$provider,$issuer,$subject]);
}

function participantOidcCompleteEmailMerge(string $email,array $merge): ?array {
 if(!$GLOBALS['db']->inTransaction())throw new LogicException('Il collegamento deve essere atomico.');
 $provider=$merge['provider']??null;
 $issuer=$merge['issuer']??null;
 $subject=$merge['subject']??null;
 if(!is_string($provider)||!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true)||
  !is_string($issuer)||$issuer===''||!is_string($subject)||$subject===''||
  participantOidcNormalizeEmail($email)!==$email||participantOidcNormalizeEmail($merge['email']??null)!==$email||
  !participantOidcProviderReady($provider))return null;
 query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$email]);
 if(!participantOidcFeatureEnabled($provider,true))return null;
 participantOidcLockIdentity($provider,$issuer,$subject);
 $account=one('SELECT * FROM portal_accounts WHERE identity_email=? AND NOT test_only FOR UPDATE',[$email]);
 if(!$account||one('SELECT 1 FROM users WHERE identity_email=? LIMIT 1',[$email])||
  one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=? AND provider=?',
   [$account['id'],$provider]))return null;
 if(flag($account['email_unverified'])){
  $account=confirmParticipantEmail($email);
  if(!$account)return null;
 }
 if(!participantOidcAttachIdentity($account,$provider,$issuer,$subject))return $account;
 return $account;
}

function participantOidcIdentityAccount(string $provider,string $issuer,string $subject): ?array {
 return one('SELECT a.* FROM portal_external_identities i JOIN portal_accounts a ON a.id=i.portal_account_id
  WHERE i.provider=? AND i.issuer=? AND i.subject=?',[$provider,$issuer,$subject]);
}

function participantOidcSignIn(string $provider,string $issuer,string $subject): ?array {
 return atomic(function()use($provider,$issuer,$subject){
  $candidate=participantOidcIdentityAccount($provider,$issuer,$subject);
  if(!$candidate)return null;
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$candidate['identity_email']]);
  if(!participantOidcFeatureEnabled($provider,true))return null;
  participantOidcLockIdentity($provider,$issuer,$subject);
  $identity=one('SELECT i.id AS external_identity_id,a.* FROM portal_external_identities i
   JOIN portal_accounts a ON a.id=i.portal_account_id
   WHERE i.provider=? AND i.issuer=? AND i.subject=? FOR UPDATE OF i,a',
   [$provider,$issuer,$subject]);
  if(!$identity||!participantOidcAccountEligible($identity))return null;
  query('UPDATE portal_external_identities SET last_login_at=clock_timestamp() WHERE id=?',[$identity['external_identity_id']]);
  query("INSERT INTO portal_external_identity_audit(portal_account_id,provider,action)
   VALUES(?,?,'login')",[$identity['id'],$provider]);
  return $identity;
 });
}

function participantOidcCreateAccount(string $provider,string $issuer,string $subject,string $email,
 string $firstName,string $lastName,array $profile): array {
 return atomic(fn()=>participantOidcCreateAccountInTransaction($provider,$issuer,$subject,$email,
  $firstName,$lastName,$profile));
}

function participantOidcCreateAccountInTransaction(string $provider,string $issuer,string $subject,string $email,
 string $firstName,string $lastName,array $profile): array {
 if(!$GLOBALS['db']->inTransaction())throw new LogicException('La creazione social deve essere atomica.');
 $normalizedEmail=participantOidcNormalizeEmail($email);
 if($normalizedEmail===null)throw new DomainException('Inserisci un indirizzo email valido.');
 $email=$normalizedEmail;
 query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$email]);
 if(!participantOidcFeatureEnabled($provider,true)||!participantOidcProviderReady($provider))
  throw new DomainException('Questo accesso non è più disponibile.');
 if(!participantOidcRegistrationEnabled(true))
  throw new DomainException('La registrazione con questo provider non è più disponibile.');
 participantOidcLockIdentity($provider,$issuer,$subject);
 if(participantOidcEmailConflict($email)||participantOidcIdentityAccount($provider,$issuer,$subject))
  throw new DomainException('Non è stato creato un profilo. Accedi con la tua email Eventizer per continuare.');
 $account=one("INSERT INTO portal_accounts(email,first_name,last_name,company,job,linkedin,email_unverified,test_only)
  VALUES(?,?,?,?,?,?,false,false) RETURNING *",
  [$email,$firstName,$lastName,$profile['company'],$profile['job'],$profile['linkedin']])
  ??throw new DomainException('Impossibile creare il profilo.');
 $identity=one('INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject,last_login_at)
  VALUES(?,?,?,?,clock_timestamp()) RETURNING id',[$account['id'],$provider,$issuer,$subject])
  ??throw new DomainException('Impossibile collegare il metodo di accesso.');
 $account['external_identity_id']=(int)$identity['id'];
 query("INSERT INTO portal_external_identity_audit(portal_account_id,provider,action)
  VALUES(?,?,'registered')",[$account['id'],$provider]);
 queuePortalWelcome($account);
 return $account;
}

function participantOidcAttachIdentity(array $account,string $provider,string $issuer,string $subject): bool {
 if(!$GLOBALS['db']->inTransaction())throw new LogicException('Il collegamento deve essere atomico.');
 query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$account['identity_email']]);
 if(!participantOidcFeatureEnabled($provider,true)||!participantOidcProviderReady($provider))
  throw new DomainException('Questo accesso non è più disponibile.');
 participantOidcLockIdentity($provider,$issuer,$subject);
 $current=one('SELECT * FROM portal_accounts WHERE id=? AND identity_email=? AND password_version=?
  AND NOT test_only FOR UPDATE',
  [(int)$account['id'],$account['identity_email'],(int)$account['password_version']]);
 if(!$current||!participantOidcAccountEligible($current))
  throw new DomainException('Profilo non disponibile per collegare il metodo di accesso.');
 $existing=one('SELECT portal_account_id FROM portal_external_identities
  WHERE provider=? AND issuer=? AND subject=? FOR UPDATE',[$provider,$issuer,$subject]);
 if($existing){
  if((int)$existing['portal_account_id']===(int)$current['id'])return false;
  throw new DomainException('Questo metodo di accesso non è disponibile per il profilo corrente.');
 }
 if(one('SELECT 1 FROM portal_external_identities WHERE portal_account_id=? AND provider=? FOR UPDATE',
  [$current['id'],$provider]))
  throw new DomainException('È già collegato un account di questo provider.');
 query('INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,?,?,?)',[$current['id'],$provider,$issuer,$subject]);
 $audit=one("INSERT INTO portal_external_identity_audit(portal_account_id,provider,action)
  VALUES(?,?,'linked') RETURNING id",[$current['id'],$provider]);
 queueParticipantSecurityNotice((int)$audit['id'],$current,$provider,'linked');
 return true;
}

function participantOidcUnlinkIdentity(array $account,string $provider,string $authMethod): bool {
 if(!$GLOBALS['db']->inTransaction())throw new LogicException('La rimozione deve essere atomica.');
 if(!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true))throw new DomainException('Provider non disponibile.');
 query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$account['identity_email']]);
 $candidate=one('SELECT issuer,subject FROM portal_external_identities WHERE portal_account_id=? AND provider=?',
  [$account['id'],$provider]);
 if(!$candidate)return false;
 participantOidcLockIdentity($provider,$candidate['issuer'],$candidate['subject']);
 $current=one('SELECT * FROM portal_accounts WHERE id=? AND identity_email=? AND password_version=?
  AND NOT test_only FOR UPDATE',
  [(int)$account['id'],$account['identity_email'],(int)$account['password_version']]);
 if(!$current||!participantOidcAccountEligible($current))
  throw new DomainException('Profilo non disponibile.');
 $identity=one('SELECT id FROM portal_external_identities
  WHERE portal_account_id=? AND provider=? FOR UPDATE',[$current['id'],$provider]);
 if(!$identity)return false;
 $alternates=rows('SELECT provider FROM portal_external_identities WHERE portal_account_id=? AND provider<>?',
  [$current['id'],$provider]);
 $hasWorkingAlternative=$authMethod==='email'&&mailMode(participantMailSettings())==='graph';
 foreach($alternates as $alternate){
  if(participantOidcProviderAvailable($alternate['provider']))$hasWorkingAlternative=true;
 }
 if(!$hasWorkingAlternative)
  throw new DomainException('Accedi di nuovo con un metodo diverso prima di rimuovere l’ultimo metodo utilizzabile.');
 query('DELETE FROM portal_external_identities WHERE id=?',[$identity['id']]);
 $audit=one("INSERT INTO portal_external_identity_audit(portal_account_id,provider,action)
  VALUES(?,?,'unlinked') RETURNING id",[$current['id'],$provider]);
 queueParticipantSecurityNotice((int)$audit['id'],$current,$provider,'unlinked');
 return true;
}

function queueParticipantSecurityNotice(int $auditId,array $account,string $provider,string $action): void {
 $label=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['label'];
 $linked=$action==='linked';
 $subject=$linked?'Metodo di accesso collegato | Eventizer':'Metodo di accesso rimosso | Eventizer';
 $body=$linked?'È stato collegato un account '.$label.' al tuo profilo Eventizer.':
  'È stato rimosso un account '.$label.' dai metodi di accesso del tuo profilo Eventizer.';
 $body.=' Se non hai eseguito questa operazione, contatta chi gestisce il portale.';
 $mode=mailMode(participantMailSettings());
 $transport=$mode==='test'?'test':'graph';
 $outboxId=enqueuePortalMail($transport,'security',$account['identity_email'],$subject,$body,time()+30*86400);
 if(query('UPDATE portal_external_identity_audit SET outbox_id=? WHERE id=? AND outbox_id IS NULL',
  [$outboxId,$auditId])->rowCount()!==1)
  throw new DomainException('Impossibile accodare l’avviso di sicurezza.');
}

function participantOidcLinkedMethods(int $accountId): array {
 return rows('SELECT provider,linked_at FROM portal_external_identities
  WHERE portal_account_id=? ORDER BY linked_at,provider',[$accountId]);
}
