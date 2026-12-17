<?php
declare(strict_types=1);
defined('AMV') || exit;

function campaignImagePath(string $token): string {
 return STORAGE.'/campaign-'.$token.'.image';
}

function campaignImageUrl(string $token): string {
 return url('admin-campaign-image',['t'=>$token]);
}

function campaignHttps(string $value): bool {
 if(strlen($value)>2048||!filter_var($value,FILTER_VALIDATE_URL)||preg_match('/[\\\\\x00-\x20]/',$value))return false;
 $parts=parse_url($value);
 return ($parts['scheme']??'')==='https'&&isset($parts['host'])&&!isset($parts['user'])&&!isset($parts['pass']);
}

function cleanRichElement(DOMNode $node,DOMNode $container,DOMDocument $dest,array &$images,bool $withImages,bool $withFontSizes): void {
 if($node instanceof DOMText){$container->appendChild($dest->createTextNode($node->nodeValue));return;}
 if(!$node instanceof DOMElement)return;
 $tag=strtolower($node->tagName);
 if(in_array($tag,['script','style','svg','math','template','iframe','object','form'],true)||($tag==='img'&&!$withImages))return;
 $permitted=['p','div','br','strong','b','em','i','u','s','ul','ol','li','h2','h3','blockquote','a','img'];
 $size=$tag==='font'&&$withFontSizes?$node->getAttribute('size'):'';
 if(preg_match('/\A[1-7]\z/',$size))$permitted[]='font';
 if(in_array($tag,$permitted,true)){
  $element=$dest->createElement($tag);
  if($tag==='font')$element->setAttribute('size',$size);
  if($tag==='a'){
   $href=$node->getAttribute('href');
   if(campaignHttps($href)){
    $element->setAttribute('href',$href);
    $element->setAttribute('rel','noopener noreferrer');
   }
  }
  if($tag==='img'){
   $token=$node->getAttribute('data-mail-image');
   if(preg_match('/\A[a-f0-9]{32}\z/',$token)){
    $images[$token]=true;
    $element->setAttribute('data-mail-image',$token);
   }else return;
   $element->setAttribute('alt',mb_substr($node->getAttribute('alt'),0,150));
  }
  $container->appendChild($element);
  $container=$element;
 }
 foreach($node->childNodes as $child)cleanRichElement($child,$container,$dest,$images,$withImages,$withFontSizes);
}

function cleanRichText(string $input,array &$images,bool $withImages=true,bool $withFontSizes=false): string {
 $from=new DOMDocument();
 $from->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>'.$input.'</body></html>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
 $to=new DOMDocument('1.0','UTF-8');
 $container=$to->appendChild($to->createElement('div'));
 $body=$from->getElementsByTagName('body')->item(0);
 if($body)foreach($body->childNodes as $child)cleanRichElement($child,$container,$to,$images,$withImages,$withFontSizes);
 $output='';
 foreach($container->childNodes as $child)$output.=$to->saveHTML($child);
 return $output;
}

function cleanEmailText(string $raw,array &$images,bool $withImages): string {
 if(!mb_check_encoding($raw,'UTF-8')||!class_exists(DOMDocument::class))
  throw new DomainException('Verifica che PHP DOM sia disponibile e il testo sia UTF-8.');
 return cleanRichText($raw,$images,$withImages,true);
}

function campaignUnsubscribeMarkup(string $link): string {
 return '<hr><p><a href="'.h($link).'">Disattiva gli avvisi sui prossimi eventi</a></p>';
}

function campaignContent(string $body,bool $email): array {
 $attachments=[];
 $body=preg_replace_callback('/<img data-mail-image="([a-f0-9]{32})" alt="([^"]*)"\s*>/',function(array $match)use(&$attachments,$email){
  $token=$match[1];
  if(!$email)return '<img src="'.h(campaignImageUrl($token)).'" alt="'.$match[2].'" data-mail-image="'.$token.'">';
  if(!isset($attachments[$token])){
   $data=@file_get_contents(campaignImagePath($token),false,null,0,500001);
   $image=$data?@getimagesizefromstring($data):false;
   if(!$image||strlen($data)>500000)throw new MailSendFailure('Un’immagine caricata risulta mancante.');
   $attachments[$token]=['data'=>$data,'type'=>$image['mime'],'name'=>'immagine-'.(count($attachments)+1).($image[2]===IMAGETYPE_PNG?'.png':'.jpg')];
  }
  return '<img src="cid:'.$token.'" alt="'.$match[2].'" style="max-width:100%;height:auto">';
 },$body);
 return [$body,$attachments];
}

function campaignUnsubscribeToken(string $email): string {
 global $cfg;
 return mailBase64Url($email).'.'.hash_hmac('sha256','announcements|'.$email,$cfg['secret']);
}

function campaignOneClickUrl(string $origin,string $email,bool $test=false): string {
 $token=rtrim(strtr(sealMailData(($test?'1':'0').$email,'campaign-one-click'),'+/','-_'),'=');
 return $origin.AMV_ROUTES['participant-unsubscribe-one-click'].'?t='.$token;
}

function consumeCampaignOneClick(string $token): void {
 if(!preg_match('/\A[A-Za-z0-9_-]{1,400}\z/',$token))throw new DomainException('Link non valido.');
 $value=openMailData(strtr($token,'-_','+/'),'campaign-one-click');
 $address=substr($value,1);
 if(!in_array($value[0]??'',['0','1'],true)||!filter_var($address,FILTER_VALIDATE_EMAIL))
  throw new DomainException('Link non valido.');
 if($value[0]==='0')disableCampaignAnnouncements($address);
}

function campaignOneClickResponse(bool $isPost): never {
 if(!$isPost){
  header('Allow: POST');
  http_response_code(405);
  exit;
 }
 $type=strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'',2)[0]));
 $token=$_GET['t']??null;
 if(!in_array($type,['application/x-www-form-urlencoded','multipart/form-data'],true)||
  ($_POST['List-Unsubscribe']??null)!=='One-Click'||!is_string($token)){
  http_response_code(400);
  exit;
 }
 try{
  consumeCampaignOneClick($token);
 }catch(DomainException $failure){
  http_response_code(404);
  exit;
 }
 http_response_code(204);
 exit;
}

function disableCampaignAnnouncements(string $address): void {
 query('UPDATE portal_accounts SET announcements=false,preference_at=clock_timestamp()
  WHERE email=? AND NOT test_only AND (announcements OR preference_at IS NULL)',[$address]);
}

function campaignUnsubscribe(bool $isPost): void {
 if(!flag(campaignSettings()['unsubscribe_link']))error(404,'Gestisci gli avvisi da Profilo → Aggiornamento Eventi.');
 $value=$_GET['t']??'';
 if(!is_string($value)||strlen($value)>500)error(404,'Link non valido.');
 $encoded=explode('.',$value,2)[0];
 $address=base64_decode(strtr($encoded,'-_','+/'),true);
 if(!$address||!filter_var($address,FILTER_VALIDATE_EMAIL)||!hash_equals(campaignUnsubscribeToken($address),$value))
  error(404,'Link non valido.');
 if($isPost)disableCampaignAnnouncements($address);
 page('Avvisi sugli eventi',heading('Avvisi sugli eventi').'<section class="surface setup">'.
  ($isPost?'<p>Gli avvisi sono stati disattivati.</p>':'<p>'.h(PARTICIPANT_EMAIL_DISABLE_WARNING).'</p>'.
   post('participant-unsubscribe',['t'=>$value]).button('Conferma disattivazione').'</form>').'</section>');
}
