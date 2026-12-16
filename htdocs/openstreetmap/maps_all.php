<?php
/* Copyright (C) 2011-2016 Laurent Destailleur  <eldy@users.sourceforge.net>
 *
 * Licensed under the GNU GPL v3 or higher (See file gpl-3.0.html)
 */

/**
 *       \file       htdocs/openstreetmap/maps_all.php
 *       \ingroup    openstreetmap
 *       \brief      Page to show all third parties, contacts or members on an OpenStreetMap map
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
require_once DOL_DOCUMENT_ROOT."/core/class/html.formother.class.php";
require_once DOL_DOCUMENT_ROOT."/societe/class/societe.class.php";
require_once DOL_DOCUMENT_ROOT."/contact/class/contact.class.php";
dol_include_once("/openstreetmap/lib/openstreetmap.lib.php");
dol_include_once("/openstreetmap/lib/routing.lib.php");
dol_include_once("/openstreetmap/class/openstreetmaproute.class.php");

$langs->loadLangs(array("openstreetmap@openstreetmap", "companies", "commercial", "categories", "members"));

// url is:  maps_all.php?mode=thirdparty|contact|member&max=max
// max = number of addresses not located yet to locate during this visit (default OPENSTREETMAP_GEOCODE_PER_VISIT, 25),
// or 'max' (also 0) for all of them. The limit keeps the use of the free services fair: without it, each visit of
// each user would ask them for all the addresses not located yet.

$mode = GETPOST('mode', 'aZ09');
if (empty($mode)) {
	$mode = 'thirdparty';
}
$maxparam = GETPOST('max', 'aZ09');
if ($maxparam === 'max' || $maxparam === '0') {
	$max = 0;	// All
} elseif ($maxparam !== '' && ctype_digit($maxparam)) {
	$max = (int) $maxparam;
} else {
	$maxparam = '';
	$max = max(1, getDolGlobalInt('OPENSTREETMAP_GEOCODE_PER_VISIT', 25));
}
$socid = GETPOSTINT('socid');

$search_sale = GETPOSTINT('search_sale');
$search_tag_customer = GETPOSTINT('search_tag_customer');
$search_tag_member = GETPOSTINT('search_tag_member');
$search_customer = GETPOST('search_customer', 'alpha');
$search_supplier = GETPOST('search_supplier', 'alpha');
$search_status = GETPOST('search_status', 'intcomma');
$search_state = GETPOSTINT('search_state');
$routeid = GETPOSTINT('route');	// Saved route to show in the panel
$routeresume = (GETPOST('route', 'aZ09') == 'last');	// Show the last route of the browser at once (after "Add to the route" on a card)
if ($search_status == '') {
	$search_status = '1';
}

// Security check
if (!isModEnabled('openstreetmap')) {
	accessforbidden();
}
if (!empty($user->socid)) {
	$socid = $user->socid;
}
if ($mode == 'thirdparty') {
	restrictedArea($user, 'societe', $socid, '&societe');
} elseif ($mode == 'contact') {
	restrictedArea($user, 'contact', 0, 'socpeople&societe', '', '', 'rowid');
} elseif ($mode == 'member') {
	restrictedArea($user, 'adherent');
} else {
	accessforbidden('Bad value for mode param into url');
}

// Saved route asked in the URL: only when the user may see it
$routedata = null;
if ($routeid > 0) {
	$savedroute = new OpenStreetMapRoute($db);
	if ($savedroute->fetch($routeid) > 0 && $savedroute->canRead($user)) {
		$routedata = openstreetmap_route_for_script($savedroute, $user);
	}
}

$filters = array(
	'socid' => $socid,
	'search_sale' => $search_sale,
	'search_tag_customer' => $search_tag_customer,
	'search_tag_member' => $search_tag_member,
	'search_customer' => $search_customer,
	'search_supplier' => $search_supplier,
	'search_status' => $search_status,
	'search_state' => $search_state,
);


/*
 * View
 */

$form = new Form($db);
$formother = new FormOther($db);

if ($mode == 'thirdparty') {
	$title = $langs->trans("OpenStreetMapMapOfThirdparties");
} elseif ($mode == 'contact') {
	$title = $langs->trans("OpenStreetMapMapOfContacts");
} else {
	$title = $langs->trans("OpenStreetMapMapOfMembers");
}

llxHeader('', $title);

print load_fiche_titre($title, '', ($mode == 'member' ? 'member' : ($mode == 'contact' ? 'contact' : 'company')));

// Filters
print '<form name="formsearch" method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="mode" value="'.dol_escape_htmltag($mode).'">';
if ($maxparam !== '') {
	print '<input type="hidden" name="max" value="'.dol_escape_htmltag($maxparam).'">';
}
if ($mode == 'thirdparty') {
	print '<div class="divsearchfield">'.$langs->trans('ProspectCustomer').': ';
	print '<select class="flat" name="search_customer">';
	print '<option value="-1">&nbsp;</option>';
	print '<option value="2"'.($search_customer == 2 ? ' selected' : '').'>'.$langs->trans('Prospect').'</option>';
	print '<option value="1"'.($search_customer == 1 ? ' selected' : '').'>'.$langs->trans('Customer').'</option>';
	print '</select></div>';
	if (isModEnabled('fournisseur') || isModEnabled('supplier_order') || isModEnabled('supplier_invoice')) {
		print '<div class="divsearchfield">'.$langs->trans('Supplier').': ';
		print $form->selectyesno("search_supplier", $search_supplier, 1, false, 1);
		print '</div>';
	}
	if ($user->hasRight('societe', 'client', 'voir')) {
		print '<div class="divsearchfield">';
		print img_picto($langs->trans("ThirdPartiesOfSaleRepresentative"), 'company', 'class="paddingrightonly"');
		print $formother->select_salesrepresentatives($search_sale, 'search_sale', $user, 0, $langs->trans('ThirdPartiesOfSaleRepresentative'), 'maxwidth250');
		print '</div>';
	}
	if (isModEnabled('category') || !empty($conf->modules['categorie'])) {	// 'category' is known by isModEnabled() only on recent versions
		print '<div class="divsearchfield">';
		print img_picto($langs->trans("CustomersCategoriesShort"), 'category', 'class="paddingrightonly"');
		print $formother->select_categories('customer', $search_tag_customer, 'search_tag_customer', 0, $langs->trans("CustomersCategoriesShort"), 'maxwidth250');
		print '</div>';
	}
}
if ($mode == 'thirdparty' || $mode == 'contact') {
	print '<div class="divsearchfield">'.$langs->trans('Status').': ';
	print $form->selectarray('search_status', array('0' => $langs->trans('ActivityCeased'), '1' => $langs->trans('InActivity')), $search_status, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth150');
	print '</div>';
}
if ($mode == 'member' && (isModEnabled('category') || !empty($conf->modules['categorie']))) {
	print '<div class="divsearchfield">';
	print img_picto($langs->trans("MembersCategoriesShort"), 'category', 'class="paddingrightonly"');
	print $formother->select_categories('member', $search_tag_member, 'search_tag_member', 0, $langs->trans("MembersCategoriesShort"), 'maxwidth250');
	print '</div>';
}
// State / province / region of the country of the company
if (!getDolGlobalString('SOCIETE_DISABLE_STATE')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formcompany.class.php';
	$formcompany = new FormCompany($db);
	print '<div class="divsearchfield">'.$langs->trans('State').': ';
	print $formcompany->select_state($search_state, $mysoc->country_code, 'search_state', 'maxwidth200');
	print '</div>';
}
print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("Search").'">';
print '</form>';

// Load the objects with their stored coordinates. No external service is called here: addresses not located
// yet are located afterwards by the browser, one by one (ajax/geocode.php), so this page shows at once.
$markers = array();
$errors = array();
$pending = array();
$num = 0;

dol_syslog("openstreetmap maps_all search addresses", LOG_DEBUG);
$resql = $db->query(openstreetmap_list_sql($db, $user, $mode, $filters));
if (!$resql) {
	dol_syslog("openstreetmap maps_all: ".$db->lasterror(), LOG_ERR);
	setEventMessages($langs->trans("Error"), null, 'errors');
} else {
	$num = $db->num_rows($resql);
	while ($obj = $db->fetch_object($resql)) {
		if (empty($obj->country_code)) {
			$obj->country_code = $mysoc->country_code;
		}
		$cached = array('rowid' => $obj->gid, 'latitude' => $obj->latitude, 'longitude' => $obj->longitude, 'address' => $obj->gaddress, 'result_code' => $obj->result_code, 'result_label' => $obj->result_label);
		$point = openstreetmap_get_coordinates($db, $mode, $obj->id, $obj, $cached, 1);

		if (isset($point['lat'])) {
			$markers[] = array(
				'id' => (int) $obj->id,
				'lat' => (float) $point['lat'],
				'lon' => (float) $point['lon'],
				'natures' => openstreetmap_marker_natures($mode, $obj),
				'name' => openstreetmap_list_name($obj),
				'address' => openstreetmap_list_address($obj),
				'popup' => openstreetmap_list_popup($mode, $obj, (float) $point['lat'], (float) $point['lon']),
			);
		} elseif (!empty($point['pending'])) {
			$pending[] = (int) $obj->id;
		} elseif ($point['error'] != 'NO_ADDRESS') {
			$errors[] = array('id' => (int) $obj->id, 'name' => openstreetmap_list_name($obj), 'address' => dol_format_address($obj, 1, ', '), 'label' => $point['label']);
		}
	}
}

$togeocode = ($max > 0) ? array_slice($pending, 0, $max) : $pending;

// Link to locate all the addresses not located yet, with the same filters
$param = '&mode='.urlencode($mode).'&max=max';
foreach ($filters as $key => $value) {
	if ((string) $value !== '' && (string) $value !== '-1' && (string) $value !== '0') {
		$param .= '&'.urlencode($key).'='.urlencode((string) $value);
	}
}

print '<div class="info">';
// The counters are updated by the script below while the addresses are located
print '<span id="osm_count">'.str_replace(
	array('__NBMARKERS__', '__NBERRORS__', '__NBPENDING__'),
	array('<span id="osm_nbmarkers">'.count($markers).'</span>', '<span id="osm_nberrors">'.count($errors).'</span>', '<span id="osm_nbpending">'.count($pending).'</span>'),
	$langs->trans("OpenStreetMapCountGeo", $num, '__NBMARKERS__', '__NBERRORS__', '__NBPENDING__')
).'</span>';
if (count($togeocode)) {
	print '<div id="osm_progress" class="paddingtop">';
	print '<span id="osm_progress_text">'.$langs->trans("OpenStreetMapGeocodingInProgress").'</span>';
	print ' <a href="#" id="osm_stop" class="button smallpaddingimp">'.$langs->trans("OpenStreetMapStopGeocoding").'</a>';
	print '<br><span class="opacitymedium small">'.$langs->trans("OpenStreetMapNominatimSlow").'</span>';
	print '</div>';
}
if (count($pending) > count($togeocode)) {
	print '<div id="osm_more" class="paddingtop">';
	print '<span class="opacitymedium small">'.$langs->trans("OpenStreetMapGeocodePerVisit", count($togeocode)).'</span> ';
	print '<a class="button smallpaddingimp" href="'.$_SERVER["PHP_SELF"].'?'.ltrim($param, '&').'">'.$langs->trans("OpenStreetMapGeocodeAll", count($pending)).'</a>';
	print '</div>';
}
print '</div>';
print '<br>';

print openstreetmap_include_leaflet(1);

// Legend: boxes of the natures of third parties; uncheck one to hide its markers
print '<div id="osm_legend" class="osm-legend">';
foreach (openstreetmap_marker_nature_labels($mode) as $nature => $label) {
	print '<span class="spannature '.$nature.'-back paddinglarge marginrightonly nowraponall">';
	print '<label for="osm_nature_'.$nature.'" class="spanlabel">'.dol_escape_htmltag($label).'</label>';
	print '<input id="osm_nature_'.$nature.'" class="flat checkforselect marginleftonly valignmiddle" type="checkbox" data-nature="'.$nature.'" checked="checked">';
	print '<span class="osm-legend-count" data-count="'.$nature.'"></span>';
	print '</span>';
}
print '</div>';

// Route with several stops (js/osmroute.js)
print '<div id="osm_route" class="osm-route"></div>';

print '<div id="map" class="divmap" style="width: 100%; height: 600px; min-height: 400px;"></div>';
print '<div id="osm_errors_title"'.(count($errors) ? '' : ' class="hidden"').'><br>'.$langs->trans("OpenStreetMapFollowingAddressCantBeLocalized").'</div>';
// An address not located links to the form of its card (new tab); it is searched again on the next visit
$editurl = openstreetmap_list_edit_url($mode);
print '<ul id="osm_errors">';
foreach ($errors as $err) {
	print '<li><a class="osm-error-fix" href="'.dol_escape_htmltag($editurl.((int) $err['id'])).'" target="_blank" rel="noopener" title="'.dol_escape_htmltag($langs->trans("OpenStreetMapFixAddress")).'">';
	print '<span class="fa fa-pencil-alt paddingright"></span>'.dol_escape_htmltag($err['name']).'</a>';
	print ' - '.dol_escape_htmltag($err['address']).' <span class="opacitymedium">('.dol_escape_htmltag($err['label']).')</span></li>';
}
print '</ul>';

$jsconf = array(
	'route' => (openstreetmap_routes_enabled() ? array_merge(openstreetmap_route_jsconfig($db, $routedata), array('resume' => ($routeresume ? 1 : 0))) : null),
	'tools' => openstreetmap_maptools_txt(),
	'markers' => $markers,
	'pending' => $togeocode,
	'nbpending' => count($pending),
	'url' => dol_buildpath('/openstreetmap/ajax/geocode.php', 1),
	'mode' => $mode,
	'filters' => $filters,
	'view' => openstreetmap_map_view($db),
	'editurl' => $editurl,
	'lat' => (float) getDolGlobalString('OPENSTREETMAP_DEFAULT_LAT', '52.2'),
	'lon' => (float) getDolGlobalString('OPENSTREETMAP_DEFAULT_LON', '5.3'),
	'tileurl' => openstreetmap_get_tile_url(),
	'attribution' => openstreetmap_get_tile_attribution(),
	'txt' => array(
		'fix' => $langs->transnoentitiesnoconv("OpenStreetMapFixAddress"),
		'done' => $langs->transnoentitiesnoconv("OpenStreetMapGeocodingDone"),
		'stopped' => $langs->transnoentitiesnoconv("OpenStreetMapGeocodingStopped"),
		'unavailable' => $langs->transnoentitiesnoconv("OpenStreetMapGeocodingServiceUnavailable"),
		'session' => $langs->transnoentitiesnoconv("OpenStreetMapGeocodingSessionLost"),
		'inprogress' => $langs->transnoentitiesnoconv("OpenStreetMapGeocodingInProgress"),
	),
);
print '<script>
(function() {
	var cfg = '.openstreetmap_json_for_script($jsconf).';

	// Fit the map to the remaining height of the window (at least 400px), also after resizing the window
	var el = document.getElementById("map");
	function fitHeight() {
		var top = el.getBoundingClientRect().top + window.pageYOffset;
		var height = window.innerHeight - top - 20;
		if (height < 400) {
			height = Math.max(400, window.innerHeight - 40);
		}
		el.style.height = height + "px";
	}
	fitHeight();

	var map = L.map("map").setView([cfg.lat, cfg.lon], 7);
	el.osmMap = map;	/* For other scripts of the page */
	L.tileLayer(cfg.tileurl, {maxZoom: 19, attribution: cfg.attribution}).addTo(map);
	L.control.scale().addTo(map);
	var group = (typeof L.markerClusterGroup === "function") ? L.markerClusterGroup() : L.featureGroup();
	var legend = new OsmMarkers.Legend(group, "osm_legend");
	var route = null;
	var picking = false;
	/* While picking stops on the map, markers have no popup: a click adds or removes the stop */
	function setMarkerPicking(marker, on) {
		if (on && marker.getPopup()) {
			marker.osmPopup = marker.getPopup();
			marker.unbindPopup();
		} else if (!on && marker.osmPopup) {
			marker.bindPopup(marker.osmPopup);
			marker.osmPopup = null;
		}
	}
	function addMarker(m) {
		var marker = OsmMarkers.marker(m.lat, m.lon, m.natures, m.popup);	/* popup escaped by the server */
		marker.osmName = m.name || "";
		marker.osmText = m.address || "";
		marker.osmStop = {key: cfg.mode + "-" + m.id, type: cfg.mode, id: m.id, name: m.name || "", address: m.address || "", lat: m.lat, lon: m.lon};
		setMarkerPicking(marker, picking);
		legend.add(marker);
	}
	group.on("click", function(e) {
		if (picking && route && e.layer && e.layer.osmStop) {
			route.togglePick(e.layer.osmStop);
		}
	});
	cfg.markers.forEach(addMarker);
	/* My location, full screen, print, search of the markers shown by the legend */
	new OsmMapTools(map, {txt: cfg.tools, locate: true, fullscreen: true, print: true, search: {
		group: group,
		markers: function() { return legend.markers.filter(function(m) { return legend.visible(m); }); }
	}});
	map.addLayer(group);
	/* Route: started after the markers, so a problem there never hides them */
	if (cfg.route) {
		try {
			route = new OsmDirections.Route(cfg.route, "osm_route", {
				map: map,
				setPicking: function(on) {
					picking = on;
					map.closePopup();
					legend.markers.forEach(function(m) { setMarkerPicking(m, on); });
				},
				visible: function() {
					/* Markers shown by the legend, in the visible part of the map */
					var bounds = map.getBounds();
					return legend.markers.filter(function(m) {
						return legend.visible(m) && bounds.contains(m.getLatLng());
					}).map(function(m) { return m.osmStop; });
				}
			});
		} catch (e) {
			console.log("openstreetmap route: " + e.message);
		}
	}
	/* First view (setup): city, municipality or country of the company, or all the markers; a saved route shows itself */
	if (route && cfg.route.route) {
		route.draw(true);
	} else if (cfg.view.mode !== "all" && cfg.view.bbox) {
		map.fitBounds([[cfg.view.bbox[0], cfg.view.bbox[1]], [cfg.view.bbox[2], cfg.view.bbox[3]]]);
	} else if (cfg.view.mode !== "all") {
		map.setView([cfg.view.lat, cfg.view.lon], cfg.view.zoom);
	} else if (cfg.markers.length > 0) {
		map.fitBounds(group.getBounds(), {padding: [20, 20], maxZoom: 15});
	}

	var timer = null;
	window.addEventListener("resize", function() {
		clearTimeout(timer);
		timer = setTimeout(function() {
			fitHeight();
			map.invalidateSize();
		}, 150);
	});

	// Locate the addresses not located yet, one request at a time, so the server and the external
	// services are never asked more than one address at once. Stop after 3 errors of the service in a row,
	// and at once when the session is lost (answer that is not JSON, for example the login page) or refused.
	var queue = cfg.pending.slice(0);
	var stopped = false;
	var serviceerrors = 0;
	var nbnotreached = 0;	/* Addresses the service did not answer for */
	var nbmarkers = cfg.markers.length;
	var nbpending = cfg.nbpending;
	var nberrors = parseInt(document.getElementById("osm_nberrors").textContent, 10) || 0;
	function setText(id, value) {
		var e = document.getElementById(id);
		if (e) {
			e.textContent = value;
		}
	}
	function finish(message) {
		setText("osm_progress_text", message);
		var stop = document.getElementById("osm_stop");
		if (stop) {
			stop.style.display = "none";
		}
	}
	function located() {
		/* The address has a final result: it is not pending anymore */
		nbpending = Math.max(0, nbpending - 1);
	}
	function serviceError() {
		serviceerrors++;
		nbnotreached++;
		if (serviceerrors >= 3) {
			finish(cfg.txt.unavailable);
			return false;
		}
		return true;
	}
	function next() {
		if (stopped) {
			finish(cfg.txt.stopped);
			return;
		}
		if (!queue.length) {
			finish(nbnotreached > 0 ? cfg.txt.unavailable : cfg.txt.done);
			return;
		}
		var id = queue.shift();
		var params = new URLSearchParams(cfg.filters);
		params.set("mode", cfg.mode);
		params.set("id", id);
		fetch(cfg.url + "?" + params.toString(), {credentials: "same-origin", headers: {"Accept": "application/json"}})
			.then(function(r) {
				return r.text().then(function(text) {
					var data = null;
					try {
						data = JSON.parse(text);
					} catch (e) {
						data = null;
					}
					return {status: r.status, data: (data && typeof data === "object") ? data : null};
				});
			})
			.then(function(res) {
				var data = res.data;
				var goon = true;
				if (!data || res.status === 401 || res.status === 403) {
					/* Not JSON (login page after the end of the session) or access refused: no need to go on */
					finish(cfg.txt.session);
					return;
				}
				if (typeof data.lat === "number" && typeof data.lon === "number") {
					serviceerrors = 0;
					addMarker(data);
					nbmarkers++;
					located();
				} else if (data.error === "NOT_FOUND" || data.error === "NO_ADDRESS") {
					/* Deleted, filtered out meanwhile, or no address: nothing to show */
					serviceerrors = 0;
					located();
				} else if (data.error === "ZERO_RESULTS") {
					serviceerrors = 0;
					located();
					nberrors++;
					var li = document.createElement("li");
					var fix = document.createElement("a");
					fix.className = "osm-error-fix";
					fix.href = cfg.editurl + encodeURIComponent(data.id);
					fix.target = "_blank";
					fix.rel = "noopener";
					fix.title = cfg.txt.fix;
					var icon = document.createElement("span");
					icon.className = "fa fa-pencil-alt paddingright";
					fix.appendChild(icon);
					fix.appendChild(document.createTextNode(data.name || ""));
					li.appendChild(fix);
					li.appendChild(document.createTextNode(" - " + (data.address || "") + " "));
					var why = document.createElement("span");
					why.className = "opacitymedium";
					why.textContent = "(" + (data.label || data.error) + ")";
					li.appendChild(why);
					document.getElementById("osm_errors").appendChild(li);
					document.getElementById("osm_errors_title").classList.remove("hidden");
				} else {
					/* SERVICE_UNAVAILABLE, or an error of the server (HTTP 4xx/5xx): the address stays pending */
					goon = serviceError();
				}
				setText("osm_nbmarkers", nbmarkers);
				setText("osm_nberrors", nberrors);
				setText("osm_nbpending", nbpending);
				if (goon) {
					next();
				}
			})
			.catch(function() {
				/* Network error */
				if (serviceError()) {
					next();
				}
			});
	}
	var stop = document.getElementById("osm_stop");
	if (stop) {
		stop.addEventListener("click", function(e) {
			e.preventDefault();
			stopped = true;
		});
	}
	if (queue.length) {
		next();
	}
})();
</script>';

llxFooter();

$db->close();
