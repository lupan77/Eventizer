<?php
declare(strict_types=1);
defined('AMV') || exit;

const PARTICIPANT_OIDC_PROVIDER_NAMES = ['microsoft','google','linkedin'];

function participantOidcProtectedConfig(): ?array {
 static $loaded=false,$config=null;
 if($loaded)return $config;
 $loaded=true;
 $path=getenv('EVENTIZER_OIDC_CONFIG_FILE');
 if(!is_string($path)||$path===''||!str_starts_with($path,'/'))return null;
 $realPath=realpath($path);
 $repositoryRoot=realpath(__DIR__.'/..');
 $documentRoot=realpath($_SERVER['DOCUMENT_ROOT']??'');
 if(!$realPath||!is_file($realPath)||!is_readable($realPath)||!$repositoryRoot||
  str_starts_with($realPath,rtrim($repositoryRoot,'/').'/')||
  ($documentRoot&&str_starts_with($realPath,rtrim($documentRoot,'/').'/'))||
  ((fileperms($realPath)&0007)!==0))return null;
 try{$candidate=require $realPath;}catch(Throwable){
  error_log('AMV OIDC protected configuration could not be loaded.');
  return null;
 }
 $config=is_array($candidate)?participantOidcNormalizeProtectedConfig($candidate):null;
 return $config;
}

function participantOidcNormalizeProtectedConfig(array $candidate): ?array {
 $base=$candidate['public_base_url']??null;
 $providers=$candidate['providers']??null;
 if(!is_string($base)||!participantOidcValidBaseUrl($base)||!is_array($providers))return null;
 $normalized=[];
 foreach(PARTICIPANT_OIDC_PROVIDER_NAMES as $provider){
  $values=$providers[$provider]??null;
  if(!is_array($values))continue;
  $clientId=$values['client_id']??null;
  $clientSecret=$values['client_secret']??null;
  if(!is_string($clientId)||$clientId===''||strlen($clientId)>4096||
   !is_string($clientSecret)||$clientSecret===''||strlen($clientSecret)>4096)continue;
  $pkce=$values['pkce_s256_enabled']??null;
  if($pkce!==null&&!is_bool($pkce))continue;
  $normalized[$provider]=['client_id'=>$clientId,'client_secret'=>$clientSecret];
  if($pkce!==null)$normalized[$provider]['pkce_s256_enabled']=$pkce;
 }
 return ['public_base_url'=>rtrim($base,'/'),'providers'=>$normalized];
}

function participantOidcValidBaseUrl(string $base): bool {
 $parts=parse_url($base);
 if(!is_array($parts)||($parts['scheme']??null)!=='https'||empty($parts['host'])||
  isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||
  (isset($parts['port'])&&$parts['port']!==443))return false;
 $path=$parts['path']??'';
 return $path===''||($path[0]==='/'&&!str_contains($path,'//')&&
  !preg_match('#(?:^|/)\.\.?(/|$)|[^a-zA-Z0-9._~/-]#',$path));
}

function participantOidcCallbackUrl(string $provider): string {
 if(!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true))throw new DomainException('Provider non disponibile.');
 $config=participantOidcProtectedConfig();
 if(!$config)throw new DomainException('Accesso social non configurato.');
 $route='participant-oidc-'.$provider.'-callback';
 return $config['public_base_url'].AMV_ROUTES[$route];
}

function participantOidcEmergencyDisabled(): bool {
 return getenv('EVENTIZER_OIDC_DISABLE')==='1';
}

function participantOidcProviderConfiguration(string $provider): ?array {
 if(!in_array($provider,PARTICIPANT_OIDC_PROVIDER_NAMES,true)||participantOidcEmergencyDisabled())return null;
 $config=participantOidcProtectedConfig();
 $providerConfig=$config['providers'][$provider]??null;
 if(!is_array($providerConfig)||empty($providerConfig['client_id'])||empty($providerConfig['client_secret'])||
  !is_string($providerConfig['client_id'])||!is_string($providerConfig['client_secret']))return null;
 return ['client_id'=>$providerConfig['client_id'],'client_secret'=>$providerConfig['client_secret'],
  'callback'=>participantOidcCallbackUrl($provider),
  'pkce_s256_enabled'=>$provider!=='linkedin'||($providerConfig['pkce_s256_enabled']??false)===true];
}
