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
  in_array($route,['participant-profile','participant-email-preference','participant-sponsor-preferences','participant-sharing'],true)=>'profile',
  in_array($route,['participant-login','participant-register','participant-code','participant-activate','participant-staff'],true)=>'login',
  str_starts_with($route,'participant-')=>'my-events',
  default=>'',
 };
}

function portalNavigation(?string $identity,?array $staff): string {
 global $area;
 $nav=primaryNavLink('catalog','Eventi','events');
 if(!$identity&&!$staff)return $nav.primaryNavLink('participant-login','Accedi','login',['origine'=>'menu']);
 if($identity)$nav.=primaryNavLink('participant-home','I miei eventi','my-events');
 if($staff)$nav.=standard()?staffNavigation($identity??strtolower(trim($staff['email']))):primaryNavLink('desk','Desk','desk',['e'=>$_SESSION['pin_event']]);
 if($identity)$nav.=primaryNavLink('participant-profile','Profilo','profile');
 $logout=$area==='public'?post('participant-logout'):post('logout',['area'=>$area]);
 return $nav.$logout.button('Esci','secondary').'</form>';
}

function portalAreaNavigation(?array $staff): string {
 global $area,$route;
 if(!$staff)return '';
 $eventId=id('e');
 $event=$eventId?['e'=>$eventId]:[];
 $items=match($area){
  'admin'=>standard()&&flag($staff['admin'])&&$route!=='admin-login'?[
   ['admin','Gestione eventi'],['admin-users','Utenti e ruoli'],['admin-appearance','Aspetto del portale'],
   ['admin-campaigns','Comunicazioni'],['admin-mail','Servizio email'],
  ]:[],
  'desk'=>in_array($route,['desk-login','desk-account'],true)?[]:($event?[
   ['desk','Accoglienza',$event],['desk-scan','Scansiona QR',$event],['desk-queue','Coda di stampa',$event],
   ['desk-batches','Lotti di stampa',$event],
  ]:(standard()?[['desk-index','Postazioni']]:[])),
  'sponsor'=>standard()?array_values(array_filter([
   ['sponsor-index','Eventi sponsor'],
   $event?['sponsor-event','Stand dell’evento',$event]:null,
   str_starts_with($route,'stand')&&id('s')?['stand','Rubrica dello stand',$event+['s'=>id('s')]]:null,
  ])):[],
  default=>[],
 };
 if(!$items)return '';
 $labels=['admin'=>'Amministrazione','desk'=>'Desk','sponsor'=>'Sponsor'];
 $html='<div class=area-subnav><nav class=wrap aria-label="Navigazione '.h($labels[$area]).'">';
 foreach($items as $item){
  [$destination,$label]=$item;
  $current=$route===$destination?' aria-current=page':'';
  $html.='<a href="'.h(url($destination,$item[2]??[])).'"'.$current.'>'.h($label).'</a>';
 }
 return $html.'</nav></div>';
}
