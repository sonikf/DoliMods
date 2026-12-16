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
 *       \file       htdocs/openstreetmap/maps_events.php
 *       \ingroup    openstreetmap
 *       \brief      Map of the events of the agenda and of the interventions of a period: one color per user, and
 *                   the line of the day of each user in the order of the hours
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
dol_include_once("/openstreetmap/lib/eventsmap.lib.php");

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Societe $mysoc
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array("agenda", "interventions", "companies", "openstreetmap@openstreetmap"));
// Other modules add their items and assignees with the hook getEventsMapItems (see HOOKS.md)
$hookmanager->initHooks(array('openstreetmapeventsmap'));

$period = GETPOST('period', 'aZ09');
if (!in_array($period, array('today', 'tomorrow', 'week', 'nextweek', 'custom'))) {
	$period = 'today';
}
$datefrom = dol_mktime(0, 0, 0, GETPOSTINT('datefrommonth'), GETPOSTINT('datefromday'), GETPOSTINT('datefromyear'), 'tzuserrel');
$dateto = dol_mktime(0, 0, 0, GETPOSTINT('datetomonth'), GETPOSTINT('datetoday'), GETPOSTINT('datetoyear'), 'tzuserrel');
$search_users = GETPOST('search_users', 'array:int');
$filtered = GETPOSTINT('filtered');	// Form sent: the boxes not checked are absent
$show_events = ($filtered ? GETPOSTINT('show_events') : 1);
$show_interventions = ($filtered ? GETPOSTINT('show_interventions') : 1);

// Security check
$allowed = openstreetmap_events_allowed($user);
if (!isModEnabled('openstreetmap') || !count($allowed)) {
	accessforbidden();
}
$allusers = openstreetmap_events_allusers($user);
if (!$allusers) {
	$search_users = array((int) $user->id);
}

list($from, $to) = openstreetmap_events_period($period, (int) $datefrom, (int) $dateto);
$types = array();
if ($show_events && in_array('event', $allowed)) {
	$types[] = 'event';
}
if ($show_interventions && in_array('intervention', $allowed)) {
	$types[] = 'intervention';
}


/*
 * View
 */

// Items of the agenda and interventions, then of the other modules (with their assignees)
$items = openstreetmap_events_items($db, $user, $from, $to, $search_users, $types);
$fromhooks = openstreetmap_events_hook_items($hookmanager, $from, $to, $search_users);
$items = openstreetmap_events_places($db, $user, array_merge($items, $fromhooks['items']));
usort($items, 'openstreetmap_events_compare');
$assignees = openstreetmap_events_assignees($db, $items, $fromhooks['assignees']);
$oneday = (($to - $from) <= 86400 + 3600);
$canassign = false;
foreach ($items as $item) {
	if (!empty($item['assignable'])) {
		$canassign = true;
		break;
	}
}

$form = new Form($db);
$title = $langs->trans("OpenStreetMapEventsMap");
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-openstreetmap page-maps-events');
print load_fiche_titre($title, '', 'fa-map-marked-alt');

// Filters
print '<form name="formsearch" method="GET" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="filtered" value="1">';
print '<div class="divsearchfield">'.$langs->trans("Period").': ';
print $form->selectarray('period', array(
	'today' => $langs->trans("Today"),
	'tomorrow' => $langs->trans("Tomorrow"),
	'week' => $langs->trans("OpenStreetMapEventsThisWeek"),
	'nextweek' => $langs->trans("OpenStreetMapEventsNextWeek"),
	'custom' => $langs->trans("OpenStreetMapEventsCustom"),
), $period, 0, 0, 0, 'onchange="document.getElementById(\'osm_custom_dates\').style.display = (this.value == \'custom\' ? \'\' : \'none\');"', 0, 0, 0, '', 'minwidth150');
print '</div>';
print '<div class="divsearchfield" id="osm_custom_dates"'.($period == 'custom' ? '' : ' style="display: none"').'>';
print $form->selectDate($period == 'custom' ? $from : dol_now(), 'datefrom', 0, 0, 0, '', 1, 0).' - ';
print $form->selectDate($period == 'custom' ? $to - 86400 : dol_now(), 'dateto', 0, 0, 0, '', 1, 0);
print '</div>';
if ($allusers) {
	print '<div class="divsearchfield">'.img_picto('', 'user', 'class="pictofixedwidth"');
	print $form->select_dolusers($search_users, 'search_users', 0, null, 0, '', '', '0', 0, 0, '', 0, '', 'minwidth200 maxwidth400', 0, 0, true);
	print '</div>';
}
if (in_array('event', $allowed) && in_array('intervention', $allowed)) {
	print '<div class="divsearchfield">';
	print '<label><input type="checkbox" name="show_events" value="1"'.($show_events ? ' checked' : '').'> '.$langs->trans("Events").'</label> &nbsp; ';
	print '<label><input type="checkbox" name="show_interventions" value="1"'.($show_interventions ? ' checked' : '').'> '.$langs->trans("Interventions").'</label>';
	print '</div>';
} else {
	print '<input type="hidden" name="show_events" value="1"><input type="hidden" name="show_interventions" value="1">';
}
print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("Search").'">';
print '</form>';

print '<div class="opacitymedium small paddingbottom">'.$langs->trans("OpenStreetMapEventsPeriod", dol_print_date($from, 'daytext', 'tzuserrel'), dol_print_date($to - 1, 'daytext', 'tzuserrel')).' - ';
print $langs->trans("OpenStreetMapEventsCount", count($items)).(count($items) >= OPENSTREETMAP_EVENTS_MAX ? ' ('.$langs->trans("OpenStreetMapEventsMax", OPENSTREETMAP_EVENTS_MAX).')' : '').'</div>';

// Data of the script: popups built and escaped here
$data = array();
$editurls = array('thirdparty' => openstreetmap_list_edit_url('thirdparty'), 'contact' => openstreetmap_list_edit_url('contact'));
foreach ($items as $i => $item) {
	$place = $item['place'];
	if ($item['fullday']) {
		$when = ($oneday ? '' : dol_print_date($item['start'], 'daytextshort', 'tzuserrel').' ').$langs->trans("OpenStreetMapEventsAllDay");
	} else {
		$when = dol_print_date($item['start'], ($oneday ? 'hour' : 'dayhourtextshort'), 'tzuserrel');
	}
	if (!$item['fullday'] && $item['end'] && $item['end'] > $item['start']) {
		$when .= ' - '.dol_print_date($item['end'], (dol_print_date($item['end'], 'day', 'tzuserrel') == dol_print_date($item['start'], 'day', 'tzuserrel') ? 'hour' : 'dayhourtextshort'), 'tzuserrel');
	}
	$what = ($item['type'] == 'intervention' ? $item['ref'].($item['label'] !== '' ? ' - '.$item['label'] : '') : ($item['type'] == 'other' && $item['ref'] !== '' ? $item['ref'].($item['label'] !== '' ? ' - '.$item['label'] : '') : $item['label']));
	$kind = ($item['type'] == 'intervention' ? $langs->trans($item['kind']) : $item['kind']);
	$popup = '<span class="fa '.dol_escape_htmltag($item['icon']).' paddingright"></span><b>'.dol_escape_htmltag($when).'</b>';
	$popup .= '<br>'.($item['url'] !== '' ? '<a href="'.dol_escape_htmltag($item['url']).'">'.dol_escape_htmltag($what).'</a>' : dol_escape_htmltag($what));
	if ($kind !== '') {
		$popup .= ' <span class="opacitymedium">('.dol_escape_htmltag($kind).')</span>';
	}
	if ($place['name'] !== '') {
		$popup .= '<br>'.dol_escape_htmltag($place['name']);
	}
	if ($place['address'] !== '') {
		$popup .= '<br><span class="opacitymedium">'.dol_escape_htmltag($place['address']).'</span>';
	}
	foreach ($item['lines'] as $line) {
		$popup .= '<br>'.dol_escape_htmltag($line);
	}
	$names = openstreetmap_events_assignees_html($item['assignees'], $assignees);
	$popup .= '<br>'.($names !== '' ? $names : '<span class="opacitymedium">'.$langs->trans("OpenStreetMapEventsNotAssigned").'</span>');
	if ($place['state'] == 'ok') {
		$directions = openstreetmap_directions_link((float) $place['lat'], (float) $place['lon']);
		if ($directions !== '') {
			$popup .= '<br>'.$directions;
		}
	}
	$jsplace = array('mode' => $place['mode'], 'id' => $place['id'], 'lat' => $place['lat'], 'lon' => $place['lon'], 'state' => $place['state']);
	if (isset($place['sign'], $place['fields'])) {
		$jsplace['sign'] = $place['sign'];
		$jsplace['fields'] = $place['fields'];
	}
	$data[] = array(
		'key' => $item['key'], 'type' => $item['type'], 'icon' => $item['icon'], 'start' => $item['start'], 'day' => dol_print_date($item['start'], 'dayrfc', 'tzuserrel'),
		'tag' => ($item['fullday'] ? '' : dol_print_date($item['start'], ($oneday ? 'hour' : '%a %H:%M'), 'tzuserrel')),
		'name' => $what.($place['name'] !== '' ? ' - '.$place['name'] : ($item['socname'] !== '' ? ' - '.$item['socname'] : '')), 'text' => $when, 'done' => $item['done'],
		'assignees' => array_values(array_intersect($item['assignees'], array_keys($assignees))),
		'assignable' => (int) $item['assignable'],
		'place' => $jsplace,
		'popup' => $popup,
		'what' => $what,
	);
}

print openstreetmap_include_leaflet(1);
print '<div id="osm_events_legend" class="osm-events-legend"></div>';
print '<div id="map" class="divmap osm-events-map" style="width: 100%; height: 600px;"></div>';
print '<div id="osm_assign" class="osm-route osm-assign"></div>';

// List of the items (also what the map can not show: no address, not found)
print '<div class="div-table-responsive"><table class="noborder centpercent" id="osm_events_list">';
print '<tr class="liste_titre"><th>'.$langs->trans("Date").'</th><th></th><th>'.$langs->trans("Label").'</th><th>'.$langs->trans("ThirdParty").'</th><th>'.$langs->trans("OpenStreetMapEventsAssignees").'</th><th>'.$langs->trans("OpenStreetMapEventsPlace").'</th></tr>';
foreach ($items as $i => $item) {
	$place = $item['place'];
	print '<tr class="oddeven" data-key="'.dol_escape_htmltag($item['key']).'">';
	print '<td class="nowraponall">'.dol_escape_htmltag($data[$i]['text']).'</td>';
	if ($item['type'] == 'event' || $item['type'] == 'intervention') {
		print '<td class="center">'.img_picto($item['type'] == 'event' ? $langs->trans("Event") : $langs->trans("Intervention"), $item['type'] == 'event' ? 'action' : 'intervention').'</td>';
	} else {
		print '<td class="center"><span class="fa '.dol_escape_htmltag($item['icon']).'" title="'.dol_escape_htmltag($item['source']).'"></span></td>';
	}
	print '<td class="tdoverflowmax300">'.($item['url'] !== '' ? '<a href="'.dol_escape_htmltag($item['url']).'">'.dol_escape_htmltag($data[$i]['what']).'</a>' : dol_escape_htmltag($data[$i]['what'])).'</td>';
	print '<td class="tdoverflowmax200">'.dol_escape_htmltag($place['name'] !== '' ? $place['name'] : $item['socname']).'</td>';
	$names = openstreetmap_events_assignees_html($item['assignees'], $assignees);
	print '<td class="tdoverflowmax200 osm-evt-assignees">'.($names !== '' ? $names : '<span class="opacitymedium">'.$langs->trans("OpenStreetMapEventsNotAssigned").'</span>').'</td>';
	print '<td class="osm-evt-place nowraponall">';
	if ($place['state'] == 'ok') {
		print '<span class="fa fa-map-marker-alt paddingright"></span>'.$langs->trans("OpenStreetMapEventsOnMap");
	} elseif ($place['state'] == 'pending') {
		print '<span class="opacitymedium">'.$langs->trans("OpenStreetMapEventsLocating").'</span>';
	} elseif ($place['state'] == 'notfound' && isset($editurls[$place['mode']])) {
		print '<a class="osm-error-fix" href="'.dol_escape_htmltag($editurls[$place['mode']].((int) $place['id'])).'" target="_blank" rel="noopener"><span class="fa fa-pencil-alt paddingright"></span>'.$langs->trans("OpenStreetMapFixAddress").'</a>';
	} elseif ($place['state'] == 'notfound') {
		print '<span class="opacitymedium">'.$langs->trans("OpenStreetMapMapsAddressNotFound").'</span>';
	} else {
		print '<span class="opacitymedium">'.($item['location'] !== '' ? dol_escape_htmltag($item['location']).' - ' : '').$langs->trans("OpenStreetMapEventsNoAddress").'</span>';
	}
	print '</td></tr>';
}
if (!count($items)) {
	print '<tr class="oddeven"><td colspan="6"><span class="opacitymedium">'.$langs->trans("OpenStreetMapEventsNone").'</span></td></tr>';
}
print '</table></div>';

$txtkeys = array(
	'lines' => 'OpenStreetMapEventsLines', 'onmap' => 'OpenStreetMapEventsOnMap', 'notfound' => 'OpenStreetMapFixAddress',
	'unavailable' => 'OpenStreetMapEventsNotLocatedNow', 'notassigned' => 'OpenStreetMapEventsNotAssigned',
	'assign' => 'OpenStreetMapAssignTitle', 'pick' => 'OpenStreetMapAssignPick', 'pickstop' => 'OpenStreetMapAssignPickStop',
	'pickhint' => 'OpenStreetMapAssignPickHint', 'unassigned' => 'OpenStreetMapAssignUnassigned', 'none' => 'OpenStreetMapAssignNone',
	'nearest' => 'OpenStreetMapAssignNearest', 'nearestnone' => 'OpenStreetMapAssignNearestNone', 'to' => 'OpenStreetMapAssignTo',
	'button' => 'OpenStreetMapAssignButton', 'clear' => 'OpenStreetMapAssignClear', 'noassignee' => 'OpenStreetMapAssignNoAssignee',
	'notassignable' => 'OpenStreetMapAssignNotAssignable', 'unavailable2' => 'OpenStreetMapRouteUnavailable', 'fold' => 'OpenStreetMapRouteFold',
	'unfold' => 'OpenStreetMapRouteUnfold', 'suggest' => 'OpenStreetMapSuggest', 'suggesttitle' => 'OpenStreetMapSuggestTitle',
	'suggestclose' => 'OpenStreetMapSuggestClose', 'suggestradius' => 'OpenStreetMapSuggestRadius', 'suggesthint' => 'OpenStreetMapSuggestHint',
	'suggestnone' => 'OpenStreetMapSuggestNone', 'suggestnobody' => 'OpenStreetMapSuggestNobody', 'suggestalldone' => 'OpenStreetMapSuggestAllDone',
	'suggestsomeerror' => 'OpenStreetMapSuggestSomeError', 'suggestvisit' => 'OpenStreetMapSuggestVisit',
);
$txt = array();
foreach ($txtkeys as $key => $langkey) {
	$txt[$key] = $langs->transnoentitiesnoconv($langkey);
}
$txt['selected'] = $langs->transnoentitiesnoconv("OpenStreetMapAssignSelected", '__N__');
$txt['done'] = $langs->transnoentitiesnoconv("OpenStreetMapAssignDone", '__N__');
$txt['suggestall'] = $langs->transnoentitiesnoconv("OpenStreetMapSuggestAll", '__N__');
$txt['suggestvisits'] = $langs->transnoentitiesnoconv("OpenStreetMapSuggestVisits", '__N__');
$txt['suggestspan'] = $langs->transnoentitiesnoconv("OpenStreetMapSuggestSpan", '__KM__');
$txt['nearestitem'] = $langs->transnoentitiesnoconv("OpenStreetMapAssignNearestItem", '__KM__', '__N__');

$jsconf = array(
	'items' => $data,
	'assignees' => array_values($assignees),
	'canassign' => $canassign ? 1 : 0,
	'choices' => ($canassign ? openstreetmap_events_assign_choices($db, $fromhooks['assignees']) : array()),
	'others' => array_values($fromhooks['assignees']),
	'groupkm' => min(50, max(0.5, (float) getDolGlobalString('OPENSTREETMAP_EVENTS_GROUP_KM', '5'))),
	'geocodeurl' => dol_buildpath('/openstreetmap/ajax/geocode.php', 1),
	'eventsurl' => dol_buildpath('/openstreetmap/ajax/events.php', 1),
	'token' => currentToken(),
	'editurls' => $editurls,
	'view' => openstreetmap_map_view($db),
	'lat' => (float) getDolGlobalString('OPENSTREETMAP_DEFAULT_LAT', '52.2'),
	'lon' => (float) getDolGlobalString('OPENSTREETMAP_DEFAULT_LON', '5.3'),
	'tools' => openstreetmap_maptools_txt(),
	'txt' => $txt,
);
print '<script src="'.openstreetmap_asset_url('/openstreetmap/js/osmevents.js').'"></script>';
print '<script>OsmEventsMap('.openstreetmap_json_for_script($jsconf).', "'.dol_escape_js(openstreetmap_get_tile_url(), 2).'", "'.dol_escape_js(openstreetmap_get_tile_attribution(), 2).'");</script>';

llxFooter();
$db->close();
