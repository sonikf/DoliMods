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
 *	\file			htdocs/openstreetmap/lib/routing.lib.php
 *  \ingroup		openstreetmap
 *  \brief			Routes with several stops: routing server (OSRM), order of the stops, search of places
 *
 *  The routing server is called by Dolibarr, never by the browser: answers are cached, and requests to the public
 *  server are paced (https://fossgis.de/arbeitsgruppen/osm-server/nutzungsbedingungen/).
 */

dol_include_once('/openstreetmap/lib/openstreetmap.lib.php');

/**
 *  Max number of places (start, stops and end) of a route
 */
define('OPENSTREETMAP_ROUTE_MAX_PLACES', 100);

/**
 *  Return if a user may use routes (users who can see one of the maps)
 *
 *  @param		User		$user		User
 *  @return		bool
 */
function openstreetmap_route_user_allowed($user)
{
	return ($user->hasRight('societe', 'lire') || $user->hasRight('societe', 'contact', 'lire') || $user->hasRight('adherent', 'lire'));
}

/**
 *  Return if routes with several stops are enabled
 *
 *  @return		bool
 */
function openstreetmap_routes_enabled()
{
	return openstreetmap_routing_url() !== '' || openstreetmap_directions_service() !== '';
}

/**
 *  Return the URL of the OSRM server (OPENSTREETMAP_ROUTING_URL, default: server of openstreetmap.org)
 *
 *  @return		string		URL without the final slash, or ''
 */
function openstreetmap_routing_url()
{
	$url = trim(getDolGlobalString('OPENSTREETMAP_ROUTING_URL', 'https://routing.openstreetmap.de/routed-car'));
	if ($url === '' || dol_strtolower($url) == 'none' || !preg_match('/^https:\/\//i', $url)) {	// Only https is called
		return '';
	}
	return rtrim($url, '/');
}

/**
 *  Return the delay between 2 requests to the routing server in milliseconds: at least 1 second for the public
 *  servers, OPENSTREETMAP_ROUTING_DELAY_MS (default 0) for an own server
 *
 *  @return		int		Delay in milliseconds
 */
function openstreetmap_routing_delay()
{
	$public = (bool) preg_match('/^https:\/\/([a-z0-9\-]+\.)*(openstreetmap\.de|project-osrm\.org)(\/|:|$)/i', openstreetmap_routing_url());
	$delay = max(0, getDolGlobalInt('OPENSTREETMAP_ROUTING_DELAY_MS'));
	return $public ? max(1050, $delay) : $delay;
}

/**
 *  Read a list of points "lat,lon;lat,lon;..." (6 decimals at most are kept)
 *
 *  @param		string		$value		List of points
 *  @return		array<int,array{lat:float,lon:float}>|string		Points, or error code 'BAD_POINTS' / 'TOO_MANY_POINTS'
 */
function openstreetmap_routing_points($value)
{
	$points = array();
	foreach (explode(';', (string) $value) as $pair) {
		if (!preg_match('/^\s*(-?[0-9]{1,2}(?:\.[0-9]+)?)\s*,\s*(-?[0-9]{1,3}(?:\.[0-9]+)?)\s*$/', $pair, $reg)) {
			return 'BAD_POINTS';
		}
		$lat = round((float) $reg[1], 6);
		$lon = round((float) $reg[2], 6);
		if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
			return 'BAD_POINTS';
		}
		$points[] = array('lat' => $lat, 'lon' => $lon);
	}
	if (count($points) < 2) {
		return 'BAD_POINTS';
	}
	if (count($points) > OPENSTREETMAP_ROUTE_MAX_PLACES) {
		return 'TOO_MANY_POINTS';
	}
	return $points;
}

/**
 *  Return the points in the format of the URLs of OSRM ("lon,lat;lon,lat")
 *
 *  @param		array<int,array{lat:float,lon:float}>	$points		Points
 *  @return		string
 */
function openstreetmap_osrm_coordinates($points)
{
	$list = array();
	foreach ($points as $point) {
		$list[] = sprintf('%.6F,%.6F', $point['lon'], $point['lat']);
	}
	return implode(';', $list);
}

/**
 *  Call a service of the OSRM server (answers cached 7 days, requests paced)
 *
 *  @param		string		$service	'route' or 'table'
 *  @param		array<int,array{lat:float,lon:float}>	$points		Points
 *  @param		string		$query		Options of the request (without '?')
 *  @return		array<mixed>|string		Answer of OSRM if OK, error code if KO
 */
function openstreetmap_osrm_call($service, $points, $query)
{
	$base = openstreetmap_routing_url();
	if ($base === '') {
		return 'DISABLED';
	}
	$url = $base.'/'.$service.'/v1/driving/'.openstreetmap_osrm_coordinates($points).'?'.$query;
	$key = 'osrm|'.$url;
	$cached = openstreetmap_cache_get($key, 604800);
	if ($cached !== null) {
		return $cached;
	}
	openstreetmap_throttle('routing', openstreetmap_routing_delay());
	$data = openstreetmap_get_json($url, array(), 0, max(10, getDolGlobalInt('OPENSTREETMAP_RESPONSE_TIMEOUT', 8)));
	if (!is_array($data)) {
		dol_syslog("openstreetmap_osrm_call ".$service.": ".$data, LOG_WARNING);
		return (strpos($data, 'HTTP_400') === 0 ? 'NO_ROUTE' : 'SERVICE_UNAVAILABLE');
	}
	if (!isset($data['code']) || $data['code'] != 'Ok') {
		dol_syslog("openstreetmap_osrm_call ".$service.": code ".(isset($data['code']) ? $data['code'] : '?'), LOG_WARNING);
		return 'NO_ROUTE';
	}
	openstreetmap_cache_set($key, $data);
	return $data;
}

/**
 *  Compute the route through the points, in their order
 *
 *  @param		array<int,array{lat:float,lon:float}>	$points		Points (start, stops, end)
 *  @return		array{distance:float,duration:float,legs:array<int,array{distance:float,duration:float}>,geometry:string}|string	Route, or error code
 */
function openstreetmap_osrm_route($points)
{
	$data = openstreetmap_osrm_call('route', $points, 'overview=full&geometries=polyline&steps=false');
	if (!is_array($data)) {
		return $data;
	}
	if (empty($data['routes'][0]) || !is_array($data['routes'][0])) {
		return 'NO_ROUTE';
	}
	$route = $data['routes'][0];
	$legs = array();
	foreach ((isset($route['legs']) && is_array($route['legs']) ? $route['legs'] : array()) as $leg) {
		$legs[] = array('distance' => (float) (isset($leg['distance']) ? $leg['distance'] : 0), 'duration' => (float) (isset($leg['duration']) ? $leg['duration'] : 0));
	}
	return array(
		'distance' => (float) (isset($route['distance']) ? $route['distance'] : 0),
		'duration' => (float) (isset($route['duration']) ? $route['duration'] : 0),
		'legs' => $legs,
		'geometry' => (isset($route['geometry']) && is_string($route['geometry'])) ? $route['geometry'] : '',
	);
}

/**
 *  Return the matrix of the durations between all points, or of the distances in straight line when the server does
 *  not answer (approximate)
 *
 *  @param		array<int,array{lat:float,lon:float}>	$points		Points
 *  @return		array{matrix:array<int,array<int,float>>,approximate:int}
 */
function openstreetmap_routing_matrix($points)
{
	$n = count($points);
	$data = openstreetmap_osrm_call('table', $points, 'annotations=duration');
	if (is_array($data) && isset($data['durations']) && is_array($data['durations']) && count($data['durations']) == $n) {
		$matrix = array();
		$ok = true;
		for ($i = 0; $i < $n && $ok; $i++) {
			for ($j = 0; $j < $n; $j++) {
				if (!isset($data['durations'][$i][$j]) || !is_numeric($data['durations'][$i][$j])) {
					$ok = false;	// A place that can not be reached
					break;
				}
				$matrix[$i][$j] = (float) $data['durations'][$i][$j];
			}
		}
		if ($ok) {
			return array('matrix' => $matrix, 'approximate' => 0);
		}
	}
	$matrix = array();
	for ($i = 0; $i < $n; $i++) {
		for ($j = 0; $j < $n; $j++) {
			$matrix[$i][$j] = 1000 * openstreetmap_distance_km($points[$i]['lat'], $points[$i]['lon'], $points[$j]['lat'], $points[$j]['lon']);
		}
	}
	return array('matrix' => $matrix, 'approximate' => 1);
}

/**
 *  Return the cost of a path in a matrix
 *
 *  @param		array<int,array<int,float>>	$matrix		Costs
 *  @param		int[]		$path		Indexes in their order
 *  @param		bool		$round		Add the return from the last index to the first one
 *  @return		float
 */
function openstreetmap_route_cost($matrix, $path, $round)
{
	$cost = 0.0;
	$n = count($path);
	for ($i = 1; $i < $n; $i++) {
		$cost += $matrix[$path[$i - 1]][$path[$i]];
	}
	if ($round && $n > 1) {
		$cost += $matrix[$path[$n - 1]][$path[0]];
	}
	return $cost;
}

/**
 *  Find a short order of the places of a route: nearest neighbour, then 2-opt and moves of one place (2 seconds max).
 *  Durations may differ in each direction.
 *
 *  @param		array<int,array<int,float>>	$matrix		Durations between the places
 *  @param		bool		$fixedstart		The first place is the start and stays first
 *  @param		string		$end			'start' (round trip, back to the first place), 'fixed' (the last place stays
 *  										last) or 'free' (the route ends at any place)
 *  @return		int[]					Indexes of the places in the new order
 */
function openstreetmap_route_optimize($matrix, $fixedstart, $end)
{
	$n = count($matrix);
	if ($n <= 2) {
		return range(0, $n - 1);
	}
	// Without fixed start: a virtual first place at no cost from and to all places
	if (!$fixedstart) {
		$shifted = array(0 => array(0 => 0.0));
		for ($i = 0; $i < $n; $i++) {
			$shifted[0][$i + 1] = 0.0;
			$shifted[$i + 1][0] = 0.0;
			for ($j = 0; $j < $n; $j++) {
				$shifted[$i + 1][$j + 1] = $matrix[$i][$j];
			}
		}
		$order = openstreetmap_route_optimize($shifted, true, $end == 'start' ? 'free' : $end);
		$result = array();
		foreach ($order as $index) {
			if ($index > 0) {
				$result[] = $index - 1;
			}
		}
		return $result;
	}
	$round = ($end == 'start');
	$last = ($end == 'fixed') ? $n - 1 : -1;

	// Nearest neighbour from the start
	$path = array(0);
	$todo = array();
	for ($i = 1; $i < $n; $i++) {
		if ($i != $last) {
			$todo[$i] = $i;
		}
	}
	$current = 0;
	while (count($todo)) {
		$best = -1;
		foreach ($todo as $i) {
			if ($best < 0 || $matrix[$current][$i] < $matrix[$current][$best]) {
				$best = $i;
			}
		}
		$path[] = $best;
		unset($todo[$best]);
		$current = $best;
	}
	if ($last >= 0) {
		$path[] = $last;
	}

	// Improve: reverse a part, move one place; the first and a fixed last place do not move
	$first = 1;
	$lastmovable = ($last >= 0) ? $n - 2 : $n - 1;
	$cost = openstreetmap_route_cost($matrix, $path, $round);
	$deadline = microtime(true) + 2;
	$improved = true;
	while ($improved && microtime(true) < $deadline) {
		$improved = false;
		for ($i = $first; $i < $lastmovable; $i++) {
			for ($j = $i + 1; $j <= $lastmovable; $j++) {
				$candidate = $path;
				array_splice($candidate, $i, $j - $i + 1, array_reverse(array_slice($path, $i, $j - $i + 1)));
				$newcost = openstreetmap_route_cost($matrix, $candidate, $round);
				if ($newcost < $cost - 0.001) {
					$path = $candidate;
					$cost = $newcost;
					$improved = true;
				}
			}
		}
		for ($i = $first; $i <= $lastmovable; $i++) {
			for ($j = $first; $j <= $lastmovable; $j++) {
				if ($i == $j) {
					continue;
				}
				$candidate = $path;
				$moved = array_splice($candidate, $i, 1);
				array_splice($candidate, $j, 0, $moved);
				$newcost = openstreetmap_route_cost($matrix, $candidate, $round);
				if ($newcost < $cost - 0.001) {
					$path = $candidate;
					$cost = $newcost;
					$improved = true;
				}
			}
		}
	}
	return $path;
}

/**
/**
 *  Search places for a stop of a route: with Photon while typing when the address suggestions are on, else with
 *  Nominatim only when asked ($final), as its usage policy forbids searches while typing
 *
 *  @param		string		$q			Text typed by the user
 *  @param		int			$final		1=The user asked for the search (Enter), 0=while typing
 *  @param		string		$lang		Language of the user
 *  @param		?array{lat:float,lon:float}		$near		Point to prefer places near it (company), or null
 *  @return		array{provider:string,items:array<int,array{label:string,lat:float,lon:float}>}|string		Result, or error code
 */
function openstreetmap_place_search($q, $final, $lang, $near = null)
{
	$q = trim(preg_replace('/\s+/', ' ', (string) $q));
	if (dol_strlen($q) < 3) {
		return array('provider' => '', 'items' => array());
	}
	if (getDolGlobalString('OPENSTREETMAP_EU_AUTOFILL')) {
		$photonlang = openstreetmap_photon_lang($lang);
		$url = getDolGlobalString('OPENSTREETMAP_PHOTON_URL', 'https://photon.komoot.io/api').'?q='.urlencode($q).'&limit=6'.($photonlang ? '&lang='.$photonlang : '');
		if ($near) {
			$url .= '&lat='.sprintf('%.4F', $near['lat']).'&lon='.sprintf('%.4F', $near['lon']);
		}
		$key = 'photonplace|'.$url;
		$items = openstreetmap_cache_get($key, 604800);
		if ($items === null) {
			$data = openstreetmap_get_json($url);
			if (!is_array($data)) {
				return 'SERVICE_UNAVAILABLE';
			}
			$items = openstreetmap_photon_places($data);
			openstreetmap_cache_set($key, $items);
		}
		return array('provider' => 'photon', 'items' => $items);
	}
	if (!$final) {
		return array('provider' => 'nominatim', 'items' => array());
	}
	$url = getDolGlobalString('OPENSTREETMAP_NOMINATIM_URL', 'https://nominatim.openstreetmap.org/search').'?format=jsonv2&limit=5&q='.urlencode($q).openstreetmap_nominatim_email();
	$key = 'nominatimplace|'.$url;
	$items = openstreetmap_cache_get($key, 2592000);
	if ($items === null) {
		openstreetmap_nominatim_throttle();
		$data = openstreetmap_get_json($url);
		if (!is_array($data)) {
			return 'SERVICE_UNAVAILABLE';
		}
		$items = array();
		foreach ($data as $place) {
			if (is_array($place) && isset($place['lat'], $place['lon'], $place['display_name'])) {
				$items[] = array('label' => (string) $place['display_name'], 'lat' => (float) $place['lat'], 'lon' => (float) $place['lon']);
			}
		}
		openstreetmap_cache_set($key, $items);
	}
	return array('provider' => 'nominatim', 'items' => $items);
}

/**
 *  Convert an answer of Photon (GeoJSON) into places with coordinates
 *
 *  @param		array<mixed>	$data		Decoded answer of Photon
 *  @return		array<int,array{label:string,lat:float,lon:float}>
 */
function openstreetmap_photon_places($data)
{
	$items = array();
	foreach ((isset($data['features']) && is_array($data['features']) ? $data['features'] : array()) as $feature) {
		if (!is_array($feature) || !isset($feature['geometry']['coordinates'][0], $feature['geometry']['coordinates'][1])) {
			continue;
		}
		$prop = (isset($feature['properties']) && is_array($feature['properties'])) ? $feature['properties'] : array();
		$parts = array();
		$name = (isset($prop['name']) && is_string($prop['name'])) ? $prop['name'] : '';
		$street = trim((isset($prop['street']) && is_string($prop['street']) ? $prop['street'] : '').' '.(isset($prop['housenumber']) && is_scalar($prop['housenumber']) ? (string) $prop['housenumber'] : ''));
		if ($name !== '') {
			$parts[] = $name;
		}
		if ($street !== '' && $street !== $name) {
			$parts[] = $street;
		}
		$town = '';
		foreach (array('city', 'town', 'village', 'district', 'county') as $k) {
			if (!empty($prop[$k]) && is_string($prop[$k])) {
				$town = $prop[$k];
				break;
			}
		}
		$place = trim((isset($prop['postcode']) && is_scalar($prop['postcode']) ? (string) $prop['postcode'] : '').' '.($town !== $name ? $town : ''));
		if ($place !== '') {
			$parts[] = $place;
		}
		if (!empty($prop['country']) && is_string($prop['country'])) {
			$parts[] = $prop['country'];
		}
		$label = implode(', ', $parts);
		if ($label === '') {
			continue;
		}
		$items[$label] = array('label' => $label, 'lat' => (float) $feature['geometry']['coordinates'][1], 'lon' => (float) $feature['geometry']['coordinates'][0]);
	}
	return array_values($items);
}

/**
 *  Search third parties, contacts and members for a stop of a route, with the permissions of the maps.
 *  Coordinates are given when stored; otherwise the script locates them with ajax/geocode.php.
 *
 *  @param		DoliDB		$db			Database handler
 *  @param		User		$user		User
 *  @param		string		$q			Text typed by the user
 *  @return		array<int,array<string,mixed>>		Objects (key, type, id, name, address, lat, lon, natures)
 *  @phan-suppress PhanPluginMoreSpecificActualReturnType
 */
function openstreetmap_route_object_search($db, $user, $q)
{
	global $conf, $mysoc;

	$modes = array();
	if (isModEnabled('societe') && $user->hasRight('societe', 'lire')) {
		$modes[] = 'thirdparty';
	}
	if (isModEnabled('societe') && $user->hasRight('societe', 'contact', 'lire')) {
		$modes[] = 'contact';
	}
	if ((isModEnabled('member') || !empty($conf->modules['adherent'])) && $user->hasRight('adherent', 'lire')) {	// 'member' is known by isModEnabled() only on recent versions
		$modes[] = 'member';
	}
	$socid = empty($user->socid) ? 0 : (int) $user->socid;
	$items = array();
	foreach ($modes as $mode) {
		$resql = $db->query(openstreetmap_list_sql($db, $user, $mode, array('socid' => $socid, 'search_name' => $q, 'limit' => 8)));
		if (!$resql) {
			dol_syslog("openstreetmap_route_object_search: ".$db->lasterror(), LOG_ERR);
			continue;
		}
		while ($obj = $db->fetch_object($resql)) {
			if (empty($obj->country_code)) {
				$obj->country_code = $mysoc->country_code;
			}
			$located = ($obj->result_code == 'OK' && $obj->latitude !== null && $obj->gaddress === openstreetmap_address_key($obj));
			$items[] = array(
				'key' => $mode.'-'.((int) $obj->id),
				'type' => $mode,
				'id' => (int) $obj->id,
				'name' => openstreetmap_list_name($obj),
				'address' => openstreetmap_list_address($obj),
				'lat' => $located ? (float) $obj->latitude : null,
				'lon' => $located ? (float) $obj->longitude : null,
				'natures' => openstreetmap_marker_natures($mode, $obj),
			);
		}
		$db->free($resql);
	}
	return $items;
}
