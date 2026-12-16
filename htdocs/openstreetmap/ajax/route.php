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
 *       \file       htdocs/openstreetmap/ajax/route.php
 *       \ingroup    openstreetmap
 *       \brief      Routes with several stops (js/osmroute.js): search of stops (GET), line of the route and best
 *                   order of the stops from the routing server (POST), saved routes (list, load, save, delete)
 */

if (!defined('NOTOKENRENEWAL')) define('NOTOKENRENEWAL', '1');
if (!defined('NOREQUIREMENU'))  define('NOREQUIREMENU', '1');
if (!defined('NOREQUIREHTML'))  define('NOREQUIREHTML', '1');
if (!defined('NOREQUIREAJAX'))  define('NOREQUIREAJAX', '1');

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

dol_include_once("/openstreetmap/lib/openstreetmap.lib.php");
dol_include_once("/openstreetmap/lib/routing.lib.php");
dol_include_once("/openstreetmap/class/openstreetmaproute.class.php");

top_httphead('application/json');

/**
 *  Print a JSON answer and exit
 *
 *  @param	array<string,mixed>	$data		Data to return
 *  @param	int		$httpcode	HTTP code
 *  @return	void
 */
function openstreetmap_route_answer($data, $httpcode = 200)
{
	http_response_code($httpcode);
	print json_encode($data);
	exit;
}

$action = GETPOST('action', 'aZ09');
$id = GETPOSTINT('id');

// Security check: users who can see one of the maps
if (!isModEnabled('openstreetmap') || !openstreetmap_routes_enabled()) {
	openstreetmap_route_answer(array('error' => 'DISABLED'), 403);
}
if (!openstreetmap_route_user_allowed($user)) {
	openstreetmap_route_answer(array('error' => 'FORBIDDEN'), 403);
}
$langs->loadLangs(array("openstreetmap@openstreetmap"));


/*
 * Actions (no change in the database: the session is released, so other pages are not blocked meanwhile)
 */

if (in_array($action, array('search', 'compute', 'optimize'))) {
	if (session_status() == PHP_SESSION_ACTIVE) {
		session_write_close();
	}
	@set_time_limit(60);
}

if ($action == 'search') {
	$q = trim(GETPOST('q', 'alphanohtml'));
	$final = GETPOSTINT('final');
	$answer = array('objects' => array(), 'places' => array(), 'provider' => '');
	if (dol_strlen($q) < 2) {
		openstreetmap_route_answer($answer);
	}
	$answer['objects'] = openstreetmap_route_object_search($db, $user, $q);
	$near = null;
	$company = openstreetmap_company_point($db, 1);
	if (isset($company['lat'])) {
		$near = array('lat' => (float) $company['lat'], 'lon' => (float) $company['lon']);
	}
	$places = openstreetmap_place_search($q, $final, $langs->defaultlang, $near);
	if (is_array($places)) {
		$answer['places'] = $places['items'];
		$answer['provider'] = $places['provider'];
	} elseif (!count($answer['objects'])) {
		$answer['error'] = $places;
	}
	openstreetmap_route_answer($answer);
}

if ($action == 'compute' || $action == 'optimize') {
	if (openstreetmap_routing_url() === '') {
		openstreetmap_route_answer(array('error' => 'DISABLED'));
	}
	$points = openstreetmap_routing_points(GETPOST('points', 'alphanohtml'));
	if (!is_array($points)) {
		openstreetmap_route_answer(array('error' => $points));
	}
	if ($action == 'compute') {
		$route = openstreetmap_osrm_route($points);
		openstreetmap_route_answer(is_array($route) ? $route : array('error' => $route));
	}

	$fixedstart = (bool) GETPOSTINT('fixedstart');
	$end = GETPOST('end', 'aZ09');
	if (!in_array($end, array('start', 'fixed', 'free')) || ($end == 'start' && !$fixedstart)) {
		$end = 'free';
	}
	$matrix = openstreetmap_routing_matrix($points);
	$order = openstreetmap_route_optimize($matrix['matrix'], $fixedstart, $end);
	$ordered = array();
	foreach ($order as $index) {
		$ordered[] = $points[$index];
	}
	if ($end == 'start') {
		$ordered[] = $points[0];	// Back to the start
	}
	$route = openstreetmap_osrm_route($ordered);
	openstreetmap_route_answer(array(
		'order' => $order,
		'approximate' => $matrix['approximate'],
		'route' => is_array($route) ? $route : array('error' => $route),
	));
}

/*
 * Saved routes (change and delete: author or administrator)
 */

if ($action == 'list') {
	$route = new OpenStreetMapRoute($db);
	$routes = $route->fetchAllForUser($user);
	if (!is_array($routes)) {
		openstreetmap_route_answer(array('error' => 'TABLES'));
	}
	$list = array();
	foreach ($routes as $r) {
		$list[] = array('id' => $r['id'], 'label' => $r['label'], 'nbstops' => $r['nbstops'], 'author' => $r['author'], 'mine' => ($r['fk_user_creat'] == $user->id ? 1 : 0));
	}
	openstreetmap_route_answer(array('routes' => $list));
}

if ($action == 'load') {
	$route = new OpenStreetMapRoute($db);
	if ($id <= 0 || $route->fetch($id) <= 0 || !$route->canRead($user)) {
		openstreetmap_route_answer(array('error' => 'NOT_FOUND'));
	}
	openstreetmap_route_answer(array('route' => openstreetmap_route_for_script($route, $user)));
}

if ($action == 'save') {
	$data = json_decode(GETPOST('data', 'restricthtml'), true);
	$route = new OpenStreetMapRoute($db);
	if ($id > 0) {
		if ($route->fetch($id) <= 0 || !$route->canWrite($user)) {
			openstreetmap_route_answer(array('error' => 'NOT_FOUND'));
		}
	}
	$error = openstreetmap_route_from_data($route, $data);
	if ($error) {
		openstreetmap_route_answer(array('error' => $error));
	}
	$result = ($id > 0 ? $route->update($user) : $route->create($user));
	if ($result <= 0) {
		dol_syslog("openstreetmap ajax/route.php save: ".$route->error, LOG_ERR);
		openstreetmap_route_answer(array('error' => 'TABLES'));
	}
	openstreetmap_route_answer(array('id' => (int) $route->id));
}

if ($action == 'delete') {
	$route = new OpenStreetMapRoute($db);
	if ($id <= 0 || $route->fetch($id) <= 0 || !$route->canWrite($user)) {
		openstreetmap_route_answer(array('error' => 'NOT_FOUND'));
	}
	if ($route->delete($user) <= 0) {
		dol_syslog("openstreetmap ajax/route.php delete: ".$route->error, LOG_ERR);
		openstreetmap_route_answer(array('error' => 'TABLES'));
	}
	openstreetmap_route_answer(array('deleted' => (int) $id));
}

openstreetmap_route_answer(array('error' => 'BAD_ACTION'), 400);
