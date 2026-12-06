<?php
declare(strict_types=1);
defined('AMV') || exit;

function eventSocialImage(int $id): ?array {
 return one('SELECT hash,alt FROM event_social_images WHERE event_id=?',[$id]);
}

function saveEventSocialImage(int $id,?string $image,bool $remove,string $alt): void {
 if($remove)query('DELETE FROM event_social_images WHERE event_id=?',[$id]);
 elseif($image!==null)query("INSERT INTO event_social_images(event_id,content,hash,alt) VALUES(?,decode(?,'base64'),?,?)
  ON CONFLICT(event_id) DO UPDATE SET content=excluded.content,hash=excluded.hash,alt=excluded.alt",
  [$id,base64_encode($image),hash('sha256',$image),$alt]);
 else query('UPDATE event_social_images SET alt=? WHERE event_id=? AND alt<>?',[$alt,$id,$alt]);
}

function serveEventSocialImage(int $id,bool $preview=false): never {
 $event=event($id);
 if(!$preview&&!publicEventVisible($event))error(404,'Immagine non disponibile.');
 $image=one("SELECT encode(content,'base64') AS content FROM event_social_images WHERE event_id=?",[$id]);
 if(!$preview&&isPublicProduction()&&!flag($event['test_only']))header('Cache-Control: public, max-age=300');
 if($image)outputPortalImage(base64_decode($image['content'],true));
 error(404,'Immagine non disponibile.');
}

function shareEventUrl(int $id): string {
 if(isPublicProduction())return productionUrl('event',['e'=>$id]);
 $host=$_SERVER['HTTP_HOST']??'';
 if(!preg_match('/\A(?:[a-z0-9.-]+|\[[0-9a-f:]+\])(?::[0-9]{1,5})?\z/i',$host))
  return productionUrl('event',['e'=>$id]);
 $scheme=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'?'https':'http';
 return $scheme.'://'.$host.url('event',['e'=>$id]);
}

function eventShareControls(array $event,?array $social): string {
 $id=(int)$event['id'];
 $public=shareEventUrl($id);
 $image=$social?url('social-image',['e'=>$id,'v'=>substr($social['hash'],0,12)]):
  (eventHasCover($event)?url('cover',['e'=>$id]):asset('global-azure.jpg'));
 $url=rawurlencode($public);
 $title=rawurlencode($event['title']);
 $targets=[
  'LinkedIn'=>'https://www.linkedin.com/sharing/share-offsite/?url='.$url,
  'WhatsApp'=>'https://wa.me/?text='.$title.'%20'.$url,
  'Telegram'=>'https://t.me/share/url?url='.$url.'&text='.$title,
 ];
 $html='<section id=condividi class="surface event-share" aria-labelledby=share-title data-share-event data-share-url="'.h($public).
  '" data-share-title="'.h($event['title']).'" data-share-image="'.h($image).'"><h2 id=share-title>Condividi l’evento</h2><div class=row>';
 foreach($targets as $name=>$target)
  $html.='<a class="button secondary" href="'.h($target).'" target=_blank rel="noopener noreferrer">'.h($name).'</a>';
 return $html.'<button type=button class=secondary data-copy-event hidden>Copia link</button></div>'.
  '<details data-instagram><summary>Instagram</summary><p>Condividi l’immagine con l’app Instagram, se disponibile. Per una Storia, incolla il link dell’evento nell’adesivo Link.</p>'.
  '<div class=row><button type=button data-share-image-button hidden>Condividi immagine</button>'.
  '<a href="'.h($image).'" download>Scarica immagine</a></div>'.
  '<label>Link dell’evento<input type=url readonly value="'.h($public).'"></label></details>'.
  '<p role=status data-share-status hidden></p></section>';
}
