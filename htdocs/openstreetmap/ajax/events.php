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
 *       \file       htdocs/openstreetmap/ajax/events.php
 *       \ingroup    openstreetmap
 *       \brief      Map of events (maps_events.php):
 *                   - assign (POST): assign items to an employee (events, interventions, items of other modules);
 *                   - locate (GET): locate the address of an object of another module, given and signed by the page.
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
 * @var HookManager $hookmanager
 * @var User $user
 * @var Societe $mysoc
 */

dol_include_once("/openstreetmap/lib/openstreetmap.lib.php");
dol_include_once("/openstreetmap/lib/eventsmap.lib.php");

top_httphead('application/json');

/**
 *  Print a JSON answer and exit
 *
 *  @param	array<string,mixed>	$data		Data to return
 *  @param	int		$httpcode	HTTP code
 *  @return	void
 */
function openstreetmap_events_answer($data, $httpcode = 200)
{
	http_response_code($httpcode);
	print json_encode($data);
	exit;
}

$action = GETPOST('action', 'aZ09');

// Security check: same as the map of events; each item is checked again when it is assigned
if (!isModEnabled('openstreetmap') || !count(openstreetmap_events_allowed($user))) {
	openstreetmap_events_answer(array('error' => 'FORBIDDEN'), 403);
}
$langs->loadLangs(array("openstreetmap@openstreetmap"));
$hookmanager->initHooks(array('openstreetmapeventsmap'));

if ($action == 'assign' && $_SERVER['REQUEST_METHOD'] == 'POST') {
	$rawkeys = GETPOST('items', 'array:alphanohtml');
	$keys = array();
	foreach ((is_array($rawkeys) ? array_slice(array_values($rawkeys), 0, OPENSTREETMAP_EVENTS_MAX) : array()) as $raw) {
		$key = openstreetmap_events_clean_key(is_string($raw) ? $raw : '', false);
		if ($key !== '') {
			$keys[] = $key;
		}
	}
	$assignee = (string) GETPOST('assignee', 'alphanohtml');
	if (!count($keys)) {
		openstreetmap_events_answer(array('error' => 'NOTHING'));
	}
	$result = openstreetmap_events_assign($db, $user, $keys, $assignee, $hookmanager);
	openstreetmap_events_answer($result);
}

if ($action == 'locate') {
	if (session_status() == PHP_SESSION_ACTIVE) {
		session_write_close();	// Do not block the other pages of the user while the service answers
	}
	$type = GETPOST('type', 'aZ09');
	$id = GETPOSTINT('id');
	$obj = (object) array(
		'address' => GETPOST('address', 'alphanohtml'), 'zip' => GETPOST('zip', 'alphanohtml'), 'town' => GETPOST('town', 'alphanohtml'),
		'country_code' => dol_strtoupper(GETPOST('country_code', 'aZ09')), 'country' => '',
	);
	if (!preg_match('/^[a-z][a-z0-9_]{0,15}$/', $type) || in_array($type, array('thirdparty', 'contact', 'member', 'user', 'company')) || $id <= 0
		|| !hash_equals(openstreetmap_events_place_sign($type, $id, openstreetmap_address_key($obj)), GETPOST('sign', 'alphanohtml'))) {
		openstreetmap_events_answer(array('error' => 'FORBIDDEN'), 403);
	}
	$point = openstreetmap_get_coordinates($db, $type, $id, $obj);
	if (isset($point['lat'])) {
		openstreetmap_events_answer(array('lat' => (float) $point['lat'], 'lon' => (float) $point['lon']));
	}
	openstreetmap_events_answer(array('error' => isset($point['error']) ? $point['error'] : 'SERVICE_UNAVAILABLE'));
}

openstreetmap_events_answer(array('error' => 'BAD_ACTION'), 400);
