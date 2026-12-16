<?php namespace ProcessWire;

/**
 * Schema files support for fields
 *
 * Converts a field to and from the data held in its schema file. The file data is the
 * field's stored row (`Field::getTableData()`) with IDs converted to names and paths, and
 * with settings that describe only this installation left out.
 *
 * WORK IN PROGRESS: part of the schema files feature, which is not yet ready for use.
 *
 * #pw-internal
 *
 * ProcessWire 3.x, Copyright 2026 by Ryan Cramer
 * https://processwire.com
 *
 * @method array getReferences(Field $field)
 * @method array getLocalKeys(Field $field)
 * @method string getUnsupportedReason(Field $field)
 *
 * @since 3.0.279
 *
 */
class SchemaFilesFields extends Wire {

	/**
	 * Core Fieldtypes that are fully described by their stored row plus the reference map
	 *
	 * @var array
	 *
	 */
	protected $rowTypes = [
		'FieldtypeCache', 'FieldtypeCheckbox', 'FieldtypeComments', 'FieldtypeDatetime', 'FieldtypeDecimal',
		'FieldtypeEmail', 'FieldtypeFieldsetClose', 'FieldtypeFieldsetOpen', 'FieldtypeFieldsetTabOpen',
		'FieldtypeFile', 'FieldtypeFloat', 'FieldtypeImage', 'FieldtypeInteger', 'FieldtypeModule',
		'FieldtypePage', 'FieldtypePageTable', 'FieldtypePageTitle', 'FieldtypePageTitleLanguage',
		'FieldtypePassword', 'FieldtypeSelector', 'FieldtypeText', 'FieldtypeTextLanguage',
		'FieldtypeTextarea', 'FieldtypeTextareaLanguage', 'FieldtypeToggle', 'FieldtypeURL',
	];

	/**
	 * Flags that are runtime state and never part of a schema file
	 *
	 * @var int
	 *
	 */
	protected $runtimeFlags = Field::flagFieldgroupContext | Field::flagSystemOverride;

	/**
	 * @var SchemaFiles
	 *
	 */
	protected $schemaFiles;

	/**
	 * @var array|null Field IDs indexed by uid
	 *
	 */
	protected $uids = null;

	/**
	 * Construct
	 *
	 * @param SchemaFiles $schemaFiles
	 *
	 */
	public function __construct(SchemaFiles $schemaFiles) {
		parent::__construct();
		$this->schemaFiles = $schemaFiles;
		$schemaFiles->wire($this);
	}

	/**
	 * Is the given field a system field?
	 *
	 * System fields have a uid derived from their name and are never created or renamed by apply.
	 *
	 * @param Field $field
	 * @return bool
	 *
	 */
	public function isSystem(Field $field) {
		return (bool) ($field->flags & (Field::flagSystem | Field::flagPermanent));
	}

	/**
	 * Get the uid of the given field
	 *
	 * @param Field $field
	 * @return string Blank if it has none yet
	 *
	 */
	public function uid(Field $field) {
		if($this->isSystem($field)) return 'f.core.' . $field->name;
		$uid = $field->get('uid');
		return is_string($uid) ? $uid : '';
	}

	/**
	 * Generate a new uid for a field
	 *
	 * @return string
	 *
	 */
	public function newUid() {
		$random = new WireRandom();
		return 'f.' . $random->alphanumeric(12, [ 'upper' => false, 'disallow' => '01lo' ]);
	}

	/**
	 * Get a field by its uid
	 *
	 * When several fields share a uid, the one with the lowest ID is returned.
	 *
	 * @param string $uid
	 * @return Field|null
	 *
	 */
	public function getByUid($uid) {
		if(!is_string($uid) || $uid === '') return null;
		if($this->uids === null) {
			$this->uids = [];
			foreach($this->wire()->fields->getAll() as $field) {
				$u = $this->uid($field);
				if($u === '') continue;
				if(!isset($this->uids[$u]) || $field->id < $this->uids[$u]) $this->uids[$u] = (int) $field->id;
			}
		}
		return isset($this->uids[$uid]) ? $this->wire()->fields->get($this->uids[$uid]) : null;
	}

	/**
	 * Forget the cached uid index, after a field was saved
	 *
	 */
	public function reset() {
		$this->uids = null;
	}

	/**
	 * Give the field a uid if it has none, or if another field already has the same one
	 *
	 * Saves the field when a uid was assigned.
	 *
	 * @param Field $field
	 * @return string The field's uid
	 *
	 */
	public function assignUid(Field $field) {
		$uid = $this->uid($field);
		if($this->isSystem($field)) return $uid;
		$owner = $this->getByUid($uid);
		if($uid !== '' && $owner && $owner->id === $field->id) return $uid;
		$uid = $this->newUid();
		$field->set('uid', $uid);
		$this->wire()->fields->save($field);
		$this->reset();
		return $uid;
	}

	/**
	 * Get the schema data a field's Fieldtype provides beyond the field's own row
	 *
	 * This is the return value of `Fieldtype::getSchemaData()`, which see:
	 *
	 * - `array`: the Fieldtype supports schema files, and this is its data (may be empty).
	 * - `null`: the Fieldtype makes no statement.
	 * - `false`: the Fieldtype states that it cannot be managed by schema files.
	 *
	 * @param Field $field
	 * @return array|null|false
	 *
	 */
	public function getTypeSchemaData(Field $field) {
		if(!$field->type) return null;
		$data = $field->type->getSchemaData($field);
		return is_array($data) || $data === false ? $data : null;
	}

	/**
	 * Why can't the given field be managed by schema files?
	 *
	 * @param Field $field
	 * @return string Blank if it can be managed
	 *
	 */
	public function ___getUnsupportedReason(Field $field) {
		$class = $field->type ? $field->type->className() : '';
		if($class === '') return 'no Fieldtype';
		$schemaData = $this->getTypeSchemaData($field);
		if($schemaData === false) return "$class does not support schema files";
		if(is_array($schemaData) || in_array($class, $this->rowTypes, true)) return '';
		$optIn = $this->schemaFiles->getSetting('fieldtypes');
		if(is_array($optIn) && in_array($class, $optIn, true)) return '';
		return "$class has not declared schema files support";
	}

	/**
	 * Get the settings of the given field that refer to something by ID
	 *
	 * @param Field $field
	 * @return array Kind of reference ('template', 'field', 'role' or 'page') indexed by setting name
	 *
	 */
	public function ___getReferences(Field $field) {
		$map = [ 'viewRoles' => 'role', 'editRoles' => 'role' ];
		$type = $field->type;
		if(wireInstanceOf($type, 'FieldtypePage')) {
			$map['parent_id'] = 'page';
			$map['template_id'] = 'template';
			$map['template_ids'] = 'template';
		} else if(wireInstanceOf($type, 'FieldtypePageTable')) {
			$map['parent_id'] = 'page';
			$map['template_id'] = 'template';
		} else if(wireInstanceOf($type, 'FieldtypeFile')) {
			$map['defaultValuePage'] = 'page';
		}
		return $map;
	}

	/**
	 * Get the settings of the given field that describe only this installation
	 *
	 * These are never written to a schema file, and apply leaves them as they are.
	 *
	 * @param Field $field
	 * @return array
	 *
	 */
	public function ___getLocalKeys(Field $field) {
		$keys = [
			'fileSchema', // File and Image: version flags of the field's own table
			'schemaVersion', // Comments: version of the field's own tables
			'closeFieldID', // FieldsetOpen: its _END field, linked by the Fieldtype
			'openFieldID', // FieldsetClose: likewise
		];
		if(wireInstanceOf($field->type, 'FieldtypeRepeater')) {
			// Repeater and FieldsetPage: the template and parent page the Fieldtype generates
			$keys[] = 'template_id';
			$keys[] = 'parent_id';
		}
		return $keys;
	}

	/**
	 * Convert the context a field has in a fieldgroup to its schema file form
	 *
	 * A context holds the settings that differ from the field's own, so the same references apply.
	 * Contexts in a namespace (`NS_name`) are converted as well.
	 *
	 * @param Field $field Field the context is for
	 * @param array $context As returned by `Fieldgroup::getFieldContextArray($field->id)`
	 * @return array
	 *
	 */
	public function contextToPortable(Field $field, array $context) {
		$prefix = Fieldgroup::contextNamespacePrefix;
		$namespaces = [];
		foreach($context as $key => $value) {
			if(strpos((string) $key, $prefix) !== 0 || !is_array($value)) continue;
			$namespaces[$key] = $this->contextToPortable($field, $value);
			unset($context[$key]);
		}
		$context = $this->schemaFiles->references()->toPortable($context, $this->getReferences($field));
		ksort($context);
		ksort($namespaces);
		return $context + $namespaces;
	}

	/**
	 * Convert the context of a field from its schema file form to the form a fieldgroup stores
	 *
	 * @param Field $field Field the context is for
	 * @param array $data As returned by contextToPortable()
	 * @param array $unresolved Populated with a description of each reference that could not be found
	 * @return array For `Fieldgroup::setFieldContextArray()`
	 *
	 */
	public function contextToStored(Field $field, array $data, array &$unresolved) {
		$prefix = Fieldgroup::contextNamespacePrefix;
		$namespaces = [];
		foreach($data as $key => $value) {
			if(strpos((string) $key, $prefix) !== 0 || !is_array($value)) continue;
			$namespaces[$key] = $this->contextToStored($field, $value, $unresolved);
			unset($data[$key]);
		}
		$data = $this->schemaFiles->references()->toStored($data, $this->getReferences($field), $unresolved);
		ksort($data);
		return $data + $namespaces;
	}

	/**
	 * Does the given field have any values on pages that use the given template?
	 *
	 * Rows in which every column is blank or null do not count. A language field stores such a
	 * row for a page whose value is empty.
	 *
	 * @param Field $field
	 * @param Template $template
	 * @return bool
	 *
	 */
	public function hasValues(Field $field, Template $template) {
		if(!$field->type || !count($field->type->getDatabaseSchema($field))) return false;
		$database = $this->wire()->database;
		$table = $database->escapeTable($field->getTable());
		if(!$database->tableExists($table)) return false;
		$query = $database->prepare("SELECT f.* FROM `$table` f JOIN pages p ON p.id=f.pages_id WHERE p.templates_id=:templates_id");
		$query->bindValue(':templates_id', (int) $template->id, \PDO::PARAM_INT);
		$query->execute();
		$found = false;
		while(!$found && ($row = $query->fetch(\PDO::FETCH_ASSOC))) {
			unset($row['pages_id'], $row['sort']);
			foreach($row as $value) {
				if($value !== null && $value !== '') $found = true;
			}
		}
		$query->closeCursor();
		return $found;
	}

	/**
	 * Get the data stored for a field, as it would be read back from the database
	 *
	 * @param Field $field
	 * @return array
	 *
	 */
	protected function storedData(Field $field) {
		$row = $field->getTableData();
		$data = $row['data'];
		// encoded the same way as Fields::encodeData(), so that a field exports the same before and after it is reloaded
		$data = wireDecodeJSON(wireEncodeJSON($data, 0));
		return is_array($data) ? $this->withoutDefaults($data) : [];
	}

	/**
	 * Remove the settings that are the same as not being set at all
	 *
	 * Fields::encodeData() leaves out a "collapsed" of integer 0 and a "columnWidth" of 0 or 100,
	 * but it stores a "collapsed" of string "0" (which the field editor submits) as 0. So a field
	 * can have either in its row with the same meaning, and schema data has neither.
	 *
	 * @param array $data Field settings, stored or from a schema file
	 * @return array
	 *
	 */
	public function withoutDefaults(array $data) {
		if(array_key_exists('collapsed', $data) && (int) $data['collapsed'] === 0 && !is_array($data['collapsed'])) unset($data['collapsed']);
		if(array_key_exists('columnWidth', $data) && (empty($data['columnWidth']) || $data['columnWidth'] == 100)) unset($data['columnWidth']);
		return $data;
	}

	/**
	 * Get the schema file data for the given field
	 *
	 * @param Field $field
	 * @return array
	 *
	 */
	public function export(Field $field) {
		$data = $this->storedData($field);
		unset($data['uid']);
		foreach($this->getLocalKeys($field) as $key) unset($data[$key]);
		$references = $this->schemaFiles->references();
		$data = $references->toPortable($data, $this->getReferences($field));
		$head = [
			'uid' => $this->uid($field),
			'name' => $field->name,
			'type' => $field->type->className(),
			'label' => (string) $field->label,
			'flags' => (int) $field->flags & ~$this->runtimeFlags,
		];
		foreach($head as $key => $value) unset($data[$key]);
		$schemaData = $this->getTypeSchemaData($field);
		if(is_array($schemaData)) $data = array_merge($data, $schemaData);
		return $this->schemaFiles->file()->orderKeys($head + $data);
	}

	/**
	 * Check that the given schema file data can be applied, without changing anything
	 *
	 * @param array $data Data from a schema file
	 * @param Field|null $field Existing field, or null if apply would create one
	 * @param array $options
	 *  - `allowDestructive` (bool): Allow changes that remove page data, such as deleting an option (default=false)
	 *  - `pendingFields` (array): Names of fields that have a schema file, which may not exist yet in a dry run
	 * @return array The field (unsaved if new), its settings converted for storage, and the data for
	 *   the Fieldtype's applySchemaData() or null if it has none: `[ Field, array, array|null ]`
	 * @throws WireException if the data cannot be applied, with the reason as the message
	 *
	 */
	public function check(array $data, $field = null, array $options = []) {

		$fields = $this->wire()->fields;
		$name = isset($data['name']) ? (string) $data['name'] : '';
		$type = isset($data['type']) ? (string) $data['type'] : '';
		$uid = isset($data['uid']) ? (string) $data['uid'] : '';

		if($name === '' || $type === '') throw new WireException('"name" and "type" are required');

		if($field) {
			if($field->type->className() !== $type) {
				throw new WireException('type change from ' . $field->type->className() . " to $type is not supported yet");
			}
			if($field->name !== $name) {
				if($this->isSystem($field)) throw new WireException('a system field cannot be renamed');
				if($fields->get($name)) throw new WireException("cannot rename to \"$name\" because that name is in use");
			}
		} else {
			if(strpos($uid, 'f.core.') === 0) throw new WireException('system fields are not created by apply');
			if(!$this->wire()->fieldtypes->get($type)) throw new WireException("$type is not installed");
			$field = $fields->newField($type);
		}

		$reason = $this->getUnsupportedReason($field);
		if($reason !== '') throw new WireException($reason);

		$new = $this->withoutDefaults($data);
		unset($new['uid'], $new['name'], $new['type'], $new['label'], $new['flags']);

		$schemaData = null;
		$typeData = $this->getTypeSchemaData($field);
		if(is_array($typeData) && count($typeData)) {
			$schemaData = [];
			foreach(array_keys($typeData) as $key) {
				if(array_key_exists($key, $new)) $schemaData[$key] = $new[$key];
				unset($new[$key]);
			}
			$field->type->applySchemaData($field, $schemaData, array_merge($options, [ 'dryRun' => true ]));
		}

		$unresolved = [];
		$new = $this->schemaFiles->references()->toStored($new, $this->getReferences($field), $unresolved);
		if(count($unresolved)) throw new WireException('unresolved: ' . implode('; ', $unresolved));

		return [ $field, $new, $schemaData ];
	}

	/**
	 * Make a field match the given schema file data, creating the field if there is none
	 *
	 * @param array $data Data from a schema file
	 * @param Field|null $field Existing field, or null to create one
	 * @param array $options See check()
	 * @return Field
	 * @throws WireException if the data cannot be applied, with the reason as the message
	 *
	 */
	public function apply(array $data, $field = null, array $options = []) {

		// everything the data refers to has to exist by now
		unset($options['pendingFields']);

		list($field, $new, $schemaData) = $this->check($data, $field, $options);
		$fields = $this->wire()->fields;
		$name = (string) $data['name'];
		$uid = isset($data['uid']) ? (string) $data['uid'] : '';

		if($field->name !== $name) $field->name = $name;
		$field->label = isset($data['label']) ? (string) $data['label'] : '';

		if(!$this->isSystem($field) && isset($data['flags'])) {
			$field->flags = ((int) $data['flags'] & ~$this->runtimeFlags) | ((int) $field->flags & $this->runtimeFlags);
		}

		// settings the Fieldtype applies itself are left as they are here
		$keep = array_merge($this->getLocalKeys($field), [ 'uid' ], $schemaData === null ? [] : array_keys($schemaData));
		foreach(array_keys($this->storedData($field)) as $key) {
			if(!array_key_exists($key, $new) && !in_array($key, $keep, true)) $field->remove($key);
		}
		foreach($new as $key => $value) {
			if(!in_array($key, $keep, true)) $field->set($key, $value);
		}

		if(!$this->isSystem($field)) {
			$owner = $this->getByUid($uid);
			if($uid === '' || ($owner && $owner->id !== $field->id)) $uid = $this->newUid();
			$field->set('uid', $uid);
		}

		$fields->save($field);
		$this->reset();

		if($schemaData !== null) {
			$field->type->applySchemaData($field, $schemaData, array_merge($options, [ 'dryRun' => false ]));
		}

		return $field;
	}
}
