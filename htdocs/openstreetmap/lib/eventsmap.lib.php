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
 *	\file			htdocs/openstreetmap/lib/eventsmap.lib.php
 *  \ingroup		openstreetmap
 *  \brief			Map of the events of the agenda and of the interventions, per user
 *
 *  Items are placed at the address of their third party (or contact), with the coordinates stored by the module.
 */

dol_include_once('/openstreetmap/lib/openstreetmap.lib.php');

/**
 *  Max number of events or of interventions on the map
 */
define('OPENSTREETMAP_EVENTS_MAX', 2000);

/**
 *  Return what the user may see on the map of events: 'event' (agenda) and 'intervention'
 *
 *  @param		User		$user		User
 *  @return		string[]
 *  @phan-suppress PhanPluginMoreSpecificActualReturnType
 */
function openstreetmap_events_allowed($user)
{
	global $conf;

	$types = array();
	if (isModEnabled('agenda') && ($user->hasRight('agenda', 'myactions', 'read') || $user->hasRight('agenda', 'allactions', 'read'))) {
		$types[] = 'event';
	}
	if ((isModEnabled('intervention') || !empty($conf->modules['ficheinter'])) && $user->hasRight('ficheinter', 'lire')) {	// 'intervention' is known by isModEnabled() only on recent versions
		$types[] = 'intervention';
	}
	return $types;
}

/**
 *  Return if the user may see the events of all users (and so choose the users of the map)
 *
 *  @param		User		$user		User
 *  @return		bool
 */
function openstreetmap_events_allusers($user)
{
	return ($user->hasRight('agenda', 'allactions', 'read') || (!in_array('event', openstreetmap_events_allowed($user)) && $user->hasRight('ficheinter', 'lire')));
}

/**
 *  Return the events and the interventions of a period, with their users and their place
 *
 *  @param		DoliDB		$db			Database handler
 *  @param		User		$user		User
 *  @param		int			$from		Start of the period (timestamp, included)
 *  @param		int			$to			End of the period (timestamp, excluded)
 *  @param		int[]		$userids	Users to show (empty = all the users the user may see)
 *  @param		string[]	$types		'event' and/or 'intervention'
 *  @return		array<int,array<string,mixed>>		Items sorted by start
 *  @phan-suppress PhanPluginMoreSpecificActualReturnType
 */
function openstreetmap_events_items($db, $user, $from, $to, $userids, $types)
{
	$items = array();
	$allowed = openstreetmap_events_allowed($user);
	$userids = array_values(array_filter(array_map('intval', $userids)));
	if (!openstreetmap_events_allusers($user)) {
		$userids = array((int) $user->id);	// Only own events and interventions
	}

	if (in_array('event', $types) && in_array('event', $allowed)) {
		$sql = "SELECT a.id, a.label, a.datep, a.datep2, a.fulldayevent, a.percent, a.fk_soc, a.fk_contact, a.fk_user_action, a.location,";
		$sql .= " c.code as type_code, c.libelle as type_label, s.nom as socname";
		$sql .= " FROM ".$db->prefix()."actioncomm as a";
		$sql .= " LEFT JOIN ".$db->prefix()."c_actioncomm as c ON c.id = a.fk_action";
		$sql .= " LEFT JOIN ".$db->prefix()."societe as s ON s.rowid = a.fk_soc";
		$sql .= " WHERE a.entity IN (".getEntity('agenda').")";
		$sql .= " AND a.datep < '".$db->idate($to)."'";
		$sql .= " AND (a.datep >= '".$db->idate($from)."' OR (a.datep2 IS NOT NULL AND a.datep2 >= '".$db->idate($from)."'))";
		$sql .= " AND (c.type IS NULL OR c.type <> 'systemauto')";	// Not the events recorded automatically (emails, validations...)
		if (!$user->hasRight('agenda', 'allactions', 'read')) {
			$sql .= " AND (a.fk_user_action = ".((int) $user->id)." OR a.id IN (SELECT ar.fk_actioncomm FROM ".$db->prefix()."actioncomm_resources as ar WHERE ar.element_type = 'user' AND ar.fk_element = ".((int) $user->id)."))";
		}
		if (!$user->hasRight('societe', 'client', 'voir')) {
			$sql .= " AND (a.fk_soc IS NULL OR a.fk_soc IN (SELECT sc.fk_soc FROM ".$db->prefix()."societe_commerciaux as sc WHERE sc.fk_user = ".((int) $user->id)."))";
		}
		if (count($userids)) {
			$sql .= " AND (a.fk_user_action IN (".$db->sanitize(implode(',', $userids)).") OR a.id IN (SELECT ar.fk_actioncomm FROM ".$db->prefix()."actioncomm_resources as ar WHERE ar.element_type = 'user' AND ar.fk_element IN (".$db->sanitize(implode(',', $userids)).")))";
		}
		$sql .= " ORDER BY a.datep ASC, a.id ASC";
		$sql .= $db->plimit(OPENSTREETMAP_EVENTS_MAX);
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("openstreetmap_events_items events: ".$db->lasterror(), LOG_ERR);
		} else {
			$events = array();
			while ($obj = $db->fetch_object($resql)) {
				$users = array();
				if ($obj->fk_user_action > 0) {
					$users[] = (int) $obj->fk_user_action;
				}
				$events[(int) $obj->id] = array(
					'key' => 'event-'.((int) $obj->id), 'type' => 'event', 'id' => (int) $obj->id, 'source' => 'agenda', 'icon' => 'fa-calendar-alt',
					'label' => (string) $obj->label, 'ref' => '', 'kind' => (string) ($obj->type_label ?: $obj->type_code),
					'start' => (int) $db->jdate($obj->datep), 'end' => ($obj->datep2 ? (int) $db->jdate($obj->datep2) : null),
					'fullday' => (int) $obj->fulldayevent, 'done' => ((int) $obj->percent == 100 ? 1 : 0),
					'socid' => (int) $obj->fk_soc, 'socname' => (string) $obj->socname, 'contactid' => (int) $obj->fk_contact,
					'location' => (string) $obj->location, 'users' => $users,
					'assignable' => ($user->hasRight('agenda', 'allactions', 'create') || ($user->hasRight('agenda', 'myactions', 'create') && (int) $obj->fk_user_action == (int) $user->id)) ? 1 : 0,
					'url' => DOL_URL_ROOT.'/comm/action/card.php?id='.((int) $obj->id),
				);
			}
			$db->free($resql);
			// Users assigned to the events, in one request
			if (count($events)) {
				$sql = "SELECT ar.fk_actioncomm, ar.fk_element FROM ".$db->prefix()."actioncomm_resources as ar";
				$sql .= " WHERE ar.element_type = 'user' AND ar.fk_actioncomm IN (".$db->sanitize(implode(',', array_keys($events))).")";
				$resql = $db->query($sql);
				if ($resql) {
					while ($obj = $db->fetch_object($resql)) {
						if (isset($events[(int) $obj->fk_actioncomm]) && !in_array((int) $obj->fk_element, $events[(int) $obj->fk_actioncomm]['users'])) {
							$events[(int) $obj->fk_actioncomm]['users'][] = (int) $obj->fk_element;
						}
					}
					$db->free($resql);
				}
			}
			$items = array_merge($items, array_values($events));
		}
	}

	if (in_array('intervention', $types) && in_array('intervention', $allowed)) {
		// Date of an intervention: its first line in the period, else its planned start (dateo), else its date (datei)
		$sql = "SELECT f.rowid, f.ref, f.description, f.fk_soc, f.fk_statut, f.dateo, f.datee, f.datei, f.fk_user_author, s.nom as socname,";
		$sql .= " (SELECT MIN(d.date) FROM ".$db->prefix()."fichinterdet as d WHERE d.fk_fichinter = f.rowid AND d.date >= '".$db->idate($from)."' AND d.date < '".$db->idate($to)."') as linedate";
		$sql .= " FROM ".$db->prefix()."fichinter as f";
		$sql .= " LEFT JOIN ".$db->prefix()."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity('intervention').")";
		$sql .= " AND (";
		$sql .= " (f.dateo IS NOT NULL AND f.dateo < '".$db->idate($to)."' AND (f.dateo >= '".$db->idate($from)."' OR (f.datee IS NOT NULL AND f.datee >= '".$db->idate($from)."')))";
		$sql .= " OR (f.dateo IS NULL AND f.datei IS NOT NULL AND f.datei >= '".$db->idate($from)."' AND f.datei < '".$db->idate($to)."')";
		$sql .= " OR EXISTS (SELECT d2.rowid FROM ".$db->prefix()."fichinterdet as d2 WHERE d2.fk_fichinter = f.rowid AND d2.date >= '".$db->idate($from)."' AND d2.date < '".$db->idate($to)."')";
		$sql .= ")";
		if (!$user->hasRight('societe', 'client', 'voir')) {
			$sql .= " AND f.fk_soc IN (SELECT sc.fk_soc FROM ".$db->prefix()."societe_commerciaux as sc WHERE sc.fk_user = ".((int) $user->id).")";
		}
		$sql .= " ORDER BY f.dateo ASC, f.rowid ASC";
		$sql .= $db->plimit(OPENSTREETMAP_EVENTS_MAX);
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("openstreetmap_events_items interventions: ".$db->lasterror(), LOG_ERR);
		} else {
			$inters = array();
			$statuses = array(0 => 'Draft', 1 => 'Validated', 2 => 'StatusInterInvoiced', 3 => 'Done');
			while ($obj = $db->fetch_object($resql)) {
				// Planned dates (dateo, datee) have no hour: without line in the period, the intervention is for the day
				$start = $obj->linedate ? $db->jdate($obj->linedate) : ($obj->dateo ? $db->jdate($obj->dateo) : $db->jdate($obj->datei));
				$inters[(int) $obj->rowid] = array(
					'key' => 'intervention-'.((int) $obj->rowid), 'type' => 'intervention', 'id' => (int) $obj->rowid, 'source' => 'ficheinter', 'icon' => 'fa-tools',
					'label' => dol_trunc(dol_string_nohtmltag((string) $obj->description, 1), 80), 'ref' => (string) $obj->ref,
					'kind' => (isset($statuses[(int) $obj->fk_statut]) ? $statuses[(int) $obj->fk_statut] : ''),
					'start' => (int) $start, 'end' => ($obj->datee && !$obj->linedate ? (int) $db->jdate($obj->datee) : null),
					'fullday' => ($obj->linedate ? 0 : 1), 'done' => ((int) $obj->fk_statut == 3 ? 1 : 0),
					'socid' => (int) $obj->fk_soc, 'socname' => (string) $obj->socname, 'contactid' => 0, 'location' => '',
					'users' => array(), 'author' => (int) $obj->fk_user_author,
					'assignable' => $user->hasRight('ficheinter', 'creer') ? 1 : 0,
					'url' => DOL_URL_ROOT.'/fichinter/card.php?id='.((int) $obj->rowid),
				);
			}
			$db->free($resql);
			// Employees: internal contacts "Intervening" (a type of contact to activate in the dictionary), else
			// "Responsible for intervention follow-up", else the author. One request.
			$contacts = array();
			if (count($inters)) {
				$sql = "SELECT ec.element_id, ec.fk_socpeople, tc.code FROM ".$db->prefix()."element_contact as ec";
				$sql .= " INNER JOIN ".$db->prefix()."c_type_contact as tc ON tc.rowid = ec.fk_c_type_contact";
				$sql .= " WHERE tc.element = 'fichinter' AND tc.source = 'internal' AND tc.code IN ('INTERVENING', 'INTERREPFOLL')";
				$sql .= " AND ec.element_id IN (".$db->sanitize(implode(',', array_keys($inters))).")";
				$resql = $db->query($sql);
				if ($resql) {
					while ($obj = $db->fetch_object($resql)) {
						$contacts[(int) $obj->element_id][(string) $obj->code][] = (int) $obj->fk_socpeople;
					}
					$db->free($resql);
				}
			}
			foreach ($inters as $id => $inter) {
				if (!empty($contacts[$id]['INTERVENING'])) {
					$inters[$id]['users'] = array_values(array_unique($contacts[$id]['INTERVENING']));
				} elseif (!empty($contacts[$id]['INTERREPFOLL'])) {
					$inters[$id]['users'] = array_values(array_unique($contacts[$id]['INTERREPFOLL']));
				} elseif ($inter['author'] > 0) {
					$inters[$id]['users'] = array($inter['author']);
				}
				unset($inters[$id]['author']);
				if (count($userids) && !count(array_intersect($userids, $inters[$id]['users']))) {
					unset($inters[$id]);
				}
			}
			$items = array_merge($items, array_values($inters));
		}
	}

	foreach ($items as $i => $item) {
		$items[$i]['assignees'] = array();
		foreach ($item['users'] as $uid) {
			$items[$i]['assignees'][] = 'user-'.((int) $uid);
		}
		$items[$i]['lines'] = array();
		$point = openstreetmap_events_location_point($item['location']);
		if ($point !== null) {
			// Coordinates typed at the start of the location of the event
			$items[$i]['place'] = array('lat' => $point[0], 'lon' => $point[1], 'name' => '', 'address' => dol_trunc(trim($item['location']), 255));
		} else {
			$items[$i]['place'] = array('thirdparty' => (int) $item['socid'], 'contact' => (int) $item['contactid']);
		}
	}
	usort($items, 'openstreetmap_events_compare');
	return $items;
}

/**
 *  Return the coordinates at the start of the location of an event: "lat, lon" in decimal degrees, for example
 *  "48.8584, 2.2945 - Gate B" or "geo:48.8584,2.2945". Both numbers need decimals ("12, 34 Main street" is an address).
 *
 *  @param		string		$location	Location of the event
 *  @return		array{0:float,1:float}|null	Latitude and longitude, or null
 */
function openstreetmap_events_location_point($location)
{
	if (!preg_match('/^\s*(?:geo:\s*)?([-+]?[0-9]{1,3}\.[0-9]+)\s*,\s*([-+]?[0-9]{1,3}\.[0-9]+)(?![0-9.])/i', (string) $location, $reg)) {
		return null;
	}
	$lat = (float) $reg[1];
	$lon = (float) $reg[2];
	if (abs($lat) > 90 || abs($lon) > 180 || ($lat == 0 && $lon == 0)) {
		return null;
	}
	return array($lat, $lon);
}

/**
 *  Compare 2 items of the map of events: by start, then by key
 *
 *  @param		array<string,mixed>	$a		Item
 *  @param		array<string,mixed>	$b		Item
 *  @return		int
 */
function openstreetmap_events_compare($a, $b)
{
	if ($a['start'] == $b['start']) {
		return strcmp((string) $a['key'], (string) $b['key']);
	}
	return ($a['start'] < $b['start'] ? -1 : 1);
}

/**
 *  Add the place of each item: coordinates given by the item, or stored for its third party or contact; else 'pending'
 *  (located by the browser) or 'none' (no address). One request per kind of object.
 *
 *  @param		DoliDB		$db			Database handler
 *  @param		User		$user		User
 *  @param		array<int,array<string,mixed>>	$items	Items of openstreetmap_events_items()
 *  @return		array<int,array<string,mixed>>			Items with 'place' => array(mode, id, lat, lon, state, address, name)
 */
function openstreetmap_events_places($db, $user, $items)
{
	global $mysoc;

	$ids = array('thirdparty' => array(), 'contact' => array());
	foreach ($items as $item) {
		$place = $item['place'];
		if (!empty($place['thirdparty'])) {
			$ids['thirdparty'][$place['thirdparty']] = (int) $place['thirdparty'];
		} elseif (!empty($place['contact'])) {
			$ids['contact'][$place['contact']] = (int) $place['contact'];
		}
	}
	$places = array();
	foreach ($ids as $mode => $list) {
		if (!count($list)) {
			continue;
		}
		// Same request as the maps (same permissions), for the objects of the items only
		$resql = $db->query(openstreetmap_list_sql($db, $user, $mode, array('socid' => 0, 'search_status' => '-1', 'only_ids' => array_values($list))));
		if (!$resql) {
			dol_syslog("openstreetmap_events_places: ".$db->lasterror(), LOG_ERR);
			continue;
		}
		while ($obj = $db->fetch_object($resql)) {
			if (empty($obj->country_code)) {
				$obj->country_code = $mysoc->country_code;
			}
			$place = array('mode' => $mode, 'id' => (int) $obj->id, 'lat' => null, 'lon' => null, 'state' => 'none', 'address' => openstreetmap_list_address($obj), 'name' => openstreetmap_list_name($obj));
			if ($obj->result_code == 'OK' && $obj->latitude !== null && $obj->gaddress === openstreetmap_address_key($obj)) {
				$place['lat'] = (float) $obj->latitude;
				$place['lon'] = (float) $obj->longitude;
				$place['state'] = 'ok';
			} elseif (trim((string) $obj->address.(string) $obj->zip.(string) $obj->town) !== '') {
				// Not located yet, address changed, or not found: the browser asks ajax/geocode.php (which knows)
				$place['state'] = ($obj->result_code == 'ZERO_RESULTS' && $obj->gaddress === openstreetmap_address_key($obj)) ? 'notfound' : 'pending';
			}
			$places[$mode.'-'.((int) $obj->id)] = $place;
		}
		$db->free($resql);
	}
	foreach ($items as $i => $item) {
		$given = $item['place'];
		$none = array('mode' => '', 'id' => 0, 'lat' => null, 'lon' => null, 'state' => 'none', 'address' => '', 'name' => (string) (isset($given['name']) ? $given['name'] : ''));
		if (isset($given['lat'], $given['lon'])) {
			// Coordinates given by the item
			$none['lat'] = (float) $given['lat'];
			$none['lon'] = (float) $given['lon'];
			$none['state'] = 'ok';
			$none['address'] = (string) (isset($given['address']) ? $given['address'] : '');
			$items[$i]['place'] = $none;
		} elseif (!empty($given['thirdparty']) || !empty($given['contact'])) {
			$key = (!empty($given['thirdparty']) ? 'thirdparty-'.((int) $given['thirdparty']) : 'contact-'.((int) $given['contact']));
			$items[$i]['place'] = isset($places[$key]) ? $places[$key] : $none;
		} else {
			$items[$i]['place'] = $none;
		}
	}
	return $items;
}

/**
 *  Return the users of the items with a color each: the color of the user card, else a color of a palette not close
 *  to a color already used. One request.
 *
 *  @param		DoliDB		$db			Database handler
 *  @param		array<int,array<string,mixed>>	$items		Items
 *  @return		array<string,array{key:string,name:string,color:string,group:string,count:int,lat:?float,lon:?float}>	Per key, users first then by name
 */
function openstreetmap_events_assignees($db, $items)
{
	$counts = array();
	foreach ($items as $item) {
		foreach ($item['assignees'] as $key) {
			$counts[$key] = (isset($counts[$key]) ? $counts[$key] : 0) + 1;
		}
	}
	$rows = array();
	$userids = array();
	foreach (array_keys($counts) as $key) {
		if (strpos($key, 'user-') === 0) {
			// @phpstan-ignore argument.type (the PHPDoc of dol_substr() wrongly types $start as string in Dolibarr 18)
			$userids[] = (int) dol_substr($key, 5);
		}
	}
	if (count($userids)) {
		$sql = "SELECT u.rowid, u.firstname, u.lastname, u.login, u.color FROM ".$db->prefix()."user as u";
		$sql .= " WHERE u.rowid IN (".$db->sanitize(implode(',', $userids)).")";
		$sql .= " ORDER BY u.lastname ASC, u.firstname ASC, u.rowid ASC";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$rows[] = array('key' => 'user-'.((int) $obj->rowid), 'name' => trim($obj->firstname.' '.$obj->lastname) ?: (string) $obj->login, 'color' => (preg_match('/^#?([0-9a-f]{6})$/i', (string) $obj->color, $reg) ? '#'.dol_strtolower($reg[1]) : ''), 'group' => '', 'lat' => null, 'lon' => null);
			}
			$db->free($resql);
		}
	}

	$palette = array('#2563eb', '#dc2626', '#16a34a', '#9333ea', '#ea580c', '#0891b2', '#ca8a04', '#db2777', '#4b5563', '#65a30d', '#7c3aed', '#0d9488');
	$taken = array();
	foreach ($rows as $row) {
		if ($row['color'] !== '') {
			$taken[] = $row['color'];
		}
	}
	$assignees = array();
	$next = 0;
	$nbcolors = count($palette);
	foreach ($rows as $row) {
		if ($row['color'] === '') {
			// The next color of the palette that is not close to a color already used
			$row['color'] = $palette[$next % $nbcolors];
			for ($try = 0; $try < $nbcolors; $try++) {
				$candidate = $palette[($next + $try) % $nbcolors];
				if (openstreetmap_color_far($candidate, $taken)) {
					$row['color'] = $candidate;
					$next += $try;
					break;
				}
			}
			$next++;
			$taken[] = $row['color'];
		}
		$row['count'] = $counts[$row['key']];
		$assignees[$row['key']] = $row;
	}
	return $assignees;
}

/**
 *  Return the HTML of the assignees of an item (colored dot and name, escaped)
 *
 *  @param	string[]	$keys		Keys of the assignees
 *  @param	array<string,array<string,mixed>>	$assignees	Assignees
 *  @return	string
 */
function openstreetmap_events_assignees_html($keys, $assignees)
{
	$out = array();
	foreach ($keys as $key) {
		if (isset($assignees[$key])) {
			$out[] = '<span class="nowraponall"><span class="osm-evt-dot" style="background: '.dol_escape_htmltag($assignees[$key]['color']).'"></span>'.dol_escape_htmltag($assignees[$key]['name']).'</span>';
		}
	}
	return implode(', ', $out);
}

/**
 *  Return if a color is far enough from colors already used (distance in RGB)
 *
 *  @param		string		$color		Color '#rrggbb'
 *  @param		string[]	$taken		Colors '#rrggbb'
 *  @return		bool
 */
function openstreetmap_color_far($color, $taken)
{
	// @phpstan-ignore argument.type, argument.type, argument.type (the PHPDoc of dol_substr() wrongly types $start as string in Dolibarr 18)
	$c = array(hexdec(dol_substr($color, 1, 2)), hexdec(dol_substr($color, 3, 2)), hexdec(dol_substr($color, 5, 2)));
	foreach ($taken as $t) {
		// @phpstan-ignore argument.type, argument.type, argument.type (the PHPDoc of dol_substr() wrongly types $start as string in Dolibarr 18)
		$o = array(hexdec(dol_substr($t, 1, 2)), hexdec(dol_substr($t, 3, 2)), hexdec(dol_substr($t, 5, 2)));
		if (sqrt(pow($c[0] - $o[0], 2) + pow($c[1] - $o[1], 2) + pow($c[2] - $o[2], 2)) < 100) {
			return false;
		}
	}
	return true;
}

/**
 *  Return the start and the end (excluded) of a period of the map of events
 *
 *  @param		string		$period		'today', 'tomorrow', 'week', 'nextweek' or 'custom'
 *  @param		int			$from		Start for 'custom' (timestamp)
 *  @param		int			$to			Last day for 'custom' (timestamp, included)
 *  @return		array{0:int,1:int}
 */
function openstreetmap_events_period($period, $from = 0, $to = 0)
{
	$now = dol_now();
	$today = dol_mktime(0, 0, 0, (int) dol_print_date($now, '%m', 'tzuserrel'), (int) dol_print_date($now, '%d', 'tzuserrel'), (int) dol_print_date($now, '%Y', 'tzuserrel'), 'tzuserrel');
	if ($period == 'tomorrow') {
		// @phpstan-ignore argument.type, argument.type (the PHPDoc of dol_time_plus_duree() wrongly types $duration_unit as int in Dolibarr 18)
		return array(dol_time_plus_duree($today, 1, 'd'), dol_time_plus_duree($today, 2, 'd'));
	}
	if ($period == 'week' || $period == 'nextweek') {
		// First day of the week of the setup (MAIN_START_WEEK: 0 = Sunday, 1 = Monday)
		$dow = (int) dol_print_date($today, '%w', 'tzuserrel');
		// @phpstan-ignore argument.type (the PHPDoc of dol_time_plus_duree() wrongly types $duration_unit as int in Dolibarr 18)
		$first = dol_time_plus_duree($today, -(($dow - getDolGlobalInt('MAIN_START_WEEK', 1) + 7) % 7), 'd');
		if ($period == 'nextweek') {
			// @phpstan-ignore argument.type (the PHPDoc of dol_time_plus_duree() wrongly types $duration_unit as int in Dolibarr 18)
			$first = dol_time_plus_duree($first, 7, 'd');
		}
		// @phpstan-ignore argument.type (the PHPDoc of dol_time_plus_duree() wrongly types $duration_unit as int in Dolibarr 18)
		return array($first, dol_time_plus_duree($first, 7, 'd'));
	}
	if ($period == 'custom' && $from > 0) {
		$end = ($to >= $from ? $to : $from);
		if (($end - $from) > 62 * 86400) {
			// @phpstan-ignore argument.type (the PHPDoc of dol_time_plus_duree() wrongly types $duration_unit as int in Dolibarr 18)
			$end = dol_time_plus_duree($from, 62, 'd');	// At most about 2 months
		}
		// @phpstan-ignore argument.type (the PHPDoc of dol_time_plus_duree() wrongly types $duration_unit as int in Dolibarr 18)
		return array($from, dol_time_plus_duree($end, 1, 'd'));
	}
	// @phpstan-ignore argument.type (the PHPDoc of dol_time_plus_duree() wrongly types $duration_unit as int in Dolibarr 18)
	return array($today, dol_time_plus_duree($today, 1, 'd'));
}

/**
 *  Return who items can be assigned to (active employees), grouped for a list of choices
 *
 *  @param		DoliDB		$db			Database handler
 *  @return		array<string,array<string,string>>		Name per key, per group
 *  @phan-suppress PhanPluginMoreSpecificActualReturnType
 */
function openstreetmap_events_assign_choices($db)
{
	global $langs;

	$groups = array();
	$group = $langs->transnoentitiesnoconv("Users");
	$sql = "SELECT u.rowid, u.firstname, u.lastname, u.login FROM ".$db->prefix()."user as u";
	$sql .= " WHERE u.statut = 1 AND u.entity IN (".getEntity('user').") AND (u.fk_soc IS NULL OR u.fk_soc = 0)";
	$sql .= " ORDER BY u.lastname ASC, u.firstname ASC";
	$sql .= $db->plimit(500);
	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$groups[$group]['user-'.((int) $obj->rowid)] = trim($obj->firstname.' '.$obj->lastname) ?: (string) $obj->login;
		}
		$db->free($resql);
	}
	return $groups;
}

/**
 *  Assign events and interventions to an employee, each checked with the permissions of the user.
 *  An item that can not be assigned is reported, the others are assigned.
 *
 *  @param		DoliDB		$db				Database handler
 *  @param		User		$user			User who assigns
 *  @param		string[]	$keys			Keys of the items
 *  @param		string		$assignee		Key of the employee ('user-<id>')
 *  @return		array{assigned:string[],errors:string[]}
 */
function openstreetmap_events_assign($db, $user, $keys, $assignee)
{
	global $langs;

	$langs->loadLangs(array("agenda", "interventions", "openstreetmap@openstreetmap"));
	$result = array('assigned' => array(), 'errors' => array());
	$touser = new User($db);
	if (!preg_match('/^user-([0-9]+)$/', (string) $assignee, $reg) || $touser->fetch((int) $reg[1]) <= 0 || (int) $touser->status != 1) {
		$result['errors'][] = $langs->transnoentitiesnoconv("OpenStreetMapAssignNoAssignee");
		return $result;
	}
	foreach ($keys as $key) {
		$itemkey = is_string($key) ? $key : '';
		if (!preg_match('/^(event|intervention)-([0-9]+)$/', $itemkey, $reg)) {
			continue;
		}
		$error = ($reg[1] == 'event' ? openstreetmap_events_assign_event($db, $user, (int) $reg[2], $touser) : openstreetmap_events_assign_intervention($db, $user, (int) $reg[2], $touser));
		if ($error === '') {
			$result['assigned'][] = $itemkey;
		} else {
			$result['errors'][] = $error;
		}
	}
	return $result;
}

/**
 *  Assign an event of the agenda to a user: the user becomes its owner and its only user
 *
 *  @param		DoliDB		$db			Database handler
 *  @param		User		$user		User who assigns
 *  @param		int			$id			Id of the event
 *  @param		User		$touser		User to assign
 *  @return		string					'' if OK, error message if KO
 */
function openstreetmap_events_assign_event($db, $user, $id, $touser)
{
	global $langs;

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$event = new ActionComm($db);
	if ($event->fetch($id) <= 0) {
		return $langs->transnoentitiesnoconv("OpenStreetMapAssignNotFound", 'event-'.$id);
	}
	$mine = ((int) $event->userownerid == (int) $user->id);
	if (!$user->hasRight('agenda', 'allactions', 'create') && !($mine && $user->hasRight('agenda', 'myactions', 'create'))) {
		return $langs->transnoentitiesnoconv("OpenStreetMapAssignNotAllowed", $event->label);
	}
	$event->fetch_userassigned();
	$event->userownerid = (int) $touser->id;
	// @phpstan-ignore assign.propertyType (Dolibarr 18 types ActionComm::$userassigned as array<int>)
	$event->userassigned = array((int) $touser->id => array('id' => (int) $touser->id, 'transparency' => 1));
	if ($event->update($user) <= 0) {
		dol_syslog("openstreetmap_events_assign_event: ".$event->error, LOG_ERR);
		return $event->label.': '.$event->error;
	}
	return '';
}

/**
 *  Assign an intervention to a user: the user replaces its internal contacts "Intervening" and "Responsible for
 *  intervention follow-up" (as "Intervening" when this type of contact is active)
 *
 *  @param		DoliDB		$db			Database handler
 *  @param		User		$user		User who assigns
 *  @param		int			$id			Id of the intervention
 *  @param		User		$touser		User to assign
 *  @return		string					'' if OK, error message if KO
 */
function openstreetmap_events_assign_intervention($db, $user, $id, $touser)
{
	global $langs;

	require_once DOL_DOCUMENT_ROOT.'/fichinter/class/fichinter.class.php';
	if (!$user->hasRight('ficheinter', 'creer')) {
		return $langs->transnoentitiesnoconv("OpenStreetMapAssignNotAllowed", 'intervention-'.$id);
	}
	$inter = new Fichinter($db);
	if ($inter->fetch($id) <= 0) {
		return $langs->transnoentitiesnoconv("OpenStreetMapAssignNotFound", 'intervention-'.$id);
	}
	$code = 'INTERREPFOLL';
	$sql = "SELECT rowid FROM ".$db->prefix()."c_type_contact WHERE element = 'fichinter' AND source = 'internal' AND code = 'INTERVENING' AND active = 1";
	$sql .= $db->plimit(1);
	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql)) {
		$code = 'INTERVENING';
	}
	$db->begin();
	foreach ($inter->liste_contact(-1, 'internal') as $contact) {
		if (in_array($contact['code'], array('INTERVENING', 'INTERREPFOLL')) && $inter->delete_contact((int) $contact['rowid']) <= 0) {
			$db->rollback();
			return $inter->ref.': '.$inter->error;
		}
	}
	if ($inter->add_contact((int) $touser->id, $code, 'internal') <= 0) {
		$db->rollback();
		return $inter->ref.': '.$inter->error;
	}
	$db->commit();
	return '';
}
