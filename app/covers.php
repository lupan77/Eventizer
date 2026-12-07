<?php
declare(strict_types=1);
defined('AMV') || exit;

function coverPath(int $eventId): string {
 return STORAGE.'/cover-'.$eventId.'.image';
}

const PORTAL_IMAGE_TYPES=[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP];
const PORTAL_IMAGE_LIMIT=4_000_000;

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

function publicCoverMarkup(int $eventId,string $class,string $alt='',bool $important=false): string {
 $params=['e'=>$eventId];
 $small=url('cover',$params+['w'=>600]);
 $large=url('cover',$params+['w'=>1200]);
 $sizes=$important?'(max-width: 760px) 100vw, 1200px':'(max-width: 560px) 100vw, (max-width: 900px) 50vw, 300px';
 return '<img class="'.h($class).'" src="'.h($large).'" srcset="'.h($small.' 600w, '.$large.' 1200w').'" sizes="'.h($sizes).
  '" alt="'.h($alt).'" '.($important?'fetchpriority=high':'loading=lazy decoding=async').'>';
}

function portalImageContents(string $path): string {
 $contents=file_get_contents($path,false,null,0,PORTAL_IMAGE_LIMIT+1);
 if($contents===false||strlen($contents)>PORTAL_IMAGE_LIMIT||!portalImageInfo($contents))
  throw new DomainException('Impossibile leggere l’immagine.');
 return $contents;
}

function portalImageInfo(string $contents): array|false {
 $size=@getimagesizefromstring($contents);
 return $size&&in_array($size[2],PORTAL_IMAGE_TYPES,true)?$size:false;
}

function orientPortalJpeg(GdImage $image,string $contents): GdImage {
 if(!function_exists('exif_read_data'))return $image;
 $stream=fopen('php://memory','w+b');
 fwrite($stream,$contents);
 rewind($stream);
 $orientation=(int)(@exif_read_data($stream)['Orientation']??1);
 fclose($stream);
 if(in_array($orientation,[2,4,5,7],true))imageflip($image,$orientation===4?IMG_FLIP_VERTICAL:IMG_FLIP_HORIZONTAL);
 $angle=match($orientation){3=>180,5,8=>90,6,7=>-90,default=>0};
 return $angle?(imagerotate($image,$angle,0)?:$image):$image;
}

function encodePortalVariant(GdImage $image,int $type,int $width): ?string {
 if(imagesx($image)>$width){
  $image=imagescale($image,$width,max(1,(int)round(imagesy($image)*$width/imagesx($image))));
  if(!$image)return null;
 }
 imagesavealpha($image,true);
 ob_start();
 $ok=match($type){
  IMAGETYPE_WEBP=>function_exists('imagewebp')&&imagewebp($image,null,82),
  IMAGETYPE_JPEG=>function_exists('imagejpeg')&&imagejpeg($image,null,86),
  IMAGETYPE_PNG=>function_exists('imagepng')&&imagepng($image,null,6),
  default=>false,
 };
 $variant=ob_get_clean();
 return $ok&&is_string($variant)&&$variant!==''&&strlen($variant)<=PORTAL_IMAGE_LIMIT?$variant:null;
}

function socialPortalImageType(int $type,string $contents): int {
 if($type!==IMAGETYPE_WEBP)return $type;
 // Extended and lossless WebP store their alpha flag in the first chunk.
 $alpha=match(substr($contents,12,4)){
  'VP8X'=>isset($contents[20])&&(ord($contents[20])&0x10)!==0,
  'VP8L'=>isset($contents[24])&&(ord($contents[24])&0x10)!==0,
  default=>false,
 };
 return $alpha?IMAGETYPE_PNG:IMAGETYPE_JPEG;
}

/** @return array{string, ?string, bool} */
function optimizePortalImage(string $contents,int $width,int $smallWidth,bool $social=false): array {
 $size=portalImageInfo($contents);
 if(!$size)throw new DomainException('Formato immagine non valido.');
 $limit=ini_parse_quantity((string)ini_get('memory_limit'));
 $pixels=$size[0]*$size[1];
 if(!function_exists('imagecreatefromstring')||$pixels>18_000_000||
  ($limit>0&&memory_get_usage(true)+$pixels*12+16_000_000>$limit))return [$contents,null,false];
 $image=@imagecreatefromstring($contents);
 if(!$image)return [$contents,null,false];
 if($size[2]===IMAGETYPE_JPEG)$image=orientPortalJpeg($image,$contents);
 $webType=function_exists('imagewebp')?IMAGETYPE_WEBP:$size[2];
 $mainType=$social?socialPortalImageType($size[2],$contents):$webType;
 $main=encodePortalVariant($image,$mainType,$width);
 if($main===null||(($size[2]!==IMAGETYPE_WEBP||!$social)&&strlen($main)>=strlen($contents)))$main=$contents;
 $small=encodePortalVariant($image,$webType,$smallWidth);
 return [$main,$small!==null&&strlen($small)<strlen($main)?$small:null,true];
}

function storePortalImageFile(string $path,string $contents): void {
 $tmp=tempnam(dirname($path),'image-');
 if($tmp===false)throw new DomainException('La cartella storage deve essere scrivibile.');
 try{
  if(file_put_contents($tmp,$contents)!==strlen($contents)||!rename($tmp,$path))
   throw new DomainException('Impossibile salvare l’immagine.');
 }finally{if(is_file($tmp))unlink($tmp);}
}

function storeEventCover(int $id,?string $contents): bool {
 $optimized=false;
 if($contents===null)query('DELETE FROM event_headers WHERE event_id=?',[$id]);
 else{
  [$main,$small,$optimized]=optimizePortalImage($contents,1200,600);
  query("INSERT INTO event_headers(event_id,content,compact,optimized) VALUES(?,decode(?,'base64'),decode(?,'base64'),?)
   ON CONFLICT(event_id) DO UPDATE SET content=excluded.content,compact=excluded.compact,optimized=excluded.optimized",
   [$id,base64_encode($main),$small===null?null:base64_encode($small),(int)$optimized]);
 }
 query('UPDATE events SET cover_present=? WHERE id=?',[(int)($contents!==null),$id]);
 return $optimized;
}

function eventCoverUpload(): string {
 $file=uploadedPortalImage('cover',4_000_000,400,180,5000,3500);
 return portalImageContents($file);
}

function serveEventCover(array $event): never {
 if(!eventHasCover($event))error(404,'Copertina non disponibile.');
 if($event['cover_present']===null)servePortalImage(coverPath((int)$event['id']));
 $image=one("SELECT encode(content,'base64') AS image FROM event_headers WHERE event_id=?",[$event['id']]);
 outputPortalImage($image?base64_decode($image['image'],true):false);
}

function publicCover(int $eventId): never {
 $event=event($eventId);
 if(!publicEventVisible($event)||!eventHasCover($event))error(404,'Copertina non disponibile.');
 if($event['cover_present']===null)$contents=@file_get_contents(coverPath($eventId),false,null,0,4_000_001);
 else{
  $column=id('w')===600?'coalesce(compact,content)':'content';
  $image=one("SELECT encode($column,'base64') AS image FROM event_headers WHERE event_id=?",[$eventId]);
  $contents=$image?base64_decode($image['image'],true):false;
 }
 if(flag($event['test_only']))header('X-Robots-Tag: noindex, nofollow');
 elseif(isPublicProduction())header('Cache-Control: public, max-age=300');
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
