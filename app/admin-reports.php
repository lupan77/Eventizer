<?php
declare(strict_types=1);
defined('AMV') || exit;

function adminReports(): void {
 $events=rows('SELECT id,title,start_at,archived,test_only FROM events
  WHERE NOT CAST(? AS boolean) OR test_only ORDER BY archived,start_at DESC,id',[(int)flag(me()['test_only'])]);
 $body=heading('Report','Amministrazione').
  '<section class=surface><h2>Iscritti al portale</h2>'.
  '<p>Esporta tutti i profili del portale, con dati anagrafici, stato della verifica e preferenze per gli aggiornamenti. Le credenziali non sono incluse.</p>'.
  a('admin-reports-portal-csv','Scarica CSV iscritti al portale',[],'button').'</section>'.
  '<section class=surface><h2>Iscritti a un evento</h2>'.
  '<p>Il CSV include iscritti presenti, assenti e cancellati, con data e ora dell’annullamento e risposte facoltative ancora conservate. '.
  'Prima della fine dell’evento, chi non ha fatto check-in risulta in attesa.</p>';
 if(!$events){page('Report',$body.'<p class=muted>Nessun evento disponibile.</p></section>');return;}
 $body.='<form method=get action="'.h(url('admin-reports-event-csv')).'"><label>Evento<select name=e required>'.
  '<option value="">Seleziona un evento</option>';
 foreach($events as $event){
  $label=$event['title'].' · '.formatEventTime($event['start_at']).
   (flag($event['archived'])?' · Archiviato':'').(flag($event['test_only'])?' · Test':'');
  $body.='<option value="'.h($event['id']).'">'.h($label).'</option>';
 }
 page('Report',$body.'</select></label>'.button('Scarica CSV iscritti all’evento').'</form></section>');
}

function exportAdminPortalProfiles(): never {
 $profiles=query("SELECT a.id,a.first_name,a.last_name,a.email,a.company,a.job,a.linkedin,
  CASE WHEN EXISTS (SELECT 1 FROM portal_account_photos photo WHERE photo.account_id=a.id) THEN 'Sì' ELSE 'No' END AS photo,
  CASE WHEN a.email_unverified THEN 'No' ELSE 'Sì' END AS verified,
  CASE WHEN NOT a.email_unverified THEN a.verified_at END AS verified_at,
  CASE WHEN a.announcements THEN 'Sì' ELSE 'No' END AS announcements,a.preference_at,
  CASE WHEN a.test_only THEN 'Test' ELSE 'Reale' END AS scope
  FROM portal_accounts a WHERE NOT CAST(? AS boolean) OR a.test_only
  ORDER BY lower(a.last_name),lower(a.first_name),a.identity_email,a.id",[(int)flag(me()['test_only'])]);
 audit('export profili portale');
 $data=(function()use($profiles){
  foreach($profiles as $row){
   foreach(['verified_at','preference_at'] as $date)
    $row[$date]=$row[$date]===null?'':formatEventTime($row[$date]);
   yield $row;
  }
 })();
 csv('iscritti-portale-eventizer.csv',['ID profilo','Nome','Cognome','Email','Azienda','Ruolo','URL LinkedIn','Foto presente',
  'Email verificata','Data e ora verifica email','Aggiornamenti eventi','Data e ora modifica preferenza','Tipo profilo'],$data);
}
