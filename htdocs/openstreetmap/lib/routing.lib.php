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
 *  \brief			Routes with several stops: routing server (OSRM), order of the stops, search of places, saved routes,
 *  				events of the visits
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

/**
 *  Decode a line in the format "encoded polyline" (precision 5) of OSRM
 *
 *  @param		string		$encoded	Encoded line
 *  @return		array<int,array{0:float,1:float}>		Points (latitude, longitude)
 */
function openstreetmap_polyline_decode($encoded)
{
	$points = array();
	$len = dol_strlen((string) $encoded);
	$index = 0;
	$lat = 0;
	$lon = 0;
	while ($index < $len) {
		foreach (array('lat', 'lon') as $axis) {
			$shift = 0;
			$result = 0;
			do {
				if ($index >= $len) {
					return $points;
				}
				$b = ord($encoded[$index++]) - 63;
				$result |= ($b & 0x1f) << $shift;
				$shift += 5;
			} while ($b >= 0x20);
			$delta = (($result & 1) ? ~($result >> 1) : ($result >> 1));
			if ($axis == 'lat') {
				$lat += $delta;
			} else {
				$lon += $delta;
			}
		}
		$points[] = array($lat / 1e5, $lon / 1e5);
	}
	return $points;
}

/**
 *  Return a distance for people (km with 1 decimal, or m)
 *
 *  @param		?float		$meters		Distance in meters
 *  @return		string
 */
function openstreetmap_format_distance($meters)
{
	if ($meters === null || $meters === '') {
		return '';
	}
	return ($meters < 1000 ? round((float) $meters).' m' : price(round($meters / 1000, 1), 0, '', 1, 1, 1).' km');
}

/**
 *  Return a duration for people (hours and minutes)
 *
 *  @param		?float		$seconds	Duration in seconds
 *  @return		string
 */
function openstreetmap_format_duration($seconds)
{
	if ($seconds === null || $seconds === '') {
		return '';
	}
	$minutes = (int) round($seconds / 60);
	return ($minutes >= 60 ? floor($minutes / 60).' h '.sprintf('%02d', $minutes % 60) : $minutes.' min');
}

/**
 *  Escape a text for XML
 *
 *  @param		mixed		$value		Text
 *  @return		string
 */
function openstreetmap_xml($value)
{
	$value = is_scalar($value) ? (string) $value : '';
	return function_exists('dol_escape_xml') ? dol_escape_xml($value) : htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 *  Return the GPX file of a route: the places as route points, and the line of the route as track when known
 *
 *  @param		OpenStreetMapRoute	$route		Route with its stops
 *  @return		string						GPX (XML)
 */
function openstreetmap_route_gpx($route)
{
	$out = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
	$out .= '<gpx version="1.1" creator="Dolibarr OpenStreetMap" xmlns="http://www.topografix.com/GPX/1/1">'."\n";
	$out .= '<metadata><name>'.openstreetmap_xml($route->label).'</name></metadata>'."\n";
	$places = array();
	if ($route->start_lat !== null && $route->start_lat !== '' && $route->start_lon !== null && $route->start_lon !== '') {
		$places[] = array((float) $route->start_lat, (float) $route->start_lon, (string) $route->start_label, '');
	}
	foreach ($route->lines as $line) {
		$places[] = array((float) $line->latitude, (float) $line->longitude, (string) $line->label, (string) $line->address);
	}
	if ($route->end_type == 'start' && count($places) && $route->start_lat !== null && $route->start_lat !== '') {
		$places[] = $places[0];
	} elseif ($route->end_type == 'address' && $route->end_lat !== null && $route->end_lat !== '' && $route->end_lon !== null && $route->end_lon !== '') {
		$places[] = array((float) $route->end_lat, (float) $route->end_lon, (string) $route->end_label, '');
	}
	foreach ($route->lines as $line) {
		$out .= '<wpt lat="'.sprintf('%.6F', $line->latitude).'" lon="'.sprintf('%.6F', $line->longitude).'"><name>'.openstreetmap_xml($line->label).'</name>'.($line->address ? '<desc>'.openstreetmap_xml($line->address).'</desc>' : '').'</wpt>'."\n";
	}
	$out .= '<rte><name>'.openstreetmap_xml($route->label).'</name>'."\n";
	foreach ($places as $place) {
		$out .= '<rtept lat="'.sprintf('%.6F', $place[0]).'" lon="'.sprintf('%.6F', $place[1]).'"><name>'.openstreetmap_xml($place[2]).'</name>'.($place[3] ? '<desc>'.openstreetmap_xml($place[3]).'</desc>' : '').'</rtept>'."\n";
	}
	$out .= '</rte>'."\n";
	$line = openstreetmap_polyline_decode((string) $route->geometry);
	if (count($line)) {
		$out .= '<trk><name>'.openstreetmap_xml($route->label).'</name><trkseg>'."\n";
		foreach ($line as $point) {
			$out .= '<trkpt lat="'.sprintf('%.5F', $point[0]).'" lon="'.sprintf('%.5F', $point[1]).'"/>'."\n";
		}
		$out .= '</trkseg></trk>'."\n";
	}
	$out .= '</gpx>'."\n";
	return $out;
}

/**
 *  Return a number of a route sent by the browser, or null
 *
 *  @param		mixed		$value		Value
 *  @param		float		$min		Min value
 *  @param		float		$max		Max value
 *  @return		?float
 */
function openstreetmap_route_number($value, $min, $max)
{
	if ($value === null || $value === '' || !is_numeric($value)) {
		return null;
	}
	$value = (float) $value;
	return ($value < $min || $value > $max) ? null : $value;
}

/**
 *  Return a text of a route sent by the browser (one line, at most 255 characters)
 *
 *  @param		mixed		$value		Value
 *  @return		string
 */
function openstreetmap_route_text($value)
{
	if (!is_scalar($value)) {
		return '';
	}
	return dol_trunc(trim(preg_replace('/\s+/u', ' ', dol_string_nohtmltag((string) $value, 0))), 255, 'right', 'UTF-8', 1);
}

/**
 *  Fill a route with the data sent by the browser (Route.prototype.payload in js/osmroute.js), checked
 *
 *  @param		OpenStreetMapRoute	$route		Route to fill
 *  @param		mixed				$data		Decoded data
 *  @return		string							'' if OK, error code if KO
 */
function openstreetmap_route_from_data($route, $data)
{
	global $db;

	if (!is_array($data) || !isset($data['stops']) || !is_array($data['stops'])) {
		return 'BAD_DATA';
	}
	$route->label = openstreetmap_route_text(isset($data['label']) ? $data['label'] : '');
	if ($route->label === '') {
		return 'NEED_LABEL';
	}
	$route->shared = empty($data['shared']) ? 0 : 1;
	foreach (array('start' => array('company', 'device', 'address'), 'end' => array('last', 'start', 'address')) as $which => $types) {
		$place = (isset($data[$which]) && is_array($data[$which])) ? $data[$which] : array();
		$type = (isset($place['type']) && in_array($place['type'], $types, true)) ? $place['type'] : $types[0];
		$route->{$which.'_type'} = $type;
		$route->{$which.'_label'} = openstreetmap_route_text(isset($place['label']) ? $place['label'] : '');
		$lat = openstreetmap_route_number(isset($place['lat']) ? $place['lat'] : null, -90, 90);
		$lon = openstreetmap_route_number(isset($place['lon']) ? $place['lon'] : null, -180, 180);
		$route->{$which.'_lat'} = ($lat === null || $lon === null) ? null : $lat;
		$route->{$which.'_lon'} = ($lat === null || $lon === null) ? null : $lon;
	}
	if (!count($data['stops']) || count($data['stops']) > OPENSTREETMAP_ROUTE_MAX_PLACES) {
		return 'BAD_DATA';
	}
	$route->lines = array();
	foreach ($data['stops'] as $stop) {
		if (!is_array($stop)) {
			return 'BAD_DATA';
		}
		$line = new OpenStreetMapRouteLine($db);
		$line->type_object = (isset($stop['type']) && in_array($stop['type'], array('thirdparty', 'contact', 'member', 'address'), true)) ? $stop['type'] : 'address';
		$line->fk_object = ($line->type_object != 'address' && !empty($stop['id'])) ? (int) $stop['id'] : null;
		if ($line->type_object != 'address' && !$line->fk_object) {
			$line->type_object = 'address';
		}
		$line->label = openstreetmap_route_text(isset($stop['name']) ? $stop['name'] : '');
		$line->address = openstreetmap_route_text(isset($stop['address']) ? $stop['address'] : '');
		$lat = openstreetmap_route_number(isset($stop['lat']) ? $stop['lat'] : null, -90, 90);
		$lon = openstreetmap_route_number(isset($stop['lon']) ? $stop['lon'] : null, -180, 180);
		if ($lat === null || $lon === null) {
			return 'BAD_DATA';
		}
		$line->latitude = $lat;
		$line->longitude = $lon;
		$line->leg_distance = openstreetmap_route_number(isset($stop['leg_distance']) ? $stop['leg_distance'] : null, 0, 1e8);
		$line->leg_duration = openstreetmap_route_number(isset($stop['leg_duration']) ? $stop['leg_duration'] : null, 0, 1e8);
		$route->lines[] = $line;
	}
	$route->distance = openstreetmap_route_number(isset($data['distance']) ? $data['distance'] : null, 0, 1e8);
	$route->duration = openstreetmap_route_number(isset($data['duration']) ? $data['duration'] : null, 0, 1e8);
	// Encoded polyline: only the characters of the format
	$geometry = (isset($data['geometry']) && is_string($data['geometry'])) ? $data['geometry'] : '';
	$route->geometry = (dol_strlen($geometry) <= 2000000 && preg_match('/^[\x3f-\x7e]*$/', $geometry)) ? $geometry : '';
	return '';
}

/**
 *  Return a saved route as given to the script of the map, with its computed line when known
 *
 *  @param		OpenStreetMapRoute	$route		Route with its stops
 *  @param		User				$user		User
 *  @return		array<string,mixed>
 */
function openstreetmap_route_for_script($route, $user)
{
	$data = $route->toArray();
	$data['canwrite'] = $route->canWrite($user) ? 1 : 0;
	$data['result'] = null;
	if ($route->distance !== null && $route->distance !== '') {
		$start = null;
		if ($route->start_lat !== null && $route->start_lat !== '' && $route->start_lon !== null && $route->start_lon !== '') {
			$start = array('lat' => (float) $route->start_lat, 'lon' => (float) $route->start_lon, 'label' => (string) $route->start_label);
		}
		$end = null;
		if ($route->end_type == 'start') {
			$end = $start;
		} elseif ($route->end_type == 'address' && $route->end_lat !== null && $route->end_lat !== '' && $route->end_lon !== null && $route->end_lon !== '') {
			$end = array('lat' => (float) $route->end_lat, 'lon' => (float) $route->end_lon, 'label' => (string) $route->end_label);
		}
		$legs = array();
		$sumdistance = 0;
		$sumduration = 0;
		foreach ($route->lines as $i => $line) {
			if ($i == 0 && !$start) {
				continue;	// Without start, the route starts at the first stop
			}
			$legs[] = array('distance' => (float) $line->leg_distance, 'duration' => (float) $line->leg_duration);
			$sumdistance += (float) $line->leg_distance;
			$sumduration += (float) $line->leg_duration;
		}
		if ($end) {
			$legs[] = array('distance' => max(0, (float) $route->distance - $sumdistance), 'duration' => max(0, (float) $route->duration - $sumduration));
		}
		$data['result'] = array(
			'distance' => (float) $route->distance,
			'duration' => (float) $route->duration,
			'legs' => $legs,
			'geometry' => (string) $route->geometry,
			'approximate' => 0,
			'start' => $start,
			'end' => $end,
		);
	}
	return $data;
}

/**
 *  Return the start or the finish of a saved route for people
 *
 *  @param		OpenStreetMapRoute	$route		Route
 *  @param		string				$which		'start' or 'end'
 *  @return		string
 */
function openstreetmap_route_place_label($route, $which)
{
	global $langs;

	$langs->load("openstreetmap@openstreetmap");
	$type = ($which == 'start' ? (string) $route->start_type : (string) $route->end_type);
	$label = ($which == 'start' ? (string) $route->start_label : (string) $route->end_label);
	if ($type == 'company') {
		return $langs->transnoentitiesnoconv("OpenStreetMapDirectionsFromCompany").($label !== '' ? ' ('.$label.')' : '');
	}
	if ($type == 'device') {
		return $langs->transnoentitiesnoconv("OpenStreetMapRouteStartDevice");
	}
	if ($type == 'start') {
		return $langs->transnoentitiesnoconv("OpenStreetMapRouteRoundTrip");
	}
	if ($type == 'last') {
		return $langs->transnoentitiesnoconv("OpenStreetMapRouteEndLast");
	}
	return $label;
}

/**
 *  Return the HTML of the name of a stop, with a link to the card of its object (all values escaped)
 *
 *  @param		OpenStreetMapRouteLine	$line	Stop
 *  @return		string						HTML
 */
function openstreetmap_route_stop_link($line)
{
	$urls = array(
		'thirdparty' => array(DOL_URL_ROOT.'/societe/card.php?socid=', 'company'),
		'contact' => array(DOL_URL_ROOT.'/contact/card.php?id=', 'contact'),
		'member' => array(DOL_URL_ROOT.'/adherents/card.php?rowid=', 'member'),
	);
	$type = (string) $line->type_object;
	if (isset($urls[$type]) && $line->fk_object > 0) {
		return '<a href="'.dol_escape_htmltag($urls[$type][0].((int) $line->fk_object)).'">'.img_picto('', $urls[$type][1], 'class="pictofixedwidth"').dol_escape_htmltag((string) $line->label).'</a>';
	}
	return img_picto('', 'fa-map-marker-alt', 'class="pictofixedwidth"').dol_escape_htmltag((string) $line->label);
}

/**
 *  Return the phone numbers of the objects of the stops of a route (one request per kind of object)
 *
 *  @param		DoliDB				$db			Database handler
 *  @param		OpenStreetMapRoute	$route		Route with its stops
 *  @return		array<string,string>			Phone per stop key ('thirdparty-12', ...)
 *  @phan-suppress PhanPluginMoreSpecificActualReturnType
 */
function openstreetmap_route_phones($db, $route)
{
	global $user;

	// A shared route may have stops the user can not see: phones only of the kinds of objects the user can read
	$ids = array();
	if ($user->hasRight('societe', 'lire')) {
		$ids['thirdparty'] = array();
	}
	if ($user->hasRight('societe', 'contact', 'lire')) {
		$ids['contact'] = array();
	}
	if ($user->hasRight('adherent', 'lire')) {
		$ids['member'] = array();
	}
	foreach ($route->lines as $line) {
		if (isset($ids[$line->type_object]) && $line->fk_object > 0) {
			$ids[$line->type_object][] = (int) $line->fk_object;
		}
	}
	$phones = array();
	foreach ($ids as $type => $list) {
		if (!count($list)) {
			continue;
		}
		if ($type == 'thirdparty') {
			$sql = "SELECT t.rowid, t.phone FROM ".$db->prefix()."societe as t";
		} elseif ($type == 'contact') {
			$sql = "SELECT t.rowid, t.phone_mobile, t.phone FROM ".$db->prefix()."socpeople as t";
		} else {
			$sql = "SELECT t.rowid, t.phone_mobile, t.phone FROM ".$db->prefix()."adherent as t";
		}
		$sql .= " WHERE t.rowid IN (".$db->sanitize(implode(',', $list)).")";
		$sql .= " AND t.entity IN (".getEntity($type == 'thirdparty' ? 'societe' : ($type == 'contact' ? 'contact' : 'adherent')).")";
		if ($type == 'contact') {
			$sql .= " AND (t.priv = 0 OR t.fk_user_creat = ".((int) $user->id).")";
		}
		// Same restriction as the lists: without permission to see all third parties, only those of the user
		if ($type != 'member' && !$user->hasRight('societe', 'client', 'voir')) {
			$field = ($type == 'thirdparty' ? 't.rowid' : 't.fk_soc');
			$sql .= " AND ".$field." IN (SELECT sc.fk_soc FROM ".$db->prefix()."societe_commerciaux as sc WHERE sc.fk_user = ".((int) $user->id).")";
		}
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("openstreetmap_route_phones: ".$db->lasterror(), LOG_ERR);
			continue;
		}
		while ($obj = $db->fetch_object($resql)) {
			$phone = !empty($obj->phone_mobile) ? $obj->phone_mobile : (string) $obj->phone;
			$phones[$type.'-'.((int) $obj->rowid)] = (string) $phone;
		}
		$db->free($resql);
	}
	return $phones;
}


/**
 *  Return the hours of the visits of a route, one after the other from $start: drive from the previous place (as
 *  saved), pause between 2 visits, time of each visit. The drive through a stop not visited is added to the next one.
 *
 *  @param		OpenStreetMapRoute	$route		Route with its stops
 *  @param		int					$start		Start of the route (timestamp)
 *  @param		array<int,int>		$visits		Minutes of the visit per position of stop
 *  @param		array<int,int>		$included	1 = visit the stop, per position of stop
 *  @param		int					$buffer		Minutes of pause between 2 visits
 *  @return		array<int,array{line:OpenStreetMapRouteLine,start:int,end:int,drive:int}>
 */
function openstreetmap_route_schedule($route, $start, $visits, $included, $buffer)
{
	$schedule = array();
	$time = (int) $start;
	$carry = 0;
	$first = true;
	$knownstart = ($route->start_lat !== null && $route->start_lat !== '');
	foreach ($route->lines as $i => $line) {
		$pos = (int) $line->position;
		$leg = (($i > 0 || $knownstart) ? (int) round((float) $line->leg_duration) : 0);
		if (empty($included[$pos])) {
			$carry += $leg;
			continue;
		}
		$drive = $leg + $carry;
		$carry = 0;
		$time += $drive + ($first ? 0 : $buffer * 60);
		$minutes = isset($visits[$pos]) ? (int) $visits[$pos] : 30;
		$schedule[] = array('line' => $line, 'start' => $time, 'end' => $time + $minutes * 60, 'drive' => $drive);
		$time += $minutes * 60;
		$first = false;
	}
	return $schedule;
}

/**
 *  Return the events created for the visits of a route (ref_ext "osmroute-<route>-<stop>") that the user may see
 *
 *  @param		DoliDB				$db			Database handler
 *  @param		OpenStreetMapRoute	$route		Route
 *  @return		array<int,array{id:int,label:string,start:int,end:int,percent:int,owner:string}>
 */
function openstreetmap_route_events($db, $route)
{
	global $user;

	$events = array();
	if (!isModEnabled('agenda') || !$user->hasRight('agenda', 'myactions', 'read')) {
		return $events;
	}
	$sql = "SELECT a.id, a.label, a.datep, a.datep2, a.percent, u.firstname, u.lastname, u.login";
	$sql .= " FROM ".$db->prefix()."actioncomm as a";
	$sql .= " LEFT JOIN ".$db->prefix()."user as u ON u.rowid = a.fk_user_action";
	$sql .= " WHERE a.entity IN (".getEntity('agenda').")";
	$sql .= " AND a.ref_ext LIKE 'osmroute-".((int) $route->id)."-%'";
	if (!$user->hasRight('agenda', 'allactions', 'read')) {
		$sql .= " AND (a.fk_user_action = ".((int) $user->id)." OR a.id IN (SELECT ar.fk_actioncomm FROM ".$db->prefix()."actioncomm_resources as ar WHERE ar.element_type = 'user' AND ar.fk_element = ".((int) $user->id)."))";
	}
	$sql .= " ORDER BY a.datep ASC, a.id ASC";
	$sql .= $db->plimit(OPENSTREETMAP_ROUTE_MAX_PLACES * 5);
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog("openstreetmap_route_events: ".$db->lasterror(), LOG_ERR);
		return $events;
	}
	while ($obj = $db->fetch_object($resql)) {
		$events[] = array(
			'id' => (int) $obj->id,
			'label' => (string) $obj->label,
			'start' => (int) $db->jdate($obj->datep),
			'end' => (int) $db->jdate($obj->datep2 ?: $obj->datep),
			'percent' => (int) $obj->percent,
			'owner' => trim($obj->firstname.' '.$obj->lastname) ?: (string) $obj->login,
		);
	}
	$db->free($resql);
	return $events;
}

/**
 *  Return the list of the types of events that a user can choose (the types of the agenda, not the automatic ones)
 *
 *  @param		DoliDB		$db			Database handler
 *  @param		string		$htmlname	Name of the field
 *  @param		string		$selected	Code of the type selected
 *  @return		string					HTML
 */
function openstreetmap_route_event_type_select($db, $htmlname, $selected)
{
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formactions.class.php';
	$formactions = new FormActions($db);
	return (string) $formactions->select_type_actions($selected, $htmlname, 'systemauto', 0, 1, 0, 1, 'minwidth200');
}

/**
 *  Return if a code of type of event exists and is active (not an automatic type)
 *
 *  @param		DoliDB		$db			Database handler
 *  @param		string		$code		Code of the type
 *  @return		bool
 */
function openstreetmap_route_event_type_ok($db, $code)
{
	$sql = "SELECT id FROM ".$db->prefix()."c_actioncomm WHERE active = 1 AND type <> 'systemauto' AND code = '".$db->escape($code)."'";
	$sql .= $db->plimit(1);
	$resql = $db->query($sql);
	$ok = ($resql && $db->num_rows($resql) > 0);
	if ($resql) {
		$db->free($resql);
	}
	return $ok;
}
