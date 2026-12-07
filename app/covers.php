<?php
declare(strict_types=1);
defined('AMV') || exit;

function coverPath(int $eventId): string {
 return STORAGE.'/cover-'.$eventId.'.image';
}

const PORTAL_IMAGE_TYPES=[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP];

function uploadedPortalImage(string $field,int $bytes,int $minW,int $minH,int $maxW,int $maxH): string {
 $file=$_FILES[$field]??null;
 if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||$file['size']>$bytes||!is_uploaded_file($file['tmp_name']))
  throw new DomainException('Carica un’immagine fino a '.($bytes/1_000_000).' MB.');
 $image=@getimagesize($file['tmp_name']);
 if(!$image||!in_array($image[2],PORTAL_IMAGE_TYPES,true)||$image[0]<$minW||$image[1]<$minH||$image[0]>$maxW||$image[1]>$maxH)
  throw new DomainException('Carica un file JPG, PNG o WebP da '.$minW.' × '.$minH.' a '.$maxW.' × '.$maxH.' pixel.');
 return $file['tmp_name'];
}

function savePortalImage(string $source,string $target): void {
 $temporary=tempnam(STORAGE,'image-');
 if(!$temporary)throw new DomainException('La cartella storage deve essere scrivibile.');
 try{
  if(!move_uploaded_file($source,$temporary)||!chmod($temporary,0600)||!rename($temporary,$target))
   throw new DomainException('Impossibile salvare l’immagine.');
 }finally{if(is_file($temporary))unlink($temporary);}
}

function servePortalImage(string $path): never {
 outputPortalImage(@file_get_contents($path,false,null,0,4_000_001));
}

function outputPortalImage(string|false $contents): never {
 $image=$contents?@getimagesizefromstring($contents):false;
 if(!$image||strlen($contents)>4_000_000||!in_array($image[2],PORTAL_IMAGE_TYPES,true))error(404,'Immagine non disponibile.');
 header('Content-Type: '.$image['mime']);
 header('Content-Length: '.strlen($contents));
 echo $contents;
 exit;
}

function eventHasCover(array $event): bool {
 $present=$event['cover_present']??null;
 return $present===null?is_file(coverPath((int)$event['id'])):flag($present);
}

function eventFeaturedImageRequested(): bool {
 return ($_GET['tipo']??null)==='evidenza';
}

function publicCoverMarkup(int $eventId,string $class,string $alt='',bool $important=false,bool $featured=false): string {
 $params=['e'=>$eventId];
 if($featured)$params['tipo']='evidenza';
 $small=url('cover',$params+['w'=>600]);
 $large=url('cover',$params+['w'=>1200]);
 $sizes=$important?'(max-width: 760px) 100vw, 1200px':'(max-width: 560px) 100vw, (max-width: 900px) 50vw, 300px';
 return '<img class="'.h($class).'" src="'.h($large).'" srcset="'.h($small.' 600w, '.$large.' 1200w').'" sizes="'.h($sizes).
  '" alt="'.h($alt).'" '.($important?'fetchpriority=high':'loading=lazy decoding=async').'>';
}

function resizePublicCover(string $contents,int $width): string {
 if(!$width||!function_exists('imagecreatefromstring'))return $contents;
 $size=getimagesizefromstring($contents);
 if(!$size||$size[0]<=$width||$size[0]*$size[1]>8_000_000)return $contents;
 $original=@imagecreatefromstring($contents);
 if(!$original)return $contents;
 $small=imagescale($original,$width,max(1,(int)round($size[1]*$width/$size[0])));
 if(!$small)return $contents;
 imagesavealpha($small,true);
 ob_start();
 $ok=match(true){
  function_exists('imagewebp')=>imagewebp($small,null,82),
  $size[2]===IMAGETYPE_JPEG&&function_exists('imagejpeg')=>imagejpeg($small,null,82),
  $size[2]===IMAGETYPE_PNG&&function_exists('imagepng')=>imagepng($small,null,6),
  default=>false,
 };
 $variant=ob_get_clean();
 return $ok&&is_string($variant)&&strlen($variant)<strlen($contents)?$variant:$contents;
}

function storeEventCover(int $id,?string $contents): void {
 if($contents===null)query('DELETE FROM event_headers WHERE event_id=?',[$id]);
 else query("INSERT INTO event_headers(event_id,content) VALUES(?,decode(?,'base64'))
  ON CONFLICT(event_id) DO UPDATE SET content=excluded.content",[$id,base64_encode($contents)]);
 query('UPDATE events SET cover_present=? WHERE id=?',[(int)($contents!==null),$id]);
}

function eventCoverUpload(): string {
 $file=uploadedPortalImage('cover',4_000_000,400,180,5000,3500);
 $contents=file_get_contents($file,false,null,0,4_000_001);
 if(!$contents||strlen($contents)>4_000_000)throw new DomainException('Impossibile leggere l’immagine.');
 return $contents;
}

function eventFeaturedImageUpload(): string {
 $file=uploadedPortalImage('featured_image',4_000_000,400,180,5000,3500);
 [$width,$height]=getimagesize($file);
 if($width!==1200||$height!==640)
  throw new DomainException('L’immagine In evidenza deve misurare 1200 × 640 pixel.');
 $contents=file_get_contents($file,false,null,0,4_000_001);
 if(!$contents||strlen($contents)>4_000_000)throw new DomainException('Impossibile leggere l’immagine In evidenza.');
 return $contents;
}

function storeEventFeaturedImage(int $id,?string $contents): void {
 if($contents===null)query('DELETE FROM event_featured_images WHERE event_id=?',[$id]);
 else query("INSERT INTO event_featured_images(event_id,content) VALUES(?,decode(?,'base64'))
  ON CONFLICT(event_id) DO UPDATE SET content=excluded.content",[$id,base64_encode($contents)]);
}

function eventFeaturedImageContents(int $id): string|false {
 $image=one("SELECT encode(content,'base64') AS image FROM event_featured_images WHERE event_id=?",[$id]);
 return $image?base64_decode($image['image'],true):false;
}

function serveEventCover(array $event): never {
 if(eventFeaturedImageRequested())outputPortalImage(eventFeaturedImageContents((int)$event['id']));
 if(!eventHasCover($event))error(404,'Copertina non disponibile.');
 if($event['cover_present']===null)servePortalImage(coverPath((int)$event['id']));
 $image=one("SELECT encode(content,'base64') AS image FROM event_headers WHERE event_id=?",[$event['id']]);
 outputPortalImage($image?base64_decode($image['image'],true):false);
}

function publicCover(int $eventId): never {
 $event=event($eventId);
 $featured=eventFeaturedImageRequested();
 if(!publicEventVisible($event)||(!$featured&&!eventHasCover($event)))error(404,'Copertina non disponibile.');
 if($featured)$contents=eventFeaturedImageContents($eventId);
 elseif($event['cover_present']===null)$contents=@file_get_contents(coverPath($eventId),false,null,0,4_000_001);
 else{
  $image=one("SELECT encode(content,'base64') AS image FROM event_headers WHERE event_id=?",[$eventId]);
  $contents=$image?base64_decode($image['image'],true):false;
 }
 if(flag($event['test_only']))header('X-Robots-Tag: noindex, nofollow');
 elseif(isPublicProduction()&&!$featured)header('Cache-Control: public, max-age=300');
 $width=id('w');
 if($contents&&in_array($width,[600,1200],true))$contents=resizePublicCover($contents,$width);
 outputPortalImage($contents);
}

function manageCover(int $eventId,bool $isPost): void {
 $event=event($eventId);
 if(flag($event['archived']))error(409,'Ripristina l’evento prima di modificarne la copertina.');
 if($isPost){
  $remove=field('operation')==='remove';
  $contents=$remove?null:eventCoverUpload();
  atomic(function()use($eventId,$contents){
   if(!one('SELECT id FROM events WHERE id=? AND NOT archived FOR UPDATE',[$eventId]))
    throw new DomainException('L’evento è archiviato.');
   storeEventCover($eventId,$contents);
  });
  flash($remove?'Copertina rimossa.':'Copertina aggiornata.');
 }
 amvRedirect('admin-event',['e'=>$eventId]);
}
