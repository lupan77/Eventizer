<?php
declare(strict_types=1);
defined('AMV') || exit;

function deskScan(array $event,bool $isPost): void {
 $id=(int)$event['id'];
 $params=['e'=>$id];
 $notice='';$person=null;
 if($isPost){
  $code=badgeCode(field('code',100));
  if(!$code){
   http_response_code(400);
   $notice='<p class=alert role=alert>Codice QR Eventizer non valido.</p>';
  }elseif(($_POST['confirm']??null)==='1'){
   [$person,$recorded]=atomic(function()use($id,$code){
    lockOpenDesk($id);
    $person=deskScannedPerson($id,$code,true);
    if(!$person||$person['checked_in']!==null)return [$person,false];
    $person['checked_in']=one('UPDATE people SET checked_in=clock_timestamp() WHERE id=? RETURNING checked_in',[$person['id']])['checked_in'];
    audit('desk-checkin',$id);
    return [$person,true];
   });
   if($person)$notice='<p class=notice role=status>'.($recorded?'Presenza registrata.':'Presenza già registrata.').'</p>';
  }else{
   $person=deskScannedPerson($id,$code);
   if($person&&$person['checked_in']!==null)$notice='<p class=notice role=status>Presenza già registrata.</p>';
  }
  if($code&&!$person){
   http_response_code(404);
   $notice='<p class=alert role=alert>Biglietto non valido per questo evento. Controlla l’evento o lo stato dell’iscrizione.</p>';
  }
 }
 $body=heading('Scansiona QR',$event['title']).'<section class="surface setup desk-scan">'.$notice;
 if($person){
  $body.='<h2>'.h($person['first_name'].' '.$person['last_name']).'</h2>'.
   '<p>'.h(implode(' · ',array_filter([$person['email'],$person['company'],$person['job']]))).'</p>';
  if($person['checked_in']===null){
   $body.=post('desk-scan',$params).'<input type=hidden name=code value="'.h($code).'">'.
    '<button name=confirm value=1>Registra check-in</button></form>';
  }else{
   $body.='<p class=muted>'.h(formatEventTime($person['checked_in'])).'</p>'.
    post('badge',$params+['person'=>$person['id']]).button('Apri etichetta','secondary').'</form>';
  }
  $body.='<p>'.a('desk-scan','Scansiona un altro QR',$params,'button').'</p>';
 }else{
  $body.=deskScannerControls($id);
 }
 page('Scansiona QR',$body.'</section>');
}

function deskScannerControls(int $id,bool $inline=false): string {
 return '<button type=button id=camera-start>Apri fotocamera</button>'.
   '<video id=camera-video hidden playsinline muted></video><p id=camera-status role=status></p>'.
   ($inline?'':'<p class=muted>Con il lettore collegato, seleziona il campo e scansiona il QR.</p>').
   post('desk-scan',['e'=>$id]).in('Codice biglietto','code','','text',true,
    'id=badge-code maxlength=32 autocomplete=off autocapitalize=none spellcheck=false data-submit-scan'.($inline?' data-no-autofocus':'')).
   button('Verifica biglietto').'</form>'.
   '<script defer src="'.h(asset('jsqr.js')).'"></script><script defer src="'.h(asset('scanner.js').'?v=3').'"></script>';

}

function deskScannedPerson(int $eventId,string $badge,bool $lock=false): ?array {
 return one('SELECT id,first_name,last_name,email,company,job,checked_in FROM people
  WHERE event_id=? AND badge=? AND eligible'.($lock?' FOR UPDATE':''),[$eventId,$badge]);
}
