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
 *	\file			htdocs/openstreetmap/class/openstreetmaproute.class.php
 *  \ingroup		openstreetmap
 *  \brief			Routes with several stops saved from the map of all objects
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobjectline.class.php';
dol_include_once('/openstreetmap/lib/routing.lib.php');


/**
 *  Route with several stops. A route is private to its author, or shared with all users who can see the maps.
 */
class OpenStreetMapRoute extends CommonObject
{
	/**
	 * @var string	Module of the object
	 */
	public $module = 'openstreetmap';

	/**
	 * @var string	Id of the object
	 */
	public $element = 'openstreetmaproute';

	/**
	 * @var string	Table of the object, without prefix
	 */
	public $table_element = 'openstreetmap_route';

	/**
	 * @var string	Table of the stops, without prefix
	 */
	public $table_element_line = 'openstreetmap_route_stop';

	/**
	 * @var string	Field of the stops that links to the route
	 */
	// @phpstan-ignore property.phpDocType (Dolibarr 18 types CommonObject::$fk_element as int)
	public $fk_element = 'fk_route';

	/**
	 * @var string	Picto
	 */
	public $picto = 'fa-route';

	/**
	 * @var int<0,1>	The object has a field entity
	 */
	public $ismultientitymanaged = 1;

	/**
	 * @var string[]	Child tables deleted with the route
	 */
	protected $childtablesoncascade = array('openstreetmap_route_stop');

	/**
	 * @var array<string,array{type:string,label:string,enabled:int<0,2>|string,position:int,visible:int<-6,6>|string,langfile?:string,notnull?:int<-1,1>,noteditable?:int<0,1>,alwayseditable?:int<0,1>|string,uieditable?:int<0,1>,default?:string|int,index?:int<0,1>,foreignkey?:string,searchall?:int<0,1>,isameasure?:int<0,1>,css?:string,cssview?:string,csslist?:string,help?:string,helplist?:string,showoncombobox?:int<0,4>|string,disabled?:int<0,1>|string,arrayofkeyval?:array<int|string,string>,autofocusoncreate?:int<0,1>,comment?:string,copytoclipboard?:int<1,2>,validate?:int<0,1>|string,showonheader?:int<0,1>,searchmulti?:int<0,1>,picto?:string,required?:int<0,1>,placeholder?:string,bi?:int<0,1>}>	Fields of the table
	 */
	public $fields = array(
		'rowid' => array('type' => 'integer', 'label' => 'TechnicalID', 'enabled' => 1, 'visible' => -1, 'notnull' => 1, 'position' => 1),
		'entity' => array('type' => 'integer', 'label' => 'Entity', 'enabled' => 1, 'visible' => 0, 'notnull' => 1, 'default' => '1', 'position' => 5),
		'label' => array('type' => 'varchar(255)', 'label' => 'Label', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'position' => 10),
		'shared' => array('type' => 'smallint', 'label' => 'OpenStreetMapRouteShared', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'default' => '0', 'position' => 20),
		'start_type' => array('type' => 'varchar(16)', 'label' => 'OpenStreetMapRouteStart', 'enabled' => 1, 'visible' => 0, 'position' => 30),
		'start_label' => array('type' => 'varchar(255)', 'label' => 'OpenStreetMapRouteStart', 'enabled' => 1, 'visible' => 0, 'position' => 31),
		'start_lat' => array('type' => 'double', 'label' => 'Latitude', 'enabled' => 1, 'visible' => 0, 'position' => 32),
		'start_lon' => array('type' => 'double', 'label' => 'Longitude', 'enabled' => 1, 'visible' => 0, 'position' => 33),
		'end_type' => array('type' => 'varchar(16)', 'label' => 'OpenStreetMapRouteEnd', 'enabled' => 1, 'visible' => 0, 'position' => 40),
		'end_label' => array('type' => 'varchar(255)', 'label' => 'OpenStreetMapRouteEnd', 'enabled' => 1, 'visible' => 0, 'position' => 41),
		'end_lat' => array('type' => 'double', 'label' => 'Latitude', 'enabled' => 1, 'visible' => 0, 'position' => 42),
		'end_lon' => array('type' => 'double', 'label' => 'Longitude', 'enabled' => 1, 'visible' => 0, 'position' => 43),
		'distance' => array('type' => 'double', 'label' => 'Distance', 'enabled' => 1, 'visible' => 1, 'position' => 50),
		'duration' => array('type' => 'double', 'label' => 'Duration', 'enabled' => 1, 'visible' => 1, 'position' => 51),
		'geometry' => array('type' => 'text', 'label' => 'OpenStreetMapRouteGeometry', 'enabled' => 1, 'visible' => 0, 'position' => 60),
		'note' => array('type' => 'text', 'label' => 'Note', 'enabled' => 1, 'visible' => 1, 'position' => 70),
		'date_creation' => array('type' => 'datetime', 'label' => 'DateCreation', 'enabled' => 1, 'visible' => -2, 'notnull' => 1, 'position' => 500),
		'fk_user_creat' => array('type' => 'integer:User:user/class/user.class.php', 'label' => 'UserAuthor', 'enabled' => 1, 'visible' => -2, 'notnull' => 1, 'position' => 510),
		'fk_user_modif' => array('type' => 'integer:User:user/class/user.class.php', 'label' => 'UserModif', 'enabled' => 1, 'visible' => -2, 'notnull' => -1, 'position' => 511),
		'tms' => array('type' => 'timestamp', 'label' => 'DateModification', 'enabled' => 1, 'visible' => -2, 'position' => 501),
	);

	/** @var int */
	public $rowid;
	/** @var int */
	public $entity;
	/** @var string */
	public $label;
	/** @var int */
	public $shared = 0;
	/** @var string */
	public $start_type;
	/** @var string */
	public $start_label;
	/** @var ?float */
	public $start_lat;
	/** @var ?float */
	public $start_lon;
	/** @var string */
	public $end_type;
	/** @var string */
	public $end_label;
	/** @var ?float */
	public $end_lat;
	/** @var ?float */
	public $end_lon;
	/** @var ?float */
	public $distance;
	/** @var ?float */
	public $duration;
	/** @var string */
	public $geometry;
	/** @var string */
	public $note;
	/** @var int */
	public $fk_user_creat;
	/** @var ?int */
	public $fk_user_modif;

	/**
	 * @var OpenStreetMapRouteLine[]	Stops, in their order
	 */
	public $lines = array();


	/**
	 *  Constructor
	 *
	 *  @param	DoliDB	$db		Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 *  Create the route and its stops ($this->lines)
	 *
	 *  @param	User	$user		User that creates
	 *  @param	int<0,1>	$notrigger	1=Do not run triggers
	 *  @return	int					Id of the route if OK, <0 if KO
	 */
	public function create(User $user, $notrigger = 1)
	{
		$this->db->begin();
		$this->fk_user_creat = $user->id;
		// @phpstan-ignore argument.type (Dolibarr 18 types $notrigger as bool)
		$id = $this->createCommon($user, $notrigger);
		if ($id <= 0 || $this->saveLines($user) < 0) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return $id;
	}

	/**
	 *  Load a route and its stops
	 *
	 *  @param	int		$id		Id of the route
	 *  @return	int				>0 if OK, 0 if not found, <0 if KO
	 */
	public function fetch($id)
	{
		$result = $this->fetchCommon($id);
		if ($result > 0) {
			$result = ($this->fetchLines() < 0 ? -1 : 1);
		}
		return $result;
	}

	/**
	 *  Load the stops of the route, in their order (one request)
	 *
	 *  @return	int		Number of stops if OK, <0 if KO
	 */
	public function fetchLines()
	{
		$line = new OpenStreetMapRouteLine($this->db);
		$sql = "SELECT ".$line->getFieldList('l');
		$sql .= " FROM ".$this->db->prefix()."openstreetmap_route_stop as l";
		$sql .= " WHERE l.fk_route = ".((int) $this->id);
		$sql .= " ORDER BY l.position ASC, l.rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__." ".$this->error, LOG_ERR);
			return -1;
		}
		$this->lines = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$newline = new OpenStreetMapRouteLine($this->db);
			$newline->setVarsFromFetchObj($obj);
			$this->lines[] = $newline;
		}
		$this->db->free($resql);
		return count($this->lines);
	}

	/**
	 *  Update the route and replace its stops by $this->lines
	 *
	 *  @param	User	$user		User that modifies
	 *  @param	int<0,1>	$notrigger	1=Do not run triggers
	 *  @return	int					>0 if OK, <0 if KO
	 */
	public function update(User $user, $notrigger = 1)
	{
		$this->db->begin();
		$this->fk_user_modif = $user->id;
		// @phpstan-ignore argument.type (Dolibarr 18 types $notrigger as bool)
		$result = $this->updateCommon($user, $notrigger);
		if ($result > 0) {
			$sql = "DELETE FROM ".$this->db->prefix()."openstreetmap_route_stop WHERE fk_route = ".((int) $this->id);
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				$result = -1;
			}
		}
		if ($result > 0 && $this->saveLines($user) < 0) {
			$result = -1;
		}
		if ($result < 0) {
			dol_syslog(__METHOD__." ".$this->error, LOG_ERR);
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return 1;
	}

	/**
	 *  Insert the stops $this->lines of the route, numbered in their order
	 *
	 *  @param	User	$user		User
	 *  @return	int					>0 if OK, <0 if KO
	 */
	protected function saveLines(User $user)
	{
		$position = 0;
		foreach ($this->lines as $line) {
			$line->fk_route = $this->id;
			$line->position = ++$position;
			if ($line->createCommon($user, 1) <= 0) {
				$this->error = $line->error;
				$this->errors = array_merge($this->errors, $line->errors);
				return -1;
			}
		}
		return 1;
	}

	/**
	 *  Delete the route and its stops
	 *
	 *  @param	User	$user		User that deletes
	 *  @param	int<0,1>	$notrigger	1=Do not run triggers
	 *  @return	int					>0 if OK, <0 if KO
	 */
	public function delete(User $user, $notrigger = 1)
	{
		// @phpstan-ignore argument.type (Dolibarr 18 types $notrigger as bool)
		return $this->deleteCommon($user, $notrigger);
	}

	/**
	 *  Return if a user may see the route: its author, or anyone who can see one of the maps for a shared route
	 *
	 *  @param	User	$user		User
	 *  @return	bool
	 */
	public function canRead(User $user)
	{
		return ($this->fk_user_creat == $user->id || (!empty($this->shared) && openstreetmap_route_user_allowed($user)));
	}

	/**
	 *  Return if a user may change or delete the route: its author or an administrator
	 *
	 *  @param	User	$user		User
	 *  @return	bool
	 */
	public function canWrite(User $user)
	{
		return ($this->fk_user_creat == $user->id || !empty($user->admin));
	}

	/**
	 *  Return the routes a user may see (own routes and shared routes), most recent first, without their stops
	 *
	 *  @param	User	$user		User
	 *  @param	int		$limit		Max number of routes
	 *  @return	array<int,array<string,mixed>>|int		Routes (id, label, shared, author, nbstops, distance, duration, date), <0 if KO
	 *  @phan-suppress PhanPluginMoreSpecificActualReturnType
	 */
	public function fetchAllForUser(User $user, $limit = 200)
	{
		$sql = "SELECT r.rowid, r.label, r.shared, r.distance, r.duration, r.date_creation, r.tms, r.fk_user_creat,";
		$sql .= " u.login, u.firstname, u.lastname, COUNT(l.rowid) as nbstops";
		$sql .= " FROM ".$this->db->prefix()."openstreetmap_route as r";
		$sql .= " LEFT JOIN ".$this->db->prefix()."user as u ON u.rowid = r.fk_user_creat";
		$sql .= " LEFT JOIN ".$this->db->prefix()."openstreetmap_route_stop as l ON l.fk_route = r.rowid";
		$sql .= " WHERE r.entity IN (".getEntity('openstreetmaproute').")";
		$sql .= " AND (r.fk_user_creat = ".((int) $user->id).(openstreetmap_route_user_allowed($user) ? " OR r.shared = 1" : "").")";
		$sql .= " GROUP BY r.rowid, r.label, r.shared, r.distance, r.duration, r.date_creation, r.tms, r.fk_user_creat, u.login, u.firstname, u.lastname";
		$sql .= " ORDER BY r.tms DESC, r.rowid DESC";
		$sql .= $this->db->plimit($limit);
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__." ".$this->error, LOG_ERR);
			return -1;
		}
		$routes = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$routes[] = array(
				'id' => (int) $obj->rowid,
				'label' => (string) $obj->label,
				'shared' => (int) $obj->shared,
				'author' => trim($obj->firstname.' '.$obj->lastname) ?: (string) $obj->login,
				'fk_user_creat' => (int) $obj->fk_user_creat,
				'nbstops' => (int) $obj->nbstops,
				'distance' => ($obj->distance === null ? null : (float) $obj->distance),
				'duration' => ($obj->duration === null ? null : (float) $obj->duration),
				'date' => $this->db->jdate($obj->tms ?: $obj->date_creation),
			);
		}
		$this->db->free($resql);
		return $routes;
	}

	/**
	 *  Return the route as given to the script of the map (js/osmmarkers.js)
	 *
	 *  @return	array<string,mixed>
	 *  @phan-suppress PhanPluginMoreSpecificActualReturnType
	 */
	public function toArray()
	{
		$stops = array();
		foreach ($this->lines as $line) {
			$stops[] = array(
				'key' => ($line->type_object == 'address' ? 'address-'.$line->id : $line->type_object.'-'.((int) $line->fk_object)),
				'type' => (string) $line->type_object,
				'id' => (int) $line->fk_object,
				'name' => (string) $line->label,
				'address' => (string) $line->address,
				'lat' => (float) $line->latitude,
				'lon' => (float) $line->longitude,
			);
		}
		return array(
			'id' => (int) $this->id,
			'label' => (string) $this->label,
			'shared' => (int) $this->shared,
			'start' => array('type' => (string) $this->start_type, 'label' => (string) $this->start_label, 'lat' => ($this->start_lat === null || $this->start_lat === '' ? null : (float) $this->start_lat), 'lon' => ($this->start_lon === null || $this->start_lon === '' ? null : (float) $this->start_lon)),
			'end' => array('type' => (string) $this->end_type, 'label' => (string) $this->end_label, 'lat' => ($this->end_lat === null || $this->end_lat === '' ? null : (float) $this->end_lat), 'lon' => ($this->end_lon === null || $this->end_lon === '' ? null : (float) $this->end_lon)),
			'stops' => $stops,
		);
	}
}


/**
 *  Stop of a route
 */
class OpenStreetMapRouteLine extends CommonObjectLine
{
	/**
	 * @var string	Id of the object
	 */
	public $element = 'openstreetmaproutestop';

	/**
	 * @var string	Table of the object, without prefix
	 */
	public $table_element = 'openstreetmap_route_stop';

	/**
	 * @var string	Field that links to the route
	 */
	// @phpstan-ignore property.phpDocType (Dolibarr 18 types CommonObject::$fk_element as int)
	public $fk_element = 'fk_route';

	/**
	 * @var array<string,array{type:string,label:string,enabled:int<0,2>|string,position:int,visible:int<-6,6>|string,langfile?:string,notnull?:int<-1,1>,noteditable?:int<0,1>,alwayseditable?:int<0,1>|string,uieditable?:int<0,1>,default?:string|int,index?:int<0,1>,foreignkey?:string,searchall?:int<0,1>,isameasure?:int<0,1>,css?:string,cssview?:string,csslist?:string,help?:string,helplist?:string,showoncombobox?:int<0,4>|string,disabled?:int<0,1>|string,arrayofkeyval?:array<int|string,string>,autofocusoncreate?:int<0,1>,comment?:string,copytoclipboard?:int<1,2>,validate?:int<0,1>|string,showonheader?:int<0,1>,searchmulti?:int<0,1>,picto?:string,required?:int<0,1>,placeholder?:string,bi?:int<0,1>}>	Fields of the table
	 */
	public $fields = array(
		'rowid' => array('type' => 'integer', 'label' => 'TechnicalID', 'enabled' => 1, 'visible' => -1, 'notnull' => 1, 'position' => 1),
		'fk_route' => array('type' => 'integer', 'label' => 'OpenStreetMapRoute', 'enabled' => 1, 'visible' => 0, 'notnull' => 1, 'position' => 5),
		'position' => array('type' => 'integer', 'label' => 'Position', 'enabled' => 1, 'visible' => 0, 'notnull' => 1, 'default' => '0', 'position' => 10),
		'type_object' => array('type' => 'varchar(16)', 'label' => 'Type', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'position' => 20),
		'fk_object' => array('type' => 'integer', 'label' => 'Id', 'enabled' => 1, 'visible' => 0, 'notnull' => -1, 'position' => 21),
		'label' => array('type' => 'varchar(255)', 'label' => 'Label', 'enabled' => 1, 'visible' => 1, 'position' => 30),
		'address' => array('type' => 'varchar(255)', 'label' => 'Address', 'enabled' => 1, 'visible' => 1, 'position' => 31),
		'latitude' => array('type' => 'double', 'label' => 'Latitude', 'enabled' => 1, 'visible' => 0, 'notnull' => 1, 'position' => 40),
		'longitude' => array('type' => 'double', 'label' => 'Longitude', 'enabled' => 1, 'visible' => 0, 'notnull' => 1, 'position' => 41),
		'leg_distance' => array('type' => 'double', 'label' => 'Distance', 'enabled' => 1, 'visible' => 1, 'position' => 50),
		'leg_duration' => array('type' => 'double', 'label' => 'Duration', 'enabled' => 1, 'visible' => 1, 'position' => 51),
	);

	/** @var int */
	public $rowid;
	/** @var int */
	public $fk_route;
	/** @var int */
	public $position;
	/** @var string */
	public $type_object;
	/** @var ?int */
	public $fk_object;
	/** @var string */
	public $label;
	/** @var string */
	public $address;
	/** @var float */
	public $latitude;
	/** @var float */
	public $longitude;
	/** @var ?float */
	public $leg_distance;
	/** @var ?float */
	public $leg_duration;

	/**
	 *  Constructor
	 *
	 *  @param	DoliDB	$db		Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}
}
