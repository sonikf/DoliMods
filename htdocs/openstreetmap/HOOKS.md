# Hooks of the OpenStreetMap module

Other modules can show their own items on the map of events, for example the tasks of sites with their external employees. The back office can then assign items that are close to each other to the same employee from the map.

Hook context: `openstreetmapeventsmap`. It is used by the page `maps_events.php` and by `ajax/events.php`.

Declare it in the descriptor of your module:

```php
$this->module_parts = array(
	'hooks' => array('data' => array('openstreetmapeventsmap'), 'entity' => '0'),
);
```

Both hooks are called in `addreplace` mode. Fill `$this->results` and return `0`: the results of all modules are merged. Each module checks its own permissions with the global `$user`.

## getEventsMapItems

Gives the items of a period and, optionally, the people they can be assigned to.

`$parameters`:

| Key | Type | Meaning |
|---|---|---|
| `from` | int | Start of the period (timestamp, included) |
| `to` | int | End of the period (timestamp, excluded) |
| `userids` | int[] | Users chosen in the filter. If empty, all users are shown. |

Return the items of the period: an item that starts after it, or ends before it, is ignored.

`$this->results['items'][]`:

| Key | Required | Format |
|---|---|---|
| `key` | yes | `<prefix>-<id>`, where `<prefix>` matches `^[a-z][a-z0-9_]{0,30}$` (e.g. `mm_task-12`). The prefixes `event`, `intervention` and `user` are reserved, and items using them are refused. |
| `start` | yes | Timestamp |
| `end` | | Timestamp, after `start` |
| `fullday` | | 1 for a whole day |
| `label`, `ref`, `kind`, `source` | | Plain text: HTML is removed and the text is cut at 255 characters |
| `lines` | | Up to 10 lines of plain text, shown in the popup |
| `icon` | | Font Awesome class `fa-xxx`. Default: `fa-tasks`. |
| `url` | | A page of this Dolibarr, as a path from its root (`/custom/mymodule/card.php?id=12`). Any other value is ignored. |
| `done` | | 1 if the item is done (shown faded) |
| `assignable` | | 1 if it can be assigned from the map |
| `assignees` | | Keys of the people assigned: `user-<id>` for Dolibarr users, or keys of your own `assignees` |
| `place` | | See below. Items without a place are listed but are not shown on the map. |

`place`, one of the following:

- `array('lat' => 48.8584, 'lon' => 2.2945, 'name' => '…', 'address' => '…')`: coordinates you already know.
- `array('thirdparty' => <socid>)` or `array('contact' => <id>)`: the address of a third party or contact, located like on the other maps.
- `array('type' => 'mm_site', 'id' => 7, 'address' => '…', 'zip' => '…', 'town' => '…', 'country_code' => 'FR', 'name' => '…')`: an object of your module with an address.
  - `type` is at most 16 characters, `[a-z0-9_]`.
  - The address is located in the background and stored in `llx_openstreetmap_geo` under (`type`, `id`). It is located again when the address changes.
  - The page signs each address, so the locate request only accepts addresses given by your hook.

`$this->results['assignees'][]` lists people who are not Dolibarr users, such as external employees:

| Key | Required | Format |
|---|---|---|
| `key` | yes | `<prefix>-<id>`, e.g. `mm_worker-3`. It must not start with `user-`. |
| `name` | yes | Plain text |
| `group` | | Group title in the list of choices (e.g. "External employees") |
| `color` | | `#rrggbb`. Default: a color far from the colors already used. |
| `lat`, `lon` | | Base of the person, used to suggest the nearest people |

Active Dolibarr users are always offered as choices (`user-<id>`).

## assignEventsMapItems

Called when the back office assigns some of your items. The items of the agenda and the interventions are assigned by this module. Every other item is passed to the hooks.

`$parameters`:

| Key | Type | Meaning |
|---|---|---|
| `items` | string[] | Keys of the items, already checked for format. Keep only your own prefix. |
| `assignee` | string | `user-<id>` or a key of your `assignees` |

Results:

- `$this->results['assigned'][]`: keys of the items you assigned.
- `$this->errors[]`: plain-text messages shown to the user.

The assignment replaces the previous assignees of the item. The button "Suggest" of the map groups the assignable items without assignee, including the items of the modules, and proposes the people of `assignees` too (with a base or with items near the group). A group that holds events or interventions is proposed to users only. Items not reported as assigned are shown as not done.

## Example (mymodule)

```php
class ActionsMymodule
{
	/** @var DoliDB */
	public $db;
	/** @var array<string,mixed> */
	public $results = array();
	/** @var string[] */
	public $errors = array();

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Tasks of the sites for the map of events
	 *
	 * @param array<string,mixed> $parameters Hook parameters (from, to, userids)
	 * @param CommonObject|null $object Object
	 * @param string $action Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function getEventsMapItems($parameters, &$object, &$action, $hookmanager)
	{
		global $user;
		if (!$user->hasRight('mymodule', 'task', 'read')) {
			return 0;
		}
		dol_include_once('/mymodule/class/mmtask.class.php');
		$task = new MmTask($this->db);
		$filter = "(t.date_planned:>=:'".$this->db->idate($parameters['from'])."') AND (t.date_planned:<:'".$this->db->idate($parameters['to'])."')";
		$tasks = $task->fetchAll('ASC', 'date_planned', 1000, 0, $filter);
		foreach ((is_array($tasks) ? $tasks : array()) as $t) {
			$site = $t->getSite();	// cached per site, no N+1
			$this->results['items'][] = array(
				'key' => 'mm_task-'.$t->id,
				'source' => 'mymodule',
				'ref' => $t->ref,
				'label' => $t->label,
				'start' => $t->date_planned,
				'end' => $t->date_end,
				'icon' => 'fa-building',
				'done' => (int) ($t->status == MmTask::STATUS_DONE),
				'assignable' => (int) $user->hasRight('mymodule', 'task', 'write'),
				'assignees' => $t->fk_worker ? array('mm_worker-'.$t->fk_worker) : array(),
				'url' => '/custom/mymodule/task_card.php?id='.$t->id,
				'place' => array('type' => 'mm_site', 'id' => $site->id, 'name' => $site->label,
					'address' => $site->address, 'zip' => $site->zip, 'town' => $site->town, 'country_code' => $site->country_code),
			);
		}
		// External employees, with their base for the suggestions
		dol_include_once('/mymodule/class/mmworker.class.php');
		$worker = new MmWorker($this->db);
		foreach ((array) $worker->fetchAll('ASC', 'lastname', 500, 0, '(t.status:=:1)') as $w) {
			$this->results['assignees'][] = array('key' => 'mm_worker-'.$w->id, 'name' => $w->getFullName(), 'group' => 'External employees', 'lat' => $w->latitude, 'lon' => $w->longitude);
		}
		return 0;
	}

	/**
	 * Assign tasks of sites to a worker
	 *
	 * @param array<string,mixed> $parameters Hook parameters (items, assignee)
	 * @param CommonObject|null $object Object
	 * @param string $action Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function assignEventsMapItems($parameters, &$object, &$action, $hookmanager)
	{
		global $user;
		$this->results['assigned'] = array();
		if (!preg_match('/^mm_worker-(\d+)$/', $parameters['assignee'], $w)) {
			return 0;	// only to our workers: Dolibarr users are refused for these tasks
		}
		if (!$user->hasRight('mymodule', 'task', 'write')) {
			$this->errors[] = 'Not allowed to assign tasks of sites';
			return 0;
		}
		dol_include_once('/mymodule/class/mmtask.class.php');
		foreach ($parameters['items'] as $key) {
			if (!preg_match('/^mm_task-(\d+)$/', $key, $reg)) {
				continue;
			}
			$task = new MmTask($this->db);
			if ($task->fetch((int) $reg[1]) > 0) {
				$task->fk_worker = (int) $w[1];
				if ($task->update($user) > 0) {
					$this->results['assigned'][] = $key;
				} else {
					$this->errors[] = $task->ref.': '.$task->error;
				}
			}
		}
		return 0;
	}
}
```
