<?php
declare(strict_types=1);
defined('AMV') || exit;

function eventSocialImage(int $id): ?array {
 return one('SELECT hash,alt FROM event_social_images WHERE event_id=?',[$id]);
}

function eventSocialImageUrl(int $id,string $hash,bool $absolute=false,bool $compact=false): string {
 $params=['e'=>$id,'v'=>substr($hash,0,12)];
 if($compact)$params['w']=800;
 return $absolute?productionUrl('social-image',$params):url('social-image',$params);
}

function saveEventSocialImage(int $id,?string $image,bool $remove,string $alt): bool {
 $optimized=false;
 if($remove)query('DELETE FROM event_social_images WHERE event_id=?',[$id]);
 elseif($image!==null){
  [$main,$small,$optimized]=optimizePortalImage($image,1200,800,true);
  query("INSERT INTO event_social_images(event_id,content,hash,alt,compact,optimized)
   VALUES(?,decode(?,'base64'),?,?,decode(?,'base64'),?)
   ON CONFLICT(event_id) DO UPDATE SET content=excluded.content,hash=excluded.hash,alt=excluded.alt,
   compact=excluded.compact,optimized=excluded.optimized",
   [$id,base64_encode($main),hash('sha256',$main),$alt,$small===null?null:base64_encode($small),(int)$optimized]);
 }
 else query('UPDATE event_social_images SET alt=? WHERE event_id=? AND alt<>?',[$alt,$id,$alt]);
 return $optimized;
}

function serveEventSocialImage(int $id,bool $preview=false): never {
 $event=event($id);
 if(!$preview&&!publicEventVisible($event))error(404,'Immagine non disponibile.');
 $column=id('w')===800?'coalesce(compact,content)':'content';
 $image=one("SELECT encode($column,'base64') AS content FROM event_social_images WHERE event_id=?",[$id]);
 if(!$preview&&isPublicProduction()&&!flag($event['test_only']))header('Cache-Control: public, max-age=300');
 if($image)outputPortalImage(base64_decode($image['content'],true));
 error(404,'Immagine non disponibile.');
}

function eventAbsoluteUrl(string $route,array $params): string {
 if(isPublicProduction())return productionUrl($route,$params);
 $host=$_SERVER['HTTP_HOST']??'';
 if(!preg_match('/\A(?:[a-z0-9.-]+|\[[0-9a-f:]+\])(?::[0-9]{1,5})?\z/i',$host))
  return url($route,$params);
 $scheme=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'?'https':'http';
 return $scheme.'://'.$host.url($route,$params);
}

function eventShareControls(array $event): string {
 $id=(int)$event['id'];
 $public=eventAbsoluteUrl('event',['e'=>$id]);
 $url=rawurlencode($public);
 $title=rawurlencode($event['title']);
 $targets=[
  'LinkedIn'=>['https://www.linkedin.com/sharing/share-offsite/?url='.$url,
   '<path fill="currentColor" fill-rule="evenodd" d="M3 2h18a1 1 0 0 1 1 1v18a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V3a1 1 0 0 1 1-1Zm4 3a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3ZM5.5 10v8.5h3V10h-3Zm5.5 0v8.5h3V14c0-1 .5-1.5 1.4-1.5 1 0 1.6.5 1.6 1.5v4.5h3v-5c0-2.4-1.3-3.7-3.4-3.7-1.3 0-2.2.5-2.6 1.2v-1h-3Z"/>'],
  'WhatsApp'=>['https://wa.me/?text='.$title.'%20'.$url,
   '<path d="M8 19.5 3 21l1.5-5A9 9 0 1 1 8 19.5Z"/><path fill="currentColor" stroke="none" d="M8 7c.5-.4 1-.3 1.3.2l1 1.8c.2.4 0 .8-.5 1.3.8 1.8 1.8 2.8 3.6 3.6.5-.6.9-.8 1.3-.6l1.9 1c.5.3.6.8.2 1.4-.5.8-1.4 1.3-2.5 1.1C10.6 16.1 8 13.5 7.2 9.9 7 8.7 7.3 7.7 8 7Z"/>'],
  'Telegram'=>['https://t.me/share/url?url='.$url.'&text='.$title,
   '<path fill="currentColor" fill-rule="evenodd" d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm5 5.5-2 10c-.1.5-.5.6-.9.3l-3-2.3-1.4 1.3c-.2.2-.4.1-.4-.2l.3-2.7 5.4-4.8c.2-.2 0-.4-.3-.2l-6.5 4.2L5.5 12c-.6-.2-.6-.6.1-.9l10.6-4.3c.5-.2 1 .1.8.7Z"/>'],
  'Mail'=>['mailto:?subject='.$title.'&body='.$url,
   '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>'],
 ];
 $tile=static fn(string $name,string $icon): string=>'<svg viewBox="0 0 24 24" aria-hidden=true>'.
  $icon.'</svg><span>'.h($name).'</span>';
 $html='<section id=condividi class="surface event-share" aria-labelledby=share-title data-share-event>'.
  '<h2 id=share-title>Condividi l’evento</h2><div class=event-share-actions>';
 foreach($targets as $name=>[$target,$icon])
  $html.='<a class="button secondary event-share-tile" href="'.h($target).'"'.
   ($name==='Mail'?'':' target=_blank rel="noopener noreferrer"').'>'.$tile($name,$icon).'</a>';
 return $html.'<button type=button class="button secondary event-share-tile" data-copy-event hidden>'.
  $tile('Copia link','<path d="m10 14 4-4m-5 2-3 3a3 3 0 0 0 4 4l3-3m-2-8 3-3a3 3 0 0 1 4 4l-3 3"/>').'</button></div>'.
  '<label data-share-link>Link dell’evento<input type=url readonly value="'.h($public).'"></label>'.
  '<p role=status data-share-status hidden></p></section>';
}
