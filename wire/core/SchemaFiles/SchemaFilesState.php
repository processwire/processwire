<?php namespace ProcessWire;

/**
 * Stores the schema data of each item as it was when the file and database last matched
 *
 * This base copy is what lets status tell a file that changed (apply it) from a database
 * item that changed (drift) from both having changed (conflict).
 *
 * The `schema_state` table is created the first time something is stored, so an installation
 * that does not use schema files never has it.
 *
 * EXPERIMENTAL: part of the schema files feature, which may still change between versions.
 *
 * #pw-internal
 *
 * ProcessWire 3.x, Copyright 2026 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.279
 *
 */
class SchemaFilesState extends Wire {

	const table = 'schema_state';

	/**
	 * @var SchemaFiles
	 *
	 */
	protected $schemaFiles;

	/**
	 * @var bool|null Does the table exist?
	 *
	 */
	protected $exists = null;

	/**
	 * @var string Name of the table that $exists is for
	 *
	 */
	protected $existsTable = '';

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
	 * Get the name of the state table
	 *
	 * The `stateTable` setting of `$config->schemaFiles` names another table. The tests use that,
	 * so that what they apply and delete is never taken from the state of the installation itself.
	 *
	 * @return string
	 *
	 */
	public function table() {
		$table = $this->schemaFiles->getSetting('stateTable');
		if(!is_string($table) || !preg_match('/^[_a-zA-Z0-9]+$/', $table)) $table = self::table;
		return $table;
	}

	/**
	 * Does the state table exist?
	 *
	 * @return bool
	 *
	 */
	protected function exists() {
		$table = $this->table();
		if($this->exists === null || $this->existsTable !== $table) {
			$this->exists = $this->wire()->database->tableExists($table);
			$this->existsTable = $table;
		}
		return $this->exists;
	}

	/**
	 * Create the state table if it does not exist
	 *
	 */
	protected function create() {
		if($this->exists()) return;
		$config = $this->wire()->config;
		$database = $this->wire()->database;
		$engine = $database->escapeStr($config->dbEngine ? $config->dbEngine : 'InnoDB');
		$charset = $database->escapeStr($config->dbCharset ? $config->dbCharset : 'utf8mb4');
		$database->exec(
			"CREATE TABLE IF NOT EXISTS `" . $this->table() . "` (" .
				"`kind` VARCHAR(16) NOT NULL, " .
				"`uid` VARCHAR(64) NOT NULL, " .
				"`name` VARCHAR(128) NOT NULL, " .
				"`data` MEDIUMTEXT NOT NULL, " .
				"`synced` DATETIME NOT NULL, " .
				"PRIMARY KEY (`kind`, `uid`)" .
			") ENGINE=$engine DEFAULT CHARSET=$charset"
		);
		$this->exists = true;
	}

	/**
	 * Get the base data of one item
	 *
	 * @param string $kind
	 * @param string $uid
	 * @return array|null Null if there is none
	 *
	 */
	public function get($kind, $uid) {
		if(!$this->exists() || $uid === '') return null;
		$query = $this->wire()->database->prepare('SELECT data FROM `' . $this->table() . '` WHERE kind=:kind AND uid=:uid');
		$query->bindValue(':kind', $kind);
		$query->bindValue(':uid', $uid);
		$query->execute();
		$data = $query->fetchColumn();
		$query->closeCursor();
		if($data === false) return null;
		try {
			return $this->schemaFiles->file()->parse($data);
		} catch(WireException $e) {
			return null;
		}
	}

	/**
	 * Get the names of all items of a kind that have base data
	 *
	 * @param string $kind
	 * @return array Names indexed by uid
	 *
	 */
	public function getNames($kind) {
		if(!$this->exists()) return [];
		$query = $this->wire()->database->prepare('SELECT uid, name FROM `' . $this->table() . '` WHERE kind=:kind ORDER BY name');
		$query->bindValue(':kind', $kind);
		$query->execute();
		$names = [];
		while($row = $query->fetch(\PDO::FETCH_NUM)) $names[$row[0]] = $row[1];
		$query->closeCursor();
		return $names;
	}

	/**
	 * Store the base data of one item
	 *
	 * @param string $kind
	 * @param array $data Schema data, which must have a 'uid' and a 'name'
	 *
	 */
	public function set($kind, array $data) {
		if(empty($data['uid'])) return;
		$this->create();
		$this->remove($kind, $data['uid']);
		$sql = 'INSERT INTO `' . $this->table() . '` (kind, uid, name, data, synced) VALUES(:kind, :uid, :name, :data, :synced)';
		$query = $this->wire()->database->prepare($sql);
		$query->bindValue(':kind', $kind);
		$query->bindValue(':uid', $data['uid']);
		$query->bindValue(':name', $data['name']);
		$query->bindValue(':data', $this->schemaFiles->file()->render($data));
		$query->bindValue(':synced', date('Y-m-d H:i:s'));
		$query->execute();
	}

	/**
	 * Remove the base data of one item
	 *
	 * @param string $kind
	 * @param string $uid
	 *
	 */
	public function remove($kind, $uid) {
		if(!$this->exists()) return;
		$query = $this->wire()->database->prepare('DELETE FROM `' . $this->table() . '` WHERE kind=:kind AND uid=:uid');
		$query->bindValue(':kind', $kind);
		$query->bindValue(':uid', $uid);
		$query->execute();
	}
}
