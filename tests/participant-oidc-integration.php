<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','account-schema','migrations','mail-transport','mail-queue','access','participants',
 'participant-oidc-config','participant-oidc-email','participant-oidc-client','participant-oidc-identity',
 'participant-oidc','participant-profile','appearance','navigation','public','pwa','seo'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkOidc(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

function oidcBase64Url(string $value): string {
 return rtrim(strtr(base64_encode($value),'+/','-_'),'=');
}

function oidcToken(array $claims,OpenSSLAsymmetricKey $key,string $kid): string {
 $header=oidcBase64Url(json_encode(['alg'=>'RS256','typ'=>'JWT','kid'=>$kid],JSON_THROW_ON_ERROR));
 $payload=oidcBase64Url(json_encode($claims,JSON_THROW_ON_ERROR));
 $input=$header.'.'.$payload;
 checkOidc(openssl_sign($input,$signature,$key,OPENSSL_ALGO_SHA256),'Cannot sign the local OIDC fixture.');
 return $input.'.'.oidcBase64Url($signature);
}

function expectOidcRejection(callable $operation,string $message): void {
 $rejected=false;
 try{$operation();}catch(Throwable){$rejected=true;}
 checkOidc($rejected,$message);
}

function oidcAdminPost(string $action,bool $enabled,int $userId,?string $provider=null): void {
 $input=sys_get_temp_dir().'/eventizer-oidc-admin-'.bin2hex(random_bytes(8)).'.json';
 checkOidc(file_put_contents($input,json_encode([
  'action'=>$action,'enabled'=>$enabled?'1':'0','uid'=>$userId,'provider'=>$provider,
 ],JSON_THROW_ON_ERROR),LOCK_EX)!==false,'Cannot save the synthetic OIDC admin request.');
 $process=proc_open([PHP_BINARY,__FILE__,'--oidc-admin-post',$input],
  [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkOidc(is_resource($process),'Cannot start the isolated OIDC admin request.');
 $stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
 $status=proc_close($process);
 @unlink($input);
 checkOidc($status===0&&$stdout===''&&$stderr==='',
  'The OIDC admin setting request must complete without SQL errors: '.$stderr);
}

function oidcKeyPair(string $kid): array {
 $private=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
 checkOidc($private instanceof OpenSSLAsymmetricKey,'Cannot generate a local RSA key.');
 $details=openssl_pkey_get_details($private);
 checkOidc(is_array($details['rsa']??null),'Cannot read the local RSA public key.');
 return [$private,['kty'=>'RSA','use'=>'sig','alg'=>'RS256','kid'=>$kid,
  'n'=>oidcBase64Url($details['rsa']['n']),'e'=>oidcBase64Url($details['rsa']['e'])]];
}

function oidcProviderFixture(string $provider,string $clientId,array $key): array {
 $details=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider];
 $issuer=$provider==='microsoft'?'https://login.microsoftonline.com/{tenantid}/v2.0':$details['issuer'];
 $authorize=$provider==='microsoft'?'https://login.microsoftonline.com/common/oauth2/v2.0/authorize':
  ($provider==='google'?'https://accounts.google.com/o/oauth2/v2/auth':'https://www.linkedin.com/oauth/v2/authorization');
 $token=$provider==='microsoft'?'https://login.microsoftonline.com/common/oauth2/v2.0/token':
  ($provider==='google'?'https://oauth2.googleapis.com/token':'https://www.linkedin.com/oauth/v2/accessToken');
 $jwks=$provider==='microsoft'?'https://login.microsoftonline.com/common/discovery/v2.0/keys':
  ($provider==='google'?'https://www.googleapis.com/oauth2/v3/certs':'https://www.linkedin.com/oauth/openid/jwks');
 $tenant='9188040d-6c67-4c5b-b112-36a304b66dad';
 $metadata=['issuer'=>$issuer,'authorization_endpoint'=>$authorize,'token_endpoint'=>$token,'jwks_uri'=>$jwks,
  'userinfo_endpoint'=>$details['userinfo'],
  'token_endpoint_auth_methods_supported'=>['client_secret_post']];
 if($provider==='microsoft')
  $metadata['token_endpoint_auth_methods_supported']=['client_secret_post','private_key_jwt','client_secret_basic'];
 if($provider==='google')$metadata['code_challenge_methods_supported']=['plain','S256'];
 return [
  'metadata'=>$metadata,
  'claims'=>['iss'=>$provider==='microsoft'?'https://login.microsoftonline.com/'.$tenant.'/v2.0':$details['issuer'],
   'sub'=>'synthetic-'.$provider,'aud'=>$clientId,'iat'=>time(),'exp'=>time()+300,
   'email'=>'oidc-'.$provider.'@example.test','email_verified'=>false,'given_name'=>'Elena',
   'family_name'=>'De Rossi']+($provider==='microsoft'?['tid'=>$tenant]:[]),
  'jwks'=>['keys'=>[$key]],
 ];
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkOidc(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),
 'Set EVENTIZER_TEST_PG_DSN to an empty disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$GLOBALS['db']=$db;
if(($argv[1]??null)==='--oidc-admin-post'){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $payload=json_decode((string)file_get_contents($argv[2]),true,8,JSON_THROW_ON_ERROR);
 $GLOBALS['area']='admin';
 $_SERVER['SCRIPT_NAME']='/index.php';
 $_SESSION=['uid'=>(int)$payload['uid']];
 $_POST=['action'=>$payload['action'],'enabled'=>$payload['enabled']];
 if(is_string($payload['provider']??null))$_POST['provider']=$payload['provider'];
 participantOidcAdminPage(true);
 exit;
}
if(($argv[1]??null)==='--merge-post'){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $payload=json_decode((string)file_get_contents($argv[2]),true,16,JSON_THROW_ON_ERROR);
 $_SERVER['SCRIPT_NAME']='/meetups/index.php';
 $_SESSION=$payload['session'];
 $_GET=['ref'=>$payload['query_ref']];
 $_POST=['reference'=>$payload['form_ref'],'action'=>$payload['action']];
 register_shutdown_function(static function()use($argv): void {
  file_put_contents($argv[3],json_encode($_SESSION,JSON_THROW_ON_ERROR),LOCK_EX);
 });
 participantOidcMergeProposal($_GET['ref'],true);
 exit;
}
if(($argv[1]??null)==='--migrate-existing'){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 checkOidc(migratePortalSchema(),'The simulated schema 25 must migrate to the current schema.');
 exit;
}
if(($argv[1]??null)==='--concurrent-attach'){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $cfg=['secret'=>str_repeat('a',64)];
 $account=one("SELECT * FROM portal_accounts WHERE identity_email='race@example.test'");
 echo "ready\n";
 flush();
 try{
  atomic(fn()=>participantOidcAttachIdentity($account,$argv[2],$argv[3],$argv[4]));
  echo "attached\n";
 }catch(DomainException){echo "blocked\n";}
 exit;
}
checkOidc(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'Use an empty PostgreSQL database.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
checkOidc(PORTAL_SCHEMA_VERSION===29&&
 one("SELECT allow_registration FROM portal_oidc_settings WHERE singleton")!==null,
 'A clean install must create the OIDC schema with registration disabled.');
checkOidc(!participantOidcFeatureEnabled('google')&&!participantOidcRegistrationEnabled(),
 'OIDC and new registrations must be disabled by default.');
$db->exec('DROP TABLE portal_account_welcomes,portal_external_identity_audit,portal_external_identities,
 portal_oidc_attempts,portal_oidc_jwks_cache,portal_oidc_provider_settings,portal_oidc_settings');
query("ALTER TABLE mail_outbox DROP CONSTRAINT mail_outbox_delivery_transport,
 DROP CONSTRAINT mail_outbox_delivery_kind,
 ADD CONSTRAINT mail_outbox_transport_check CHECK(transport IN ('graph','test','smtp','live')),
 ADD CONSTRAINT mail_outbox_kind_check CHECK(kind IN ('code','probe','registration','cancellation',
  'reminder','waitlist','admin-alert'))");
query('UPDATE portal_schema_version SET version=25 WHERE singleton');
$process=proc_open([PHP_BINARY,__FILE__,'--migrate-existing'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
checkOidc(is_resource($process),'Cannot start isolated schema-upgrade check.');
$upgradeOutput=stream_get_contents($pipes[1]);fclose($pipes[1]);
$upgradeError=stream_get_contents($pipes[2]);fclose($pipes[2]);
checkOidc(proc_close($process)===0&&$upgradeOutput===''&&$upgradeError===''&&
 portalSchemaVersion()===29&&!participantOidcFeatureEnabled('google')&&!participantOidcRegistrationEnabled(),
 'The isolated schema-25 upgrade must restore the OIDC schema with all flags disabled.');

$temporary=sys_get_temp_dir().'/eventizer-oidc-'.bin2hex(random_bytes(8));
$webRoot=$temporary.'/web';
checkOidc(mkdir($temporary,0700)&&mkdir($webRoot,0700),'Cannot create isolated OIDC test directories.');
$configPath=$temporary.'/oidc.php';
$example=require __DIR__.'/../app/participant-oidc-config.example.php';
checkOidc($example['providers']['linkedin']['pkce_s256_enabled']===false,
 'LinkedIn must remain disabled until PKCE S256 is confirmed in staging.');
$providerConfig=participantOidcNormalizeProtectedConfig([
 'public_base_url'=>'https://eventizer.example.test/',
 'providers'=>[
  'google'=>['client_id'=>'valid-google','client_secret'=>'synthetic-secret'],
  'linkedin'=>['client_id'=>['invalid'],'client_secret'=>'synthetic-secret'],
 ],
]);
checkOidc(participantOidcValidBaseUrl('https://eventizer.example.test')&&
 participantOidcValidBaseUrl('https://eventizer.example.test/')&&
 participantOidcValidBaseUrl('https://eventizer.example.test/meetups/')&&
 !participantOidcValidBaseUrl('https://eventizer.example.test//meetups')&&
 !participantOidcValidBaseUrl('https://eventizer.example.test/../meetups')&&
 is_array($providerConfig)&&isset($providerConfig['providers']['google'])&&
 !isset($providerConfig['providers']['linkedin']),
 'Base URL validation must handle root/subdirectory URLs, and one invalid provider must not disable others.');
$example=require __DIR__.'/../app/participant-oidc-config.example.php';
$example['public_base_url']='https://eventizer.example.test/meetups/';
foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
 $example['providers'][$provider]=['client_id'=>'fixture-'.$provider,'client_secret'=>'synthetic-secret'];
}
$example['providers']['linkedin']['pkce_s256_enabled']=true;
checkOidc(file_put_contents($configPath,'<?php return '.var_export($example,true).';',LOCK_EX)!==false,
 'Cannot write the synthetic OIDC configuration.');
chmod($configPath,0600);
$_SERVER['DOCUMENT_ROOT']=$webRoot;
$_SERVER['SCRIPT_NAME']='/index.php';
putenv('EVENTIZER_OIDC_CONFIG_FILE='.$configPath);
putenv('EVENTIZER_OIDC_DISABLE');
$_SESSION=[];
$cfg=['secret'=>bin2hex(random_bytes(32))];

try{
 $settings=participantOidcProtectedConfig();
 checkOidc(is_array($settings),'The protected local configuration must load.');
 checkOidc(participantOidcCallbackUrl('google')===
  'https://eventizer.example.test/meetups/accedi/social/google/callback',
  'The protected configuration must produce the exact callback under its public subdirectory path.');
 foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
  $providerConfig=participantOidcProviderConfiguration($provider);
  checkOidc(is_array($providerConfig),'Each configured provider must be available to the test client.');
  [$private,$jwk]=oidcKeyPair('key-'.$provider);
  $fixture=oidcProviderFixture($provider,$providerConfig['client_id'],$jwk);
  $context=(object)['token'=>null,'metadata'=>$fixture['metadata'],'jwks'=>$fixture['jwks'],
   'jwks_calls'=>0,'token_calls'=>0,'userinfo_calls'=>0,'verifier_valid'=>false,'signing_key'=>$private,
   'userinfo'=>['sub'=>'synthetic-'.$provider,'given_name'=>'Maria Luisa','family_name'=>'De Rossi']];
  $transport=static function(string $url,?string $body,array $headers)use($context,$providerConfig,$provider): array {
   if(str_ends_with($url,'/.well-known/openid-configuration'))
    return ['status'=>200,'body'=>json_encode($context->metadata,JSON_THROW_ON_ERROR)];
   if(str_ends_with($url,'/token')||str_ends_with($url,'/accessToken')){
    parse_str((string)$body,$parameters);
    if(str_contains($url,'login.microsoftonline.com')){
     $basic='Authorization: Basic '.base64_encode(urlencode($providerConfig['client_id']).':'.
      urlencode($providerConfig['client_secret']));
     checkOidc(in_array($basic,$headers,true)&&!isset($parameters['client_secret']),
      'Microsoft discovery advertising Basic must send the client credentials in the Authorization header.');
    }
    $context->token_calls++;
    $expected=oidcBase64Url(hash('sha256',$context->verifier??'',true));
    $context->verifier_valid=($parameters['client_id']??null)===$providerConfig['client_id']&&
     ($parameters['code_verifier']??null)===$context->verifier&&
     ($parameters['grant_type']??null)==='authorization_code'&&
     !array_key_exists('refresh_token',$parameters)&&$expected!=='';
    return ['status'=>200,'body'=>json_encode(['access_token'=>'synthetic-access-token',
     'token_type'=>'Bearer','expires_in'=>300,'id_token'=>oidcToken($context->claims,$context->signing_key,$context->kid)],JSON_THROW_ON_ERROR)];
   }
   if($url===($context->metadata['jwks_uri']??'')){
    $context->jwks_calls++;
    return ['status'=>200,'body'=>json_encode($context->jwks,JSON_THROW_ON_ERROR)];
   }
   if($url===PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['userinfo']){
    checkOidc(in_array('Authorization: Bearer synthetic-access-token',$headers,true),
     'UserInfo must receive the access token only at the approved endpoint.');
    $context->userinfo_calls++;
    return ['status'=>200,'body'=>json_encode($context->userinfo,JSON_THROW_ON_ERROR)];
   }
   throw new RuntimeException('Unexpected local OIDC fixture endpoint: '.$url);
  };
  $client=participantOidcClient($provider,$providerConfig,$transport);
  $authorization=$client->captureAuthorizationRequest();
  parse_str((string)parse_url($authorization['url'],PHP_URL_QUERY),$authorizationParams);
  checkOidc(($authorizationParams['response_type']??null)==='code'&&
   ($authorizationParams['code_challenge_method']??null)==='S256'&&
   ($authorizationParams['code_challenge']??null)===oidcBase64Url(hash('sha256',$authorization['code_verifier'],true))&&
   ($authorizationParams['scope']??null)==='profile email openid'&&
   !str_contains((string)$authorization['url'],'offline_access'),
   $provider.' must use Authorization Code, PKCE S256 and minimal scopes.');
  if($provider==='google'){
   $staffClient=participantOidcClient($provider,$providerConfig,$transport);
   $staffClient->addAuthParam(['prompt'=>'login','max_age'=>'0',
    'claims'=>'{"id_token":{"auth_time":{"essential":true}}}']);
   $staffAuthorization=$staffClient->captureAuthorizationRequest();
   parse_str((string)parse_url($staffAuthorization['url'],PHP_URL_QUERY),$staffParams);
   checkOidc(($staffParams['prompt']??null)==='login'&&($staffParams['max_age']??null)==='0'&&
    json_decode($staffParams['claims']??'',true)===['id_token'=>['auth_time'=>['essential'=>true]]]&&
    ($staffParams['scope']??null)==='profile email openid',
    'The real OIDC client must serialize the Google auth_time request without additional scopes.');
  }
  $context->kid=$jwk['kid'];
  $context->verifier=$authorization['code_verifier'];
  $context->claims=$fixture['claims']+['nonce'=>$authorization['nonce']];
  $attempt=['state_hash'=>hash('sha256',$authorization['state']),'nonce'=>$authorization['nonce'],
   'code_verifier'=>$authorization['code_verifier']];
  $verifiedClient=participantOidcClient($provider,$providerConfig,$transport);
  $claims=$verifiedClient->exchangeAuthorizationCode($attempt,'synthetic-code',$authorization['state']);
  checkOidc($claims->sub==='synthetic-'.$provider&&$claims->email_verified===false&&
   $context->verifier_valid&&$context->token_calls===1&&$context->jwks_calls===1,
   $provider.' must accept a correctly signed synthetic token without requiring email_verified.');
  checkOidc(participantOidcNormalizeEmail($claims->email)==='oidc-'.$provider.'@example.test'&&
   !participantOidcEmailNeedsCode($claims->email,' OIDC-'.$provider.'@example.test ')&&
   participantOidcEmailNeedsCode($claims->email,'different@example.test')&&
   participantOidcEmailNeedsCode(null,'oidc-'.$provider.'@example.test'),
   $provider.' email policy must require OTP only when the submitted address is absent or changed.');
  checkOidc(participantOidcNameClaim('Elena')==='Elena'&&
   participantOidcNameClaim('Maria Luisa De Rossi')==='Maria Luisa De Rossi',
   'Name claims must remain whole and must not be split into guessed first and last names.');
  checkOidc($verifiedClient->registrationNameClaims($claims)===['first_name'=>'Elena','last_name'=>'De Rossi']&&
   $context->userinfo_calls===0,'Complete ID token names must not require UserInfo.');
  $partial=clone $claims;
  unset($partial->family_name);
  checkOidc($verifiedClient->registrationNameClaims($partial)===['first_name'=>'Elena','last_name'=>'De Rossi'],
   $provider.' must preserve the ID token name and fill the missing surname from UserInfo.');
  unset($partial->given_name);
  checkOidc($verifiedClient->registrationNameClaims($partial)===['first_name'=>'Maria Luisa','last_name'=>'De Rossi'],
   $provider.' must use separate UserInfo names without splitting them.');
  $context->userinfo=['sub'=>'synthetic-'.$provider,'name'=>'Only Display Name'];
  checkOidc($verifiedClient->registrationNameClaims($partial)===['first_name'=>'','last_name'=>''],
   $provider.' must not split a display name.');
  $context->userinfo=['sub'=>'different-subject','given_name'=>'Wrong'];
  expectOidcRejection(fn()=>$verifiedClient->registrationNameClaims($partial),
   $provider.' must reject UserInfo belonging to another subject.');
  $context->userinfo=['sub'=>'synthetic-'.$provider,'given_name'=>'Maria Luisa','family_name'=>'De Rossi'];
  $context->metadata['userinfo_endpoint']='https://untrusted.example.test/userinfo';
  $untrustedClient=participantOidcClient($provider,$providerConfig,$transport);
  $untrustedClaims=$untrustedClient->exchangeAuthorizationCode($attempt,'synthetic-code',$authorization['state']);
  unset($untrustedClaims->given_name);
  $calls=$context->userinfo_calls;
  expectOidcRejection(fn()=>$untrustedClient->registrationNameClaims($untrustedClaims),
   $provider.' must reject an untrusted UserInfo endpoint.');
  checkOidc($context->userinfo_calls===$calls,'An untrusted endpoint must not receive the access token.');
  $context->metadata['userinfo_endpoint']=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['userinfo'];

  if($provider==='microsoft'){
   foreach(['9188040d-6c67-4c5b-b112-36a304b66dad','11111111-2222-3333-4444-555555555555'] as $tenant){
    $next=participantOidcClient($provider,$providerConfig,$transport)->captureAuthorizationRequest();
    $context->verifier=$next['code_verifier'];
    $context->claims=array_replace($fixture['claims'],[
     'nonce'=>$next['nonce'],'tid'=>$tenant,'iss'=>'https://login.microsoftonline.com/'.$tenant.'/v2.0',
    ]);
    $attempt=['state_hash'=>hash('sha256',$next['state']),'nonce'=>$next['nonce'],
     'code_verifier'=>$next['code_verifier']];
    $claims=participantOidcClient($provider,$providerConfig,$transport)
     ->exchangeAuthorizationCode($attempt,'synthetic-code',$next['state']);
    checkOidc($claims->tid===$tenant,'Microsoft must accept personal and organizational tenant issuers.');
    $context->claims['tid']='aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
    $invalidTenantClient=participantOidcClient($provider,$providerConfig,$transport);
    expectOidcRejection(fn()=>$invalidTenantClient->exchangeAuthorizationCode($attempt,'synthetic-code',$next['state']),
     'Microsoft must reject an issuer whose tenant differs from tid.');
    checkOidc(str_contains($invalidTenantClient->safeDiagnostic(),'phase=strict_claims'),
     'Strict tenant validation failures must be distinguishable from token exchange failures.');
   }
   foreach([400,200] as $status){
    $failedTransport=static function(string $url,?string $body,array $headers)use($transport,$status): array {
     if($body!==null)return ['status'=>$status,'body'=>json_encode([
      'error'=>'invalid_client','error_description'=>'DO-NOT-LOG synthetic secret and user data',
      'error_codes'=>[7000215,'DO-NOT-LOG'], 'access_token'=>'DO-NOT-LOG',
     ],JSON_THROW_ON_ERROR)];
     return $transport($url,$body,$headers);
    };
    $failedClient=participantOidcClient($provider,$providerConfig,$failedTransport);
    expectOidcRejection(fn()=>$failedClient->exchangeAuthorizationCode($attempt,'DO-NOT-LOG',$next['state']),
     'Provider error responses must still fail authentication.');
    $phase=$status===200?'token_response':'token_exchange';
    checkOidc($failedClient->safeDiagnostic()==='phase='.$phase.' endpoint=token http='.$status.
     ' curl=0 oauth=invalid_client provider_codes=7000215',
     'Callback diagnostics must contain only known stages, status, allowlisted OAuth errors and numeric provider codes.');
   }
  }

  if($provider==='google'){
   $invalidClaims=[
    'iss'=>static fn(array $claims): array=>array_replace($claims,['iss'=>'https://issuer.example.test']),
    'aud'=>static fn(array $claims): array=>array_replace($claims,['aud'=>'another-client']),
    'azp'=>static fn(array $claims): array=>array_replace($claims,['azp'=>'another-client']),
    'nonce'=>static fn(array $claims): array=>array_replace($claims,['nonce'=>'wrong-nonce']),
    'exp'=>static fn(array $claims): array=>array_replace($claims,['exp'=>time()-120]),
    'iat'=>static fn(array $claims): array=>array_replace($claims,['iat'=>time()-700]),
    'nbf'=>static fn(array $claims): array=>array_replace($claims,['nbf'=>time()+120]),
    'sub'=>static fn(array $claims): array=>array_replace($claims,['sub'=>'']),
   ];
   foreach($invalidClaims as $name=>$mutate){
    $next=participantOidcClient($provider,$providerConfig,$transport)->captureAuthorizationRequest();
    $context->kid=$jwk['kid'];$context->signing_key=$private;$context->verifier=$next['code_verifier'];
    $context->claims=$mutate($fixture['claims']+['nonce'=>$next['nonce']]);
    $attempt=['state_hash'=>hash('sha256',$next['state']),'nonce'=>$next['nonce'],
     'code_verifier'=>$next['code_verifier']];
    expectOidcRejection(fn()=>participantOidcClient($provider,$providerConfig,$transport)
     ->exchangeAuthorizationCode($attempt,'invalid-'.$name,$next['state']),
     'OIDC must reject invalid '.$name.' claims.');
   }
   $next=participantOidcClient($provider,$providerConfig,$transport)->captureAuthorizationRequest();
   $context->kid=$jwk['kid'];$context->signing_key=$private;$context->verifier=$next['code_verifier'];
   $context->claims=$fixture['claims']+['nonce'=>$next['nonce']];
   $attempt=['state_hash'=>hash('sha256',$next['state']),'nonce'=>$next['nonce'],
    'code_verifier'=>$next['code_verifier']];
   $callsBeforeStateCheck=$context->token_calls;
   expectOidcRejection(fn()=>participantOidcClient($provider,$providerConfig,$transport)
    ->exchangeAuthorizationCode($attempt,'wrong-state-code',str_repeat('a',64)),
    'OIDC must reject a state not bound to the consumed attempt.');
   checkOidc($context->token_calls===$callsBeforeStateCheck,
    'A mismatched state must be rejected before exchanging the authorization code.');
   [$wrongPrivate]=oidcKeyPair('wrong-signature-key');
   $context->signing_key=$wrongPrivate;
   expectOidcRejection(fn()=>participantOidcClient($provider,$providerConfig,$transport)
    ->exchangeAuthorizationCode($attempt,'wrong-signature',$next['state']),
    'OIDC must reject a token signed by a key not in the provider key set.');

   [$rotatedPrivate,$rotatedJwk]=oidcKeyPair('rotated-google');
   $context->jwks=['keys'=>[$rotatedJwk]];
   $next=participantOidcClient($provider,$providerConfig,$transport)->captureAuthorizationRequest();
   $context->kid=$rotatedJwk['kid'];
   $context->verifier=$next['code_verifier'];
   $context->claims=$fixture['claims']+['nonce'=>$next['nonce']];
   $rotationAttempt=['state_hash'=>hash('sha256',$next['state']),'nonce'=>$next['nonce'],
    'code_verifier'=>$next['code_verifier']];
   $rotated=participantOidcClient($provider,$providerConfig,
    static function(string $url,?string $body,array $headers)use($context,$rotatedPrivate,$providerConfig): array {
     if(str_ends_with($url,'/.well-known/openid-configuration'))
      return ['status'=>200,'body'=>json_encode($context->metadata,JSON_THROW_ON_ERROR)];
     if(str_ends_with($url,'/token')){
      parse_str((string)$body,$parameters);
      $context->verifier_valid=($parameters['code_verifier']??null)===$context->verifier;
      return ['status'=>200,'body'=>json_encode(['access_token'=>'synthetic-access-token',
       'token_type'=>'Bearer','expires_in'=>300,'id_token'=>oidcToken($context->claims,$rotatedPrivate,$context->kid)],JSON_THROW_ON_ERROR)];
     }
     if($url===($context->metadata['jwks_uri']??'')){
      $context->jwks_calls++;
      return ['status'=>200,'body'=>json_encode($context->jwks,JSON_THROW_ON_ERROR)];
     }
     throw new RuntimeException('Unexpected local OIDC rotation endpoint.');
    })->exchangeAuthorizationCode($rotationAttempt,'rotated-code',$next['state']);
   checkOidc($rotated->sub==='synthetic-google'&&$context->jwks_calls===2,
    'A new key id must force a JWKS refresh and accept the rotated key.');
  }
 }

 query("UPDATE portal_oidc_settings SET enabled=true,allow_registration=true WHERE singleton");
 query("UPDATE portal_oidc_provider_settings SET enabled=true");
 checkOidc(participantOidcFeatureEnabled('google')&&participantOidcRegistrationEnabled(),
  'The global, provider and registration toggles must enable the flow.');
 $oidcAdmin=one("INSERT INTO users(name,email,admin) VALUES
  ('OIDC Test Admin','oidc-admin@example.test',true) RETURNING id");
 oidcAdminPost('registration',false,(int)$oidcAdmin['id']);
 checkOidc(!participantOidcRegistrationEnabled(),
  'The registration toggle must persist a false value through the real admin POST handler.');
 oidcAdminPost('registration',true,(int)$oidcAdmin['id']);
 checkOidc(participantOidcRegistrationEnabled(),
  'The registration toggle must persist a true value through the real admin POST handler.');
 oidcAdminPost('global',false,(int)$oidcAdmin['id']);
 checkOidc(!participantOidcFeatureEnabled('google'),
  'The global provider toggle must persist a false value through the real admin POST handler.');
 oidcAdminPost('global',true,(int)$oidcAdmin['id']);
 checkOidc(participantOidcFeatureEnabled('google'),
  'The global provider toggle must persist a true value through the real admin POST handler.');
 oidcAdminPost('provider',false,(int)$oidcAdmin['id'],'google');
 checkOidc(!participantOidcFeatureEnabled('google'),
  'An individual provider toggle must persist a false value through the real admin POST handler.');
 oidcAdminPost('provider',true,(int)$oidcAdmin['id'],'google');
 checkOidc(participantOidcFeatureEnabled('google'),
  'An individual provider toggle must persist a true value through the real admin POST handler.');
 $GLOBALS['area']='admin';
 $GLOBALS['route']='admin-authentication';
 $GLOBALS['portalSchemaReady']=true;
 $GLOBALS['cfg']['site']='Eventizer test';
 $adminSession=one('SELECT id,version FROM users WHERE id=?',[$oidcAdmin['id']]);
 $_SESSION=['uid'=>(int)$adminSession['id'],'version'=>(int)$adminSession['version'],
  'admin_mfa_verified'=>true];
 ob_start();
 participantOidcAdminPage(false);
 $adminSettingsHtml=ob_get_clean();
 checkOidc(str_contains($adminSettingsHtml,'Nuove registrazioni: attive'),
  'The authentication page must display the saved registration setting.');
 $GLOBALS['area']='setup';
 $GLOBALS['route']='participant-oidc-merge';
 $GLOBALS['portalSchemaReady']=false;
 $_SESSION=[];
 $GLOBALS['area']='public';
 $GLOBALS['route']='participant-login';
 ob_start();
 participantEntry('participant-login',false);
 $loginHtml=ob_get_clean();
 $loginDocument=new DOMDocument();
 $loginDocument->loadHTML('<?xml encoding="UTF-8">'.$loginHtml,LIBXML_NOERROR|LIBXML_NOWARNING);
 $loginXpath=new DOMXPath($loginDocument);
 $loginCard='//section[contains(concat(" ",normalize-space(@class)," ")," participant-login-card ")]';
 checkOidc(str_contains($loginHtml,'Inserisci la tua email per accedere o iscriverti.')&&
  !str_contains($loginHtml,'Non hai un account?')&&
  $loginXpath->query($loginCard.'//a[contains(@href,"/accedi/registrati")]')->length===0,
  'The unified entry page must explain email-based login or signup without a separate registration link.');
 checkOidc($loginXpath->query($loginCard.'//input[@name="email" and @type="email"]')->length===1&&
  $loginXpath->query($loginCard.'//button[contains(@class,"participant-login-submit")]')->length===1&&
  $loginXpath->query($loginCard.'//button[contains(@class,"oidc-provider-button")]/img[@alt="" and @aria-hidden="true"]')->length===3,
  'Login must keep email first and render available branded providers within one card.');
 foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
  checkOidc($loginXpath->query($loginCard.'//form[input[@name="provider" and @value="'.$provider.'"]]'.
   '/input[@name="action" and @value="login"]')->length===1,
   'Each branded button must retain its provider and login action.');
 }
 query("UPDATE portal_oidc_provider_settings SET enabled=false WHERE provider='google'");
 $filteredButtons=participantOidcButtons('login','participant-login');
 checkOidc(!str_contains($filteredButtons,'oidc-google.svg')&&str_contains($filteredButtons,'oidc-microsoft.svg'),
  'Disabled providers must not appear in the branded login options.');
 query("UPDATE portal_oidc_settings SET enabled=false WHERE singleton");
 checkOidc(participantOidcButtons('login','participant-login')==='',
  'No social controls or separator should appear when social login is disabled.');
 query("UPDATE portal_oidc_settings SET enabled=true WHERE singleton");
 query("UPDATE portal_oidc_provider_settings SET enabled=true WHERE provider='google'");
 query('UPDATE portal_oidc_settings SET allow_registration=false WHERE singleton');
 try{
  participantOidcCreateAccount('google','https://accounts.google.com','blocked-registration',
   'blocked@example.test','Blocked','Registration',['company'=>'','job'=>'','linkedin'=>'']);
  throw new RuntimeException('An account was created while new registrations were disabled.');
 }catch(DomainException){}
 checkOidc(one("SELECT 1 FROM portal_accounts WHERE identity_email='blocked@example.test'")===null,
  'The registration switch must be rechecked inside the account-creation transaction.');
 query('UPDATE portal_oidc_settings SET allow_registration=true WHERE singleton');

 $registrationReference=bin2hex(random_bytes(24));
 $_SESSION['participant_oidc_registrations'][$registrationReference]=[
  'provider'=>'microsoft','issuer'=>'https://login.microsoftonline.com/9188040d-6c67-4c5b-b112-36a304b66dad/v2.0',
  'subject'=>'layout-fixture','provider_email'=>'layout@example.test','first_name'=>'','last_name'=>'',
  'context'=>['event_id'=>0,'route'=>'participant-enrol','invite'=>null,'room'=>null],
  'expires_at'=>time()+600,
 ];
 $GLOBALS['area']='public';
 $GLOBALS['route']='participant-oidc-register';
 ob_start();
 participantOidcRegistration($registrationReference,false);
 $registrationHtml=ob_get_clean();
 checkOidc(str_contains($registrationHtml,'<main id=content class="wrap account-entry">')&&
  str_contains($registrationHtml,'name="company"')&&str_contains($registrationHtml,'name="job"'),
  'Social profile completion must use the existing account-entry layout that aligns multiline field labels and stacks fields on mobile.');
 $registrationDocument=new DOMDocument();
 $registrationDocument->loadHTML('<?xml encoding="UTF-8">'.$registrationHtml,LIBXML_NOERROR|LIBXML_NOWARNING);
 $registrationXpath=new DOMXPath($registrationDocument);
 checkOidc($registrationXpath->query('//form//button[contains(@class,"participant-form-submit") and text()="Crea il mio profilo"]')->length===1&&
  $registrationXpath->query('//p[contains(@class,"participant-form-alternative")]/a[contains(@href,"/accedi")]')->length===1,
  'Social registration must center its submit action and retain the styled email login alternative.');
 $_SESSION=[];

  $mergeTarget=one("INSERT INTO portal_accounts(email,first_name,last_name,announcements,email_unverified)
   VALUES('existing@example.test','Existing','Participant',false,true) RETURNING *");
  $mergeCandidate=[
   'provider'=>'linkedin','issuer'=>'https://www.linkedin.com/oauth',
   'subject'=>'existing-merge-subject','email'=>'existing@example.test',
  ];
  checkOidc(participantOidcMergeTargetAvailable($mergeCandidate),
   'An ordinary existing portal account can be offered for explicit linking.');
  query('UPDATE portal_oidc_settings SET allow_registration=false WHERE singleton');
  $merged=atomic(fn()=>participantOidcCompleteEmailMerge('existing@example.test',$mergeCandidate));
  checkOidc(is_array($merged)&&one("SELECT 1 FROM portal_external_identities
   WHERE portal_account_id=? AND provider='linkedin' AND subject='existing-merge-subject'",[$mergeTarget['id']])!==null&&
   !flag($merged['email_unverified'])&&$merged['verified_at']!==null&&
   !participantOidcMergeTargetAvailable($mergeCandidate),
   'After classic email verification, an existing unverified account can link its provider even with registrations disabled.');

   $proposalTarget=one("INSERT INTO portal_accounts(email,first_name,last_name,announcements,email_unverified)
    VALUES('proposal@example.test','Proposal','Participant',false,true) RETURNING *");
   $proposalReference=bin2hex(random_bytes(24));
   $proposalContext=['event_id'=>714,'route'=>'participant-enrol','invite'=>'invite-for-test','room'=>null];
   $proposalSession=$_SESSION;
   $proposalSession['participant_oidc_merge_proposals'][$proposalReference]=[
    'provider'=>'google','issuer'=>'https://accounts.google.com','subject'=>'proposal-subject',
    'email'=>'proposal@example.test','expires_at'=>time()+600,'context'=>$proposalContext,
   ];
   $_SESSION=$proposalSession;
   $GLOBALS['area']='setup';
   $GLOBALS['route']='participant-oidc-merge';
   $GLOBALS['cfg']['site']='Eventizer test';
   $_SERVER['SCRIPT_NAME']='/meetups/index.php';
   ob_start();
   participantOidcMergeProposal($proposalReference,false);
   $proposalHtml=ob_get_clean();
   checkOidc(str_contains($proposalHtml,'Hai già un account Eventizer?')&&
    str_contains($proposalHtml,'name=reference value="'.$proposalReference.'"')&&
    preg_match('/<form method=post action="([^"]+)"/',$proposalHtml,$formMatch)===1,
    'The merge proposal request must render its confirmation form without a never-returning error.');
   $formAction=html_entity_decode($formMatch[1],ENT_QUOTES|ENT_HTML5,'UTF-8');
   parse_str((string)parse_url($formAction,PHP_URL_QUERY),$formQuery);
   checkOidc(($formQuery['ref']??null)===$proposalReference,
    'The rendered merge form action must preserve its reference in the query string.');
   $runMergePost=static function(string $action)use($temporary,$proposalReference,$formQuery): array {
    $input=$temporary.'/merge-'.$action.'.json';
    $output=$temporary.'/merge-'.$action.'-session.json';
    $payload=['session'=>$_SESSION,'query_ref'=>$formQuery['ref'],'form_ref'=>$proposalReference,
     'action'=>$action];
    checkOidc(file_put_contents($input,json_encode($payload,JSON_THROW_ON_ERROR),LOCK_EX)!==false,
     'Cannot save the synthetic merge POST request.');
    $process=proc_open([PHP_BINARY,__FILE__,'--merge-post',$input,$output],
     [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    checkOidc(is_resource($process),'Cannot start the isolated merge POST request.');
    $stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);
    $stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
    $status=proc_close($process);
    $session=is_file($output)?json_decode((string)file_get_contents($output),true,16,JSON_THROW_ON_ERROR):null;
    @unlink($input);
    @unlink($output);
    checkOidc($status===0&&$stdout===''&&$stderr===''&&is_array($session),
     'The isolated merge POST must complete without errors.');
    return $session;
   };
   $confirmedSession=$runMergePost('confirm');
   $pendingMerge=$confirmedSession['participant_oidc_merge_login']??null;
   checkOidc(is_array($pendingMerge)&&$pendingMerge['provider']==='google'&&
    $pendingMerge['email']==='proposal@example.test'&&$pendingMerge['context']===$proposalContext&&
    $pendingMerge['reference']!==$proposalReference&&
    ($confirmedSession['participant_prefill']['participant-login']??null)==='proposal@example.test'&&
    ($confirmedSession['participant_return_event']??null)===$proposalContext['event_id']&&
    ($confirmedSession['participant_return_invite']??null)===$proposalContext['invite'],
    'Confirming the merge must continue to classic email verification and preserve event and invite context.');
   $declinedSession=$runMergePost('cancel');
   checkOidc(!isset($declinedSession['participant_oidc_merge_proposals'][$proposalReference])&&
    !isset($declinedSession['participant_oidc_merge_login'])&&
    ($declinedSession['participant_return_event']??null)===$proposalContext['event_id']&&
    ($declinedSession['participant_return_invite']??null)===$proposalContext['invite']&&
    ($declinedSession['notice']??null)==='Nessun collegamento effettuato. Puoi continuare con il tuo accesso email.',
    'Declining the merge must return to classic login without linking and preserve event and invite context.');

  $notMerged=atomic(fn()=>participantOidcCompleteEmailMerge('other@example.test',[
   'provider'=>'linkedin','issuer'=>'https://www.linkedin.com/oauth',
   'subject'=>'mismatched-email-subject','email'=>'existing@example.test',
  ]));
  checkOidc($notMerged===null&&one("SELECT 1 FROM portal_external_identities WHERE subject='mismatched-email-subject'")===null,
   'The merge transaction must reject a mismatch between the verified email and the pending OIDC email.');
  query('UPDATE portal_oidc_settings SET allow_registration=true WHERE singleton');
  $pendingLink=participantOidcPendingLinkRecord('google','https://accounts.google.com','pending-subject',
   $mergeTarget,participantOidcReturnContext(),true);
  checkOidc($pendingLink['return_to_login']===true,
   'A link initiated during social login must retain its classic-login return destination.');
  $emailOutbox=[];
  foreach(['registration','cancellation','reminder','waitlist','welcome','security'] as $kind)
   $emailOutbox[$kind]=enqueuePortalMail('graph',$kind,'existing@example.test',$kind,$kind,time()+3600);
  invalidatePortalMailForAddressChange('existing@example.test');
  $outboxStates=[];
  foreach($emailOutbox as $kind=>$id)$outboxStates[$kind]=one('SELECT state FROM mail_outbox WHERE id=?',[$id])['state'];
  checkOidc($outboxStates===['registration'=>'expired','cancellation'=>'expired','reminder'=>'expired',
   'waitlist'=>'expired','welcome'=>'expired','security'=>'queued'],
   'Changing the primary address must expire ordinary welcome mail but retain security notices for the old address.');

 $newProfile=participantOidcCreateAccount('google','https://accounts.google.com','new-subject',
  ' NEW-PARTICIPANT@example.test ','Maria Luisa','De Rossi',
  ['company'=>'Example','job'=>'Participant','linkedin'=>'']);
 checkOidc($newProfile['identity_email']==='new-participant@example.test'&&
  $newProfile['first_name']==='Maria Luisa'&&$newProfile['last_name']==='De Rossi'&&
  !flag($newProfile['email_unverified'])&&
  (int)one("SELECT count(*) AS n FROM portal_account_welcomes WHERE portal_account_id=?",[$newProfile['id']])['n']===1&&
  one("SELECT 1 FROM mail_outbox WHERE kind='welcome' AND recipient='new-participant@example.test'")!==null,
  'A new social profile must keep distinct names, the primary address and exactly one queued welcome.');
 $before=one('SELECT email,announcements,preference_at FROM portal_accounts WHERE id=?',[$newProfile['id']]);
 checkOidc(participantOidcEmailConflict('new-participant@example.test'),
  'The created profile must block a later registration attempt with the same normalized email.');
 try{
  participantOidcCreateAccount('google','https://accounts.google.com','different-subject',
   'new-participant@example.test','Other','Person',['company'=>'','job'=>'','linkedin'=>'']);
  throw new RuntimeException('An OIDC account with a duplicate normalized email was created.');
 }catch(DomainException){}
 checkOidc((int)one('SELECT count(*) AS n FROM portal_accounts WHERE identity_email=?',
  ['new-participant@example.test'])['n']===1,
  'A collision must not create a duplicate or orphaned portal profile.');
 $signedIn=participantOidcSignIn('google','https://accounts.google.com','new-subject');
 checkOidc((int)($signedIn['id']??0)===(int)$newProfile['id']&&
  one('SELECT email,announcements,preference_at FROM portal_accounts WHERE id=?',[$newProfile['id']])===$before&&
  (int)one('SELECT count(*) AS n FROM portal_external_identity_audit WHERE portal_account_id=? AND action=?',
   [$newProfile['id'],'login'])['n']===1,
  'A linked login must preserve the main email and preferences while recording only the login audit.');
 $_SESSION=[];
 setParticipantSession($signedIn,null,'oidc-google');
 checkOidc(($_SESSION['participant']['oidc_identity_id']??null)===(int)$signedIn['external_identity_id']&&
  activeParticipant()===$newProfile['identity_email'],
  'An OIDC login must bind its participant session to the exact linked identity.');
 query('INSERT INTO users(name,email,active) VALUES(?,?,true)',
  ['Promoted participant',$newProfile['identity_email']]);
 $returning=participantOidcSignIn('google','https://accounts.google.com','new-subject');
 checkOidc((int)$returning['id']===(int)$newProfile['id']&&activeParticipant()===$newProfile['identity_email']&&
  $_SESSION['participant']['operator']===null&&!isset($_SESSION['uid']),
  'An existing social identity keeps participant access without inheriting operator privileges.');
 $otherProfile=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('NEW-PARTICIPANT@example.test','Other','Person',false) RETURNING id");
 $event=one("INSERT INTO events(title,slug,venue,description,start_at,end_at)
  VALUES('Collision','oidc-collision','Venue','',now()+interval '1 day',now()+interval '2 days') RETURNING id");
 foreach([[$newProfile['id'],'Own'],[$otherProfile['id'],'Other'],[null,'Legacy']] as [$ownerId,$name])
  query('INSERT INTO people(event_id,first_name,last_name,email,badge,registered,portal_account_id)
   VALUES(?,?,?,?,?,true,?)',[$event['id'],$name,'Person',$newProfile['identity_email'],bin2hex(random_bytes(16)),$ownerId]);
 [$ownerSql,$ownerArgs]=participantBookingOwner($newProfile['identity_email']);
 $visible=rows('SELECT p.first_name FROM people p WHERE p.event_id=? AND '.$ownerSql,
  [$event['id'],...$ownerArgs]);
 checkOidc($visible===[['first_name'=>'Own']]&&
  (int)participantEventAccount($newProfile['identity_email'],false)['id']===(int)$newProfile['id'],
  'An OIDC session must not expose another profile or an unverified legacy booking sharing the email.');
 query('UPDATE users SET active=false WHERE identity_email=?',[$newProfile['identity_email']]);
 checkOidc(activeParticipant()===$newProfile['identity_email'],'A separate operator does not own the participant session.');
 query('UPDATE portal_accounts SET email_unverified=true WHERE id=?',[$newProfile['id']]);
 checkOidc(activeParticipant()===null&&participantOidcSignIn('google','https://accounts.google.com','new-subject')===null,
  'An unverified participant must lose social access.');
 query('UPDATE portal_accounts SET email_unverified=false WHERE id=?',[$newProfile['id']]);
 $_SESSION=[];

 $classic=one("INSERT INTO portal_accounts(email,first_name,last_name,announcements,email_unverified)
  VALUES('classic@example.test','Classic','Participant',false,false) RETURNING *");
 query("INSERT INTO users(name,email,active) VALUES('Operator','operator@example.test',false)");
 $operator=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('operator@example.test','Operator','Account',false) RETURNING *");
 checkOidc(participantOidcAccountEligible($classic)&&!participantOidcAccountEligible($operator),
  'Ordinary participants may link identities, while operational accounts remain excluded even if disabled.');
 atomic(fn()=>participantOidcAttachIdentity($classic,'microsoft',
  'https://login.microsoftonline.com/tenant/v2.0','classic-subject'));
 checkOidc((int)one('SELECT count(*) AS n FROM portal_external_identities WHERE portal_account_id=?',
  [$classic['id']])['n']===1&&
  one("SELECT 1 FROM mail_outbox WHERE kind='security' AND recipient='classic@example.test'")!==null,
  'Linking an identity must preserve the existing profile and queue a primary-email security notice.');
 try{
  atomic(fn()=>participantOidcAttachIdentity($classic,'google','https://accounts.google.com','classic-google'));
  throw new RuntimeException('A second provider was attached to the same account.');
 }catch(DomainException){}
 checkOidc(!participantOidcMergeTargetAvailable([
  'provider'=>'google','issuer'=>'https://accounts.google.com','subject'=>'classic-google','email'=>'classic@example.test',
 ])&&atomic(fn()=>participantOidcCompleteEmailMerge('classic@example.test',[
  'provider'=>'google','issuer'=>'https://accounts.google.com','subject'=>'classic-google','email'=>'classic@example.test',
 ]))===null&&
  (int)one('SELECT count(*) AS n FROM portal_external_identities WHERE portal_account_id=?',[$classic['id']])['n']===1,
  'Existing providers must block both direct attachment and verified-email merge of another provider.');
 $raceAccount=one("INSERT INTO portal_accounts(email,first_name,last_name,email_unverified)
  VALUES('race@example.test','Race','Participant',false) RETURNING id");
 $db->beginTransaction();
 query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',['race@example.test']);
 $workers=[];
 foreach([['google','https://accounts.google.com','race-google'],
  ['microsoft','https://login.microsoftonline.com/tenant/v2.0','race-microsoft']] as $identity){
  $worker=proc_open([PHP_BINARY,__FILE__,'--concurrent-attach',...$identity],
   [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
  checkOidc(is_resource($worker)&&trim((string)fgets($pipes[1]))==='ready','Cannot start concurrent attachment.');
  $workers[]=[$worker,$pipes];
 }
 $db->commit();
 $results=[];
 foreach($workers as [$worker,$pipes]){
  $results[]=trim((string)stream_get_contents($pipes[1]));fclose($pipes[1]);
  $workerError=stream_get_contents($pipes[2]);fclose($pipes[2]);
  checkOidc(proc_close($worker)===0&&$workerError==='','Concurrent attachment failed: '.$workerError);
 }
 sort($results);
 checkOidc($results===['attached','blocked']&&
  (int)one('SELECT count(*) AS n FROM portal_external_identities WHERE portal_account_id=?',[$raceAccount['id']])['n']===1,
  'Concurrent attachments to one account must admit only one provider.');
 query("INSERT INTO portal_external_identities(portal_account_id,provider,issuer,subject)
  VALUES(?,'google','https://accounts.google.com','legacy-google')",[$classic['id']]);
 $classicMicrosoft=participantOidcSignIn('microsoft','https://login.microsoftonline.com/tenant/v2.0',
  'classic-subject');
 $_SESSION=[];
 setParticipantSession($classicMicrosoft,null,'oidc-microsoft');
 checkOidc(activeParticipant()===$classic['identity_email'],'A linked OIDC session should work before unlinking.');
 checkOidc(participantOidcSignIn('google','https://accounts.google.com','legacy-google')!==null&&
  participantOidcSignIn('microsoft','https://login.microsoftonline.com/tenant/v2.0','classic-subject')!==null&&
  (int)one('SELECT count(*) AS n FROM portal_external_identities WHERE portal_account_id=?',[$classic['id']])['n']===2&&
  activeParticipant()===$classic['identity_email'],
  'Pre-existing multiple associations must remain intact and both must continue to work.');

 query('UPDATE portal_oidc_settings SET enabled=false WHERE singleton');
 checkOidc(!participantOidcFeatureEnabled('google')&&participantOidcSignIn('google',
  'https://accounts.google.com','new-subject')===null,
  'Disabling OIDC must immediately block the linked login.');
 putenv('EVENTIZER_OIDC_DISABLE=1');
 checkOidc(!participantOidcFeatureEnabled('google')&&!participantOidcRegistrationEnabled(),
  'The emergency server-side switch must override every database setting.');
 echo "OIDC schema, synthetic signatures, PKCE, key rotation, identity policy and mail queue checks passed.\n";
}finally{
 unset($GLOBALS['db']);
 @unlink($configPath);
 @rmdir($webRoot);
 @rmdir($temporary);
 putenv('EVENTIZER_OIDC_CONFIG_FILE');
 putenv('EVENTIZER_OIDC_DISABLE');
}
