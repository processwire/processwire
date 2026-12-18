<?php namespace ProcessWire;

/**
 * Schema files support for one kind of item: what fields and templates have in common
 *
 * EXPERIMENTAL: part of the schema files feature, which may still change between versions.
 *
 * #pw-internal
 *
 * ProcessWire 3.x, Copyright 2026 by Ryan Cramer
 * https://processwire.com
 *
 * @method string getUnsupportedReason($item) Why the item cannot be managed by schema files, or blank if it can
 *
 * @since 3.0.279
 *
 */
abstract class SchemaFilesItems extends Wire {

	/**
	 * @var SchemaFiles
	 *
	 */
	protected $schemaFiles;

	/**
	 * @var array|null Item IDs indexed by uid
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
	 * The kind of item, as used in results and in the state table: 'field' or 'template'
	 *
	 * @return string
	 *
	 */
	abstract public function kind();

	/**
	 * The directory under the schema path where the files of this kind are kept
	 *
	 * @return string
	 *
	 */
	abstract public function dir();

	/**
	 * The first part of a uid for this kind: 'f' or 't'
	 *
	 * @return string
	 *
	 */
	abstract protected function prefix();

	/**
	 * Get all items of this kind
	 *
	 * @return array
	 *
	 */
	abstract public function getAll();

	/**
	 * Get an item by ID or name
	 *
	 * @param int|string $key
	 * @return Field|Template|null
	 *
	 */
	abstract public function getItem($key);

	/**
	 * Is the given item a system item?
	 *
	 * System items have a uid derived from their name and are never created, renamed or deleted by apply.
	 *
	 * @param Field|Template $item
	 * @return bool
	 *
	 */
	abstract public function isSystem($item);

	/**
	 * Save the given item
	 *
	 * @param Field|Template $item
	 *
	 */
	abstract protected function save($item);

	/**
	 * Get the schema file data for the given item
	 *
	 * @param Field|Template $item
	 * @return array
	 *
	 */
	abstract public function export($item);

	/**
	 * Check that the given schema file data can be applied, without changing anything
	 *
	 * @param array $data Data from a schema file
	 * @param Field|Template|null $item Existing item, or null if apply would create one
	 * @param array $options
	 * @return array
	 * @throws WireException if the data cannot be applied, with the reason as the message
	 *
	 */
	abstract public function check(array $data, $item = null, array $options = []);

	/**
	 * Make an item match the given schema file data, creating the item if there is none
	 *
	 * @param array $data Data from a schema file
	 * @param Field|Template|null $item Existing item, or null to create one
	 * @param array $options
	 * @return Field|Template
	 * @throws WireException if the data cannot be applied, with the reason as the message
	 *
	 */
	abstract public function apply(array $data, $item = null, array $options = []);

	/**
	 * Does the given item appear in status at all?
	 *
	 * False for an item that belongs to another item's file, such as the template a Repeater generates.
	 *
	 * @param Field|Template $item
	 * @return bool
	 *
	 */
	public function isListed($item) {
		return true;
	}

	/**
	 * Why can't the item that has the name in the given file data be the item the file describes?
	 *
	 * @param Field|Template $item
	 * @param array $data Data from a schema file
	 * @return string Blank if it can
	 *
	 */
	public function getMismatch($item, array $data) {
		return '';
	}

	/**
	 * Get schema data without the settings that are the same as not being set at all
	 *
	 * Used on what is exported, on what is applied and on both sides of a comparison.
	 *
	 * @param array $data Schema data, stored or from a file
	 * @return array
	 *
	 */
	public function withoutDefaults(array $data) {
		return $data;
	}

	/**
	 * Get the names that a dry run accepts though they do not exist yet, from the options given to check()
	 *
	 * @param array $options
	 * @return array Names indexed by kind of reference: 'field' and 'template'
	 *
	 */
	protected function pending(array $options) {
		return [
			'field' => isset($options['pendingFields']) ? (array) $options['pendingFields'] : [],
			'template' => isset($options['pendingTemplates']) ? (array) $options['pendingTemplates'] : [],
		];
	}

	/**
	 * Get the uid of the given item
	 *
	 * @param Field|Template $item
	 * @return string Blank if it has none yet
	 *
	 */
	public function uid($item) {
		if($this->isSystem($item)) return $this->prefix() . '.core.' . $item->name;
		$uid = $item->get('uid');
		return is_string($uid) ? $uid : '';
	}

	/**
	 * Is the given uid one that a system item has?
	 *
	 * @param string $uid
	 * @return bool
	 *
	 */
	public function isSystemUid($uid) {
		return strpos((string) $uid, $this->prefix() . '.core.') === 0;
	}

	/**
	 * Generate a new uid
	 *
	 * @return string
	 *
	 */
	public function newUid() {
		$random = new WireRandom();
		return $this->prefix() . '.' . $random->alphanumeric(12, [ 'upper' => false, 'disallow' => '01lo' ]);
	}

	/**
	 * Get an item by its uid
	 *
	 * When several items share a uid, the one with the lowest ID is returned.
	 *
	 * @param string $uid
	 * @return Field|Template|null
	 *
	 */
	public function getByUid($uid) {
		if(!is_string($uid) || $uid === '') return null;
		if($this->uids === null) {
			$this->uids = [];
			foreach($this->getAll() as $item) {
				$u = $this->uid($item);
				if($u === '') continue;
				if(!isset($this->uids[$u]) || $item->id < $this->uids[$u]) $this->uids[$u] = (int) $item->id;
			}
		}
		return isset($this->uids[$uid]) ? $this->getItem($this->uids[$uid]) : null;
	}

	/**
	 * Forget the cached uid index, after an item was saved
	 *
	 */
	public function reset() {
		$this->uids = null;
	}

	/**
	 * Does the given item need a new uid: it has none, or another item already has the same one
	 *
	 * @param Field|Template $item
	 * @return bool Always false for a system item
	 *
	 */
	public function needsUid($item) {
		if($this->isSystem($item)) return false;
		$uid = $this->uid($item);
		if($uid === '') return true;
		$owner = $this->getByUid($uid);
		return $owner && $owner->id !== $item->id;
	}

	/**
	 * Give the item a uid if it needs one, and save it if so
	 *
	 * @param Field|Template $item
	 * @return string The item's uid
	 *
	 */
	public function assignUid($item) {
		if(!$this->needsUid($item)) return $this->uid($item);
		$uid = $this->newUid();
		$item->set('uid', $uid);
		$this->save($item);
		$this->reset();
		return $uid;
	}
}
