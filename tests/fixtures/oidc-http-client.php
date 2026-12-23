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
  public function captureAuthorizationRequest(): array {
   $state=bin2hex(random_bytes(32));
   return ['url'=>'https://example.test/authorize?state='.$state,'state'=>$state,
    'nonce'=>'fixture-nonce','code_verifier'=>'fixture-verifier'];
  }
  public function exchangeAuthorizationCode(array $attempt,string $code,string $state): object {
   if(!hash_equals($attempt['state_hash'],hash('sha256',$state)))
    throw new DomainException('Invalid fixture state.');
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
   ];
   if(!array_key_exists($code,$emails))throw new DomainException('Invalid fixture code.');
   $issuer=match($this->provider){
    'google'=>'https://accounts.google.com',
    'linkedin'=>'https://www.linkedin.com/oauth',
    default=>'https://login.microsoftonline.com/tenant/v2.0',
   };
   return (object)['iss'=>$issuer,
    'sub'=>'fixture-'.$code,'email'=>$emails[$code],'given_name'=>'Fixture','family_name'=>'Participant'];
  }
  public function safeDiagnostic(): string {return 'fixture';}
 };
}
