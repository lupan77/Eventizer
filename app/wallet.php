<?php
declare(strict_types=1);
defined('AMV') || exit;

function walletProviders(): array {
 static $providers=null;
 if($providers!==null)return $providers;
 $providers=[];
 $file=STORAGE.'/wallet.php';
 if(!is_file($file))return $providers;
 try{$config=require $file;}
 catch(ParseError){
  error_log('Eventizer Wallet: impossibile leggere la configurazione PHP.');
  return $providers;
 }
 if(!is_array($config)){
  error_log('Eventizer Wallet: configurazione non valida.');
  return $providers;
 }
 foreach([
  'apple'=>['pass_type'=>'/\Apass\.[a-z0-9.-]+\z/i','team'=>'/\A[A-Z0-9]{10}\z/',
   'certificate'=>null,'key'=>null,'wwdr'=>null],
  'google'=>['class_id'=>'/\A[0-9]+\.[A-Za-z0-9_.-]+\z/','service_email'=>'/\A[A-Za-z0-9._-]+@[A-Za-z0-9.-]+\.gserviceaccount\.com\z/',
   'origin'=>'/\A[A-Za-z0-9.-]+\z/','key'=>null],
 ] as $provider=>$required){
  if(!array_key_exists($provider,$config))continue;
  $settings=$config[$provider];
  foreach($required as $name=>$pattern){
   $value=is_array($settings)?($settings[$name]??null):null;
   if(!is_string($value)||!($pattern?preg_match($pattern,$value):str_starts_with($value,'/')&&is_file($value)&&is_readable($value))){
    error_log('Eventizer Wallet: impostazione non valida per '.$provider.'/'.$name.'.');
    continue 2;
   }
  }
  if(!extension_loaded('openssl')||($provider==='apple'&&(!class_exists(ZipArchive::class)||!extension_loaded('gd')))){
   error_log('Eventizer Wallet: estensioni PHP mancanti per '.$provider.'.');
   continue;
  }
  $providers[$provider]=$settings;
 }
 return $providers;
}

function walletEventOpen(array $event): bool {
 return !flag($event['archived'])&&!flag($event['test_only'])&&strtotime($event['end_at'])>time();
}

function walletButtons(array $event): string {
 if(!walletEventOpen($event)||!($providers=walletProviders()))return '';
 $html='<div class=wallet-actions><div class=row>';
 foreach(['apple'=>'Aggiungi a Apple Wallet','google'=>'Aggiungi a Google Wallet'] as $provider=>$label){
  if(isset($providers[$provider]))
   $html.=post('participant-wallet',['e'=>$event['id']]).'<input type=hidden name=wallet value='.$provider.'>'.
    button($label,'secondary').'</form>';
 }
 return $html.'</div><p class=muted>Per aggiungere il biglietto serve una connessione. Dopo averlo salvato, puoi mostrarlo anche offline.</p></div>';
}

function serveWalletTicket(array $event,string $badge,string $provider): never {
 $settings=walletProviders()[$provider]??null;
 if(!$settings||!walletEventOpen($event)||badgeCode($badge)!==$badge)
  error(404,'Biglietto Wallet non disponibile.');
 try{
  if($provider==='google'){
   $link=googleWalletLink($event,$badge,$settings);
   page('Google Wallet',heading('Google Wallet',$event['title']).'<section class="surface setup">'.
    '<p>Continua su Google per salvare il biglietto nel tuo Wallet.</p><p><a class=button href="'.h($link).
    '" rel=noreferrer>Continua su Google Wallet</a></p>'.
    a('participant-ticket-view','Torna al biglietto',['e'=>$event['id']]).'</section>');
   exit;
  }
  $pass=appleWalletPass($event,$badge,$settings);
 }catch(RuntimeException $exception){
  error_log('Eventizer Wallet: emissione '.$provider.' non riuscita: '.$exception->getMessage());
  error(503,'Impossibile aggiungere il biglietto al Wallet. Puoi ancora mostrare il QR da I miei eventi.');
 }
 header('Content-Type: application/vnd.apple.pkpass');
 header('Content-Disposition: attachment; filename="biglietto-eventizer.pkpass"');
 echo $pass;
 exit;
}

function walletPassId(array $event,string $badge): string {
 global $cfg;
 return hash_hmac('sha256','eventizer-wallet:'.$event['id'].':'.$badge,$cfg['secret']);
}

function walletDate(string $date): string {
 return (new DateTimeImmutable($date))->setTimezone(new DateTimeZone('Europe/Rome'))->format(DATE_ATOM);
}

function walletSigningKey(string $path): OpenSSLAsymmetricKey {
 $key=openssl_pkey_get_private('file://'.$path);
 if($key===false)throw new RuntimeException('Chiave privata non valida.');
 return $key;
}

function googleWalletLink(array $event,string $badge,array $settings): string {
 $encode=static fn(string $bytes): string=>rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');
 $localized=static fn(string $value): array=>['defaultValue'=>['language'=>'it-IT','value'=>$value]];
 $issuer=explode('.',$settings['class_id'],2)[0];
 $date=['id'=>'date','header'=>'Data e ora','body'=>formatEventTime($event['start_at'])];
 $venue=eventAddress($event);
 $fields=[$date];
 if($venue!=='')$fields[]=['id'=>'venue','header'=>'Luogo','body'=>$venue];
 $object=[
  'id'=>$issuer.'.'.walletPassId($event,$badge),'classId'=>$settings['class_id'],'state'=>'ACTIVE',
  'cardTitle'=>$localized(PRODUCT_NAME),'header'=>$localized($event['title']),
  'barcode'=>['type'=>'QR_CODE','value'=>$badge],
  'textModulesData'=>$fields,'hexBackgroundColor'=>'#091522',
  'validTimeInterval'=>['end'=>['date'=>walletDate($event['end_at'])]],
 ];
 $now=time();
 $claims=['iss'=>$settings['service_email'],'aud'=>'google','typ'=>'savetowallet','origins'=>[$settings['origin']],
  'iat'=>$now,'exp'=>$now+300,'payload'=>['genericObjects'=>[$object]]];
 $token=$encode(json_encode(['alg'=>'RS256','typ'=>'JWT'],JSON_THROW_ON_ERROR)).'.'.
  $encode(json_encode($claims,JSON_THROW_ON_ERROR));
 $key=walletSigningKey($settings['key']);
 $details=openssl_pkey_get_details($key);
 if(!$details||$details['type']!==OPENSSL_KEYTYPE_RSA||
  !openssl_sign($token,$signature,$key,OPENSSL_ALGO_SHA256))throw new RuntimeException('Firma Google non riuscita.');
 return 'https://pay.google.com/gp/v/save/'.$token.'.'.$encode($signature);
}

function appleWalletIcon(GdImage $source,int $size): string {
 $image=imagescale($source,$size,$size,IMG_BICUBIC_FIXED);
 if($image===false)throw new RuntimeException('Ridimensionamento icona non riuscito.');
 imagesavealpha($image,true);
 ob_start();
 try{
  if(!imagepng($image))throw new RuntimeException('Generazione icona non riuscita.');
  return (string)ob_get_contents();
 }finally{ob_end_clean();}
}

function appleWalletPass(array $event,string $badge,array $settings): string {
 $where=eventAddress($event);
 $ticket=[
  'primaryFields'=>[['key'=>'event','label'=>'EVENTO','value'=>$event['title']]],
  'secondaryFields'=>[['key'=>'date','label'=>'DATA E ORA','value'=>walletDate($event['start_at']),
   'dateStyle'=>'PKDateStyleMedium','timeStyle'=>'PKDateStyleShort']],
 ];
 if($where!=='')$ticket['auxiliaryFields']=[['key'=>'location','label'=>'LUOGO','value'=>$where]];
 $pass=[
  'formatVersion'=>1,'passTypeIdentifier'=>$settings['pass_type'],'teamIdentifier'=>$settings['team'],
  'serialNumber'=>walletPassId($event,$badge),'organizationName'=>PRODUCT_NAME,
  'description'=>'Biglietto Eventizer','logoText'=>PRODUCT_NAME,'sharingProhibited'=>true,
  'backgroundColor'=>'rgb(9, 21, 34)','foregroundColor'=>'rgb(255, 255, 255)',
  'eventTicket'=>$ticket,'expirationDate'=>walletDate($event['end_at']),
  'barcodes'=>[['format'=>'PKBarcodeFormatQR','message'=>$badge,'messageEncoding'=>'iso-8859-1']],
 ];
 $icon=imagecreatefrompng(__DIR__.'/../assets/eventizer-192.png');
 if($icon===false)throw new RuntimeException('Icona del pass non disponibile.');
 $files=['pass.json'=>json_encode($pass,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
 foreach(['icon.png'=>38,'icon@2x.png'=>76,'icon@3x.png'=>114] as $name=>$size)
  $files[$name]=appleWalletIcon($icon,$size);
 $files['manifest.json']=json_encode(array_map(static fn(string $bytes): string=>sha1($bytes),$files),JSON_THROW_ON_ERROR);
 $temporary=[];
 try{
  foreach(['manifest','signature','zip'] as $name){
   $path=tempnam(sys_get_temp_dir(),'eventizer-wallet-');
   if($path===false)throw new RuntimeException('File temporaneo non disponibile.');
   $temporary[$name]=$path;
  }
  $manifest=$files['manifest.json'];
  if(file_put_contents($temporary['manifest'],$manifest)!==strlen($manifest)||
   !openssl_cms_sign($temporary['manifest'],$temporary['signature'],'file://'.$settings['certificate'],
    walletSigningKey($settings['key']),null,OPENSSL_CMS_DETACHED|OPENSSL_CMS_BINARY,OPENSSL_ENCODING_DER,$settings['wwdr']))
   throw new RuntimeException('Firma Apple non riuscita.');
  $signature=file_get_contents($temporary['signature']);
  if($signature===false||$signature==='')throw new RuntimeException('Firma Apple non disponibile.');
  $files['signature']=$signature;
  $zip=new ZipArchive();
  if($zip->open($temporary['zip'],ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)
   throw new RuntimeException('Archivio Apple non disponibile.');
  $complete=true;
  foreach($files as $name=>$bytes)if(!$zip->addFromString($name,$bytes)){$complete=false;break;}
  if(!$zip->close()||!$complete)throw new RuntimeException('Archivio Apple incompleto.');
  $bytes=file_get_contents($temporary['zip']);
  if($bytes===false||$bytes==='')throw new RuntimeException('Archivio Apple non leggibile.');
  return $bytes;
 }finally{
  foreach($temporary as $path)if(is_file($path))unlink($path);
 }
}
