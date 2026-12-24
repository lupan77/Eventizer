<?php
declare(strict_types=1);
defined('AMV') || exit;

const PARTICIPANT_OIDC_PROVIDER_DETAILS = [
 'microsoft'=>[
  'label'=>'Microsoft',
  'provider_url'=>'https://login.microsoftonline.com/common/v2.0',
  'issuer'=>'https://login.microsoftonline.com/{tenantid}/v2.0',
  'hosts'=>['login.microsoftonline.com'],
  'userinfo'=>'https://graph.microsoft.com/oidc/userinfo',
 ],
 'google'=>[
  'label'=>'Google',
  'provider_url'=>'https://accounts.google.com',
  'issuer'=>'https://accounts.google.com',
  'hosts'=>['accounts.google.com','oauth2.googleapis.com','www.googleapis.com'],
  'userinfo'=>'https://openidconnect.googleapis.com/v1/userinfo',
 ],
 'linkedin'=>[
  'label'=>'LinkedIn',
  'provider_url'=>'https://www.linkedin.com/oauth',
  'issuer'=>'https://www.linkedin.com/oauth',
  'hosts'=>['www.linkedin.com','api.linkedin.com'],
  'userinfo'=>'https://api.linkedin.com/v2/userinfo',
 ],
];

$oidcAutoload=__DIR__.'/third-party/oidc/vendor/autoload.php';
if(is_file($oidcAutoload))require_once $oidcAutoload;

if(class_exists(\Jumbojett\OpenIDConnectClient::class)){
 class EventizerOidcClient extends \Jumbojett\OpenIDConnectClient {
  private ?string $authorizationUrl=null;
  private ?Closure $testTransport=null;
  private string $provider;
  private ?string $jwksUrl=null;
  private bool $refreshJwks=false;
  private bool $pkceS256Enabled;
  private bool $userinfoRequest=false;
  private string $diagnosticPhase='initialization';
  private string $diagnosticEndpoint='none';
  private int $diagnosticStatus=0;
  private int $diagnosticCurlError=0;
  private string $diagnosticOauthError='none';
  private array $diagnosticProviderCodes=[];

  public function __construct(string $provider,string $clientId,string $clientSecret,?callable $testTransport=null,
   bool $pkceS256Enabled=true) {
   $details=PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]??throw new DomainException('Provider non disponibile.');
   parent::__construct($details['provider_url'],$clientId,$clientSecret,$details['issuer']);
   $this->provider=$provider;
   $this->testTransport=$testTransport===null?null:Closure::fromCallable($testTransport);
   $this->pkceS256Enabled=$pkceS256Enabled;
  }

  public function captureAuthorizationRequest(): array {
   $previousRequest=$_REQUEST;
   $previousSession=[];
   foreach(['openid_connect_state','openid_connect_nonce','openid_connect_code_verifier'] as $key){
    $previousSession[$key]=[array_key_exists($key,$_SESSION),$_SESSION[$key]??null];
   }
   $_REQUEST=[];
   $this->authorizationUrl=null;
   $generatedState=$generatedNonce=$codeVerifier=null;
   try{
    $this->authenticate();
    $generatedState=$_SESSION['openid_connect_state']??null;
    $generatedNonce=$_SESSION['openid_connect_nonce']??null;
    $codeVerifier=$_SESSION['openid_connect_code_verifier']??null;
   }
   finally{
    $_REQUEST=$previousRequest;
    foreach($previousSession as $key=>[$present,$value]){
     if($present)$_SESSION[$key]=$value;
     else unset($_SESSION[$key]);
    }
   }
   $query=parse_url($this->authorizationUrl??'',PHP_URL_QUERY);
   parse_str(is_string($query)?$query:'',$params);
   if(!is_string($params['state']??null)||!is_string($params['nonce']??null)||
    !is_string($generatedState)||!hash_equals($generatedState,$params['state'])||
    !is_string($generatedNonce)||!hash_equals($generatedNonce,$params['nonce'])||
    !is_string($params['code_challenge']??null)||($params['code_challenge_method']??null)!=='S256'||
    !is_string($codeVerifier)){
    throw new DomainException('Il provider non conferma PKCE S256.');
   }
   $host=parse_url($this->authorizationUrl,PHP_URL_HOST);
   if(!is_string($host)||!in_array(strtolower($host),PARTICIPANT_OIDC_PROVIDER_DETAILS[$this->provider]['hosts'],true))
    throw new DomainException('Endpoint di autorizzazione non attendibile.');
   return ['url'=>$this->authorizationUrl,'state'=>$params['state'],'nonce'=>$params['nonce'],
    'code_verifier'=>$codeVerifier];
  }

  public function exchangeAuthorizationCode(array $attempt,string $code,string $state): object {
   $this->diagnosticPhase='state';
   if(!is_string($attempt['state_hash']??null)||!hash_equals($attempt['state_hash'],hash('sha256',$state))||
    !is_string($attempt['nonce']??null)||!is_string($attempt['code_verifier']??null))
    throw new DomainException('Tentativo OIDC non valido.');
   $previousRequest=$_REQUEST;
   $previousSession=[];
   foreach(['openid_connect_state','openid_connect_nonce','openid_connect_code_verifier'] as $key){
    $previousSession[$key]=[array_key_exists($key,$_SESSION),$_SESSION[$key]??null];
   }
   $_SESSION['openid_connect_state']=$state;
   $_SESSION['openid_connect_nonce']=$attempt['nonce'];
   $_SESSION['openid_connect_code_verifier']=$attempt['code_verifier'];
   $_REQUEST=['code'=>$code,'state'=>$state];
   try{
    if(!$this->authenticate())throw new DomainException('Risposta OIDC non valida.');
    $this->diagnosticPhase='strict_claims';
    $claims=$this->strictVerifiedClaims($attempt['nonce']);
    return $claims;
   }finally{
    $_REQUEST=$previousRequest;
    foreach($previousSession as $key=>[$present,$value]){
     if($present)$_SESSION[$key]=$value;
     else unset($_SESSION[$key]);
    }
   }
  }

  public function registrationNameClaims(object $claims): array {
   $first=participantOidcNameClaim($claims->given_name??null);
   $last=participantOidcNameClaim($claims->family_name??null);
   if($first!==''&&$last!=='')return ['first_name'=>$first,'last_name'=>$last];
   if(!is_string($claims->sub??null)||$claims->sub===''||
    $this->getProviderConfigValue('userinfo_endpoint')!==PARTICIPANT_OIDC_PROVIDER_DETAILS[$this->provider]['userinfo'])
    throw new DomainException('Endpoint UserInfo non attendibile.');
   $this->userinfoRequest=true;
   try{$info=$this->requestUserInfo();}
   finally{$this->userinfoRequest=false;}
   if(!is_object($info)||!is_string($info->sub??null)||!hash_equals($claims->sub,$info->sub))
    throw new DomainException('Risposta UserInfo non valida.');
   return ['first_name'=>$first!==''?$first:participantOidcNameClaim($info->given_name??null),
    'last_name'=>$last!==''?$last:participantOidcNameClaim($info->family_name??null)];
  }

  public function redirect(string $url) {
   $this->authorizationUrl=$url;
  }

  public function safeDiagnostic(): string {
   return 'phase='.$this->diagnosticPhase.' endpoint='.$this->diagnosticEndpoint.
    ' http='.$this->diagnosticStatus.' curl='.$this->diagnosticCurlError.
    ' oauth='.$this->diagnosticOauthError.' provider_codes='.implode(':',$this->diagnosticProviderCodes);
  }

  protected function requestTokens(string $code,array $headers=[]) {
   $this->diagnosticPhase='token_exchange';
   $response=parent::requestTokens($code,$headers);
   $this->diagnosticPhase='token_response';
   return $response;
  }

  protected function verifyJWTClaims($claims,?string $accessToken=null): bool {
   $this->diagnosticPhase='claims';
   return parent::verifyJWTClaims($claims,$accessToken);
  }

  protected function getProviderConfigValue(string $param,$default=null) {
   if($param==='code_challenge_methods_supported'){
    $advertised=parent::getProviderConfigValue($param,[]);
    if(is_array($advertised)&&in_array('S256',$advertised,true))return $advertised;
    return $this->pkceS256Enabled?['S256']:$advertised;
   }
   return parent::getProviderConfigValue($param,$default);
  }

  public function verifySignatures(string $jwt): void {
   $this->diagnosticPhase='signature';
   $parts=explode('.',$jwt);
   $header=isset($parts[0])?json_decode(base64_decode(strtr($parts[0],'-_','+/'),true)?:''):null;
   $kid=is_object($header)&&is_string($header->kid??null)?$header->kid:null;
   if($kid!==null){
    $cached=one('SELECT document FROM portal_oidc_jwks_cache
     WHERE provider=? AND expires_at>clock_timestamp()',[$this->provider]);
    $document=$cached?json_decode($cached['document']??'',true):null;
    $keyIds=is_array($document['keys']??null)?
     array_column(array_filter($document['keys'],'is_array'),'kid'):[];
    if($cached&&!in_array($kid,$keyIds,true))$this->refreshJwks=true;
   }
   try{parent::verifySignatures($jwt);}
   finally{$this->refreshJwks=false;}
  }

  protected function commitSession() {
  }

  protected function fetchURL(string $url,?string $postBody=null,array $headers=[]): string {
   $this->diagnosticEndpoint=$postBody!==null?'token':
    (str_ends_with((string)parse_url($url,PHP_URL_PATH),'/.well-known/openid-configuration')?'discovery':'jwks');
   $this->diagnosticStatus=0;
   $this->diagnosticCurlError=0;
   if(!$this->approvedEndpoint($url))throw new \Jumbojett\OpenIDConnectClientException('OIDC endpoint rejected.');
   if($postBody===null&&$this->jwksUrl!==null&&hash_equals($this->jwksUrl,$url)&&!$this->refreshJwks){
    $cached=one('SELECT document FROM portal_oidc_jwks_cache
     WHERE provider=? AND endpoint=? AND expires_at>clock_timestamp()',[$this->provider,$url]);
    if($cached)return $cached['document'];
   }
   if($this->testTransport!==null){
    $response=($this->testTransport)($url,$postBody,$headers);
    if(!is_array($response)||!is_string($response['body']??null))
     throw new \Jumbojett\OpenIDConnectClientException('OIDC fixture transport failed.');
    $this->responseCode=(int)($response['status']??200);
    $this->responseContentType='application/json';
    $this->recordDiagnosticResponse($response['body']);
    if($this->responseCode<200||$this->responseCode>=300)
     throw new \Jumbojett\OpenIDConnectClientException('OIDC provider request failed.');
    $body=$response['body'];
    return $this->cacheOidcResponse($url,$postBody,$body);
   }
   $handle=curl_init($url);
   if($handle===false)throw new \Jumbojett\OpenIDConnectClientException('OIDC transport unavailable.');
   $body='';
   $options=[
    CURLOPT_RETURNTRANSFER=>false,
    CURLOPT_FOLLOWLOCATION=>false,
    CURLOPT_CONNECTTIMEOUT=>4,
    CURLOPT_TIMEOUT=>8,
    CURLOPT_SSL_VERIFYPEER=>true,
    CURLOPT_SSL_VERIFYHOST=>2,
    CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
    CURLOPT_HTTPHEADER=>array_merge(['Accept: application/json'],$headers),
    CURLOPT_USERAGENT=>'Eventizer OIDC',
    CURLOPT_WRITEFUNCTION=>static function($curl,string $chunk)use(&$body): int {
     if(strlen($body)+strlen($chunk)>1048576)return 0;
     $body.=$chunk;
     return strlen($chunk);
    },
   ];
   if($postBody!==null){
    $options[CURLOPT_POST]=true;
    $options[CURLOPT_POSTFIELDS]=$postBody;
    $options[CURLOPT_HTTPHEADER]=array_merge($options[CURLOPT_HTTPHEADER],['Content-Type: application/x-www-form-urlencoded']);
   }
   curl_setopt_array($handle,$options);
   $result=curl_exec($handle);
   $this->responseCode=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
   $this->responseContentType=(string)curl_getinfo($handle,CURLINFO_CONTENT_TYPE);
   $curlError=curl_errno($handle);
   $this->diagnosticCurlError=$curlError;
   curl_close($handle);
   $this->recordDiagnosticResponse($body);
   if($result===false||$curlError!==0||$this->responseCode<200||$this->responseCode>=300)
    throw new \Jumbojett\OpenIDConnectClientException('OIDC provider request failed.');
   return $this->cacheOidcResponse($url,$postBody,$body);
  }

  private function recordDiagnosticResponse(string $body): void {
   $this->diagnosticStatus=$this->responseCode;
   if($this->diagnosticEndpoint!=='token')return;
   $response=json_decode($body,true);
   $error=is_array($response)?($response['error']??null):null;
   $this->diagnosticOauthError=in_array($error,[
    'invalid_request','invalid_client','invalid_grant','unauthorized_client','unsupported_grant_type',
    'invalid_scope','access_denied','server_error','temporarily_unavailable',
   ],true)?$error:($error===null?'none':'other');
   $codes=is_array($response)?($response['error_codes']??[]):[];
   $this->diagnosticProviderCodes=is_array($codes)?array_slice(array_values(array_filter($codes,
    static fn(mixed $code): bool=>is_int($code)&&$code>0&&$code<=99999999)),0,5):[];
  }

  private function cacheOidcResponse(string $url,?string $postBody,string $body): string {
   $path=parse_url($url,PHP_URL_PATH);
   if($postBody===null&&is_string($path)&&str_ends_with($path,'/.well-known/openid-configuration')){
    $metadata=json_decode($body);
    if(is_object($metadata)&&is_string($metadata->jwks_uri??null)&&$this->approvedEndpoint($metadata->jwks_uri))
     $this->jwksUrl=$metadata->jwks_uri;
   }elseif($postBody===null&&$this->jwksUrl!==null&&hash_equals($this->jwksUrl,$url)){
    $document=json_decode($body,true);
    if(!is_array($document)||!is_array($document['keys']??null))
     throw new \Jumbojett\OpenIDConnectClientException('OIDC key set rejected.');
    atomic(function()use($url,$body){
     query("INSERT INTO portal_oidc_jwks_cache(provider,endpoint,document,expires_at,updated_at)
      VALUES(?,?,CAST(? AS jsonb),clock_timestamp()+interval '10 minutes',clock_timestamp())
      ON CONFLICT(provider) DO UPDATE SET endpoint=excluded.endpoint,document=excluded.document,
       expires_at=excluded.expires_at,updated_at=excluded.updated_at",
      [$this->provider,$url,$body]);
    });
   }
   return $body;
  }

  private function approvedEndpoint(string $url): bool {
   if($this->userinfoRequest)return $url===PARTICIPANT_OIDC_PROVIDER_DETAILS[$this->provider]['userinfo'];
   $parts=parse_url($url);
   $hosts=PARTICIPANT_OIDC_PROVIDER_DETAILS[$this->provider]['hosts'];
   return is_array($parts)&&($parts['scheme']??null)==='https'&&
    in_array(strtolower((string)($parts['host']??'')),$hosts,true)&&
    (!isset($parts['port'])||$parts['port']===443)&&
    !isset($parts['user'])&&!isset($parts['pass'])&&!isset($parts['fragment']);
  }

  private function strictVerifiedClaims(string $expectedNonce): object {
   $claims=$this->getVerifiedClaims();
   $header=$this->getIdTokenHeader();
   $now=time();
   $clientId=$this->getClientID();
   if(!is_object($claims)||!is_object($header)||($header->alg??null)!=='RS256'||
    !is_string($header->kid??null)||$header->kid===''||
    !is_string($claims->iss??null)||!is_string($claims->sub??null)||$claims->sub===''||
    !is_string($claims->nonce??null)||!hash_equals($expectedNonce,$claims->nonce)||
    !isset($claims->exp,$claims->iat)||!is_int($claims->exp)||!is_int($claims->iat)||
    $claims->exp<$now-60||$claims->iat>$now+60||$claims->iat<$now-600||
    (isset($claims->nbf)&&(!is_int($claims->nbf)||$claims->nbf>$now+60))) {
    throw new DomainException('Token OIDC non valido.');
   }
   $audiences=is_array($claims->aud??null)?$claims->aud:[$claims->aud??null];
   if(!in_array($clientId,$audiences,true)||
    (count($audiences)>1&&($claims->azp??null)!==$clientId)||
    (isset($claims->azp)&&$claims->azp!==$clientId)){
    throw new DomainException('Destinatario OIDC non valido.');
   }
   if($this->provider==='microsoft'){
    $tenant=$claims->tid??null;
    if(!is_string($tenant)||!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/',$tenant)||
     $claims->iss!=='https://login.microsoftonline.com/'.$tenant.'/v2.0'){
     throw new DomainException('Issuer Microsoft non valido.');
    }
   }elseif($claims->iss!==PARTICIPANT_OIDC_PROVIDER_DETAILS[$this->provider]['issuer']){
    throw new DomainException('Issuer OIDC non valido.');
   }
   return $claims;
  }
 }
}

function participantOidcClientAvailable(): bool {
 return class_exists(EventizerOidcClient::class)&&extension_loaded('curl')&&extension_loaded('openssl');
}

function participantOidcClient(string $provider,array $config,?callable $testTransport=null): EventizerOidcClient {
 if(!participantOidcClientAvailable()||!isset(PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]))
  throw new DomainException('Client OIDC non disponibile.');
 $client=new EventizerOidcClient($provider,$config['client_id'],$config['client_secret'],$testTransport,
  (bool)($config['pkce_s256_enabled']??true));
 $client->setRedirectURL($config['callback']);
 $client->setAllowImplicitFlow(false);
 $client->setCodeChallengeMethod('S256');
 $client->setLeeway(60);
 $client->setTimeout(8);
 $client->addScope(['profile','email']);
 $client->setIssuerValidator(static function(string $issuer)use($provider): bool {
  if($provider==='microsoft')
   return preg_match('~\Ahttps://login\.microsoftonline\.com/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/v2\.0\z~',$issuer)===1;
  return $issuer===PARTICIPANT_OIDC_PROVIDER_DETAILS[$provider]['issuer'];
 });
 return $client;
}
