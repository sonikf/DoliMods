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
 *       \brief      Routes saved from the map of all objects: list, and card of a route (stops, map, print, GPX,
 *                   events in the agenda for the visits)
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

$langs->loadLangs(array("companies", "agenda", "openstreetmap@openstreetmap"));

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
$cancreateevents = (isModEnabled('agenda') && $user->hasRight('agenda', 'myactions', 'create'));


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

// Events of the visits in the agenda, one per stop chosen; ref_ext links each event to the route and the stop
if (($action == 'createevents' || $action == 'confirm_deleteevents') && $object->id > 0 && $cancreateevents) {
	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$error = 0;
	$db->begin();

	// Events of this route already created: deleted when asked, except those done
	$existing = openstreetmap_route_events($db, $object);
	$deleted = 0;
	$kept = 0;
	if ($action == 'confirm_deleteevents' || GETPOSTINT('replaceevents')) {
		foreach ($existing as $ev) {
			$event = new ActionComm($db);
			if ($event->fetch($ev['id']) <= 0) {
				continue;
			}
			$mine = ($event->userownerid == $user->id || $event->authorid == $user->id);
			if ((int) $event->percentage == 100 || !($mine ? $user->hasRight('agenda', 'myactions', 'delete') : $user->hasRight('agenda', 'allactions', 'delete'))) {
				$kept++;
				continue;
			}
			if ($event->delete($user) <= 0) {
				$error++;
				setEventMessages($event->error, $event->errors, 'errors');
				break;
			}
			$deleted++;
		}
	}

	$nb = 0;
	if (!$error && $action == 'createevents') {
		$datestart = dol_mktime(GETPOSTINT('eventdatehour'), GETPOSTINT('eventdatemin'), 0, GETPOSTINT('eventdatemonth'), GETPOSTINT('eventdateday'), GETPOSTINT('eventdateyear'), 'tzuserrel');
		$typecode = GETPOST('eventtype', 'aZ09');
		$owner = ($user->hasRight('agenda', 'allactions', 'create') && GETPOSTINT('eventuser') > 0) ? GETPOSTINT('eventuser') : (int) $user->id;
		$defaultvisit = max(5, min(600, GETPOSTISSET('visitminutes') ? GETPOSTINT('visitminutes') : 30));
		$buffer = max(0, min(240, GETPOSTINT('bufferminutes')));
		$visits = array();
		$included = array();
		foreach ($object->lines as $line) {
			$pos = (int) $line->position;
			$visits[$pos] = max(5, min(600, (GETPOST('visit_'.$pos, 'alphanohtml') !== '' ? GETPOSTINT('visit_'.$pos) : $defaultvisit)));	// Empty: time of a visit by default
			$included[$pos] = (GETPOSTISSET('filtered') ? GETPOSTINT('include_'.$pos) : 1);
		}
		if (empty($datestart)) {
			$error++;
			setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentitiesnoconv("Date")), null, 'errors');
		} elseif (!array_sum($included)) {
			$error++;
			setEventMessages($langs->trans("OpenStreetMapRouteEventsNoStop"), null, 'errors');
		} elseif (!getDolGlobalString('AGENDA_USE_EVENT_TYPE')) {
			$typecode = 'AC_OTH';	// Types of events not used in the agenda
		} elseif ($typecode === '' || !openstreetmap_route_event_type_ok($db, $typecode)) {
			$typecode = 'AC_RDV';
		}
		if (!$error) {
			// Third parties of the contacts, in one request
			$contactsoc = array();
			$contactids = array();
			foreach ($object->lines as $line) {
				if ($line->type_object == 'contact' && $line->fk_object > 0) {
					$contactids[] = (int) $line->fk_object;
				}
			}
			if (count($contactids)) {
				$sql = "SELECT rowid, fk_soc FROM ".$db->prefix()."socpeople WHERE rowid IN (".$db->sanitize(implode(',', $contactids)).")";
				$sql .= " AND entity IN (".getEntity('contact').")";
				$resql = $db->query($sql);
				if ($resql) {
					while ($obj = $db->fetch_object($resql)) {
						$contactsoc[(int) $obj->rowid] = (int) $obj->fk_soc;
					}
					$db->free($resql);
				}
			}
			$schedule = openstreetmap_route_schedule($object, (int) $datestart, $visits, $included, $buffer);
			$total = count($schedule);
			foreach ($schedule as $i => $visit) {
				$line = $visit['line'];
				$event = new ActionComm($db);
				$event->type_code = $typecode;
				$event->label = $langs->transnoentitiesnoconv("OpenStreetMapRouteVisit", $line->label);
				$event->datep = $visit['start'];
				$event->datef = $visit['end'];
				$event->percentage = 0;
				$event->userownerid = $owner;
				// @phpstan-ignore assign.propertyType (Dolibarr 18 types ActionComm::$userassigned as array<int>)
				$event->userassigned = array($owner => array('id' => $owner, 'transparency' => 1));
				$event->location = (string) $line->address;
				$event->ref_ext = 'osmroute-'.((int) $object->id).'-'.((int) $line->position);
				$event->note_private = $langs->transnoentitiesnoconv("OpenStreetMapRoute").': '.$object->label.' ('.($i + 1).'/'.$total.')';
				if ($visit['drive'] > 0) {
					$event->note_private .= "\n".$langs->transnoentitiesnoconv("OpenStreetMapRouteEventsDrive", openstreetmap_format_duration($visit['drive']));
				}
				if ($line->type_object == 'thirdparty') {
					$event->socid = (int) $line->fk_object;
				} elseif ($line->type_object == 'contact') {
					$event->contact_id = (int) $line->fk_object;
					$event->socpeopleassigned = array((int) $line->fk_object => (int) $line->fk_object);
					if (!empty($contactsoc[(int) $line->fk_object])) {
						$event->socid = $contactsoc[(int) $line->fk_object];
					}
				} elseif ($line->type_object == 'member') {
					$event->elementtype = 'member';
					$event->elementid = (int) $line->fk_object;
					$event->fk_element = $event->elementid;	// @phan-suppress-current-line PhanDeprecatedProperty (read by older Dolibarr versions)
				}
				if ($event->create($user) <= 0) {
					$error++;
					setEventMessages($event->error, $event->errors, 'errors');
					break;
				}
				$nb++;
			}
		}
	}

	if ($error) {
		$db->rollback();
		$action = ($action == 'createevents' ? 'events' : '');
	} else {
		$db->commit();
		if ($nb) {
			setEventMessages($langs->trans("OpenStreetMapRouteEventsCreated", $nb), null, 'mesgs');
		}
		if ($deleted) {
			setEventMessages($langs->trans("OpenStreetMapRouteEventsDeleted", $deleted), null, 'mesgs');
		}
		if ($kept) {
			setEventMessages($langs->trans("OpenStreetMapRouteEventsKept", $kept), null, 'warnings');
		}
		header("Location: ".$_SERVER["PHP_SELF"]."?id=".((int) $object->id));
		exit;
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
	if (isModEnabled('agenda')) {
		print dolGetButtonAction($langs->trans("NotEnoughPermissions"), $langs->trans("OpenStreetMapRouteCreateEvents"), 'default', $_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&action=events&token='.newToken(), '', $cancreateevents);
	}
	print dolGetButtonAction($langs->trans("NotEnoughPermissions"), $langs->trans("Modify"), 'default', $_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&action=edit&token='.newToken(), '', $canwrite);
	print dolGetButtonAction($langs->trans("NotEnoughPermissions"), $langs->trans("Delete"), 'delete', $_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&action=delete&token='.newToken(), '', $canwrite);
	print '</div>';
}

// Events of the visits already in the agenda
$routeevents = ($object->id > 0 && isModEnabled('agenda')) ? openstreetmap_route_events($db, $object) : array();
if ($action == 'deleteevents' && $cancreateevents) {
	print $form->formconfirm($_SERVER["PHP_SELF"].'?id='.((int) $object->id), $langs->trans("OpenStreetMapRouteEventsDelete"), $langs->trans("OpenStreetMapRouteEventsDeleteConfirm", count($routeevents)), 'confirm_deleteevents', '', 0, 1);
}

// Form to plan the visits; the hours follow what is typed
if ($action == 'events' && $cancreateevents) {
	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.((int) $object->id).'" id="osm_plan">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="createevents">';
	print '<input type="hidden" name="filtered" value="1">';
	print load_fiche_titre($langs->trans("OpenStreetMapRouteCreateEvents"), '', 'fa-calendar-alt');
	print '<div class="opacitymedium paddingbottom">'.$langs->trans("OpenStreetMapRouteCreateEventsDesc").'</div>';
	print '<table class="border centpercent tableforfield">';
	print '<tr><td class="titlefield">'.$langs->trans("OpenStreetMapRouteEventsStart").'</td><td>';
	$defaultstart = dol_mktime(9, 0, 0, (int) dol_print_date(dol_now() + 86400, '%m', 'tzuserrel'), (int) dol_print_date(dol_now() + 86400, '%d', 'tzuserrel'), (int) dol_print_date(dol_now() + 86400, '%Y', 'tzuserrel'), 'tzuserrel');
	print $form->selectDate($defaultstart, 'eventdate', 1, 1, 0, 'osm_plan', 1, 0);
	print '</td></tr>';
	if (getDolGlobalString('AGENDA_USE_EVENT_TYPE')) {
		print '<tr><td>'.$langs->trans("Type").'</td><td>'.openstreetmap_route_event_type_select($db, 'eventtype', 'AC_RDV').'</td></tr>';
	}
	print '<tr><td>'.$langs->trans("ActionAffectedTo").'</td><td>';
	if ($user->hasRight('agenda', 'allactions', 'create')) {
		print $form->select_dolusers($user->id, 'eventuser', 0, null, 0, '', '', '0', 0, 0, '', 0, '', 'minwidth200');
	} else {
		print $user->getNomUrl(-1);
	}
	print '</td></tr>';
	print '<tr><td>'.$langs->trans("OpenStreetMapRouteVisitMinutes").'</td><td><input class="flat width50 right" name="visitminutes" id="osm_visitminutes" value="30"> min';
	print ' &nbsp; '.$langs->trans("OpenStreetMapRouteBufferMinutes").' <input class="flat width50 right" name="bufferminutes" id="osm_bufferminutes" value="0"> min</td></tr>';
	if (count($routeevents)) {
		print '<tr><td></td><td><label><input type="checkbox" name="replaceevents" value="1" checked> '.$langs->trans("OpenStreetMapRouteEventsReplace", count($routeevents)).'</label></td></tr>';
	}
	print '</table><br>';
	// Stops: visit or not, time of the visit, hours computed
	print '<div class="div-table-responsive"><table class="noborder centpercent" id="osm_plan_stops">';
	print '<tr class="liste_titre"><th class="center">'.$langs->trans("OpenStreetMapRouteEventsVisit").'</th><th>#</th><th>'.$langs->trans("Name").'</th>';
	print '<th class="right">'.$langs->trans("OpenStreetMapRouteEventsDriveTitle").'</th><th class="right">'.$langs->trans("OpenStreetMapRouteEventsArrival").'</th>';
	print '<th class="right">'.$langs->trans("OpenStreetMapRouteVisitMinutes").'</th><th class="right">'.$langs->trans("OpenStreetMapRouteEventsDeparture").'</th></tr>';
	$firstleg = ($object->start_lat !== null && $object->start_lat !== '');
	foreach ($object->lines as $i => $line) {
		$pos = (int) $line->position;
		$leg = (($i > 0 || $firstleg) ? (int) round((float) $line->leg_duration) : 0);
		print '<tr class="oddeven" data-leg="'.$leg.'">';
		print '<td class="center"><input type="checkbox" name="include_'.$pos.'" value="1" checked class="osm-plan-include"></td>';
		print '<td>'.($i + 1).'</td><td>'.openstreetmap_route_stop_link($line).'<br><span class="opacitymedium small">'.dol_escape_htmltag((string) $line->address).'</span></td>';
		print '<td class="right nowraponall osm-plan-drive">'.dol_escape_htmltag(openstreetmap_format_duration($leg)).'</td>';
		print '<td class="right nowraponall osm-plan-arrival"></td>';
		print '<td class="right nowraponall"><input class="flat width50 right osm-plan-visit" name="visit_'.$pos.'" value="" placeholder="30"> min</td>';
		print '<td class="right nowraponall osm-plan-departure"></td>';
		print '</tr>';
	}
	$lastleg = 0;
	if ($object->end_type == 'start' || $object->end_type == 'address') {
		$sum = 0;
		foreach ($object->lines as $i => $line) {
			$sum += (($i > 0 || $firstleg) ? (float) $line->leg_duration : 0);
		}
		$lastleg = max(0, (int) round((float) $object->duration - $sum));
	}
	print '<tr class="oddeven osm-plan-end" data-leg="'.$lastleg.'"><td></td><td></td><td>'.dol_escape_htmltag(openstreetmap_route_place_label($object, 'end')).'</td>';
	print '<td class="right osm-plan-drive">'.($lastleg ? dol_escape_htmltag(openstreetmap_format_duration($lastleg)) : '').'</td><td class="right osm-plan-arrival"></td><td></td><td></td></tr>';
	print '</table></div>';
	if ($object->distance === null || $object->distance === '') {
		print '<div class="warning">'.$langs->trans("OpenStreetMapRouteEventsNoTimes").'</div>';
	}
	print '<div class="center"><input type="submit" class="button" value="'.$langs->trans("OpenStreetMapRouteCreateEvents").'">';
	print ' <a class="button button-cancel" href="'.$_SERVER["PHP_SELF"].'?id='.((int) $object->id).'">'.$langs->trans("Cancel").'</a></div>';
	print '</form><br>';
	// Hours shown while typing (the server computes them again when the events are created)
	print '<script>
(function() {
	var form = document.getElementById("osm_plan");
	function val(name) {
		var e = form.querySelector("[name=\"" + name + "\"]");
		return e ? parseInt(e.value, 10) : NaN;
	}
	function pad(n) {
		return (n < 10 ? "0" : "") + n;
	}
	function hm(d) {
		return pad(d.getHours()) + ":" + pad(d.getMinutes());
	}
	function compute() {
		var y = val("eventdateyear"), mo = val("eventdatemonth"), d = val("eventdateday"), h = val("eventdatehour"), mi = val("eventdatemin");
		var rows = form.querySelectorAll("#osm_plan_stops tr[data-leg]");
		if ([y, mo, d].some(isNaN)) {
			return;
		}
		var t = new Date(y, mo - 1, d, isNaN(h) ? 9 : h, isNaN(mi) ? 0 : mi, 0).getTime();
		var def = Math.max(5, parseInt(document.getElementById("osm_visitminutes").value, 10) || 30);
		var buffer = Math.max(0, parseInt(document.getElementById("osm_bufferminutes").value, 10) || 0);
		var carry = 0, first = true;
		rows.forEach(function(row) {
			var leg = parseInt(row.getAttribute("data-leg"), 10) || 0;
			var include = row.querySelector(".osm-plan-include");
			var arrival = row.querySelector(".osm-plan-arrival"), departure = row.querySelector(".osm-plan-departure");
			if (include && !include.checked) {
				carry += leg;	/* Drive through a stop not visited */
				arrival.textContent = "";
				departure.textContent = "";
				row.classList.add("opacitymedium");
				return;
			}
			row.classList.remove("opacitymedium");
			t += (leg + carry) * 1000 + (first || !include ? 0 : buffer * 60000);
			carry = 0;
			arrival.textContent = hm(new Date(t));
			if (include) {
				var input = row.querySelector(".osm-plan-visit");
				var minutes = Math.max(5, parseInt(input.value, 10) || def);
				input.placeholder = def;
				t += minutes * 60000;
				departure.textContent = hm(new Date(t));
				first = false;
			}
		});
	}
	form.addEventListener("input", compute);
	form.addEventListener("change", compute);
	setInterval(compute, 1000);	/* The date picker changes the hidden fields without event */
	compute();
})();
</script>';
}

// Events already created for this route
if (count($routeevents) && $action != 'events') {
	print load_fiche_titre($langs->trans("OpenStreetMapRouteEventsList", count($routeevents)), '', 'fa-calendar-alt');
	print '<div class="div-table-responsive"><table class="noborder centpercent" id="osm_route_events">';
	print '<tr class="liste_titre"><th>'.$langs->trans("Date").'</th><th>'.$langs->trans("Label").'</th><th>'.$langs->trans("ActionAffectedTo").'</th><th class="right">'.$langs->trans("Status").'</th></tr>';
	$days = array();
	foreach ($routeevents as $ev) {
		$days[dol_print_date($ev['start'], 'dayrfc', 'tzuserrel')] = $ev['start'];
		print '<tr class="oddeven">';
		print '<td class="nowraponall">'.dol_print_date($ev['start'], 'dayhour', 'tzuserrel').' - '.dol_print_date($ev['end'], 'hour', 'tzuserrel').'</td>';
		print '<td><a href="'.DOL_URL_ROOT.'/comm/action/card.php?id='.((int) $ev['id']).'">'.img_picto('', 'action', 'class="pictofixedwidth"').dol_escape_htmltag($ev['label']).'</a></td>';
		print '<td>'.dol_escape_htmltag($ev['owner']).'</td>';
		print '<td class="right">'.($ev['percent'] == 100 ? $langs->trans("Done") : ($ev['percent'] > 0 ? $langs->trans("ActionRunningShort") : $langs->trans("ToDo"))).'</td>';
		print '</tr>';
	}
	print '</table></div>';
	// Links: agenda of the day
	print '<div class="paddingtop">';
	foreach ($days as $day => $ts) {
		print '<a class="marginrightonly" href="'.DOL_URL_ROOT.'/comm/action/index.php?mode=show_day&year='.dol_print_date($ts, '%Y', 'tzuserrel').'&month='.dol_print_date($ts, '%m', 'tzuserrel').'&day='.dol_print_date($ts, '%d', 'tzuserrel').'">'.img_picto('', 'calendar', 'class="pictofixedwidth"').$langs->trans("OpenStreetMapRouteEventsAgendaOf", dol_print_date($ts, 'daytext', 'tzuserrel')).'</a>';
	}
	if ($cancreateevents) {
		print ' <a class="button smallpaddingimp" href="'.$_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&action=deleteevents&token='.newToken().'">'.$langs->trans("OpenStreetMapRouteEventsDelete").'</a>';
	}
	print '</div><br>';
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
