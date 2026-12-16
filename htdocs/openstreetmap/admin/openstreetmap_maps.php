<?php
/* Copyright (C) 2008-2011 Laurent Destailleur  <eldy@users.sourceforge.net>
 */

/**
 *	    \file       htdocs/openstreetmap/admin/openstreetmap_maps.php
 *      \ingroup    openstreetmap
 *      \brief      Setup page for openstreetmap module (Maps)
 */

// Load Dolibarr environment
$res=0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (! $res && ! empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) $res=@include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp=empty($_SERVER['SCRIPT_FILENAME'])?'':$_SERVER['SCRIPT_FILENAME'];$tmp2=realpath(__FILE__); $i=strlen($tmp)-1; $j=strlen($tmp2)-1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i]==$tmp2[$j]) { $i--; $j--; }
if (! $res && $i > 0 && file_exists(substr($tmp, 0, ($i+1))."/main.inc.php")) $res=@include substr($tmp, 0, ($i+1))."/main.inc.php";
if (! $res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i+1)))."/main.inc.php")) $res=@include dirname(substr($tmp, 0, ($i+1)))."/main.inc.php";
// Try main.inc.php using relative path
if (! $res && file_exists("../../main.inc.php")) $res=@include "../../main.inc.php";
if (! $res && file_exists("../../../main.inc.php")) $res=@include "../../../main.inc.php";
if (! $res) die("Include of main fails");
/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 * @var Societe $mysoc
 */

require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
dol_include_once("/openstreetmap/lib/openstreetmap.lib.php");
dol_include_once("/openstreetmap/lib/routing.lib.php");

if (!$user->admin) {
	accessforbidden();
}

$langs->loadLangs(array("admin", "other", "errors", "openstreetmap@openstreetmap"));

$action = GETPOST('action', 'aZ09');
$actionsave = GETPOST('save', 'alpha');

// Constants set with an on/off switch
$switchconsts = array('OPENSTREETMAP_ENABLE_MAPS', 'OPENSTREETMAP_ENABLE_MAPS_CONTACTS', 'OPENSTREETMAP_MENU_MAP_CONTACTS', 'OPENSTREETMAP_ENABLE_MAPS_MEMBERS');


/*
 * Actions
 */

// Links of the on/off switches when Ajax is disabled (with Ajax, the switch saves the constant itself)
if (preg_match('/^(set|del)_([A-Z0-9_]+)$/', $action, $reg) && in_array($reg[2], $switchconsts)) {
	if ($reg[1] == 'set') {
		$result = dolibarr_set_const($db, $reg[2], '1', 'chaine', 0, '', $conf->entity);
	} else {
		$result = dolibarr_del_const($db, $reg[2], $conf->entity);
	}
	if ($result > 0) {
		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("Error"), null, 'errors');
	}
}

if ($actionsave) {
	$db->begin();

	$res=0;
	$res+=dolibarr_set_const($db, 'OPENSTREETMAP_MAPS_ZOOM_LEVEL', (string) max(2, min(18, GETPOSTINT('OPENSTREETMAP_MAPS_ZOOM_LEVEL') ? GETPOSTINT('OPENSTREETMAP_MAPS_ZOOM_LEVEL') : 15)), 'chaine', 0, '', $conf->entity);
	$directions = GETPOST('OPENSTREETMAP_DIRECTIONS', 'aZ09');
	$res+=dolibarr_set_const($db, 'OPENSTREETMAP_DIRECTIONS', (in_array($directions, array('osm', 'graphhopper', 'google', 'none')) ? $directions : 'osm'), 'chaine', 0, '', $conf->entity);
	$directionsfrom = GETPOST('OPENSTREETMAP_DIRECTIONS_FROM', 'aZ09');
	$res+=dolibarr_set_const($db, 'OPENSTREETMAP_DIRECTIONS_FROM', (in_array($directionsfrom, array('auto', 'company', 'device')) ? $directionsfrom : 'auto'), 'chaine', 0, '', $conf->entity);
	$mapview = GETPOST('OPENSTREETMAP_MAP_VIEW', 'aZ09');
	$res+=dolibarr_set_const($db, 'OPENSTREETMAP_MAP_VIEW', (array_key_exists($mapview, openstreetmap_map_view_choices()) ? $mapview : 'city'), 'chaine', 0, '', $conf->entity);
	$level = GETPOSTINT('OPENSTREETMAP_MUNICIPALITY_LEVEL');
	$res+=($level >= 3 && $level <= 11 ? dolibarr_set_const($db, 'OPENSTREETMAP_MUNICIPALITY_LEVEL', (string) $level, 'chaine', 0, '', $conf->entity) : (dolibarr_del_const($db, 'OPENSTREETMAP_MUNICIPALITY_LEVEL', $conf->entity) >= 0 ? 1 : 0));
	// Routing server: an URL in https, or "none"; empty = default server
	$routingurl = trim(GETPOST('OPENSTREETMAP_ROUTING_URL', 'alphanohtml'));
	if ($routingurl !== '' && dol_strtolower($routingurl) != 'none' && !preg_match('/^https:\/\/[^\s\'"<>]+$/i', $routingurl)) {
		setEventMessages($langs->trans("OpenStreetMapErrorUrlMustBeHttps", 'OPENSTREETMAP_ROUTING_URL'), null, 'errors');
	} elseif ($routingurl === '') {
		$res+=(dolibarr_del_const($db, 'OPENSTREETMAP_ROUTING_URL', $conf->entity) >= 0 ? 1 : 0);
	} else {
		$res+=dolibarr_set_const($db, 'OPENSTREETMAP_ROUTING_URL', $routingurl, 'chaine', 0, '', $conf->entity);
	}

	if ($res == 6) {
		$db->commit();
		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
		// Company (start of the routes) and limits of the first view: searched now, so the map never waits for them
		$mapview = getDolGlobalString('OPENSTREETMAP_MAP_VIEW', 'city');
		if ($mapview != 'all' || (openstreetmap_routes_enabled() && getDolGlobalString('OPENSTREETMAP_DIRECTIONS_FROM', 'auto') != 'device')) {
			$companypoint = openstreetmap_company_point($db, 0);
			if (isset($companypoint['lat']) && $mapview == 'country') {
				openstreetmap_country_bbox($mysoc->country_code, (float) $companypoint['lat'], (float) $companypoint['lon'], 0);
			} elseif (isset($companypoint['lat']) && $mapview == 'municipality') {
				openstreetmap_municipality((float) $companypoint['lat'], (float) $companypoint['lon'], 0);
			}
		}
	} else {
		$db->rollback();
		setEventMessages($langs->trans("Error"), null, 'errors');
	}
}


/*
 * View
 */

$form=new Form($db);

$help_url='EN:Module_OpenStreetMap_EN|FR:Module_OpenStreetMap|ES:Modulo_OpenStreetMap';
llxHeader('', $langs->trans("OpenStreetMapSetup"), $help_url);

$linkback='<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.img_picto($langs->trans("BackToModuleList"), 'fa-arrow-left', 'class="pictofixedwidth"').'<span class="hideonsmartphone">'.$langs->trans("BackToModuleList").'</span></a>';
print load_fiche_titre($langs->trans("OpenStreetMapSetup"), $linkback, 'setup');

$head=openstreetmapadmin_prepare_head();

print '<form name="openstreetmapconfig" action="'.$_SERVER["PHP_SELF"].'" method="post">';
print '<input type="hidden" name="token" value="'.newToken().'">';

print dol_get_fiche_head($head, 'maps', $langs->trans("OpenStreetMapTools"), -1);

print '<div class="neutral">';

print $langs->trans("OpenStreetMapEnableThisToolThirdParties").': ';
if (isModEnabled('societe')) {
	print ajax_constantonoff('OPENSTREETMAP_ENABLE_MAPS', array(), null, 0, 0, 1);	// Reload to show the change of the menu
} else print $langs->trans("ModuleMustBeEnabledFirst", $langs->transnoentitiesnoconv("Module1Name"));
print '<br><br>';

print $langs->trans("OpenStreetMapEnableThisToolContacts").': ';
if (isModEnabled('societe')) {
	print ajax_constantonoff('OPENSTREETMAP_ENABLE_MAPS_CONTACTS', array(), null, 0, 0, 1);
} else print $langs->trans("ModuleMustBeEnabledFirst", $langs->transnoentitiesnoconv("Module1Name"));
print '<br><br>';

print $langs->trans("OpenStreetMapMenuMapContacts").': ';
if (isModEnabled('societe')) {
	print ajax_constantonoff('OPENSTREETMAP_MENU_MAP_CONTACTS', array(), null, 0, 0, 1);
	print ' <span class="opacitymedium small">'.$langs->trans("OpenStreetMapMenuMapContactsDesc").'</span>';
} else print $langs->trans("ModuleMustBeEnabledFirst", $langs->transnoentitiesnoconv("Module1Name"));
print '<br><br>';

print $langs->trans("OpenStreetMapEnableThisToolMembers").': ';
if (isModEnabled('member') || !empty($conf->modules['adherent'])) {	// 'member' is known by isModEnabled() only on recent versions
	print ajax_constantonoff('OPENSTREETMAP_ENABLE_MAPS_MEMBERS', array(), null, 0, 0, 1);
} else print $langs->trans("ModuleMustBeEnabledFirst", $langs->transnoentitiesnoconv("Module310Name"));
print '<br><br>';

// First view of the map of all objects
print $langs->trans("OpenStreetMapView").': ';
print $form->selectarray('OPENSTREETMAP_MAP_VIEW', openstreetmap_map_view_choices(), getDolGlobalString('OPENSTREETMAP_MAP_VIEW', 'city'), 0, 0, 0, '', 0, 0, 0, '', 'minwidth200');
print ' <span class="opacitymedium small">'.$langs->trans("OpenStreetMapViewDesc").'</span>';
$viewnow = openstreetmap_map_view($db);
if (getDolGlobalString('OPENSTREETMAP_MAP_VIEW', 'city') != 'all' && $viewnow['mode'] == 'all') {
	print '<br><span class="warning small">'.$langs->trans("OpenStreetMapViewNoCompany").'</span>';
} elseif ($viewnow['mode'] == 'country' && $viewnow['bbox'] === null) {
	print '<br><span class="opacitymedium small">'.$langs->trans("OpenStreetMapViewNoCountry").'</span>';
}
// Level of the municipalities: by country, or one of the areas found around the company
$areas = ($viewnow['lat'] !== null ? openstreetmap_view_areas((float) $viewnow['lat'], (float) $viewnow['lon'], 1) : null);
$levels = array(0 => $langs->trans("OpenStreetMapViewLevelAuto", openstreetmap_municipality_level($mysoc->country_code)));
foreach ((is_array($areas) ? $areas : array()) as $arealevel => $area) {
	if ($arealevel > 2) {
		$levels[$arealevel] = $langs->trans("OpenStreetMapViewLevel", $area['name'], $arealevel);
	}
}
print '<br>'.$langs->trans("OpenStreetMapViewMunicipalityLevel").': ';
print $form->selectarray('OPENSTREETMAP_MUNICIPALITY_LEVEL', $levels, getDolGlobalInt('OPENSTREETMAP_MUNICIPALITY_LEVEL'), 0, 0, 0, '', 0, 0, 0, '', 'minwidth200');
print ' <span class="opacitymedium small">'.$langs->trans("OpenStreetMapViewMunicipalityLevelDesc").'</span>';
if ($viewnow['mode'] == 'municipality') {
	$municipality = openstreetmap_municipality((float) $viewnow['lat'], (float) $viewnow['lon'], 1);
	if ($municipality) {
		print '<br><span class="opacitymedium small">'.$langs->trans("OpenStreetMapViewMunicipalityFound", $municipality['name']).'</span>';
	} else {
		print '<br><span class="opacitymedium small">'.$langs->trans("OpenStreetMapViewNoMunicipality").'</span>';
	}
}
print '<br>';

print $langs->trans("OpenStreetMapZoomLevel", 2, 18).': ';
print '<input class="flat" name="OPENSTREETMAP_MAPS_ZOOM_LEVEL" id="OPENSTREETMAP_MAPS_ZOOM_LEVEL" value="'.(GETPOSTISSET("OPENSTREETMAP_MAPS_ZOOM_LEVEL") ? GETPOST("OPENSTREETMAP_MAPS_ZOOM_LEVEL", 'int') : getDolGlobalInt('OPENSTREETMAP_MAPS_ZOOM_LEVEL', 15)).'" size="2">';
print '<br>';

// Link "Directions" in the popups of the markers and on the map of a card
print $langs->trans("OpenStreetMapDirectionsService").': ';
print $form->selectarray('OPENSTREETMAP_DIRECTIONS', array(
	'osm' => $langs->trans("OpenStreetMapDirectionsOsm"),
	'graphhopper' => $langs->trans("OpenStreetMapDirectionsGraphhopper"),
	'google' => $langs->trans("OpenStreetMapDirectionsGoogle"),
	'none' => $langs->trans("OpenStreetMapDirectionsNone"),
), getDolGlobalString('OPENSTREETMAP_DIRECTIONS', 'osm'), 0, 0, 0, '', 0, 0, 0, '', 'minwidth200');
print ' <span class="opacitymedium small">'.$langs->trans("OpenStreetMapDirectionsServiceDesc").'</span>';
print '<br>';

print $langs->trans("OpenStreetMapDirectionsFrom").': ';
print $form->selectarray('OPENSTREETMAP_DIRECTIONS_FROM', array(
	'auto' => $langs->trans("OpenStreetMapDirectionsFromAuto"),
	'company' => $langs->trans("OpenStreetMapDirectionsFromCompany"),
	'device' => $langs->trans("OpenStreetMapDirectionsFromDevice"),
), getDolGlobalString('OPENSTREETMAP_DIRECTIONS_FROM', 'auto'), 0, 0, 0, '', 0, 0, 0, '', 'minwidth200');
print ' <span class="opacitymedium small">'.$langs->trans("OpenStreetMapDirectionsFromDesc").'</span>';
print '<br>';

// Routing server: line, distance and best order of the routes
print $langs->trans("OpenStreetMapRoutingUrl").': ';
print '<input class="flat minwidth300" name="OPENSTREETMAP_ROUTING_URL" value="'.dol_escape_htmltag(GETPOSTISSET('OPENSTREETMAP_ROUTING_URL') ? GETPOST('OPENSTREETMAP_ROUTING_URL', 'alphanohtml') : getDolGlobalString('OPENSTREETMAP_ROUTING_URL')).'" placeholder="https://routing.openstreetmap.de/routed-car">';
print '<br><span class="opacitymedium small">'.$langs->trans("OpenStreetMapRoutingUrlDesc").'</span>';

// Routes start from the company: show if it is located
if (openstreetmap_routes_enabled() && getDolGlobalString('OPENSTREETMAP_DIRECTIONS_FROM', 'auto') != 'device') {
	$companypoint = openstreetmap_company_point($db, 1);
	print '<br><span class="opacitymedium small">'.$langs->trans("OpenStreetMapCompanyLocation").': ';
	if (isset($companypoint['lat'])) {
		print $langs->trans("OpenStreetMapCompanyLocated", sprintf('%.5F', $companypoint['lat']), sprintf('%.5F', $companypoint['lon']));
	} elseif (isset($companypoint['error']) && $companypoint['error'] == 'NO_ADDRESS') {
		print $langs->trans("OpenStreetMapCompanyNoAddress");
	} else {
		print $langs->trans("OpenStreetMapCompanyNotLocated");
	}
	print '</span>';
}

print '</div>';

print dol_get_fiche_end();

print '<div class="center"><input type="submit" name="save" class="button button-save" value="'.$langs->trans("Save").'"></div>';

print "</form>\n";

llxFooter();

$db->close();
