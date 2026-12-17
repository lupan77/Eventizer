<?php
declare(strict_types=1);
defined('AMV') || exit;

const PARTICIPANT_MAIL=STORAGE.'/mail.php';
const GRAPH_CREDENTIAL=STORAGE.'/mail-certificate.php';

final class MailSendFailure extends RuntimeException {
 public function __construct(string $message,public readonly bool $retry=false,public readonly int $delay=0,
  public readonly bool $uncertain=false,public readonly bool $throttled=false){
  parent::__construct($message);
 }
}

function participantMailSettings(): array {
 return is_file(PARTICIPANT_MAIL)?require PARTICIPANT_MAIL:[];
}

function mailMode(array $settings): string {
 $mode=$settings['mode']??'off';
 return $mode==='graph'?'graph':'off';
}

function mailKey(string $purpose): string {
 global $cfg;
 return hash_hmac('sha256','amv-mail/'.$purpose,$cfg['secret'],true);
}

function sealMailData(string $data,string $purpose): string {
 if(!extension_loaded('openssl'))throw new DomainException('Abilita OpenSSL in PHP per le email del portale.');
 $nonce=random_bytes(12);
 $cipher=openssl_encrypt($data,'aes-256-gcm',mailKey($purpose),OPENSSL_RAW_DATA,$nonce,$tag,$purpose);
 if($cipher===false)throw new DomainException('Impossibile proteggere il contenuto email.');
 return base64_encode($nonce.$tag.$cipher);
}

function openMailData(string $sealed,string $purpose): string {
 $data=base64_decode($sealed,true);
 if($data===false||strlen($data)<28)throw new DomainException('Il contenuto email salvato è illeggibile.');
 $plain=openssl_decrypt(substr($data,28),'aes-256-gcm',mailKey($purpose),OPENSSL_RAW_DATA,
  substr($data,0,12),substr($data,12,16),$purpose);
 if($plain===false)throw new DomainException('Impossibile aprire il contenuto email salvato.');
 return $plain;
}

function mailCertificate(): ?array {
 return is_file(GRAPH_CREDENTIAL)?require GRAPH_CREDENTIAL:null;
}

function generateMailCertificate(): void {
 if(!extension_loaded('openssl'))throw new DomainException('Abilita OpenSSL in PHP prima di generare il certificato.');
 $options=['config'=>__DIR__.'/mail-openssl.cnf','private_key_type'=>OPENSSL_KEYTYPE_RSA,
  'private_key_bits'=>2048,'digest_alg'=>'sha256'];
 $key=openssl_pkey_new($options);
 $request=$key?openssl_csr_new(['commonName'=>PRODUCT_NAME.' Email'],$key,$options):false;
 $certificate=$request?openssl_csr_sign($request,null,$key,365,$options+['x509_extensions'=>'mail_certificate'],random_int(1,PHP_INT_MAX)):false;
 if(!$certificate||!openssl_x509_export($certificate,$pem)||!openssl_pkey_export($key,$private,null,$options))
  throw new DomainException('Impossibile generare il certificato applicativo.');
 $validity=openssl_x509_parse($certificate);
 $fingerprint=openssl_x509_fingerprint($certificate,'sha256');
 if(!$validity||!$fingerprint)throw new DomainException('Impossibile leggere il certificato generato.');
 setupWrite(['certificate'=>$pem,'key'=>sealMailData($private,'private-key'),
  'expires'=>$validity['validTo_time_t'],'fingerprint'=>$fingerprint],GRAPH_CREDENTIAL);
}

function mailBase64Url(string $value): string {
 return rtrim(strtr(base64_encode($value),'+/','-_'),'=');
}

function graphAssertion(array $settings,array $credential,string $tokenUrl): string {
 require_once __DIR__.'/third-party/graph/vendor/autoload.php';
 $fingerprint=openssl_x509_fingerprint($credential['certificate'],'sha256',true);
 if(!$fingerprint||$credential['expires']<=time())throw new MailSendFailure('Il certificato Entra è scaduto o illeggibile.');
 $private=phpseclib3\Crypt\RSA::loadPrivateKey(openMailData($credential['key'],'private-key'))
  ->withPadding(phpseclib3\Crypt\RSA::SIGNATURE_PSS)->withHash('sha256')->withMGFHash('sha256')->withSaltLength(32);
 $header=['alg'=>'PS256','typ'=>'JWT','x5t#S256'=>mailBase64Url($fingerprint)];
 $now=time();
 $jti=random_bytes(16);
 $jti[6]=chr((ord($jti[6])&15)|64);
 $jti[8]=chr((ord($jti[8])&63)|128);
 $hex=bin2hex($jti);
 $claims=['aud'=>$tokenUrl,'iss'=>$settings['client'],'sub'=>$settings['client'],'iat'=>$now,'nbf'=>$now-30,
  'exp'=>$now+300,'jti'=>sprintf('%s-%s-%s-%s-%s',substr($hex,0,8),substr($hex,8,4),substr($hex,12,4),substr($hex,16,4),substr($hex,20))];
 $data=mailBase64Url(json_encode($header,JSON_THROW_ON_ERROR)).'.'.mailBase64Url(json_encode($claims,JSON_THROW_ON_ERROR));
 return $data.'.'.mailBase64Url($private->sign($data));
}

function graphRequest(string $url,string $data,array $headers): array {
 if(!extension_loaded('curl'))throw new MailSendFailure('Abilita cURL in PHP per Microsoft Graph.');
 $handle=curl_init($url);
 $retry=0;
 $body='';
 curl_setopt_array($handle,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$data,CURLOPT_HTTPHEADER=>$headers,
  CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>9,
  CURLOPT_WRITEFUNCTION=>function($handle,string $part)use(&$body): int {
   if(strlen($body)+strlen($part)>128_000)return 0;
   $body.=$part;
   return strlen($part);
  },
  CURLOPT_HEADERFUNCTION=>function($handle,string $line)use(&$retry): int {
   if(stripos($line,'Retry-After:')===0){
    $value=trim(substr($line,12));
    $retry=ctype_digit($value)?(int)$value:max(0,(strtotime($value)?:time())-time());
   }
   return strlen($line);
  },
 ]);
 $ok=curl_exec($handle);
 $status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
 $errno=curl_errno($handle);
 curl_close($handle);
 if($ok===false)throw new MailSendFailure('Connessione HTTPS a Microsoft non riuscita (cURL '.$errno.').',true,
  uncertain:!in_array($errno,[CURLE_COULDNT_RESOLVE_PROXY,CURLE_COULDNT_RESOLVE_HOST,CURLE_COULDNT_CONNECT],true));
 return ['status'=>$status,'body'=>$body,'retry'=>$retry];
}

function graphFailure(string $service,array $answer): never {
 $status=$answer['status'];
 $detail=match($status){
  401=>' Verifica le credenziali applicative.',
  403=>' Verifica il ruolo Application Mail.Send e l’ambito della casella.',
  404=>' Verifica l’identificativo della casella.',
  429=>' Microsoft ha limitato temporaneamente gli invii.',
  default=>'',
 };
 $parsed=json_decode($answer['body'],true);
 if($service==='Microsoft Entra'&&preg_match('/AADSTS[0-9]+/',(string)($parsed['error_description']??''),$matches))
  $detail.=' '.$matches[0].'.';
 throw new MailSendFailure($service.' ha risposto HTTP '.$status.'.'.$detail,
  in_array($status,[408,429],true)||$status>=500,(int)($answer['retry']??0),false,$status===429);
}

function graphMimeSender(array $settings): string {
 $address=$settings['from_address']??$settings['mailbox']??'';
 return filter_var($address,FILTER_VALIDATE_EMAIL)?$address:'';
}

function graphCampaignMime(array $settings,string $to,string $subject,string $body,array $images,string $unsubscribe): string {
 $from=graphMimeSender($settings);
 if($from==='')throw new MailSendFailure('Configura l’indirizzo mittente per le campagne in Servizio email.');
 if(strlen($unsubscribe)>995||!str_starts_with($unsubscribe,'https://')||
  !filter_var($unsubscribe,FILTER_VALIDATE_URL)||preg_match('/[^\x21-\x7e]|[<>]/',$unsubscribe))
  throw new MailSendFailure('Indirizzo di disiscrizione della comunicazione non valido.');
 require_once __DIR__.'/third-party/phpmailer/Exception.php';
 require_once __DIR__.'/third-party/phpmailer/PHPMailer.php';
 $mail=new PHPMailer\PHPMailer\PHPMailer(true);
 $mail->isSMTP();
 $mail->CharSet='UTF-8';
 $mail->Encoding='quoted-printable';
 $mail->XMailer=null;
 $mail->isHTML();
 try{
  $mail->setFrom($from);
  $mail->addAddress($to);
  $mail->Subject=$subject;
  $mail->Body=$body;
  $mail->addCustomHeader('Content-Language','it-IT');
  $mail->addCustomHeader('List-Unsubscribe-Post','List-Unsubscribe=One-Click');
  foreach($images as $cid=>$image)$mail->addStringEmbeddedImage($image['data'],$cid,$image['name'],'base64',$image['type']);
  $mail->preSend();
 }catch(PHPMailer\PHPMailer\Exception $failure){
  throw new MailSendFailure('Impossibile preparare il messaggio MIME della comunicazione.');
 }
 // PHPMailer RFC 2047-encodes long custom headers; this header must contain a literal URI.
 return base64_encode("List-Unsubscribe:\r\n <".$unsubscribe.">\r\n".$mail->getSentMIMEMessage());
}

function sendGraphMail(array $settings,string $to,string $subject,string $body,?callable $request=null,
 bool $html=false,array $images=[],?string $unsubscribe=null): void {
 static $tokens=[];
 $credential=mailCertificate();
 if(!$credential)throw new MailSendFailure('Genera un certificato e caricalo nell’app Microsoft Entra.');
 $tokenUrl='https://login.microsoftonline.com/'.$settings['tenant'].'/oauth2/v2.0/token';
 $cacheKey=$settings['tenant'].'|'.$settings['client'].'|'.$credential['fingerprint'];
 $token=$request===null?($tokens[$cacheKey]??null):null;
 $cache=$request===null;
 $request??='graphRequest';
 if(!$token||$token['expires']<=time()){
  $form=http_build_query(['client_id'=>$settings['client'],'scope'=>'https://graph.microsoft.com/.default',
   'grant_type'=>'client_credentials','client_assertion_type'=>'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
   'client_assertion'=>graphAssertion($settings,$credential,$tokenUrl)]);
  try{
   $answer=$request($tokenUrl,$form,['Content-Type: application/x-www-form-urlencoded']);
  }catch(MailSendFailure $failure){
   if(!$failure->uncertain)throw $failure;
   throw new MailSendFailure($failure->getMessage(),$failure->retry,$failure->delay,throttled:$failure->throttled);
  }
  if($answer['status']!==200)graphFailure('Microsoft Entra',$answer);
  $response=json_decode($answer['body'],true);
  $access=$response['access_token']??null;
  if(!is_string($access)||$access===''||preg_match('/[\r\n]/',$access))throw new MailSendFailure('Microsoft Entra ha restituito un token non valido.');
  $token=['value'=>$access,'expires'=>time()+max(0,(int)($response['expires_in']??0)-60)];
  if($cache)$tokens[$cacheKey]=$token;
 }
 $endpoint='https://graph.microsoft.com/v1.0/users/'.rawurlencode($settings['mailbox']).'/sendMail';
  if($unsubscribe!==null){
   $payload=graphCampaignMime($settings,$to,$subject,$body,$images,$unsubscribe);
   $contentType='text/plain';
  }else{
   $message=['subject'=>$subject,'body'=>['contentType'=>$html?'HTML':'Text','content'=>$body],
   'toRecipients'=>[['emailAddress'=>['address'=>$to]]],
   // Exchange derives Content-Language from PidTagMessageLocaleId (1040 = it-IT).
   'singleValueExtendedProperties'=>[['id'=>'Integer 0x3FF1','value'=>'1040']]];
   foreach($images as $contentId=>$image)$message['attachments'][]=[
    '@odata.type'=>'#microsoft.graph.fileAttachment','name'=>$image['name'],'isInline'=>true,
    'contentId'=>$contentId,'contentType'=>$image['type'],'contentBytes'=>base64_encode($image['data'])
   ];
   $payload=json_encode(['message'=>$message,'saveToSentItems'=>true],JSON_THROW_ON_ERROR);
   $contentType='application/json';
  }
 try{
   $answer=$request($endpoint,$payload,['Content-Type: '.$contentType,'Authorization: Bearer '.$token['value']]);
 }catch(MailSendFailure $failure){
  if($failure->uncertain)throw new MailSendFailure('Esito della richiesta di invio sconosciuto. Verifica la traccia Exchange.',uncertain:true);
  throw $failure;
 }
 if($answer['status']===408||$answer['status']>=500)
  throw new MailSendFailure('Microsoft Graph ha risposto HTTP '.$answer['status'].' durante l’invio. Verifica la traccia Exchange.',false,0,true);
 if($answer['status']===401)unset($tokens[$cacheKey]);
 if($answer['status']!==202)graphFailure('Microsoft Graph',$answer);
}
