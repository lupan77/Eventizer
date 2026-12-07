<?php
declare(strict_types=1);
defined('AMV') || exit;

const APP_ICON=STORAGE.'/app-icon.php';
const APP_ICON_SIZES=[512,192,180];
const APP_INSTALL_LABEL="Scarica l'app di Eventizer nel tuo telefono";

function appIconUrl(int $size): string {
 if(!is_file(APP_ICON))return asset('eventizer-'.$size.'.png');
 return url('app-icon',['size'=>$size,'v'=>filemtime(APP_ICON)]);
}

function saveAppIcon(): void {
 $file=uploadedPortalImage('app_icon',2_000_000,512,512,512,512);
 if(getimagesize($file)[2]!==IMAGETYPE_PNG)throw new DomainException('Carica un PNG quadrato da 512 × 512 pixel.');
 $original=file_get_contents($file);
 if(!$original)throw new DomainException('Impossibile leggere l’icona.');
 $icons=[512=>base64_encode($original)];
 foreach([192,180] as $size){
  if(function_exists('imagecreatefromstring')){
   $small=resizeAppIcon($original,$size);
  }else{
   $variant=uploadedPortalImage('app_icon_'.$size,2_000_000,$size,$size,$size,$size);
   $small=getimagesize($variant)[2]===IMAGETYPE_PNG?file_get_contents($variant):false;
  }
  if(!$small)throw new DomainException('Impossibile generare le icone ridotte. Riprova usando un browser aggiornato.');
  $icons[$size]=base64_encode($small);
 }
 setupWrite($icons,APP_ICON);
}

function resizeAppIcon(string $contents,int $size): string|false {
 $source=@imagecreatefromstring($contents);
 if(!$source)return false;
 $variant=imagescale($source,$size,$size);
 if(!$variant)return false;
 imagesavealpha($variant,true);
 ob_start();
 try{return imagepng($variant)?ob_get_contents():false;}
 finally{ob_end_clean();}
}

function serveAppAsset(string $route): never {
 $method=$_SERVER['REQUEST_METHOD'];
 if(!in_array($method,['GET','HEAD'],true)){
  header('Allow: GET, HEAD');
  http_response_code(405);
  exit;
 }
 header('Cache-Control: no-cache');
 header('X-Content-Type-Options: nosniff');
 if($route==='app-manifest'){
  $manifest=json_decode(file_get_contents(__DIR__.'/../assets/eventizer.webmanifest'),true,8,JSON_THROW_ON_ERROR);
  $manifest['start_url']=$manifest['scope']=url('home');
  foreach($manifest['icons'] as &$icon)$icon['src']=appIconUrl((int)$icon['sizes']);
  unset($icon);
  header('Content-Type: application/manifest+json; charset=UTF-8');
  if($method==='GET')echo json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  exit;
 }
 $size=$route==='favicon'?192:id('size');
 if(!in_array($size,APP_ICON_SIZES,true)){
  http_response_code(404);
  exit;
 }
 $contents=is_file(APP_ICON)?require APP_ICON:[];
 $data=isset($contents[$size])?base64_decode($contents[$size],true):false;
 if(!$data)$data=file_get_contents(__DIR__.'/../assets/eventizer-'.$size.'.png');
 if($route==='favicon'&&is_file(SITE_FAVICON)){
  $custom=file_get_contents(SITE_FAVICON,false,null,0,2_000_001);
  if($custom!==false&&strlen($custom)<=2_000_000)$data=$custom;
 }
 header('Content-Type: image/png');
 header('Content-Length: '.strlen($data));
 if($method==='GET')echo $data;
 exit;
}

function installAppIcon(): string {
 return '<svg class=install-phone viewBox="0 0 24 24" fill=none stroke=currentColor stroke-width="1.7" aria-hidden=true>'.
  '<rect x=6 y=2 width=12 height=20 rx=2></rect><path d="M10 18h4" stroke-linecap=round></path></svg>';
}

function installAppInstructions(): string {
 return '<ul class=install-guide>'.
  '<li>Su iPhone, in Safari, scegli <strong>Condividi → Aggiungi alla schermata Home</strong>, attiva <strong>Apri come app web</strong> se presente e tocca <strong>Aggiungi</strong>.</li>'.
  '<li>Su Android, apri il menu del browser e scegli <strong>Installa app</strong> o <strong>Aggiungi a schermata Home</strong>.</li></ul>';
}

function installAppLink(): string {
 return '<details class=install-app data-install-app><summary>'.installAppIcon().h(APP_INSTALL_LABEL).'</summary>'.
  installAppInstructions().'</details>';
}

function installAppInvitation(): string {
 return '<aside class=install-invitation aria-labelledby=install-invitation-title data-install-invitation hidden>'.
  '<div class=install-invitation-heading>'.installAppIcon().'<h2 id=install-invitation-title>'.h(APP_INSTALL_LABEL).'</h2></div>'.
  '<div class=row><button type=button data-install-start aria-controls=install-instructions aria-expanded=false>Installa l’app</button>'.
  '<button class=secondary type=button data-install-dismiss>Continua nel sito</button></div>'.
  '<div id=install-instructions hidden>'.installAppInstructions().'</div></aside>';
}
