<?php
declare(strict_types=1);
defined('AMV') || exit;

const PARTICIPANT_OIDC_PROVIDER_DETAILS=[
 'microsoft'=>['label'=>'Microsoft'],
 'google'=>['label'=>'Google'],
 'linkedin'=>['label'=>'LinkedIn'],
];

function participantOidcClientAvailable(): bool {return true;}

function participantOidcClient(string $provider,array $config): object {
 return new class($provider) {
  public function __construct(private string $provider) {}
  private array $authParams=[];
  public function addAuthParam(array $params): void {$this->authParams=$params;}
  public function captureAuthorizationRequest(): array {
   $state=bin2hex(random_bytes(32));
   return ['url'=>'https://example.test/authorize?'.http_build_query(['state'=>$state]+$this->authParams),'state'=>$state,
    'nonce'=>'fixture-nonce','code_verifier'=>'fixture-verifier'];
  }
  public function exchangeAuthorizationCode(array $attempt,string $code,string $state): object {
   if(!hash_equals($attempt['state_hash'],hash('sha256',$state)))
    throw new DomainException('Invalid fixture state.');
   if(in_array($code,['names-full','names-partial','names-absent','names-failed'],true)){
    $claims=['iss'=>match($this->provider){
     'google'=>'https://accounts.google.com',
     'linkedin'=>'https://www.linkedin.com/oauth',
     default=>'https://login.microsoftonline.com/tenant/v2.0',
    },'sub'=>'fixture-'.$code,'email'=>$this->provider.'-'.$code.'@example.test',
     'name'=>'Display Name'];
    if($code!=='names-absent')$claims['given_name']='Maria Luisa';
    if($code==='names-full')$claims['family_name']='De Rossi';
    return (object)$claims;
   }
   $emails=[
    'first'=>'callback-first@example.test',
    'decline'=>'callback-decline@example.test',
    'linked'=>'callback-linked@example.test',
    'second'=>'callback-second@example.test',
    'new'=>'callback-new@example.test',
    'new-microsoft'=>'callback-new-microsoft@example.test',
    'changed'=>'callback-original@example.test',
    'missing'=>null,
    'linkedin'=>'callback-linkedin@example.test',
    'auto-pending'=>'auto-pending@example.test',
    'auto-expired'=>'auto-expired@example.test',
    'auto-history'=>'auto-history@example.test',
    'auto-google'=>'auto-google@example.test',
    'auto-linkedin'=>'auto-linkedin@example.test',
    'auto-no-auth'=>'auto-no-auth@example.test',
    'auto-no-auth-fresh'=>'auto-no-auth@example.test',
    'already-active'=>'already-active@example.test',
    'session-desk'=>'session-desk@example.test',
    'staff-new'=>'staff-new@example.test',
    'staff-history'=>'staff-history@example.test',
    'staff-linkedin'=>'staff-linkedin@example.test',
    'staff-desk'=>'staff-desk@example.test',
    'staff-sponsor'=>'staff-sponsor@example.test',
    'promote-microsoft'=>'promote-microsoft@example.test',
    'promote-google'=>'promote-google@example.test',
    'promote-google-organizer'=>'promote-google-organizer@example.test',
    'promote-linkedin'=>'promote-linkedin@example.test',
    'staff-conflict'=>'staff-conflict@example.test',
    'staff-stale'=>'staff-history@example.test',
    'staff-missing'=>'staff-history@example.test',
    'staff-malformed'=>'staff-history@example.test',
    'staff-future'=>'staff-history@example.test',
    'staff-history-no-auth'=>'staff-history@example.test',
    'reconciliation'=>'reconciliation@example.test',
    'reconciliation-stale'=>'reconciliation@example.test',
    'reconciliation-missing'=>'reconciliation@example.test',
    'reconciliation-malformed'=>'reconciliation@example.test',
    'reconciliation-future'=>'reconciliation@example.test',
    'reconciliation-wrong'=>'reconciliation@example.test',
   ];
   if(!array_key_exists($code,$emails))throw new DomainException('Invalid fixture code.');
   $issuer=match($this->provider){
    'google'=>'https://accounts.google.com',
    'linkedin'=>'https://www.linkedin.com/oauth',
    default=>'https://login.microsoftonline.com/tenant/v2.0',
   };
   $claims=['iss'=>$issuer,
    'sub'=>'fixture-'.(in_array($code,['staff-stale','staff-missing','staff-malformed','staff-future','staff-history-no-auth'],true)?'staff-history':
     ($code==='auto-no-auth-fresh'?'auto-no-auth':
     (in_array($code,['reconciliation-stale','reconciliation-missing','reconciliation-malformed','reconciliation-future'],true)?'reconciliation':$code))),
    'email'=>$emails[$code],'given_name'=>'Fixture','family_name'=>'Participant',
    'auth_time'=>match($code){
     'staff-stale','reconciliation-stale'=>time()-3600,
     'staff-malformed','reconciliation-malformed'=>(string)time(),
     'staff-future','reconciliation-future'=>time()+3600,
     default=>time(),
    }];
   if(in_array($code,['staff-missing','staff-history-no-auth','reconciliation-missing','auto-no-auth'],true))unset($claims['auth_time']);
   return (object)$claims;
  }
  public function registrationNameClaims(object $claims): array {
   if($claims->sub==='fixture-names-failed')throw new DomainException('UserInfo unavailable.');
   return ['first_name'=>participantOidcNameClaim($claims->given_name??null),
    'last_name'=>participantOidcNameClaim($claims->family_name??null)];
  }
  public function safeDiagnostic(): string {return 'fixture';}
 };
}
