<?php
declare(strict_types=1);
defined('AMV') || exit;
require_once __DIR__.'/wallet.php';

function badgeCode(string $value): ?string {
 $code=strtolower(trim($value));
 return preg_match('/\A[0-9a-f]{32}\z/',$code)?$code:null;
}

function ticketPng(string $badge): string {
 if(badgeCode($badge)===null)throw new DomainException('Codice biglietto non valido.');
 return qrPng($badge);
}

function qrPng(string $data,int $scale=8): string {
 require_once __DIR__.'/third-party/qrcode-generator/qrcode.php';
 $qr=QRCode::getMinimumQRCode($data,QR_ERROR_CORRECT_LEVEL_M);
 $modules=$qr->getModuleCount();
 $margin=4*$scale;
 $width=$modules*$scale+2*$margin;
 $edge=str_repeat("\xff",$margin);
 $blank="\0".str_repeat("\xff",$width);
 $pixels=str_repeat($blank,$margin);
 for($row=0;$row<$modules;$row++){
  $line="\0".$edge;
  for($column=0;$column<$modules;$column++)
   $line.=str_repeat($qr->isDark($row,$column)?"\0":"\xff",$scale);
  $pixels.=str_repeat($line.$edge,$scale);
 }
 $pixels.=str_repeat($blank,$margin);
 $chunk=static fn(string $type,string $data)=>pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
 return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',$width,$width,8,0,0,0,0)).
  $chunk('IDAT',gzcompress($pixels,6)).$chunk('IEND','');
}

function queueRegistrationNotice(array $event,array $account,string $badge,bool $resend=false): int {
 $details=$event['title']."\n".formatEventTime($event['start_at'])."\n".eventAddress($event);
 $body="La tua iscrizione è confermata.\n\n".$details."\n\nMostra il QR di questa email al desk per il check-in.";
 $expires=strtotime($event['end_at']);
 if($resend)$expires=max($expires,time()+86400);
 $id=enqueuePortalMail('live','registration',$account['email'],$resend?'Il tuo biglietto | Eventizer':'Iscrizione confermata | Eventizer',
  $body,$expires,['badge'=>$badge,'event_id'=>(int)$event['id']]);
 if(!$resend)
  queueEventContactNotice($event,$account,'registration','Nuova iscrizione | Eventizer',
   "Un partecipante si è iscritto all’evento.\n\n".$details,$expires);
 return $id;
}

function ticketStillValid(array $ticket): bool {
 $args=[$ticket['event_id'],$ticket['badge']];
 if(isset($ticket['reminder_start'])){
  return one('SELECT 1 FROM people p JOIN events e ON e.id=p.event_id
   WHERE p.event_id=? AND p.badge=? AND p.eligible AND p.registered AND p.checked_in IS NULL
   AND e.published AND NOT e.archived AND NOT e.manually_completed AND e.reminder_days IS NOT NULL AND e.start_at=?',
   [...$args,$ticket['reminder_start']])!==null;
 }
 return one('SELECT 1 FROM people WHERE event_id=? AND badge=? AND eligible AND registered',$args)!==null;
}
