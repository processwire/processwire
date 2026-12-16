<?php namespace ProcessWire;

/**
 * Schema files: fields kept as versioned files
 *
 * #pw-summary Keeps the definition of each field in a file under /site/schema/, so that schema can be versioned and deployed.
 *
 * #pw-body =
 * WORK IN PROGRESS: this feature is not yet ready for use. The file format, the uid scheme
 * and the commands may all change without a migration path. Only fields are handled so far,
 * and only Fieldtypes whose configuration is fully in the field's own row.
 *
 * The database remains what ProcessWire reads at runtime. Files are written from the
 * database with `export` and written to the database with `apply`. Nothing happens
 * unless `$config->schemaFiles` is enabled.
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
	 * The write-back hooks added by this instance, each `[ object hooked, hook ID ]`
	 *
	 * @var array
	 *
	 */
	protected $hookIds = [];

	/**
	 * Is the feature enabled?
	 *
	 * @return bool
	 *
	 */
	public function enabled() {
		return !empty($this->wire()->config->schemaFiles);
	}

	/**
	 * Get a value from the $config->schemaFiles array
	 *
	 * @param string $key
	 * @return mixed|null
	 *
	 */
	public function getSetting($key) {
		$settings = $this->wire()->config->schemaFiles;
		return is_array($settings) && isset($settings[$key]) ? $settings[$key] : null;
	}

	/**
	 * Get the path where schema files are kept
	 *
	 * @param string $kind Optionally 'fields' for that directory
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
	 * @return bool
	 *
	 */
	protected function same(array $a, array $b) {
		return $this->file()->hash($this->comparable($a)) === $this->file()->hash($this->comparable($b));
	}

	/**
	 * Get schema data in the form used for comparison: no uid, and with the settings every item has
	 *
	 * A hand-written file may leave out "label" and "flags", which is the same as blank and 0,
	 * may have a "collapsed" of 0 or a "columnWidth" of 100, which is the same as neither,
	 * and may have settings that are indexed by name in any order.
	 *
	 * @param array $data
	 * @return array
	 *
	 */
	protected function comparable(array $data) {
		unset($data['uid']);
		if(!isset($data['label'])) $data['label'] = '';
		if(!isset($data['flags'])) $data['flags'] = 0;
		$data = $this->fields()->withoutDefaults($data);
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
	 * Read all field files
	 *
	 * @return array Indexed by filename, each `[ 'data' => array ]` or `[ 'error' => string ]`, sorted by item name
	 *
	 */
	protected function readFieldFiles() {
		$files = [];
		$path = $this->path('fields');
		if(!is_dir($path)) return $files;
		foreach(glob($path . '*.php') as $file) {
			try {
				$data = $this->file()->read($file);
				if(empty($data['name']) || empty($data['type'])) throw new WireException(basename($file) . ': "name" and "type" are required');
				$files[$file] = [ 'data' => $data, 'sort' => (string) $data['name'] ];
			} catch(WireException $e) {
				$files[$file] = [ 'error' => $e->getMessage(), 'sort' => basename($file, '.php') ];
			}
		}
		uasort($files, function($a, $b) { return strcmp($a['sort'], $b['sort']); });
		return $files;
	}

	/**
	 * Work out where one field file stands against the database
	 *
	 * @param string $file
	 * @param array $info One entry from readFieldFiles()
	 * @return array Item with keys: kind, name, uid, status, note, file, fileData, dbData, baseData, field
	 *
	 */
	protected function getFieldFileItem($file, array $info) {

		$item = [
			'kind' => 'field', 'name' => $info['sort'], 'uid' => '', 'status' => self::statusInvalid, 'note' => '',
			'file' => $file, 'fileData' => null, 'dbData' => null, 'baseData' => null, 'field' => null,
		];

		if(isset($info['error'])) {
			$item['note'] = $info['error'];
			return $item;
		}

		$api = $this->fields();
		$data = $info['data'];
		$uid = isset($data['uid']) ? (string) $data['uid'] : '';
		$item['fileData'] = $data;
		$item['uid'] = $uid;
		$field = $api->getByUid($uid);
		$adopt = false;

		if(!$field) {
			$byName = $this->wire()->fields->get($data['name']);
			if($byName) {
				$sameType = $byName->type && $byName->type->className() === $data['type'];
				$byNameUid = $api->uid($byName);
				if($sameType && ($uid === '' || $byNameUid === '')) {
					$field = $byName;
					$adopt = $uid !== '';
				} else {
					$item['status'] = self::statusBlocked;
					$item['note'] = $sameType
						? "another field named \"$data[name]\" has uid $byNameUid"
						: "a field named \"$data[name]\" exists with type " . ($byName->type ? $byName->type->className() : 'none');
					return $item;
				}
			}
		}

		if(!$field) {
			$item['status'] = self::statusNew;
			return $item;
		}

		$item['field'] = $field;
		$reason = $api->getUnsupportedReason($field);
		if($reason !== '') {
			$item['status'] = self::statusBlocked;
			$item['note'] = $reason;
			return $item;
		}

		$dbData = $api->export($field);
		$baseData = $this->state()->get('field', $uid !== '' ? $uid : $dbData['uid']);
		$item['dbData'] = $dbData;
		$item['baseData'] = $baseData;
		if($field->name !== $data['name']) $item['note'] = "named \"$field->name\" in the database";

		if($this->same($data, $dbData)) {
			$item['status'] = $adopt ? self::statusAdopt : self::statusSynced;
		} else if($baseData === null) {
			$item['status'] = self::statusPending;
		} else {
			$fileChanged = !$this->same($data, $baseData);
			$dbChanged = !$this->same($dbData, $baseData);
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
	 * Get every item with where it stands: each schema file, and each field with no file
	 *
	 * @return array Items, see getFieldFileItem() for the keys
	 *
	 */
	public function getItems() {
		$api = $this->fields();
		$api->reset();
		$items = [];
		$seen = [];
		foreach($this->readFieldFiles() as $file => $info) {
			$item = $this->getFieldFileItem($file, $info);
			if($item['field']) $seen[$item['field']->id] = true;
			$items[] = $item;
		}
		$tracked = $this->state()->getNames('field');
		foreach($this->wire()->fields->getAll() as $field) {
			if(isset($seen[$field->id])) continue;
			$reason = $api->getUnsupportedReason($field);
			$uid = $api->uid($field);
			if($reason !== '') {
				$status = self::statusUnmanaged;
			} else {
				$status = $uid !== '' && isset($tracked[$uid]) ? self::statusMissing : self::statusUntracked;
			}
			$items[] = [
				'kind' => 'field', 'name' => $field->name, 'uid' => $uid, 'status' => $status, 'note' => $reason,
				'file' => '', 'fileData' => null, 'dbData' => null, 'baseData' => null, 'field' => $field,
			];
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
		$fileData = $this->comparable(is_array($item['fileData']) ? $item['fileData'] : []);
		$dbData = $this->comparable(is_array($item['dbData']) ? $item['dbData'] : []);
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
	 * Write fields from the database to their schema files
	 *
	 * Assigns a uid to each exported field that has none.
	 *
	 * @param array $names Names of fields to export, or empty for all that can be managed
	 * @return array Results, each `[ 'name' => string, 'action' => string, 'note' => string ]`
	 *
	 */
	public function export(array $names = []) {
		$api = $this->fields();
		$api->reset();
		$results = [];
		self::$suspended++;
		try {
			foreach($this->wire()->fields->getAll() as $field) {
				if(count($names) && !in_array($field->name, $names, true)) continue;
				$reason = $api->getUnsupportedReason($field);
				if($reason !== '') {
					if(count($names)) $results[] = [ 'name' => $field->name, 'action' => 'skipped', 'note' => $reason ];
					continue;
				}
				$api->assignUid($field);
				$note = '';
				$written = $this->writeFieldFile($field, $note);
				$results[] = [ 'name' => $field->name, 'action' => $written ? 'written' : 'unchanged', 'note' => $note ];
			}
		} finally {
			self::$suspended--;
		}
		foreach($names as $name) {
			if(!$this->wire()->fields->get($name)) $results[] = [ 'name' => $name, 'action' => 'skipped', 'note' => 'no such field' ];
		}
		return $results;
	}

	/**
	 * Make the database match the schema files
	 *
	 * Creates fields that have a file and no database item, changes settings, and renames.
	 * Never changes a field's type. Items where the database changed since the last sync (drift,
	 * conflict) are left alone unless the `force` option is used. A field whose file was removed
	 * since the last sync is reported, and deleted only with the `allowDelete` option.
	 *
	 * @param array $options
	 *  - `names` (array): Only apply the files for these field names (default=[] for all)
	 *  - `dryRun` (bool): Report what would be done without doing it (default=false)
	 *  - `force` (bool): Also apply files where the database has changed since the last sync (default=false)
	 *  - `allowDestructive` (bool): Allow changes that remove page data, such as deleting an option (default=false)
	 *  - `allowDelete` (bool): Delete the fields whose file was removed since the last sync, with their values (default=false)
	 * @return array Results, each `[ 'name' => string, 'action' => string, 'note' => string ]`
	 *
	 */
	public function apply(array $options = []) {

		$options = array_merge([ 'names' => [], 'dryRun' => false, 'force' => false, 'allowDestructive' => false, 'allowDelete' => false ], $options);
		$api = $this->fields();
		$results = [];

		self::$suspended++;

		$files = $this->readFieldFiles();
		$pending = [];
		foreach($files as $info) $pending[] = $info['sort'];
		$applyOptions = [ 'allowDestructive' => $options['allowDestructive'], 'pendingFields' => $pending ];

		// a file that could not be applied is tried again after the others, since it may refer to
		// a field that one of them creates or renames
		do {
			$retry = [];
			$numBlocked = count($files);

			foreach($files as $file => $info) {

				if(count($options['names']) && !in_array($info['sort'], $options['names'], true)) continue;

				// resolved one at a time, since applying one file can create the item another file refers to
				$api->reset();
				$item = $this->getFieldFileItem($file, $info);
				$status = $item['status'];
				$result = [ 'name' => $item['name'], 'action' => $status, 'note' => $item['note'] ];
				$data = $item['fileData'];
				$field = $item['field'];

				if($status === self::statusSynced) {
					// tried again and now the same, because another file's rename was all it waited for
					unset($results[$file]);
					if(!$options['dryRun'] && ($item['baseData'] === null || !$this->same($item['baseData'], $data))) {
						$this->state()->set('field', array_merge($data, [ 'uid' => $item['dbData']['uid'] ]));
					}
					continue;
				}

				if($status === self::statusInvalid || $status === self::statusBlocked) {
					if($status === self::statusBlocked) $retry[$file] = $info;
					$results[$file] = $result;
					continue;
				}

				if(($status === self::statusDrift || $status === self::statusConflict) && !$options['force']) {
					$result['note'] = trim("$result[note], skipped because the database changed (export to keep it, or apply with force)", ', ');
					$results[$file] = $result;
					continue;
				}

				try {
					if($options['dryRun']) {
						$api->check($data, $field, $applyOptions);
						$result['action'] = "would " . $this->applyVerb($status, $item);
					} else {
						$verb = $this->applyVerb($status, $item, true);
						$field = $api->apply($data, $field, $applyOptions);
						$dbData = $api->export($field);
						$this->state()->set('field', $dbData);
						$result['action'] = $verb;
						if(empty($data['uid'])) {
							$this->file()->write($file, array_merge($data, [ 'uid' => $dbData['uid'] ]), "Schema file for field \"$field->name\"");
						}
						if(!$this->same($data, $dbData)) {
							$keys = [];
							foreach($this->getDiff([ 'fileData' => $data, 'dbData' => $dbData ]) as $d) $keys[] = $d['key'];
							$result['note'] = 'saved, but these settings read back differently: ' . implode(', ', $keys);
						}
					}
				} catch(\Exception $e) {
					$result['action'] = self::statusBlocked;
					$result['note'] = $e->getMessage();
					$retry[$file] = $info;
				}

				$results[$file] = $result;
			}

			$files = $options['dryRun'] ? [] : $retry;

		} while(count($files) && count($files) < $numBlocked);

		$results = array_values($results);

		foreach($this->applyDeletes($options) as $result) $results[] = $result;

		self::$suspended--;

		return $results;
	}

	/**
	 * Delete the fields whose schema file was removed since the last sync
	 *
	 * Only a field that had a file when it was last synced on this installation is deleted, and
	 * only with the `allowDelete` option. Without it they are reported and left alone. The field
	 * is removed from the templates that use it first, and its values are deleted with it. A field
	 * that a Repeater's schema file still lists is not deleted.
	 *
	 * @param array $options As given to apply()
	 * @return array Results
	 *
	 */
	protected function applyDeletes(array $options) {

		$api = $this->fields();
		$fields = $this->wire()->fields;
		$results = [];
		$missing = [];

		foreach($this->getItems() as $item) {
			if($item['status'] !== self::statusMissing) continue;
			if(count($options['names']) && !in_array($item['name'], $options['names'], true)) continue;
			// repeaters first, since they can contain the other fields
			if(wireInstanceOf($item['field']->type, 'FieldtypeRepeater')) array_unshift($missing, $item); else $missing[] = $item;
		}

		foreach($missing as $item) {

			/** @var Field $field */
			$field = $item['field'];
			$result = [ 'name' => $item['name'], 'action' => self::statusMissing, 'note' => '' ];
			$templates = [];
			$owner = '';

			foreach($field->getFieldgroups() as $fieldgroup) {
				$repeater = $this->getFieldgroupOwner($fieldgroup);
				if($repeater && $repeater->id !== $field->id) {
					// in a dry run the repeater's file may already leave the field out, which apply would act on first
					$listed = true;
					foreach($options['dryRun'] ? $this->getFieldFilesByUid($api->uid($repeater)) : [] as $file) {
						$fileData = $this->file()->read($file);
						$listed = isset($fileData['repeaterFields']) && in_array($field->name, (array) $fileData['repeaterFields'], true);
					}
					if($listed) $owner = $repeater->name;
				}
				// the template a repeater generated is not one to name
				if($repeater) continue;
				foreach($fieldgroup->getTemplates() as $template) $templates[] = $template->name;
			}

			if(!$options['allowDelete']) {
				$result['note'] = 'its schema file was removed, apply with allow-delete to delete the field and its values';
			} else if($api->isSystem($field)) {
				$result['action'] = self::statusBlocked;
				$result['note'] = 'a system field is not deleted';
			} else if($owner !== '') {
				$result['action'] = self::statusBlocked;
				$result['note'] = "not deleted because field \"$owner\" still contains it";
			} else if(!$options['force'] && !$this->same($api->export($field), (array) $this->state()->get('field', $item['uid']))) {
				$result['note'] = 'not deleted because the database changed since the last sync (apply with force)';
			} else {
				$note = count($templates) ? 'removed from ' . implode(', ', $templates) : '';
				if($options['dryRun']) {
					$result['action'] = 'would delete';
					$result['note'] = $note === '' ? '' : "and be $note";
				} else {
					try {
						foreach($field->getFieldgroups() as $fieldgroup) {
							$fieldgroup->remove($field);
							$fieldgroup->save();
						}
						$fields->delete($field);
						$this->state()->remove('field', $item['uid']);
						$api->reset();
						$result['action'] = 'deleted';
						$result['note'] = $note;
					} catch(\Exception $e) {
						$result['action'] = self::statusBlocked;
						$result['note'] = $e->getMessage();
					}
				}
			}

			$results[] = $result;
		}

		return $results;
	}

	/**
	 * Get the Repeater or FieldsetPage field that generated the given fieldgroup
	 *
	 * @param Fieldgroup $fieldgroup
	 * @return Field|null
	 *
	 */
	protected function getFieldgroupOwner(Fieldgroup $fieldgroup) {
		foreach($this->wire()->fields->getAll() as $field) {
			if(!wireInstanceOf($field->type, 'FieldtypeRepeater')) continue;
			$template = $this->wire()->templates->get((int) $field->get('template_id'));
			if($template && (int) $template->fieldgroup->id === (int) $fieldgroup->id) return $field;
		}
		return null;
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
		if($item['field'] && $item['field']->name !== $item['fileData']['name']) return $past ? 'renamed' : 'rename';
		return $past ? 'updated' : 'update';
	}

	/**
	 * Write the schema file of one field from the database and record it as synced
	 *
	 * Removes a file the same field has under another name, which is what a rename leaves.
	 *
	 * @param Field $field Field that has a uid
	 * @param string $note Populated with a note about what else was done
	 * @return bool True if the file was written, false if it already had these contents
	 * @throws WireException if the file cannot be written
	 *
	 */
	protected function writeFieldFile(Field $field, &$note = '') {
		$data = $this->fields()->export($field);
		$file = $this->path('fields') . $field->name . '.php';
		$written = $this->file()->write($file, $data, "Schema file for field \"$field->name\"");
		foreach($this->getFieldFilesByUid($data['uid']) as $oldFile) {
			if($oldFile === $file) continue;
			$this->wire()->files->unlink($oldFile);
			$note = 'removed ' . basename($oldFile);
		}
		$this->state()->set('field', $data);
		return $written;
	}

	/**
	 * Get the field files that have the given uid
	 *
	 * @param string $uid
	 * @return array Filenames
	 *
	 */
	protected function getFieldFilesByUid($uid) {
		$files = [];
		if($uid === '') return $files;
		foreach($this->readFieldFiles() as $file => $info) {
			if(isset($info['data']['uid']) && $info['data']['uid'] === $uid) $files[] = $file;
		}
		return $files;
	}

	/**
	 * Add the hooks that keep schema files current as fields are saved, renamed and deleted
	 *
	 * Does nothing if the `writeBack` setting is false.
	 *
	 */
	public function addHooks() {
		if($this->getSetting('writeBack') === false || count($this->hookIds)) return;
		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$this->hookIds[] = [ $fields, $fields->addHookBefore('saveReady', $this, 'hookFieldSaveReady') ];
		$this->hookIds[] = [ $fields, $fields->addHookAfter('saved', $this, 'hookFieldSaved') ];
		$this->hookIds[] = [ $fields, $fields->addHookAfter('deleted', $this, 'hookFieldDeleted') ];
		$this->hookIds[] = [ $fields, $fields->addHookAfter('saveFieldgroupContext', $this, 'hookFieldgroupSaved') ];
		$this->hookIds[] = [ $fields, $fields->addHookAfter('renamed', $this, 'hookRenamed') ];
		$this->hookIds[] = [ $templates, $templates->addHookAfter('renamed', $this, 'hookRenamed') ];
		$fieldgroups = $this->wire()->fieldgroups;
		$this->hookIds[] = [ $fieldgroups, $fieldgroups->addHookAfter('saved', $this, 'hookFieldgroupSaved') ];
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
	 * Hook before Fields::saveReady: give the field a uid if it needs one
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookFieldSaveReady(HookEvent $event) {
		if(self::$suspended) return;
		$field = $event->arguments(0);
		$api = $this->fields();
		if(!$field instanceof Field || !$field->type || $api->isSystem($field)) return;
		if($api->getUnsupportedReason($field) !== '') return;
		$api->reset();
		$uid = $api->uid($field);
		$owner = $api->getByUid($uid);
		if($uid === '' || ($owner && $owner->id !== $field->id)) $field->set('uid', $api->newUid());
	}

	/**
	 * Hook after Fields::saved: write the field's file
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookFieldSaved(HookEvent $event) {
		if(self::$suspended) return;
		$field = $event->arguments(0);
		if($field instanceof Field) $this->writeBack($field);
	}

	/**
	 * Hook after Fields::deleted: remove the field's file
	 *
	 * Elsewhere the field then shows as missing, and apply deletes it when deletes are allowed.
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookFieldDeleted(HookEvent $event) {
		if(self::$suspended) return;
		$field = $event->arguments(0);
		if(!$field instanceof Field) return;
		$uid = $this->fields()->uid($field);
		$this->fields()->reset();
		if($uid === '') return;
		foreach($this->getFieldFilesByUid($uid) as $file) {
			if(!$this->wire()->files->unlink($file)) $this->warning("Schema file " . basename($file) . " could not be removed");
		}
		$this->state()->remove('field', $uid);
	}

	/**
	 * Hook after Templates::renamed and Fields::renamed: rewrite the field files that refer to the renamed item
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookRenamed(HookEvent $event) {
		if(self::$suspended) return;
		$this->writeBackDrift();
	}

	/**
	 * Write the files of the fields that changed in the database since the last sync
	 *
	 * For after a rename, which changes the files of the fields that refer to the renamed item.
	 *
	 */
	protected function writeBackDrift() {
		foreach($this->getItems() as $item) {
			if($item['status'] === self::statusDrift) $this->writeBack($item['field']);
		}
	}

	/**
	 * Hook after Fieldgroups::saved and Fields::saveFieldgroupContext: write the files of the fields that own the fieldgroup
	 *
	 * A Repeater or FieldsetPage field keeps its fields and their contexts in the fieldgroup of
	 * the template it generates, and both are part of the field's file.
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookFieldgroupSaved(HookEvent $event) {
		if(self::$suspended) return;
		$fieldgroup = $event->arguments(0);
		if(!$fieldgroup instanceof Fieldgroup) $fieldgroup = $event->arguments(1);
		if(!$fieldgroup instanceof Fieldgroup || !$fieldgroup->id) return;
		$field = $this->getFieldgroupOwner($fieldgroup);
		if($field) $this->writeBack($field);
	}

	/**
	 * Bring a field's schema file up to date after the field was saved
	 *
	 * The file is left alone when it has changes that were not applied yet, since writing it
	 * would discard them. If the file cannot be written a warning is shown, and status
	 * reports the field as drift until it is exported.
	 *
	 * @param Field $field
	 * @return bool True if the file is current afterwards
	 *
	 */
	public function writeBack(Field $field) {
		$api = $this->fields();
		$api->reset();
		if($api->getUnsupportedReason($field) !== '') return false;
		$uid = $api->uid($field);
		if($uid === '') return false;
		$data = $api->export($field);
		$base = $this->state()->get('field', $uid);
		foreach($this->getFieldFilesByUid($uid) as $file) {
			try {
				$fileData = $this->file()->read($file);
			} catch(WireException $e) {
				continue;
			}
			if($this->same($fileData, $data)) continue;
			if($base === null || !$this->same($fileData, $base)) {
				$this->warning(
					"Schema file " . basename($file) . " has changes that were not applied, so it was not updated. " .
					"Run 'schema diff $field->name' to compare."
				);
				return false;
			}
		}
		try {
			$this->writeFieldFile($field);
		} catch(WireException $e) {
			$this->warning("Field \"$field->name\" was saved, but its schema file was not: " . $e->getMessage());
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
		$uids = [];
		$names = [];
		foreach($this->readFieldFiles() as $file => $info) {
			$base = basename($file);
			if(isset($info['error'])) {
				$messages[] = $info['error'];
				continue;
			}
			$data = $info['data'];
			if("$data[name].php" !== $base) $messages[] = "$base: file name does not match the name \"$data[name]\"";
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
		return $messages;
	}

	/**
	 * Execute a CLI command
	 *
	 * @param array $args
	 *
	 */
	public function executeCli(array $args) {

		if(!$this->enabled()) {
			echo "Schema files are not enabled (\$config->schemaFiles)";
			return;
		}

		$command = (string) array_shift($args);
		$flags = [];
		$names = [];
		foreach($args as $arg) {
			if(strpos($arg, '--') === 0) $flags[substr($arg, 2)] = true; else $names[] = $arg;
		}

		if($command === 'status') {
			$items = $this->getItems();
			if(isset($flags['json'])) {
				$out = [];
				foreach($items as $item) {
					$out[] = [ 'kind' => $item['kind'], 'name' => $item['name'], 'uid' => $item['uid'], 'status' => $item['status'], 'note' => $item['note'] ];
				}
				echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				return;
			}
			$counts = [];
			foreach($items as $item) {
				$status = $item['status'];
				$counts[$status] = isset($counts[$status]) ? $counts[$status] + 1 : 1;
				if($status === self::statusSynced && !isset($flags['all'])) continue;
				if(($status === self::statusUnmanaged || $status === self::statusUntracked) && !isset($flags['all'])) continue;
				echo sprintf('%-10s', $status) . "field $item[name]" . ($item['note'] !== '' ? " ($item[note])" : '') . "\n";
			}
			$summary = [];
			foreach($counts as $status => $count) $summary[] = "$count $status";
			echo count($summary) ? implode(', ', $summary) : 'No fields';

		} else if($command === 'diff') {
			$n = 0;
			foreach($this->getItems() as $item) {
				if(count($names) && !in_array($item['name'], $names, true)) continue;
				if($item['fileData'] === null || $item['dbData'] === null) continue;
				$diff = $this->getDiff($item);
				if(!count($diff)) continue;
				echo "field $item[name] [$item[status]]\n";
				foreach($diff as $d) {
					echo "  $d[key]: database " . $this->cliValue($d['db']) . ', file ' . $this->cliValue($d['file']) . "\n";
				}
				$n++;
			}
			if(!$n) echo 'No differences';

		} else if($command === 'apply') {
			$results = $this->apply([
				'names' => $names, 'dryRun' => isset($flags['dry-run']), 'force' => isset($flags['force']),
				'allowDestructive' => isset($flags['allow-destructive']), 'allowDelete' => isset($flags['allow-delete']),
			]);
			$this->cliResults($results, 'Nothing to apply');

		} else if($command === 'export') {
			if(!count($names) && !isset($flags['all'])) {
				echo 'Specify field names to export, or --all';
				return;
			}
			$results = $this->export($names);
			foreach($results as $key => $result) {
				if($result['action'] === 'unchanged' && $result['note'] === '') unset($results[$key]);
			}
			$this->cliResults($results, 'Nothing changed');

		} else if($command === 'lint') {
			$messages = $this->lint();
			echo count($messages) ? implode("\n", $messages) : 'No problems found';

		} else {
			echo "Unknown command. Use: status, diff, apply, export or lint";
		}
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
			$lines[] = sprintf('%-14s', $result['action']) . "field $result[name]" . ($result['note'] !== '' ? " ($result[note])" : '');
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
			'status [--all] [--json]' => 'Show where each schema file stands against the database',
			'diff [name…]' => 'Show the settings that differ between files and database',
			'apply [--dry-run] [--force] [--allow-destructive] [--allow-delete] [name…]' => 'Make the database match the files',
			'export --all | name…' => 'Write fields from the database to files',
			'lint' => 'Check the files for problems',
		];
	}
}
