<?php
declare(strict_types=1);
defined('AMV') || exit;

function deskScan(array $event,bool $isPost): void {
 $id=(int)$event['id'];
 $result='';
 if($isPost){
  $code=badgeCode(field('code',100));
  $scan=$code?atomic(function()use($id,$code){
   lockOpenDesk($id);
   $person=one('SELECT p.id,'.eventPersonKey().' AS person_key FROM people p
    LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.event_id=? AND p.badge=? AND p.eligible',[$id,$code]);
   if(!$person)return null;
   $outcome=recordDeskQueuedScan($id,['person'=>$person['id'],'hash'=>hash('sha256',$code)]);
   if($outcome==='invalid')return null;
   $badge=one('SELECT id,first_name,last_name,delivered,printed,print_owner FROM ('.deskBadgePeople().')
    badge_people WHERE person_key=?',[$id,$person['person_key']]);
   return $badge?[$badge,$outcome]:null;
  }):null;
  if(!$scan){
   http_response_code($code?404:400);
   $result='<p class=alert role=alert>'.($code?'Biglietto non valido per questo evento.':'Codice QR Eventizer non valido.').'</p>';
  }else{
   [$person,$outcome]=$scan;
   $status=$person['delivered']?'Badge già consegnato.':($person['printed']?'Stampa già confermata.':
    ($person['print_owner']?'Badge in lavorazione.':'Badge in coda di stampa.'));
   $result='<section class=surface><h2>'.h($person['first_name'].' '.$person['last_name']).'</h2>'.
    '<p role=status>'.($outcome==='recorded'?'Presenza registrata. ':'Presenza già registrata. ').$status.'</p>'.
    deskPrintButton($id,(int)$person['id'],$outcome==='duplicate').'</section>';
  }
 }
 page('Scansiona QR',heading('Scansiona QR',$event['title']).$result.deskScanner(deskReaderForm($id)));
}

function deskScanner(string $form): string {
 return '<section class="surface setup desk-scan"><button type=button id=camera-start>Apri fotocamera</button>'.
  '<video id=camera-video hidden playsinline muted></video><p id=camera-status role=status></p>'.
  $form.'</section><script defer src="'.h(asset('jsqr.js')).'"></script>'.
  '<script defer src="'.h(asset('scanner.js?v=4')).'"></script>';
}

function deskReaderForm(int $id): string {
 return post('desk-scan',['e'=>$id]).deskBadgeCodeInput().button('Registra QR').'</form>';
}

function deskBadgeCodeInput(): string {
 return in('Codice biglietto','code','','text',true,
  'id=badge-code maxlength=32 autocomplete=off autocapitalize=none spellcheck=false data-submit-scan');
}

function deskPrintButton(int $eventId,int $person,bool $reprint=false): string {
 return post('badge',['e'=>$eventId,'person'=>$person,'stampa'=>1]).button($reprint?'Ristampa badge':'Stampa badge').'</form>';
}
