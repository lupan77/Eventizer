<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
require __DIR__.'/base.php';
require __DIR__.'/campaign-schema.php';
require __DIR__.'/account-schema.php';
require __DIR__.'/event-schema.php';
require __DIR__.'/covers.php';
require __DIR__.'/event-engagement.php';
require __DIR__.'/appearance.php';

try{
 if(!function_exists('imagewebp')||!gd_info()['WebP Support'])
  throw new DomainException('Abilita PHP GD con supporto WebP per la CLI.');
 $cfg=is_file(STATE)?require STATE:null;
 if(!($cfg['complete']??false))throw new DomainException('Completa prima l’installazione del portale.');
 $db=db($cfg);
 $db->exec('SET search_path TO amv_web, pg_catalog');
 ensureAccountSchema();
 ensureEventSchema();
 $updated=$failed=0;
 $run=function(string $label,callable $action)use(&$updated,&$failed): void {
  try{
   $result=$action();
   if($result===true)$updated++;
   if($result===false)throw new DomainException('L’immagine originale è stata mantenuta: GD non ha potuto elaborarla.');
  }catch(DomainException $exception){
   $failed++;
   fwrite(STDERR,$label.': '.$exception->getMessage()."\n");
  }
 };
 foreach(rows('SELECT e.id FROM events e LEFT JOIN event_headers h ON h.event_id=e.id
  WHERE e.cover_present IS NULL OR NOT h.optimized ORDER BY e.id') as $event){
  $id=(int)$event['id'];
  $run('Copertina evento '.$id,fn()=>atomic(function()use($id){
   $event=one('SELECT cover_present FROM events WHERE id=? FOR UPDATE',[$id]);
   if(!$event)return null;
   if($event['cover_present']===null){
    $path=coverPath($id);
    return is_file($path)?storeEventCover($id,portalImageContents($path)):null;
   }
   $row=one("SELECT encode(content,'base64') AS content FROM event_headers WHERE event_id=? AND NOT optimized",[$id]);
   return $row?storeEventCover($id,base64_decode($row['content'])):null;
  }));
 }
 foreach(rows('SELECT event_id FROM event_social_images WHERE NOT optimized ORDER BY event_id') as $event){
  $id=(int)$event['event_id'];
  $run('Immagine social evento '.$id,fn()=>atomic(function()use($id){
   if(!one('SELECT id FROM events WHERE id=? FOR UPDATE',[$id]))return null;
   $row=one("SELECT encode(content,'base64') AS content,alt FROM event_social_images WHERE event_id=? AND NOT optimized",[$id]);
   return $row?saveEventSocialImage($id,base64_decode($row['content']),false,$row['alt']):null;
  }));
 }
 for($slot=1;$slot<=HOME_BANNER_LIMIT;$slot++){
  $path=homeBannerImagePath($slot);
  if(!is_file($path))continue;
  $run('Testata '.$slot,fn()=>withHomeBannerImageLock($slot,function()use($slot,$path){
   clearstatcache(true,$path);
   if(!is_file($path))return null;
   $contents=portalImageContents($path);
   return homeBannerCompactData($path,$contents)===null?storeHomeBannerImage($slot,$contents):null;
  }));
 }
 fwrite(STDOUT,"Immagini elaborate: $updated; non ottimizzate: $failed.\n");
 exit($failed?1:0);
}catch(DomainException $exception){
 fwrite(STDERR,$exception->getMessage()."\n");
 exit(1);
}catch(Throwable $exception){
 fwrite(STDERR,'Eventizer: ottimizzazione interrotta ('.$exception::class.").\n");
 exit(1);
}
