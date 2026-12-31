<?php namespace ProcessWire;

/**
 * Schema files: fields and templates kept as versioned files
 *
 * #pw-summary Keeps the definition of each field and template in a file under /site/schema/, so that schema can be versioned and deployed.
 *
 * #pw-body =
 * EXPERIMENTAL: this feature is usable, though the file format, the settings and the commands
 * may still change between versions. Fields and templates are handled so far, and only the
 * Fieldtypes that say they support it or keep everything in the field's row.
 *
 * The database remains what ProcessWire reads at runtime. Files are written from the
 * database with `export` and written to the database with `apply`. Nothing happens
 * unless the `enabled` setting of `$config->schemaFiles` is true. See /wire/config.php
 * for the settings, and for what the `mode` of an installation means.
 *
 * ~~~~~
 * php index.php schema status
 * php index.php schema export --all
 * php index.php schema diff
 * php index.php schema apply --dry-run
 * php index.php schema apply
 * ~~~~~
 * #pw-body
 *
 * ProcessWire 3.x, Copyright 2026 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.279
 *
 */
class SchemaFiles extends Wire implements CliModule {

	/**
	 * Statuses an item can have
	 *
	 */
	const statusSynced = 'synced'; // file and database match
	const statusPending = 'pending'; // file changed: apply would change the database
	const statusNew = 'new'; // file has no item in the database: apply would create it
	const statusAdopt = 'adopt'; // matches an existing item by name: apply would only record the uid
	const statusDrift = 'drift'; // database changed since the last sync: export would change the file
	const statusConflict = 'conflict'; // both changed
	const statusUntracked = 'untracked'; // in the database with no file
	const statusMissing = 'missing'; // had a file at the last sync and no longer does
	const statusUnmanaged = 'unmanaged'; // in the database, of a type schema files do not handle
	const statusBlocked = 'blocked'; // file cannot be applied
	const statusInvalid = 'invalid'; // file cannot be read

	/**
	 * @var SchemaFilesFile|null
	 *
	 */
	protected $file = null;

	/**
	 * @var SchemaFilesReferences|null
	 *
	 */
	protected $references = null;

	/**
	 * @var SchemaFilesFields|null
	 *
	 */
	protected $fields = null;

	/**
	 * @var SchemaFilesTemplates|null
	 *
	 */
	protected $templates = null;

	/**
	 * @var SchemaFilesState|null
	 *
	 */
	protected $state = null;

	/**
	 * Greater than 0 while export or apply is saving items itself, so that write-back stays out of the way
	 *
	 * Static because the hooks and the command can be on different instances.
	 *
	 * @var int
	 *
	 */
	protected static $suspended = 0;

	/**
	 * The one instance whose write-back hooks act, or null when those of every instance do
	 *
	 * @var SchemaFiles|null
	 *
	 */
	protected static $hooksOnly = null;

	/**
	 * Open handle of the apply lock file while this process holds the lock
	 *
	 * @var resource|null
	 *
	 */
	protected static $lock = null;

	/**
	 * Items that an apply changed in memory and then failed to save, as "kind:id" => true
	 *
	 * Such an item compares as equal to its file while the database still has the old settings.
	 *
	 * @var array
	 *
	 */
	protected static $unsaved = [];

	/**
	 * How many times this process has taken the apply lock without releasing it
	 *
	 * @var int
	 *
	 */
	protected static $lockDepth = 0;

	/**
	 * The write-back hooks added by this instance, each `[ object hooked, hook ID ]`
	 *
	 * @var array
	 *
	 */
	protected $hookIds = [];

	/**
	 * Default settings, for those that `$config->schemaFiles` does not have
	 *
	 * @var array
	 *
	 */
	protected $defaults = [
		'enabled' => false,
		'mode' => 'live',
		'writeBack' => null, // null: as the mode says
		'path' => '',
		'fieldtypes' => [],
		'stateTable' => '', // for the tests: another table than schema_state
	];

	/**
	 * Is the feature enabled?
	 *
	 * @return bool
	 *
	 */
	public function enabled() {
		return (bool) $this->getSetting('enabled');
	}

	/**
	 * Get a value from the $config->schemaFiles array
	 *
	 * A setting the array does not have has its default value. Boolean true for
	 * `$config->schemaFiles` is the same as an array with only `enabled` true.
	 *
	 * The `mode` is always 'dev' or 'live'. `writeBack` is always a boolean: what the
	 * setting of that name says when there is one, and otherwise whether the mode is 'dev'.
	 *
	 * @param string $key
	 * @return mixed|null Null when there is no such setting
	 *
	 */
	public function getSetting($key) {
		$settings = $this->wire()->config->schemaFiles;
		if($settings === true) $settings = [ 'enabled' => true ];
		if(!is_array($settings)) $settings = [];
		if($key === 'mode') {
			// 'live' is the mode that changes no files, so it is the one when the setting is not 'dev'
			if(isset($settings['mode'])) return $settings['mode'] === 'dev' ? 'dev' : 'live';
			// no mode given: an installation set to write files (as in 3.0.279) is a dev one
			return isset($settings['writeBack']) && $settings['writeBack'] === true ? 'dev' : 'live';
		} else if($key === 'writeBack') {
			// follows the mode, unless the setting is present to say otherwise
			if(isset($settings['writeBack']) && is_bool($settings['writeBack'])) return $settings['writeBack'];
			return $this->getSetting('mode') === 'dev';
		}
		if(array_key_exists($key, $settings)) return $settings[$key];
		return isset($this->defaults[$key]) ? $this->defaults[$key] : null;
	}

	/**
	 * Get the path where schema files are kept
	 *
	 * @param string $kind Optionally 'fields' or 'templates' for that directory
	 * @return string
	 *
	 */
	public function path($kind = '') {
		$path = $this->getSetting('path');
		$path = is_string($path) && strlen($path) ? rtrim($path, '/') . '/' : $this->wire()->config->paths->site . 'schema/';
		return $kind === '' ? $path : "$path$kind/";
	}

	/**
	 * @return SchemaFilesFile
	 *
	 */
	public function file() {
		if($this->file === null) $this->file = $this->wire(new SchemaFilesFile());
		return $this->file;
	}

	/**
	 * @return SchemaFilesReferences
	 *
	 */
	public function references() {
		if($this->references === null) $this->references = $this->wire(new SchemaFilesReferences());
		return $this->references;
	}

	/**
	 * @return SchemaFilesFields
	 *
	 */
	public function fields() {
		if($this->fields === null) $this->fields = new SchemaFilesFields($this);
		return $this->fields;
	}

	/**
	 * @return SchemaFilesTemplates
	 *
	 */
	public function templates() {
		if($this->templates === null) $this->templates = new SchemaFilesTemplates($this);
		return $this->templates;
	}

	/**
	 * Get the helper for each kind of item, in the order they are applied
	 *
	 * @return SchemaFilesItems[] Indexed by kind: 'field' and 'template'
	 *
	 */
	public function kinds() {
		return [ 'field' => $this->fields(), 'template' => $this->templates() ];
	}

	/**
	 * Get the helper for one kind of item
	 *
	 * @param string|Field|Template $kind Kind, or an item of that kind
	 * @return SchemaFilesItems
	 *
	 */
	public function api($kind) {
		if(is_object($kind)) $kind = $kind instanceof Template ? 'template' : 'field';
		return $kind === 'template' ? $this->templates() : $this->fields();
	}

	/**
	 * @return SchemaFilesState
	 *
	 */
	public function state() {
		if($this->state === null) $this->state = new SchemaFilesState($this);
		return $this->state;
	}

	/**
	 * Are two sets of schema data the same, ignoring the uid?
	 *
	 * @param array $a
	 * @param array $b
	 * @param string $kind
	 * @return bool
	 *
	 */
	protected function same(array $a, array $b, $kind = 'field') {
		return $this->file()->hash($this->comparable($a, $kind)) === $this->file()->hash($this->comparable($b, $kind));
	}

	/**
	 * Get schema data in the form used for comparison: no uid, and with the settings every item has
	 *
	 * A hand-written file may leave out "label" and "flags", which is the same as blank and 0,
	 * may spell out settings that have their default value, which is the same as leaving them out,
	 * and may have settings that are indexed by name in any order.
	 *
	 * @param array $data
	 * @param string $kind
	 * @return array
	 *
	 */
	protected function comparable(array $data, $kind = 'field') {
		unset($data['uid']);
		if($kind === 'field' && !isset($data['label'])) $data['label'] = '';
		if(!isset($data['flags'])) $data['flags'] = 0;
		$data = $this->api($kind)->withoutDefaults($data);
		foreach($data as $key => $value) {
			if(is_array($value)) $data[$key] = $this->sortKeyed($value);
		}
		return $data;
	}

	/**
	 * Sort the arrays within a setting that are indexed by name, since their order means nothing
	 *
	 * Order is kept in lists and in arrays indexed by number, such as the options of an Options field.
	 *
	 * @param array $a
	 * @return array
	 *
	 */
	protected function sortKeyed(array $a) {
		$named = count($a) > 0;
		foreach($a as $key => $value) {
			if(is_int($key)) $named = false;
			if(is_array($value)) $a[$key] = $this->sortKeyed($value);
		}
		if($named) ksort($a, SORT_STRING);
		return $a;
	}

	/**
	 * Was the given item asked for by name?
	 *
	 * A name selects the field and the template of that name, "field:name" or "template:name"
	 * only that one, and the words "fields" and "templates" all of that kind. An item that is
	 * itself named "fields" or "templates" has to be given as "field:fields", for example.
	 *
	 * @param array $names Names as given to export() or apply()
	 * @param string $kind
	 * @param string $name
	 * @return bool True also when no names were given
	 *
	 */
	protected function named(array $names, $kind, $name) {
		if(!count($names)) return true;
		if(in_array("$kind:$name", $names, true) || in_array($kind . 's', $names, true)) return true;
		return $name !== 'fields' && $name !== 'templates' && in_array($name, $names, true);
	}

	/**
	 * Was the given item asked for by its own name, and not only as one of all fields or templates?
	 *
	 * @param array $names
	 * @param string $kind
	 * @param string $name
	 * @return bool
	 *
	 */
	protected function namedItem(array $names, $kind, $name) {
		return count($names) && $this->named(array_diff($names, [ 'fields', 'templates' ]) ?: [ ':' ], $kind, $name);
	}

	/**
	 * Get a result for each of the given names that is not the name of any of the given items
	 *
	 * @param array $names Names as given to export() or apply()
	 * @param array $items Items that each have a 'kind' and 'name', or null for those of getItems()
	 * @return array Results with the action 'skipped'
	 *
	 */
	protected function unknownNames(array $names, $items = null) {
		$results = [];
		$names = array_diff($names, [ 'fields', 'templates' ]);
		if(!count($names)) return $results;
		$known = [];
		foreach($items === null ? $this->getItems() : $items as $item) {
			if($item['name'] !== 'fields' && $item['name'] !== 'templates') $known[$item['name']] = true;
			$known["$item[kind]:$item[name]"] = true;
		}
		foreach($names as $name) {
			if(isset($known[$name])) continue;
			$kind = '';
			if(strpos($name, 'template:') === 0 || strpos($name, 'field:') === 0) list($kind, $name) = explode(':', $name, 2);
			$note = $kind === '' ? 'no such field or template' : "no such $kind";
			$results[] = [ 'kind' => $kind === '' ? 'name' : $kind, 'name' => $name, 'action' => 'skipped', 'note' => $note ];
		}
		return $results;
	}

	/**
	 * Read all files of one kind
	 *
	 * @param string $kind
	 * @return array Indexed by filename, each `[ 'kind' => string, 'data' => array ]` or with 'error' rather than 'data', sorted by item name
	 *
	 */
	protected function readFiles($kind) {
		$files = [];
		$path = $this->path($this->api($kind)->dir());
		if(!is_dir($path)) return $files;
		foreach(glob($path . '*.php') as $file) {
			try {
				$data = $this->file()->read($file);
				if($kind === 'field' && (empty($data['name']) || empty($data['type']))) {
					throw new WireException(basename($file) . ': "name" and "type" are required');
				}
				if(empty($data['name']) || !is_string($data['name'])) throw new WireException(basename($file) . ': "name" is required');
				$files[$file] = [ 'kind' => $kind, 'data' => $data, 'sort' => $data['name'] ];
			} catch(WireException $e) {
				$files[$file] = [ 'kind' => $kind, 'error' => $e->getMessage(), 'sort' => basename($file, '.php') ];
			}
		}
		uasort($files, function($a, $b) { return strcmp($a['sort'], $b['sort']); });
		return $files;
	}

	/**
	 * Work out where one schema file stands against the database
	 *
	 * @param string $file
	 * @param array $info One entry from readFiles()
	 * @return array Item with keys: kind, name, uid, status, note, file, fileData, dbData, baseData, item
	 *
	 */
	protected function getFileItem($file, array $info) {

		$kind = $info['kind'];
		$item = [
			'kind' => $kind, 'name' => $info['sort'], 'uid' => '', 'status' => self::statusInvalid, 'note' => '',
			'file' => $file, 'fileData' => null, 'dbData' => null, 'baseData' => null, 'item' => null,
		];

		if(isset($info['error'])) {
			$item['note'] = $info['error'];
			return $item;
		}

		$api = $this->api($kind);
		$data = $info['data'];
		$uid = isset($data['uid']) ? (string) $data['uid'] : '';
		$item['fileData'] = $data;
		$item['uid'] = $uid;
		$object = $api->getByUid($uid);
		$adopt = false;

		if(!$object) {
			$byName = $api->getItem($data['name']);
			if($byName) {
				$mismatch = $api->getMismatch($byName, $data);
				$byNameUid = $api->uid($byName);
				if($mismatch === '' && ($uid === '' || $byNameUid === '')) {
					$object = $byName;
					$adopt = $uid !== '';
				} else {
					$item['status'] = self::statusBlocked;
					$item['note'] = $mismatch === '' ? "another $kind named \"$data[name]\" has uid $byNameUid" : $mismatch;
					return $item;
				}
			}
		}

		if(!$object) {
			$item['status'] = self::statusNew;
			return $item;
		}

		$item['item'] = $object;
		$reason = $api->isListed($object) ? $api->getUnsupportedReason($object) : 'it belongs to the schema file of the field that generated it';
		if($reason !== '') {
			$item['status'] = self::statusBlocked;
			$item['note'] = $reason;
			return $item;
		}

		$dbData = $api->export($object);
		$baseData = $this->state()->get($kind, $uid !== '' ? $uid : $dbData['uid']);
		$item['dbData'] = $dbData;
		$item['baseData'] = $baseData;
		if($object->name !== $data['name']) $item['note'] = "named \"$object->name\" in the database";

		if($this->same($data, $dbData, $kind)) {
			$item['status'] = $adopt ? self::statusAdopt : self::statusSynced;
		} else if($baseData === null) {
			$item['status'] = self::statusPending;
		} else {
			$fileChanged = !$this->same($data, $baseData, $kind);
			$dbChanged = !$this->same($dbData, $baseData, $kind);
			if($fileChanged && $dbChanged) {
				$item['status'] = self::statusConflict;
			} else {
				$item['status'] = $dbChanged ? self::statusDrift : self::statusPending;
			}
		}

		if($adopt) $item['note'] = trim("$item[note], matched by name", ', ');

		return $item;
	}

	/**
	 * Get every item with where it stands: each schema file, and each field and template with no file
	 *
	 * @param string $kind Optionally only 'field' or 'template'
	 * @return array Items, see getFileItem() for the keys
	 *
	 */
	public function getItems($kind = '') {
		$items = [];
		foreach($this->kinds() as $k => $api) {
			if($kind !== '' && $kind !== $k) continue;
			$api->reset();
			$seen = [];
			foreach($this->readFiles($k) as $file => $info) {
				$item = $this->getFileItem($file, $info);
				if($item['item']) $seen[$item['item']->id] = true;
				$items[] = $item;
			}
			$tracked = $this->state()->getNames($k);
			$invalid = false;
			foreach($items as $item) {
				if($item['kind'] === $k && $item['status'] === self::statusInvalid) $invalid = true;
			}
			foreach($api->getAll() as $object) {
				if(isset($seen[$object->id]) || !$api->isListed($object)) continue;
				$reason = $api->getUnsupportedReason($object);
				$uid = $api->uid($object);
				if($reason !== '') {
					$status = self::statusUnmanaged;
				} else {
					$status = $uid !== '' && isset($tracked[$uid]) ? self::statusMissing : self::statusUntracked;
					if($status === self::statusMissing && $invalid) $reason = 'or its file is one that cannot be read';
				}
				$items[] = [
					'kind' => $k, 'name' => $object->name, 'uid' => $uid, 'status' => $status, 'note' => $reason,
					'file' => '', 'fileData' => null, 'dbData' => null, 'baseData' => null, 'item' => $object,
				];
			}
		}
		return $items;
	}

	/**
	 * Get the differences between an item's file and the database
	 *
	 * @param array $item
	 * @return array Each `[ 'key' => string, 'db' => mixed, 'file' => mixed ]`, where a missing value is null
	 *
	 */
	public function getDiff(array $item) {
		$kind = isset($item['kind']) ? $item['kind'] : 'field';
		$fileData = $this->comparable(is_array($item['fileData']) ? $item['fileData'] : [], $kind);
		$dbData = $this->comparable(is_array($item['dbData']) ? $item['dbData'] : [], $kind);
		return $this->getDiffValues($dbData, $fileData);
	}

	/**
	 * Is the given array a list (keys 0 to n-1)?
	 *
	 * @param array $a
	 * @return bool
	 *
	 */
	protected function isList(array $a) {
		return !count($a) || array_keys($a) === range(0, count($a) - 1);
	}

	/**
	 * Get the keys whose values differ between two arrays
	 *
	 * @param array $dbData
	 * @param array $fileData
	 * @param string $prefix Prefix for the reported keys, when comparing arrays within a setting
	 * @return array See getDiff()
	 *
	 */
	protected function getDiffValues(array $dbData, array $fileData, $prefix = '') {
		$diff = [];
		foreach(array_unique(array_merge(array_keys($dbData), array_keys($fileData))) as $key) {
			$a = array_key_exists($key, $dbData) ? $dbData[$key] : null;
			$b = array_key_exists($key, $fileData) ? $fileData[$key] : null;
			if($a === $b) continue;
			if(is_array($a) && is_array($b) && $prefix === '' && (!$this->isList($a) || !$this->isList($b))) {
				// one level into keyed arrays, so that one changed option is not shown as the whole list
				foreach($this->getDiffValues($a, $b, "$key.") as $d) $diff[] = $d;
				if(array_keys($a) !== array_keys($b) && array_values(array_intersect(array_keys($a), array_keys($b))) !== array_values(array_intersect(array_keys($b), array_keys($a)))) {
					$diff[] = [ 'key' => "$key (order)", 'db' => array_keys($a), 'file' => array_keys($b) ];
				}
				continue;
			}
			$diff[] = [ 'key' => $prefix . $key, 'db' => $a, 'file' => $b ];
		}
		return $diff;
	}

	/**
	 * Write fields and templates from the database to their schema files
	 *
	 * Assigns a uid to each exported item that has none.
	 *
	 * @param array $names Names of the fields and templates to export, or empty for all that can be managed.
	 *   A name can be given as "field:name" or "template:name" where both kinds have one, and
	 *   "fields" or "templates" is all of that kind.
	 * @return array Results, each `[ 'kind' => string, 'name' => string, 'action' => string, 'note' => string ]`
	 *
	 */
	public function export(array $names = []) {
		$results = [];
		$found = [];
		self::$suspended++;
		try {
			foreach($this->kinds() as $kind => $api) {
				$api->reset();
				foreach($api->getAll() as $object) {
					if(!$this->named($names, $kind, $object->name)) continue;
					$found[] = [ 'kind' => $kind, 'name' => $object->name ];
					$reason = $api->isListed($object) ? $api->getUnsupportedReason($object) : 'it belongs to the schema file of the field that generated it';
					if($reason !== '') {
						if($this->namedItem($names, $kind, $object->name)) $results[] = [ 'kind' => $kind, 'name' => $object->name, 'action' => 'skipped', 'note' => $reason ];
						continue;
					}
					$api->assignUid($object);
					$note = '';
					$written = $this->writeFile($object, $note);
					$results[] = [ 'kind' => $kind, 'name' => $object->name, 'action' => $written ? 'written' : 'unchanged', 'note' => $note ];
				}
			}
		} finally {
			self::$suspended--;
		}
		foreach($this->unknownNames($names, $found) as $result) $results[] = $result;
		return $results;
	}

	/**
	 * Make the database match the schema files
	 *
	 * Creates the fields and templates that have a file and no database item, changes settings,
	 * renames, and makes each template have the fields its file lists. Never changes a field's
	 * type. Items where the database changed since the last sync (drift, conflict) are left
	 * alone unless the `force` option is used. An item whose file was removed since the last
	 * sync is reported, and deleted only with the `allowDelete` option.
	 *
	 * Only one apply runs at a time in an installation. When another is running, nothing is done
	 * and the one result has the action "locked", unless the `wait` option gives it time to finish.
	 * A dry run changes nothing, so it does not take the lock.
	 *
	 * @param array $options
	 *  - `names` (array): Only apply the files for these field and template names (default=[] for all).
	 *     A name can be given as "field:name" or "template:name", and "fields" or "templates" is all of that kind.
	 *  - `dryRun` (bool): Report what would be done without doing it (default=false)
	 *  - `force` (bool): Also apply files where the database has changed since the last sync (default=false)
	 *  - `allowDestructive` (bool): Allow changes that remove page data, such as deleting an option
	 *     or removing a field from a template (default=false)
	 *  - `allowDelete` (bool): Delete the fields (with their values) and templates whose file was
	 *     removed since the last sync (default=false)
	 *  - `wait` (int): Seconds to wait for another apply to finish before giving up (default=0)
	 * @return array Results, each `[ 'kind' => string, 'name' => string, 'action' => string, 'note' => string ]`
	 *
	 */
	public function apply(array $options = []) {

		$options = array_merge([
			'names' => [], 'dryRun' => false, 'force' => false, 'allowDestructive' => false, 'allowDelete' => false, 'wait' => 0,
		], $options);

		if($options['dryRun']) return array_merge($this->applyLocked($options), $this->unknownNames($options['names']));

		if(!$this->lock((int) $options['wait'])) {
			$time = (int) @filemtime($this->lockFile());
			$seconds = $time ? max(0, time() - $time) : 0;
			$note = 'another apply is running' . ($time ? ", started $seconds " . ($seconds === 1 ? 'second' : 'seconds') . ' ago' : '');
			return [ [ 'kind' => 'schema', 'name' => 'apply', 'action' => 'locked', 'note' => "$note: nothing was done" ] ];
		}

		try {
			return array_merge($this->applyLocked($options), $this->unknownNames($options['names']));
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Get the name of the file that is locked while an apply runs
	 *
	 * It is in the cache directory of the installation and not with the schema files, because
	 * it is about this installation's database and has no place in version control.
	 *
	 * #pw-internal
	 *
	 * @return string
	 *
	 */
	public function lockFile() {
		return $this->wire()->config->paths->cache . 'SchemaFilesApply.lock';
	}

	/**
	 * Take the apply lock
	 *
	 * The lock is one the operating system keeps on an open file, so it goes away with the
	 * process that holds it and a failed apply cannot leave it behind. The file itself stays.
	 * It is empty, and its modification time is when the apply that last held it started.
	 *
	 * @param int $wait Seconds to wait for it
	 * @return bool False when another process has it, or the lock file cannot be opened
	 *
	 */
	protected function lock($wait = 0) {
		if(self::$lock !== null) {
			// an apply started from within an apply of this process
			self::$lockDepth++;
			return true;
		}
		$file = $this->lockFile();
		$fp = @fopen($file, 'c');
		if($fp === false) {
			$this->error("Unable to open apply lock file: $file", Notice::log);
			return false;
		}
		$until = microtime(true) + max(0, $wait);
		while(!flock($fp, LOCK_EX | LOCK_NB)) {
			if(microtime(true) >= $until) {
				fclose($fp);
				return false;
			}
			usleep(250000);
			clearstatcache(true, $file);
		}
		touch($file);
		clearstatcache(true, $file);
		$this->wire()->files->chmod($file);
		self::$lock = $fp;
		self::$lockDepth = 1;
		return true;
	}

	/**
	 * Release the apply lock
	 *
	 */
	protected function unlock() {
		if(self::$lock === null) return;
		if(--self::$lockDepth > 0) return;
		flock(self::$lock, LOCK_UN);
		fclose(self::$lock);
		self::$lock = null;
		self::$lockDepth = 0;
	}

	/**
	 * Implementation for apply(), called with the apply lock held unless it is a dry run
	 *
	 * @param array $options As given to apply(), with defaults filled in
	 * @return array
	 *
	 */
	protected function applyLocked(array $options) {

		$results = [];
		$files = [];
		$applyOptions = [
			'allowDestructive' => $options['allowDestructive'],
			'pendingFields' => [], 'pendingTemplates' => [], 'pendingFieldgroups' => [],
		];

		self::$suspended++;

		try {
			foreach(array_keys($this->kinds()) as $kind) {
				foreach($this->readFiles($kind) as $file => $info) {
					$files[$file] = $info;
					$applyOptions[$kind === 'field' ? 'pendingFields' : 'pendingTemplates'][] = $info['sort'];
					if($kind !== 'template' || !isset($info['data']['fields'])) continue;
					$applyOptions['pendingFieldgroups'][] = empty($info['data']['fieldgroup']) ? $info['sort'] : (string) $info['data']['fieldgroup'];
				}
			}

			// where each file stands before anything is applied: what apply changes in the database
			// along the way, such as the name of a field in the templates that list it, is not drift
			$options['before'] = [];
			foreach($files as $file => $info) $options['before'][$file] = $this->getFileItem($file, $info)['status'];

			// likewise for the items whose file was removed: were they as last synced before this run?
			$options['unchanged'] = [];
			foreach($this->getItems() as $item) {
				if($item['status'] !== self::statusMissing) continue;
				$base = (array) $this->state()->get($item['kind'], $item['uid']);
				$options['unchanged']["$item[kind]:$item[uid]"] = $this->same($this->api($item['kind'])->export($item['item']), $base, $item['kind']);
			}

			// a file can refer to an item by the name another file renames it to
			$aliases = [];
			foreach($files as $info) {
				$uid = isset($info['data']['uid']) ? (string) $info['data']['uid'] : '';
				$object = $uid === '' ? null : $this->api($info['kind'])->getByUid($uid);
				if($object && $object->name !== $info['sort']) $aliases[$info['kind']][$info['sort']] = (int) $object->id;
			}
			$this->references()->setAliases($aliases);

			$created = [];
			$blocked = $this->applyFiles($files, $options, $applyOptions, $results, $created);

			if(count($blocked) && !$options['dryRun']) {
				// what is left may be waiting on each other, as when a new template lists a new Page
				// field that selects pages using that template: the new templates are created with
				// nothing but their name, so that everything has something to refer to
				foreach($blocked as $file => $info) {
					if($info['kind'] !== 'template' || !$this->named($options['names'], 'template', $info['sort'])) continue;
					$this->templates()->reset();
					$item = $this->getFileItem($file, $info);
					if($item['status'] !== self::statusNew) continue;
					try {
						$this->templates()->createShell($item['fileData']);
						$created[$file] = true;
					} catch(\Exception $e) {
						// reported as blocked by the pass that follows
					}
				}
				if(count($created)) $this->applyFiles($blocked, $options, $applyOptions, $results, $created);
			}

			if(!$options['dryRun']) {
				// bring the record of the last sync up to date for what this run changed without
				// applying the item's own file, so that it is not taken for drift by the next run
				foreach($files as $file => $info) {
					if(isset($info['error'])) continue;
					$kind = $info['kind'];
					$this->api($kind)->reset();
					$item = $this->getFileItem($file, $info);
					if($item['dbData'] === null) continue;
					$before = $options['before'][$file];
					if($item['status'] === self::statusSynced && $item['item'] && isset(self::$unsaved["$kind:{$item['item']->id}"])) {
						// the same as its file in memory only, since its save failed
						continue;
					}
					if($item['status'] === self::statusSynced) {
						// applied early, and the same as its file only now that what it refers to was renamed
						if($item['baseData'] === null || !$this->same($item['baseData'], $item['fileData'], $kind)) {
							$this->state()->set($kind, array_merge($item['fileData'], [ 'uid' => $item['dbData']['uid'] ]));
						}
						if(isset($results[$file]) && strpos($results[$file]['note'], 'read back differently') !== false) $results[$file]['note'] = '';
					} else if($before === self::statusPending || $before === self::statusSynced) {
						// not applied, or not in full: the database had no changes of its own before this
						// run, so what differs from the record now is the doing of this run
						if($item['baseData'] !== null && !$this->same($item['baseData'], $item['dbData'], $kind)) {
							$this->state()->set($kind, $item['dbData']);
						}
					}
				}
			}

			$results = array_values($results);
			foreach($this->applyDeletes($options) as $result) $results[] = $result;

		} finally {
			$this->references()->setAliases([]);
			self::$suspended--;
		}

		return $results;
	}

	/**
	 * Apply the given schema files, trying those that could not be applied again while that gets anywhere
	 *
	 * A file that cannot be applied is tried again after the others, since it may refer to an
	 * item that one of them creates or renames.
	 *
	 * @param array $files Entries from readFiles() indexed by filename, fields before templates
	 * @param array $options As given to apply()
	 * @param array $applyOptions Options for the check() and apply() of each kind
	 * @param array $results Results indexed by filename, added to and updated
	 * @param array $created Filenames of the templates that were created with only their name
	 * @return array The files that could not be applied
	 *
	 */
	protected function applyFiles(array $files, array $options, array $applyOptions, array &$results, array $created = []) {

		do {
			$retry = [];
			$numBlocked = count($files);

			foreach($files as $file => $info) {

				$kind = $info['kind'];
				if(!$this->named($options['names'], $kind, $info['sort'])) continue;

				// resolved one at a time, since applying one file can create the item another file refers to
				$api = $this->api($kind);
				$api->reset();
				$item = $this->getFileItem($file, $info);
				$status = $item['status'];
				$result = [ 'kind' => $kind, 'name' => $item['name'], 'action' => $status, 'note' => $item['note'] ];
				$data = $item['fileData'];
				$object = $item['item'];

				if($status === self::statusSynced && !$options['dryRun'] && $object && isset(self::$unsaved["$kind:$object->id"])) {
					// the same as its file only in memory: an earlier apply of it failed after it had
					// changed the object, so the database is not known to match until it is saved
					$status = self::statusPending;
				}

				if($status === self::statusSynced) {
					// tried again and now the same, because another file's rename was all it waited for
					unset($results[$file]);
					if(!$options['dryRun'] && ($item['baseData'] === null || !$this->same($item['baseData'], $data, $kind))) {
						$this->state()->set($kind, array_merge($data, [ 'uid' => $item['dbData']['uid'] ]));
					}
					continue;
				}

				if($status === self::statusInvalid || $status === self::statusBlocked) {
					if($status === self::statusBlocked) $retry[$file] = $info;
					$results[$file] = $result;
					continue;
				}

				$before = isset($options['before'][$file]) ? $options['before'][$file] : $status;
				$drifted = $status === self::statusDrift || $status === self::statusConflict;
				if($drifted && $before !== self::statusDrift && $before !== self::statusConflict && $before !== self::statusBlocked) $drifted = false;

				if($drifted && !$options['force']) {
					$result['note'] = trim("$result[note], skipped because the database changed (export to keep it, or apply with force)", ', ');
					$results[$file] = $result;
					continue;
				}

				try {
					if($options['dryRun']) {
						$api->check($data, $object, $applyOptions);
						$result['action'] = "would " . $this->applyVerb($status, $item);
					} else {
						$verb = isset($created[$file]) ? 'created' : $this->applyVerb($status, $item, true);
						$object = $api->apply($data, $object, $applyOptions);
						unset(self::$unsaved["$kind:$object->id"]);
						$dbData = $api->export($object);
						$this->state()->set($kind, $dbData);
						$result['action'] = $verb;
						if(empty($data['uid'])) {
							$this->file()->write($file, array_merge($data, [ 'uid' => $dbData['uid'] ]), "Schema file for $kind \"$object->name\"");
						}
						if(!$this->same($data, $dbData, $kind)) {
							$keys = [];
							foreach($this->getDiff([ 'kind' => $kind, 'fileData' => $data, 'dbData' => $dbData ]) as $d) $keys[] = $d['key'];
							$result['note'] = 'saved, but these settings read back differently: ' . implode(', ', $keys);
						}
					}
				} catch(\Exception $e) {
					$result['action'] = self::statusBlocked;
					$result['note'] = $e->getMessage();
					$retry[$file] = $info;
					if(!$options['dryRun'] && $object && $object->id) self::$unsaved["$kind:$object->id"] = true;
				}

				$results[$file] = $result;
			}

			$files = $options['dryRun'] ? [] : $retry;

		} while(count($files) && count($files) < $numBlocked);

		return $retry;
	}

	/**
	 * Get the schema files that cannot be read, of all kinds
	 *
	 * @return array Each as "directory/file.php"
	 *
	 */
	protected function getInvalidFiles() {
		$invalid = [];
		foreach($this->kinds() as $kind => $api) {
			foreach($this->readFiles($kind) as $file => $info) {
				if(isset($info['error'])) $invalid[] = $api->dir() . '/' . basename($file);
			}
		}
		return $invalid;
	}

	/**
	 * Delete the templates and fields whose schema file was removed since the last sync
	 *
	 * Only an item that had a file when it was last synced on this installation is deleted, and
	 * only with the `allowDelete` option. Without it they are reported and left alone.
	 *
	 * A template is deleted only when no pages use it. A field is removed first from the
	 * templates that have no schema file, and its values are deleted with it. A field that the
	 * schema file of a template, a Repeater or a File field still lists is not deleted.
	 * Nothing is deleted while any schema file cannot be read, since that file may be the
	 * one of an item that then only looks as if its file was removed.
	 *
	 * @param array $options As given to apply()
	 * @return array Results
	 *
	 */
	protected function applyDeletes(array $options) {

		$results = [];
		$groups = [ [], [], [] ];

		foreach($this->getItems() as $item) {
			if($item['status'] !== self::statusMissing) continue;
			if(!$this->named($options['names'], $item['kind'], $item['name'])) continue;
			// templates first and then the fields that have fields of their own, since each can contain the fields that follow
			if($item['kind'] === 'template') {
				$groups[0][] = $item;
			} else {
				$contains = wireInstanceOf($item['item']->type, [ 'FieldtypeRepeater', 'FieldtypeFile' ]);
				$groups[$contains ? 1 : 2][] = $item;
			}
		}

		$missing = array_merge($groups[0], $groups[1], $groups[2]);

		// a file that cannot be read may be the file of any of them, or the file that lists one of
		// them, so nothing counts as removed and nothing is deleted while there is one
		$invalid = count($missing) ? $this->getInvalidFiles() : [];
		if(count($invalid)) {
			$note = 'not deleted while a schema file cannot be read: ' . implode(', ', $invalid);
			foreach($missing as $item) {
				$results[] = [ 'kind' => $item['kind'], 'name' => $item['name'], 'action' => self::statusBlocked, 'note' => $note ];
			}
			return $results;
		}

		foreach($missing as $item) {

			$kind = $item['kind'];
			$api = $this->api($kind);
			$object = $item['item'];
			$result = [ 'kind' => $kind, 'name' => $item['name'], 'action' => self::statusMissing, 'note' => '' ];
			$note = '';
			$blocked = '';
			$key = "$kind:$item[uid]";
			$unchanged = isset($options['unchanged'][$key])
				? $options['unchanged'][$key]
				: $this->same($api->export($object), (array) $this->state()->get($kind, $item['uid']), $kind);

			if($kind === 'template') {
				/** @var Template $object */
				$numPages = $this->wire()->templates->getNumPages($object);
				if($numPages) $blocked = "not deleted because $numPages " . ($numPages === 1 ? 'page uses it' : 'pages use it');
			} else {
				/** @var Field $object */
				list($removeFrom, $listedBy) = $this->getFieldUses($object, $options['dryRun']);
				if($listedBy !== '') $blocked = "not deleted because $listedBy still contains it";
				if(count($removeFrom)) $note = 'removed from ' . implode(', ', $removeFrom);
			}

			if(!$options['allowDelete']) {
				$result['note'] = $kind === 'template'
					? 'its schema file was removed, apply with allow-delete to delete the template'
					: 'its schema file was removed, apply with allow-delete to delete the field and its values';
			} else if($api->isSystem($object)) {
				$result['action'] = self::statusBlocked;
				$result['note'] = "a system $kind is not deleted";
			} else if($blocked !== '') {
				$result['action'] = self::statusBlocked;
				$result['note'] = $blocked;
			} else if(!$options['force'] && !$unchanged) {
				$result['note'] = 'not deleted because the database changed since the last sync (apply with force)';
			} else if($options['dryRun']) {
				$result['action'] = 'would delete';
				$result['note'] = $note === '' ? '' : "and be $note";
			} else {
				try {
					if($kind === 'template') {
						$this->wire()->templates->delete($object);
					} else {
						foreach($object->getFieldgroups() as $fieldgroup) {
							$fieldgroup->remove($object);
							$fieldgroup->save();
						}
						$this->wire()->fields->delete($object);
					}
					$this->state()->remove($kind, $item['uid']);
					$api->reset();
					$result['action'] = 'deleted';
					$result['note'] = $note;
				} catch(\Exception $e) {
					$result['action'] = self::statusBlocked;
					$result['note'] = $e->getMessage();
				}
			}

			if($result['action'] !== 'deleted' && $unchanged && !$options['dryRun']) {
				// kept: what this run changed in it, such as the name of an item it refers to, is not drift
				$this->state()->set($kind, $api->export($object));
			}

			$results[] = $result;
		}

		return $results;
	}

	/**
	 * Find what uses a field that is about to be deleted
	 *
	 * @param Field $field
	 * @param bool $dryRun In a dry run, a file that already leaves the field out counts as not
	 *   containing it, since apply would act on that file first
	 * @return array `[ names of the templates with no schema file that use it, description of one
	 *   template or field whose schema file contains it or blank if none ]`
	 *
	 */
	protected function getFieldUses(Field $field, $dryRun) {
		$removeFrom = [];
		$listedBy = '';
		foreach($field->getFieldgroups() as $fieldgroup) {
			$repeater = $this->getFieldgroupOwner($fieldgroup);
			if($repeater && $repeater->id === $field->id) continue;
			$owners = [];
			if($repeater) {
				$owners[] = [ 'field', $repeater, wireInstanceOf($repeater->type, 'FieldtypeRepeater') ? 'repeaterFields' : 'customFields' ];
			} else {
				foreach($fieldgroup->getTemplates() as $template) {
					if($this->templates()->ownsFieldgroup($template)) $owners[] = [ 'template', $template, 'fields' ];
				}
			}
			$tracked = false;
			foreach($owners as $owner) {
				list($kind, $object, $key) = $owner;
				$files = $this->getFilesByUid($kind, $this->api($kind)->uid($object));
				// a repeater or file field with no file still contains the field, where a template with no file gives it up
				$listed = $kind === 'field' || count($files) > 0;
				if(count($files)) $tracked = true;
				foreach($dryRun ? $files : [] as $file) {
					$fileData = $this->file()->read($file);
					$listed = $kind === 'field'
						? $this->listsField($fileData, $field->name)
						: isset($fileData[$key]) && in_array($field->name, (array) $fileData[$key], true);
				}
				if($listed) $listedBy = "$kind \"$object->name\"";
			}
			// the template that belongs to a field is not one to name
			if($repeater || $tracked) continue;
			foreach($fieldgroup->getTemplates() as $template) $removeFrom[] = $template->name;
		}
		return [ $removeFrom, $listedBy ];
	}

	/**
	 * Does the schema data of a field list the named field among fields of its own?
	 *
	 * Those are in a list under a key named "fields" or ending in "Fields", at any depth: the
	 * `repeaterFields` of a Repeater, the `customFields` of a File field, or the `fields` of
	 * each type of a field that has types.
	 *
	 * @param array $data
	 * @param string $name
	 * @return bool
	 *
	 */
	protected function listsField(array $data, $name) {
		foreach($data as $key => $value) {
			if(!is_array($value)) continue;
			$isList = is_string($key) && ($key === 'fields' || substr($key, -6) === 'Fields');
			if($isList && in_array($name, $value, true)) return true;
			if(!$isList && $this->listsField($value, $name)) return true;
		}
		return false;
	}

	/**
	 * Get the field whose schema file holds the fields of the given fieldgroup
	 *
	 * That is the Repeater or FieldsetPage field that generated it, or the File or Image field
	 * that it holds the custom fields of.
	 *
	 * @param Fieldgroup $fieldgroup
	 * @return Field|null
	 *
	 */
	public function getFieldgroupOwner(Fieldgroup $fieldgroup) {
		foreach($fieldgroup->getTemplates() as $template) {
			$field = $this->getCustomFieldsOwner($template);
			if($field) return $field;
		}
		foreach($this->wire()->fields->getAll() as $field) {
			if(!wireInstanceOf($field->type, 'FieldtypeRepeater')) continue;
			$template = $this->wire()->templates->get((int) $field->get('template_id'));
			if($template && (int) $template->fieldgroup->id === (int) $fieldgroup->id) return $field;
		}
		return null;
	}

	/**
	 * Get the File or Image field that the given template holds the custom fields of
	 *
	 * Such a template is named "field-{name}", or "field-x-{name}" while custom fields are disabled.
	 *
	 * @param Template $template
	 * @return Field|null
	 *
	 */
	public function getCustomFieldsOwner(Template $template) {
		$name = (string) $template->name;
		if(strpos($name, 'field-') !== 0) return null;
		$field = $this->wire()->fields->get(substr($name, strpos($name, 'field-x-') === 0 ? 8 : 6));
		if(!$field || !$field->type) return null;
		return in_array($field->type->className(), [ 'FieldtypeFile', 'FieldtypeImage' ], true) ? $field : null;
	}

	/**
	 * Get the field whose schema file the given template belongs to, if it is not one with a file of its own
	 *
	 * @param Template $template
	 * @return Field|null
	 *
	 */
	public function getTemplateOwner(Template $template) {
		$field = $this->getCustomFieldsOwner($template);
		if($field) return $field;
		return $template->fieldgroup && $template->fieldgroup->id ? $this->getFieldgroupOwner($template->fieldgroup) : null;
	}

	/**
	 * Get the verb for what apply does to an item of the given status
	 *
	 * @param string $status
	 * @param array $item
	 * @param bool $past Past tense?
	 * @return string
	 *
	 */
	protected function applyVerb($status, array $item, $past = false) {
		if($status === self::statusNew) return $past ? 'created' : 'create';
		if($status === self::statusAdopt) return $past ? 'adopted' : 'adopt';
		if($item['item'] && $item['item']->name !== $item['fileData']['name']) return $past ? 'renamed' : 'rename';
		return $past ? 'updated' : 'update';
	}

	/**
	 * Write the schema file of one field or template from the database and record it as synced
	 *
	 * Removes a file the same item has under another name, which is what a rename leaves.
	 *
	 * @param Field|Template $object Item that has a uid
	 * @param string $note Populated with a note about what else was done
	 * @return bool True if the file was written, false if it already had these contents
	 * @throws WireException if the file cannot be written
	 *
	 */
	protected function writeFile($object, &$note = '') {
		$api = $this->api($object);
		$kind = $api->kind();
		$data = $api->export($object);
		$file = $this->path($api->dir()) . $object->name . '.php';
		$written = $this->file()->write($file, $data, "Schema file for $kind \"$object->name\"");
		foreach($this->getFilesByUid($kind, $data['uid']) as $oldFile) {
			if($oldFile === $file) continue;
			$this->wire()->files->unlink($oldFile);
			$note = 'removed ' . basename($oldFile);
		}
		$this->state()->set($kind, $data);
		return $written;
	}

	/**
	 * Get the files of one kind that have the given uid
	 *
	 * @param string $kind
	 * @param string $uid
	 * @return array Filenames
	 *
	 */
	protected function getFilesByUid($kind, $uid) {
		$files = [];
		if($uid === '') return $files;
		foreach($this->readFiles($kind) as $file => $info) {
			if(isset($info['data']['uid']) && $info['data']['uid'] === $uid) $files[] = $file;
		}
		return $files;
	}

	/**
	 * Add the hooks that keep schema files current as fields and templates are saved, renamed and deleted
	 *
	 * Does nothing unless the `writeBack` setting is true.
	 *
	 */
	public function addHooks() {
		if(!$this->getSetting('writeBack') || count($this->hookIds)) return;
		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$fieldgroups = $this->wire()->fieldgroups;
		foreach([ $fields, $templates ] as $items) {
			$this->hookIds[] = [ $items, $items->addHookBefore('saveReady', $this, 'hookSaveReady') ];
			$this->hookIds[] = [ $items, $items->addHookAfter('saved', $this, 'hookSaved') ];
			$this->hookIds[] = [ $items, $items->addHookAfter('deleted', $this, 'hookDeleted') ];
			$this->hookIds[] = [ $items, $items->addHookAfter('renamed', $this, 'hookRenamed') ];
		}
		$this->hookIds[] = [ $fields, $fields->addHookAfter('saveFieldgroupContext', $this, 'hookFieldgroupSaved') ];
		$this->hookIds[] = [ $fieldgroups, $fieldgroups->addHookAfter('saved', $this, 'hookFieldgroupSaved') ];
	}

	/**
	 * Limit write-back to the hooks of the given instance, or lift that limit with null
	 *
	 * For the tests, which work in a schema directory of their own. Without this the hooks an
	 * installation added when it started would write to that directory as well.
	 *
	 * #pw-internal
	 *
	 * @param SchemaFiles|null $schemaFiles
	 *
	 */
	public static function hooksOnly($schemaFiles = null) {
		self::$hooksOnly = $schemaFiles instanceof SchemaFiles ? $schemaFiles : null;
	}

	/**
	 * Are the write-back hooks of this instance to do nothing at present?
	 *
	 * @return bool
	 *
	 */
	protected function hooksOff() {
		return self::$suspended > 0 || (self::$hooksOnly !== null && self::$hooksOnly !== $this);
	}

	/**
	 * Remove the hooks added by addHooks()
	 *
	 */
	public function removeHooks() {
		foreach($this->hookIds as $hook) $hook[0]->removeHook($hook[1]);
		$this->hookIds = [];
	}

	/**
	 * Can write-back keep a file for the given item?
	 *
	 * @param mixed $object
	 * @return bool
	 *
	 */
	protected function writesBack($object) {
		if($object instanceof Field) {
			if(!$object->type) return false;
		} else if(!$object instanceof Template) {
			return false;
		}
		$api = $this->api($object);
		return $api->isListed($object) && $api->getUnsupportedReason($object) === '';
	}

	/**
	 * Hook before Fields::saveReady and Templates::saveReady: give the item a uid if it needs one
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookSaveReady(HookEvent $event) {
		if($this->hooksOff()) return;
		$object = $event->arguments(0);
		if(!$this->writesBack($object)) return;
		$api = $this->api($object);
		$api->reset();
		if($api->needsUid($object)) $object->set('uid', $api->newUid());
	}

	/**
	 * Hook after Fields::saved and Templates::saved: write the item's file
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookSaved(HookEvent $event) {
		if($this->hooksOff()) return;
		$object = $event->arguments(0);
		if($object instanceof Template) {
			// the template a field generated, or the one for its custom fields, is in that field's file
			$owner = $this->getTemplateOwner($object);
			if($owner) $object = $owner;
		}
		if($object instanceof Field || $object instanceof Template) $this->writeBack($object);
	}

	/**
	 * Hook after Fields::deleted and Templates::deleted: remove the item's file
	 *
	 * Elsewhere the item then shows as missing, and apply deletes it when deletes are allowed.
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookDeleted(HookEvent $event) {
		if($this->hooksOff()) return;
		$object = $event->arguments(0);
		if(!$object instanceof Field && !$object instanceof Template) return;
		if($object instanceof Template) {
			// the template for the custom fields of a File field: that field's file no longer has them
			$owner = $this->getCustomFieldsOwner($object);
			if($owner) {
				$this->writeBack($owner);
				return;
			}
		}
		$api = $this->api($object);
		$uid = $api->uid($object);
		$api->reset();
		if($uid === '') return;
		foreach($this->getFilesByUid($api->kind(), $uid) as $file) {
			if(!$this->wire()->files->unlink($file)) $this->warning("Schema file " . basename($file) . " could not be removed");
		}
		$this->state()->remove($api->kind(), $uid);
	}

	/**
	 * Hook after Fields::renamed and Templates::renamed: rewrite the files that refer to the renamed item
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookRenamed(HookEvent $event) {
		if($this->hooksOff()) return;
		$this->writeBackDrift();
	}

	/**
	 * Write the files of the items that changed in the database since the last sync
	 *
	 * For after a rename, which changes the files of the items that refer to the renamed one.
	 *
	 */
	protected function writeBackDrift() {
		foreach($this->getItems() as $item) {
			if($item['status'] === self::statusDrift) $this->writeBack($item['item']);
		}
	}

	/**
	 * Hook after Fieldgroups::saved and Fields::saveFieldgroupContext: write the file that holds the fieldgroup's fields
	 *
	 * That is the file of the template the fieldgroup belongs to, or of the Repeater or
	 * FieldsetPage field that generated it, or of the File or Image field it holds the custom fields of.
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookFieldgroupSaved(HookEvent $event) {
		if($this->hooksOff()) return;
		$fieldgroup = $event->arguments(0);
		if(!$fieldgroup instanceof Fieldgroup) $fieldgroup = $event->arguments(1);
		if(!$fieldgroup instanceof Fieldgroup || !$fieldgroup->id) return;
		$field = $this->getFieldgroupOwner($fieldgroup);
		if($field) {
			$this->writeBack($field);
			return;
		}
		foreach($fieldgroup->getTemplates() as $template) {
			if($this->templates()->ownsFieldgroup($template)) $this->writeBack($template);
		}
	}

	/**
	 * Bring the schema file of a field or template up to date after it was saved
	 *
	 * The file is left alone when it has changes that were not applied yet, since writing it
	 * would discard them. If the file cannot be written a warning is shown, and status
	 * reports the item as drift until it is exported.
	 *
	 * @param Field|Template $object
	 * @return bool True if the file is current afterwards
	 *
	 */
	public function writeBack($object) {
		if(!$this->writesBack($object)) return false;
		$api = $this->api($object);
		$kind = $api->kind();
		$api->reset();
		$uid = $api->uid($object);
		if($uid === '') return false;
		$data = $api->export($object);
		$base = $this->state()->get($kind, $uid);
		$current = $base !== null && $this->same($base, $data, $kind) && $base['name'] === $data['name'];
		$files = $this->getFilesByUid($kind, $uid);
		foreach($files as $file) {
			try {
				$fileData = $this->file()->read($file);
			} catch(WireException $e) {
				continue;
			}
			if($this->same($fileData, $data, $kind)) continue;
			$current = false;
			if($base === null || !$this->same($fileData, $base, $kind)) {
				$this->warning(
					"Schema file " . basename($file) . " has changes that were not applied, so it was not updated. " .
					"Run 'schema diff $object->name' to compare."
				);
				return false;
			}
		}
		// nothing to do when the item was saved without a change to what its file holds
		if($current && count($files) === 1) return true;
		try {
			$this->writeFile($object);
		} catch(WireException $e) {
			$this->warning(ucfirst($kind) . " \"$object->name\" was saved, but its schema file was not: " . $e->getMessage());
			return false;
		}
		return true;
	}

	/**
	 * Check schema files for problems that status does not report
	 *
	 * @return array Messages
	 *
	 */
	public function lint() {
		$messages = [];
		foreach($this->kinds() as $kind => $api) {
			$uids = [];
			$names = [];
			foreach($this->readFiles($kind) as $file => $info) {
				$base = $api->dir() . '/' . basename($file);
				if(isset($info['error'])) {
					$messages[] = $api->dir() . '/' . $info['error'];
					continue;
				}
				$data = $info['data'];
				if("$data[name].php" !== basename($file)) $messages[] = "$base: file name does not match the name \"$data[name]\"";
				if(empty($data['uid'])) {
					$messages[] = "$base: no uid (apply will add one)";
				} else if(isset($uids[$data['uid']])) {
					$messages[] = "$base: same uid as " . $uids[$data['uid']];
				} else {
					$uids[$data['uid']] = $base;
				}
				if(isset($names[$data['name']])) $messages[] = "$base: same name as " . $names[$data['name']];
				$names[$data['name']] = $base;
			}
		}
		return $messages;
	}

	/**
	 * Execute a CLI command
	 *
	 * @param array $args
	 * @return int Exit status, see cliExit()
	 *
	 */
	public function executeCli(array $args) {

		if(!$this->enabled()) {
			echo "Schema files are not enabled: set 'enabled' to true in \$config->schemaFiles";
			return 1;
		}

		$command = (string) array_shift($args);
		$flags = [];
		$names = [];
		foreach($args as $arg) {
			if(strpos($arg, '--') !== 0) {
				$names[] = $arg;
			} else if(strpos($arg, '=')) {
				list($flag, $value) = explode('=', substr($arg, 2), 2);
				$flags[$flag] = $value;
			} else {
				$flags[substr($arg, 2)] = true;
			}
		}

		if($command === 'status') {
			$items = $this->getItems();
			$unknown = $this->unknownNames($names, $items);
			foreach($items as $key => $item) {
				if(!$this->named($names, $item['kind'], $item['name'])) unset($items[$key]);
			}
			if(isset($flags['json'])) {
				$out = [];
				foreach($items as $item) {
					$out[] = [ 'kind' => $item['kind'], 'name' => $item['name'], 'uid' => $item['uid'], 'status' => $item['status'], 'note' => $item['note'] ];
				}
				echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				return $this->cliExit(array_merge($items, $unknown));
			}
			$counts = [];
			foreach($items as $item) {
				$status = $item['status'];
				$counts[$status] = isset($counts[$status]) ? $counts[$status] + 1 : 1;
				// an item asked for by name is always shown
				$quiet = $status === self::statusSynced || $status === self::statusUnmanaged || $status === self::statusUntracked;
				if($quiet && !isset($flags['all']) && !$this->namedItem($names, $item['kind'], $item['name'])) continue;
				echo sprintf('%-10s', $status) . "$item[kind] $item[name]" . ($item['note'] !== '' ? " ($item[note])" : '') . "\n";
			}
			$summary = [];
			foreach($counts as $status => $count) $summary[] = "$count $status";
			foreach($unknown as $result) echo sprintf('%-10s', $result['action']) . "$result[kind] $result[name] ($result[note])\n";
			echo count($summary) ? implode(', ', $summary) : 'Nothing found';
			return $this->cliExit(array_merge($items, $unknown));

		} else if($command === 'diff') {
			$n = 0;
			$items = $this->getItems();
			foreach($this->unknownNames($names, $items) as $result) {
				echo "$result[action] $result[kind] $result[name] ($result[note])\n";
				$n++;
			}
			foreach($items as $item) {
				if(!$this->named($names, $item['kind'], $item['name'])) continue;
				$only = '';
				if($item['status'] === self::statusNew) {
					$only = 'file only: apply would create it';
				} else if($item['status'] === self::statusMissing) {
					$only = 'database only: its schema file was removed';
				} else if($item['status'] === self::statusInvalid) {
					$only = 'file cannot be read' . ($item['note'] !== '' ? ": $item[note]" : '');
				}
				if($only !== '') {
					echo "$item[kind] $item[name] [$item[status]]\n  $only\n";
					$n++;
					continue;
				}
				if($item['fileData'] === null || $item['dbData'] === null) continue;
				$diff = $this->getDiff($item);
				if(!count($diff)) continue;
				echo "$item[kind] $item[name] [$item[status]]\n";
				foreach($diff as $d) {
					echo "  $d[key]: database " . $this->cliValue($d['db']) . ', file ' . $this->cliValue($d['file']) . "\n";
				}
				$n++;
			}
			if(!$n) echo 'No differences';
			return $this->cliExit($this->unknownNames($names, $items));

		} else if($command === 'apply') {
			$results = $this->apply([
				'names' => $names, 'dryRun' => isset($flags['dry-run']), 'force' => isset($flags['force']),
				'allowDestructive' => isset($flags['allow-destructive']), 'allowDelete' => isset($flags['allow-delete']),
				'wait' => isset($flags['wait']) ? ($flags['wait'] === true ? 30 : (int) $flags['wait']) : 0,
			]);
			$this->cliResults($results, 'Nothing to apply');
			return $this->cliExit($results);

		} else if($command === 'export') {
			if(!count($names) && !isset($flags['all'])) {
				echo 'Specify the names of fields and templates to export, or --all';
				return 1;
			}
			$results = $this->export($names);
			$exit = $this->cliExit($results);
			foreach($results as $key => $result) {
				if($result['action'] === 'unchanged' && $result['note'] === '') unset($results[$key]);
			}
			$this->cliResults($results, 'Nothing changed');
			return $exit;

		} else if($command === 'lint') {
			$messages = $this->lint();
			echo count($messages) ? implode("\n", $messages) : 'No problems found';
			return count($messages) ? 1 : 0;

		} else {
			echo "Unknown command. Use: status, diff, apply, export or lint";
			return 1;
		}
	}

	/**
	 * Get the exit status for the given results or items
	 *
	 * - 0: Nothing needs attention.
	 * - 1: At least one item could not be handled: its file cannot be read, it is blocked, it is
	 *   in conflict, it was skipped because the database changed, or a name given matches nothing.
	 * - 2: Nothing was done because another apply is running. Trying again later may succeed.
	 *
	 * An item that is pending, new or missing is no problem by itself, as that is what apply is for.
	 *
	 * @param array $results Results of apply() or export(), or items of getItems()
	 * @return int
	 *
	 */
	protected function cliExit(array $results) {
		$problems = [ self::statusInvalid, self::statusBlocked, self::statusConflict, 'skipped' ];
		$exit = 0;
		foreach($results as $result) {
			$action = isset($result['action']) ? $result['action'] : $result['status'];
			if($action === 'locked') return 2;
			if(in_array($action, $problems, true)) $exit = 1;
			// in the results of apply, an item with its status for an action is one that was not applied
			if(isset($result['action']) && $action === self::statusDrift) $exit = 1;
		}
		return $exit;
	}

	/**
	 * Output results from apply() or export()
	 *
	 * @param array $results
	 * @param string $none What to output when there are no results
	 *
	 */
	protected function cliResults(array $results, $none) {
		$lines = [];
		foreach($results as $result) {
			$lines[] = sprintf('%-14s', $result['action']) . "$result[kind] $result[name]" . ($result['note'] !== '' ? " ($result[note])" : '');
		}
		echo count($lines) ? implode("\n", $lines) : $none;
	}

	/**
	 * Get a value as a short string for CLI output
	 *
	 * @param mixed $value
	 * @return string
	 *
	 */
	protected function cliValue($value) {
		if($value === null) return '(none)';
		$str = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		return strlen($str) > 80 ? substr($str, 0, 80) . '…' : $str;
	}

	/**
	 * Get CLI commands
	 *
	 * @return array
	 *
	 */
	public function getCliCommands() {
		return [
			'status [--all] [--json] [name…]' => 'Show where each schema file stands against the database',
			'diff [name…]' => 'Show the settings that differ between files and database',
			'apply [options] [name…]' => 'Make the database match the files',
			'export --all | name…' => 'Write fields and templates from the database to files',
			'lint' => 'Check the files for problems',
			':note' => [
				'Names: without any, a command is for all fields and templates',
				'       NAME is the field and the template of that name',
				'       field:NAME or template:NAME is only that one',
				'       fields or templates is all of that kind',
				'',
				'Apply options: --dry-run, --force, --allow-destructive, --allow-delete, --wait[=SECONDS]',
				'               --dry-run reports what would be done without doing it',
				'               --force also applies files where the database changed since the last sync',
				'               --allow-destructive allows changes that remove page data',
				'               --allow-delete deletes the fields and templates whose file was removed',
				'               --wait waits for another apply to finish, 30 seconds unless given',
				'',
				'Exit status: 0 when nothing needs attention',
				'             1 when an item is blocked, in conflict, was skipped or its file cannot be read',
				'             2 when another apply is running and nothing was done',
			],
		];
	}
}
