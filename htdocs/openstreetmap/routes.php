<?php
/* This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

/**
 *       \file       htdocs/openstreetmap/routes.php
 *       \ingroup    openstreetmap
 *       \brief      Routes saved from the map of all objects: list, and card of a route (stops, map, print, GPX)
 */

if (!defined('MAIN_SECURITY_FORCERP')) {
	// https://wiki.openstreetmap.org/wiki/Referer
	define('MAIN_SECURITY_FORCERP', 'strict-origin-when-cross-origin');
}

// Load Dolibarr environment
$res=0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
// @phpstan-ignore booleanNot.alwaysTrue (standard header of module pages, $res is still 0 here)
if (! $res && ! empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) $res=@include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp=empty($_SERVER['SCRIPT_FILENAME'])?'':$_SERVER['SCRIPT_FILENAME'];$tmp2=realpath(__FILE__); $i=strlen($tmp)-1; $j=strlen($tmp2)-1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i]==$tmp2[$j]) { $i--; $j--; }
if (! $res && $i > 0 && file_exists(substr($tmp, 0, ($i+1))."/main.inc.php")) $res=@include substr($tmp, 0, ($i+1))."/main.inc.php";
if (! $res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i+1)))."/main.inc.php")) $res=@include dirname(substr($tmp, 0, ($i+1)))."/main.inc.php";
// Try main.inc.php using relative path
if (! $res && file_exists("../main.inc.php")) $res=@include "../main.inc.php";
if (! $res && file_exists("../../main.inc.php")) $res=@include "../../main.inc.php";
if (! $res && file_exists("../../../main.inc.php")) $res=@include "../../../main.inc.php";
if (! $res) die("Include of main fails");
/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var User $user
 * @var Translate $langs
 * @var Societe $mysoc
 */
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
dol_include_once("/openstreetmap/lib/openstreetmap.lib.php");
dol_include_once("/openstreetmap/lib/routing.lib.php");
dol_include_once("/openstreetmap/class/openstreetmaproute.class.php");

$langs->loadLangs(array("companies", "openstreetmap@openstreetmap"));

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$optioncss = GETPOST('optioncss', 'aZ09');

// Security check: users who can see one of the maps; a route is seen by its author, or by all when shared
if (!isModEnabled('openstreetmap') || !openstreetmap_route_user_allowed($user)) {
	accessforbidden();
}
$object = new OpenStreetMapRoute($db);
if ($id > 0) {
	$result = $object->fetch($id);
	if ($result < 0) {
		dol_print_error($db, $object->error);
		exit;
	}
	if ($result == 0 || !$object->canRead($user)) {
		accessforbidden();
	}
}
$canwrite = ($object->id > 0 && $object->canWrite($user));


/*
 * Actions
 */

if ($action == 'gpx' && $object->id > 0) {
	$filename = dol_sanitizeFileName($object->label ?: 'route').'.gpx';
	top_httphead('application/gpx+xml');
	header('Content-Disposition: attachment; filename="'.$filename.'"');
	print openstreetmap_route_gpx($object);
	exit;
}

if ($action == 'confirm_delete' && $confirm == 'yes' && $canwrite) {
	if ($object->delete($user) > 0) {
		setEventMessages($langs->trans("RecordDeleted"), null, 'mesgs');
		header("Location: ".$_SERVER["PHP_SELF"]);
		exit;
	}
	setEventMessages($object->error, $object->errors, 'errors');
	$action = '';
}

if ($action == 'update' && $canwrite) {
	$label = openstreetmap_route_text(GETPOST('label', 'alphanohtml'));
	if ($label === '') {
		setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentitiesnoconv("Label")), null, 'errors');
		$action = 'edit';
	} else {
		$object->label = $label;
		$object->shared = GETPOSTINT('shared') ? 1 : 0;
		$object->note = GETPOST('note', 'restricthtml');
		if ($object->update($user) > 0) {
			setEventMessages($langs->trans("RecordSaved"), null, 'mesgs');
			header("Location: ".$_SERVER["PHP_SELF"]."?id=".((int) $object->id));
			exit;
		}
		setEventMessages($object->error, $object->errors, 'errors');
		$action = 'edit';
	}
}


/*
 * View
 */

$form = new Form($db);
$title = ($object->id > 0 ? $object->label : $langs->trans("OpenStreetMapRoutes"));
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-openstreetmap page-routes');

$mapurl = dol_buildpath('/openstreetmap/maps_all.php', 1);
$mapmode = ($user->hasRight('societe', 'lire') ? 'thirdparty' : ($user->hasRight('societe', 'contact', 'lire') ? 'contact' : 'member'));

if ($object->id <= 0) {
	// List of the routes the user may see
	$routes = $object->fetchAllForUser($user);
	$newbutton = dolGetButtonTitle($langs->trans("OpenStreetMapRouteNew"), '', 'fa fa-plus-circle', $mapurl.'?mode='.$mapmode);
	print load_fiche_titre($langs->trans("OpenStreetMapRoutes"), $newbutton, 'fa-route');
	if (!is_array($routes)) {
		print '<div class="error">'.$langs->trans("OpenStreetMapRouteTables").'</div>';
	} else {
		print '<div class="div-table-responsive">';
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre">';
		print '<th>'.$langs->trans("Label").'</th>';
		print '<th class="right">'.$langs->trans("OpenStreetMapRouteStopsTitle").'</th>';
		print '<th class="right">'.$langs->trans("Distance").'</th>';
		print '<th class="right">'.$langs->trans("Duration").'</th>';
		print '<th class="center">'.$langs->trans("OpenStreetMapRouteShared").'</th>';
		print '<th>'.$langs->trans("Author").'</th>';
		print '<th class="center">'.$langs->trans("DateModification").'</th>';
		print '<th></th><th></th>';
		print '</tr>';
		foreach ($routes as $r) {
			print '<tr class="oddeven">';
			print '<td><a href="'.$_SERVER["PHP_SELF"].'?id='.((int) $r['id']).'"><span class="fa fa-route paddingright"></span>'.dol_escape_htmltag($r['label']).'</a></td>';
			print '<td class="right">'.((int) $r['nbstops']).'</td>';
			print '<td class="right nowraponall">'.dol_escape_htmltag(openstreetmap_format_distance($r['distance'])).'</td>';
			print '<td class="right nowraponall">'.dol_escape_htmltag(openstreetmap_format_duration($r['duration'])).'</td>';
			print '<td class="center">'.yn($r['shared']).'</td>';
			print '<td>'.dol_escape_htmltag($r['author']).'</td>';
			print '<td class="center nowraponall">'.dol_print_date($r['date'], 'dayhour', 'tzuserrel').'</td>';
			print '<td class="right nowraponall"><a class="editfielda" href="'.$mapurl.'?mode='.$mapmode.'&route='.((int) $r['id']).'">'.img_picto($langs->trans("OpenStreetMapRouteEditStops"), 'fa-map', 'class="paddingright"').$langs->trans("OpenStreetMapRouteEditStops").'</a></td>';
			// Change and delete: author or administrator
			print '<td class="right nowraponall">';
			if ($r['fk_user_creat'] == $user->id || !empty($user->admin)) {
				print '<a class="editfielda marginrightonly" href="'.$_SERVER["PHP_SELF"].'?id='.((int) $r['id']).'&action=edit&token='.newToken().'" title="'.dol_escape_htmltag($langs->trans("Modify")).'">'.img_edit($langs->trans("Modify")).'</a>';
				print '<a class="osm-route-list-delete" href="'.$_SERVER["PHP_SELF"].'?id='.((int) $r['id']).'&action=delete&token='.newToken().'" title="'.dol_escape_htmltag($langs->trans("Delete")).'">'.img_delete($langs->trans("Delete")).'</a>';
			}
			print '</td>';
			print '</tr>';
		}
		if (!count($routes)) {
			print '<tr class="oddeven"><td colspan="9"><span class="opacitymedium">'.$langs->trans("OpenStreetMapRouteNone").'</span></td></tr>';
		}
		print '</table>';
		print '</div>';
	}
	llxFooter();
	$db->close();
	exit;
}

// Card of a route
if ($action == 'delete' && $canwrite) {
	print $form->formconfirm($_SERVER["PHP_SELF"].'?id='.((int) $object->id), $langs->trans("Delete"), $langs->trans("OpenStreetMapRouteConfirmDelete", $object->label), 'confirm_delete', '', 0, 1);
}

$linkback = '<a href="'.$_SERVER["PHP_SELF"].'">'.$langs->trans("BackToList").'</a>';
print load_fiche_titre(dol_escape_htmltag($object->label), ($optioncss == 'print' ? '' : $linkback), 'fa-route');

$author = new User($db);
$author->fetch($object->fk_user_creat);

if ($action == 'edit' && $canwrite) {
	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.((int) $object->id).'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="update">';
}
print '<table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">'.$langs->trans("Label").'</td><td>';
print ($action == 'edit' && $canwrite) ? '<input class="flat minwidth300" name="label" maxlength="255" value="'.dol_escape_htmltag($object->label).'">' : dol_escape_htmltag($object->label);
print '</td></tr>';
print '<tr><td>'.$langs->trans("OpenStreetMapRouteShared").'</td><td>';
print ($action == 'edit' && $canwrite) ? $form->selectyesno('shared', $object->shared, 1) : yn($object->shared);
print '</td></tr>';
print '<tr><td>'.$langs->trans("Author").'</td><td>'.($author->id > 0 ? $author->getNomUrl(-1) : '').'</td></tr>';
print '<tr><td>'.$langs->trans("OpenStreetMapRouteStartTitle").'</td><td>'.dol_escape_htmltag(openstreetmap_route_place_label($object, 'start')).'</td></tr>';
print '<tr><td>'.$langs->trans("OpenStreetMapRouteFinish").'</td><td>'.dol_escape_htmltag(openstreetmap_route_place_label($object, 'end')).'</td></tr>';
print '<tr><td>'.$langs->trans("Distance").' / '.$langs->trans("Duration").'</td><td>';
print ($object->distance !== null && $object->distance !== '') ? dol_escape_htmltag(openstreetmap_format_distance($object->distance).' - '.openstreetmap_format_duration($object->duration)) : '<span class="opacitymedium">'.$langs->trans("OpenStreetMapRouteNotComputed").'</span>';
print '</td></tr>';
print '<tr><td class="tdtop">'.$langs->trans("NotePrivate").'</td><td>';
print ($action == 'edit' && $canwrite) ? '<textarea class="flat quatrevingtpercent" rows="3" name="note">'.dol_escape_htmltag((string) $object->note, 0, 1).'</textarea>' : dol_htmlentitiesbr((string) $object->note);
print '</td></tr>';
print '</table>';
if ($action == 'edit' && $canwrite) {
	print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans("Save").'"> <a class="button button-cancel" href="'.$_SERVER["PHP_SELF"].'?id='.((int) $object->id).'">'.$langs->trans("Cancel").'</a></div>';
	print '</form>';
}

// Buttons
if ($optioncss != 'print' && $action != 'edit') {
	print '<div class="tabsAction">';
	print dolGetButtonAction('', $langs->trans("OpenStreetMapRouteEditStops"), 'default', $mapurl.'?mode='.$mapmode.'&route='.((int) $object->id), '', true);
	print dolGetButtonAction('', $langs->trans("Print"), 'default', $_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&optioncss=print', '', true, array('attr' => array('target' => '_blank')));
	print dolGetButtonAction('', $langs->trans("OpenStreetMapRouteGpx"), 'default', $_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&action=gpx&token='.newToken(), '', true);
	print dolGetButtonAction($langs->trans("NotEnoughPermissions"), $langs->trans("Modify"), 'default', $_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&action=edit&token='.newToken(), '', $canwrite);
	print dolGetButtonAction($langs->trans("NotEnoughPermissions"), $langs->trans("Delete"), 'delete', $_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&action=delete&token='.newToken(), '', $canwrite);
	print '</div>';
}

// Stops
print '<div class="div-table-responsive">';
print '<table class="noborder centpercent" id="osm_route_stops">';
print '<tr class="liste_titre"><th class="center">#</th><th>'.$langs->trans("Name").'</th><th>'.$langs->trans("Address").'</th><th>'.$langs->trans("Phone").'</th>';
print '<th class="right">'.$langs->trans("Distance").'</th><th class="right">'.$langs->trans("Duration").'</th></tr>';
$phones = openstreetmap_route_phones($db, $object);
foreach ($object->lines as $i => $line) {
	print '<tr class="oddeven">';
	print '<td class="center">'.($i + 1).'</td>';
	print '<td>'.openstreetmap_route_stop_link($line).'</td>';
	print '<td>'.dol_escape_htmltag((string) $line->address).'</td>';
	$phone = isset($phones[$line->type_object.'-'.((int) $line->fk_object)]) ? $phones[$line->type_object.'-'.((int) $line->fk_object)] : '';
	print '<td class="nowraponall">'.($phone !== '' ? dol_print_phone($phone, '', 0, 0, 'AC_TEL') : '').'</td>';
	print '<td class="right nowraponall">'.dol_escape_htmltag(openstreetmap_format_distance($line->leg_distance)).'</td>';
	print '<td class="right nowraponall">'.dol_escape_htmltag(openstreetmap_format_duration($line->leg_duration)).'</td>';
	print '</tr>';
}
print '</table>';
print '</div>';

// Map with the line of the route
$jsroute = openstreetmap_route_for_script($object, $user);
print openstreetmap_include_leaflet(0);
print '<br><div id="map" class="divmap" style="width: 100%; height: 450px;"></div>';
print '<script>
(function() {
	var route = '.openstreetmap_json_for_script($jsroute).';
	var map = L.map("map");
	L.tileLayer("'.dol_escape_js(openstreetmap_get_tile_url(), 2).'", {maxZoom: 19, attribution: "'.dol_escape_js(openstreetmap_get_tile_attribution(), 2).'"}).addTo(map);
	L.control.scale().addTo(map);
	new OsmMapTools(map, {txt: '.openstreetmap_json_for_script(openstreetmap_maptools_txt()).', locate: true, fullscreen: true});
	var bounds = [];
	function num(text, css) {
		return L.divIcon({className: "osm-route-num-icon", html: "<div class=\"osm-route-num " + css + "\">" + text + "</div>", iconSize: [22, 22], iconAnchor: [11, 11]});
	}
	if (route.result && route.result.geometry) {
		var line = OsmDirections.decodePolyline(route.result.geometry);
		if (line.length) {
			L.polyline(line, {color: "#2563eb", weight: 5, opacity: 0.75}).addTo(map);
			bounds = bounds.concat(line);
		}
	}
	if (route.result && route.result.start) {
		L.marker([route.result.start.lat, route.result.start.lon], {icon: num("S", "osm-route-num-start")}).bindTooltip(route.result.start.label || "").addTo(map);
		bounds.push([route.result.start.lat, route.result.start.lon]);
	}
	route.stops.forEach(function(s, i) {
		L.marker([s.lat, s.lon], {icon: num(String(i + 1), "")}).bindTooltip(s.name).addTo(map);
		bounds.push([s.lat, s.lon]);
	});
	if (bounds.length) {
		map.fitBounds(bounds, {padding: [30, 30], maxZoom: 15});
	} else {
		map.setView([0, 0], 2);
	}
	'.($optioncss == 'print' ? 'setTimeout(function() { window.print(); }, 1500);' : '').'
})();
</script>';

llxFooter();
$db->close();
