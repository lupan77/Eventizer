<?php
declare(strict_types=1);
defined('AMV') || exit;

function primaryNavLink(string $route,string $label,string $section,array $params=[]): string {
 return '<a href="'.h(url($route,$params)).'"'.($section===primaryNavSection()?' class=nav-accent aria-current=true':'').'>'.h($label).'</a>';
}

function primaryNavSection(): string {
 global $area,$route;
 if(in_array($area,['desk','sponsor','admin'],true))return $area;
 return match(true){
  in_array($route,['home','catalog','event','participant-enrol'],true)=>'events',
  in_array($route,['participant-profile','participant-email-preference','participant-sponsor-preferences','participant-sharing','participant-oidc-link-start','participant-oidc-link-confirm','participant-oidc-unlink'],true)=>'profile',
  in_array($route,['participant-login','participant-register','participant-code','participant-oidc-register','participant-activate','participant-staff','participant-password-reset','participant-password-code','participant-operating-password','participant-operating-password-code'],true)=>'login',
  str_starts_with($route,'participant-')=>'my-events',
  default=>'',
 };
}

function portalNavigation(?string $identity,?array $staff): string {
 global $area;
 $nav=primaryNavLink('catalog','Eventi','events');
 if(!$identity&&!$staff)return $nav.primaryNavLink('participant-login','Accedi','login',['origine'=>'menu']);
 if($identity)$nav.=primaryNavLink('participant-home','I miei eventi','my-events');
 if($staff){
  if(isset($_SESSION['operator_scope'])){
   [$section,$eventId]=$_SESSION['operator_scope'];
   $nav.=primaryNavLink($section==='desk'?'desk':'sponsor-event',ucfirst($section),$section,['e'=>$eventId]);
  }else $nav.=standard()?staffNavigation($identity??strtolower(trim($staff['email']))):
   primaryNavLink('desk','Desk','desk',['e'=>$_SESSION['pin_event']]);
 }
 if($identity)$nav.=primaryNavLink('participant-profile','Profilo','profile');
 $logout=$area==='public'?post('participant-logout'):post('logout',['area'=>$area,'e'=>isset($_SESSION['operator_scope'])?id('e'):null]);
 return $nav.$logout.button('Esci','secondary').'</form>';
}

function portalAreaNavigation(?array $staff): string {
 global $area,$route;
 if(!$staff)return '';
 $eventId=id('e');
 $event=$eventId?['e'=>$eventId]:[];
 $items=match($area){
  'admin'=>standard()&&flag($staff['admin'])&&$route!=='admin-login'?[
   ['admin','Gestione eventi'],['admin-users','Utenti e ruoli'],['admin-authentication','Autenticazione'],['admin-appearance','Aspetto del portale'],
   ['admin-campaigns','Comunicazioni'],['admin-reports','Report'],['admin-backup','Backup'],
  ]:[],
  'desk'=>!empty($GLOBALS['desk_archive_view'])?[['desk-index','Postazioni'],['desk','Consulta archivio',$event]]:
   (in_array($route,['desk-login','desk-account'],true)?[]:($event?[
   ['desk-fast','Scansiona QR',$event],
   ['desk','Cerca partecipante',$event+['vista'=>'registrazione']],
   ['desk-arrival','Nuovo arrivo',$event],
   ['desk-queue','Coda badge',$event],
  ]:(standard()?[['desk-index','Postazioni']]:[]))),
  'sponsor'=>standard()?array_values(array_filter([
   ['sponsor-index','Eventi Sponsor'],
   $event?['sponsor-event','Stand dell’evento',$event]:null,
   isset($GLOBALS['stand_navigation'])?['stand-config','Configurazione',$GLOBALS['stand_navigation']]:null,
  ])):[],
  default=>[],
 };
 if(isset($_SESSION['operator_scope']))
  $items=array_values(array_filter($items,fn($item)=>$item[0]!=='desk-index'));
 if(!$items)return '';
 $labels=['admin'=>'Amministrazione','desk'=>'Desk','sponsor'=>'Sponsor'];
 $html='<div class=area-subnav><nav class=wrap aria-label="Navigazione '.h($labels[$area]).'">';
 foreach($items as $item){
  [$destination,$label]=$item;
  $active=$route===$destination||($destination==='desk-fast'&&$route==='desk-scan')||
   ($destination==='sponsor-event'&&isset($GLOBALS['stand_navigation'])&&$route!=='stand-config')||
   ($destination==='admin-backup'&&str_starts_with($route,'admin-backup-'))||
   ($destination==='admin-campaigns'&&(str_starts_with($route,'admin-campaign')||$route==='admin-mail'))||
   ($destination==='desk-queue'&&in_array($route,['desk-batches','badge'],true));
  $html.='<a href="'.h(url($destination,$item[2]??[])).'"'.
   ($active?' aria-current=page':'').'>'.h($label).'</a>';
 }
 return $html.'</nav></div>';
}

function adminEventTab(mixed $tab): string {
 return in_array($tab,['iscrizioni','agenda','desk','sponsor','pubblicazione'],true)?$tab:'panoramica';
}

function adminEventNavigation(?array $staff): string {
 global $area,$route;
 $id=id('e');
 if($area!=='admin'||!$id||!$staff||!standard()||
  (!flag($staff['admin'])&&($GLOBALS['authorized_management_event']??null)!==$id))return '';
 $active=match($route){
  'admin-event'=>adminEventTab($_POST['editor_tab']??$_GET['scheda']??null),
  'admin-registrations','admin-attendance','admin-participants','admin-cancelled','admin-registration-links','admin-event-waitlist','admin-event-report'=>'iscrizioni',
  'admin-agenda'=>'agenda',
  'admin-desk-stations','admin-gamification'=>'panoramica',
  'admin-sponsors','admin-sponsor-edit','admin-sponsor-log'=>'sponsor',
  'admin-event-preview','admin-archive','admin-complete','admin-delete'=>'pubblicazione',
  'admin-event-referral'=>'referral',
  default=>null,
 };
 if($active===null)return '';
 $html='<nav class=section-tabs aria-label="Sezioni dell’evento" data-admin-event-tabs>';
 foreach(['panoramica'=>'Panoramica','iscrizioni'=>'Iscrizioni','agenda'=>'Agenda','desk'=>'Desk',
  'sponsor'=>'Sponsor','pubblicazione'=>'Pubblicazione'] as $tab=>$label)
  $html.='<a href="'.h(url('admin-event',['e'=>$id,'scheda'=>$tab])).'" data-event-tab='.$tab.
   ($tab===$active?' aria-current=page':'').'>'.h($label).'</a>';
 return $html.'<a href="'.h(url('admin-event-referral',['e'=>$id])).'"'.
  ($active==='referral'?' aria-current=page':'').'>Referral</a></nav>';
}
