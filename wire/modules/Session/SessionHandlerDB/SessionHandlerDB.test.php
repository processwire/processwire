<?php namespace ProcessWire;

/**
 * Tests for SessionHandlerDB
 *
 * These use their own table, so they do not affect a site's sessions table, and the module
 * does not have to be installed.
 *
 */
class WireTest_SessionHandlerDB extends WireTest {

	/** @var SessionHandlerDB */
	protected $handler;

	/** @var array Pipes of the process started by holdLock() */
	protected $pipes = [];

	public function init() {
		if(!class_exists(__NAMESPACE__ . "\\SessionHandlerDB", false)) {
			require_once($this->wire()->config->paths->modules . 'Session/SessionHandlerDB/SessionHandlerDB.module');
		}
		require_once(__DIR__ . '/SessionHandlerDB.fixture.php');
		$this->handler = $this->newHandler();
	}

	public function execute() {
		$this->dropTable();
		try {
			$this->handler->___install();
			$this->testStorage('installed');
			$this->testUserAgent();
			$this->testDestroyAfterOutput();
			$this->testLockWait();
			$this->testDestroyReleasesLock();
			$this->testTransaction();
			$this->testLostConnection();
			$this->dropTable();
			$this->createVersion6Table();
			$this->testUpgrade();
			$this->testStorage('upgraded');
		} finally {
			$this->dropTable();
		}
	}

	/**
	 * Session IDs and data that work with PHP's file sessions
	 *
	 * @param string $label
	 *
	 */
	protected function testStorage($label) {
		$handler = $this->handler;

		$values = [
			'text' => 'x|s:7:"Zoë 😀";',
			'NUL bytes (serialized private properties)' => "x|s:4:\"\0a\0b\";",
			'backslashes (serialized class names)' => 'x|O:15:"ProcessWire\\Foo":0:{}y|s:4:"\\x41";',
			'bytes that are not UTF-8' => "x|s:5:\"\xff\xfe\x80\xe9\xc3\";",
			'every byte' => implode('', array_map('chr', range(0, 255))),
			'empty' => '',
		];
		foreach($values as $name => $data) {
			$id = $this->newId();
			$this->check("$label: write $name", true, $handler->write($id, $data));
			$this->check("$label: read back $name", bin2hex($data), bin2hex($this->read($id)));
		}

		foreach([48, 128, 256] as $length) {
			$id = $this->newId($length);
			$handler->write($id, "x|i:$length;");
			$this->check("$label: $length character session ID", "x|i:$length;", $this->read($id));
			$other = substr($id, 0, -1) . ($id[$length - 1] === 'a' ? 'b' : 'a');
			$this->check("$label: $length character ID differing in the last character is another session", '', $this->read($other));
		}

		$lower = $this->newId(31) . 'k';
		$upper = substr($lower, 0, 31) . 'K';
		$handler->write($lower, 'x|s:5:"lower";');
		$this->check("$label: ID differing only in case does not exist", false, $handler->validateId($upper));
		$this->check("$label: ID differing only in case has no data", '', $this->read($upper));
		$handler->write($upper, 'x|s:5:"upper";');
		$this->check("$label: IDs differing only in case are separate sessions", 'x|s:5:"lower";', $this->read($lower));
		$handler->destroy($upper);
		$this->check("$label: destroy leaves an ID differing only in case", true, $handler->validateId($lower));

		$id = $this->newId();
		$handler->write($id, 'x|i:1;');
		$this->check("$label: getSessions() includes string ID", true, in_array($id, array_column($handler->getSessions(), 'id'), true));
	}

	/**
	 * A user agent that does not fit the column must not prevent the session from being saved
	 *
	 */
	protected function testUserAgent() {
		$handler = $this->newHandler();
		$handler->useUA = 1;
		$previous = $_SERVER['HTTP_USER_AGENT'] ?? null;
		$agents = [
			'long' => [str_repeat('M', 300), str_repeat('M', 250)],
			'long multibyte' => [str_repeat('é', 300), str_repeat('é', 250)],
			'not UTF-8' => ["Agent\xff/1.0", 'Agent/1.0'],
		];
		try {
			foreach($agents as $name => list($agent, $expect)) {
				$_SERVER['HTTP_USER_AGENT'] = $agent;
				$id = $this->newId();
				$this->check("Session is saved with user agent: $name", true, $handler->write($id, 'x|i:1;'));
				$this->check("Stored user agent: $name", $expect, $this->column($id, 'ua'));
			}
		} finally {
			if($previous === null) unset($_SERVER['HTTP_USER_AGENT']); else $_SERVER['HTTP_USER_AGENT'] = $previous;
		}
	}

	/**
	 * Destroying a session once output has started must not cause a "headers already sent" warning
	 *
	 */
	protected function testDestroyAfterOutput() {
		if(!headers_sent()) return;
		$id = $this->newId();
		$this->handler->write($id, 'x|i:1;');
		$warnings = [];
		set_error_handler(function($no, $str) use(&$warnings) { $warnings[] = $str; return true; });
		try {
			$this->check('Destroy after output has started', true, $this->handler->destroy($id));
		} finally {
			restore_error_handler();
		}
		$this->check('Destroy after output has no warnings', [], $warnings);
		$this->check('Destroyed session does not exist', false, $this->handler->validateId($id));
	}

	/**
	 * A request waits for another that has the same session open, as with file sessions
	 *
	 */
	protected function testLockWait() {
		$id = $this->newId();
		$this->handler->write($id, 'x|i:1;');

		$handler = $this->newHandler();
		$handler->lockSeconds = 20;
		$process = $this->holdLock($id, 1.5);
		if(!$process) return;
		$timer = microtime(true);
		try {
			$data = $handler->read($id);
			$handler->unlock($id);
		} catch(WireException $e) {
			$data = $e->getMessage();
		}
		$elapsed = microtime(true) - $timer;
		proc_close($process);
		$this->check('Read waits for the lock and then succeeds', 'x|i:1;', $data);
		$this->check('Read waited for the other request', true, $elapsed > 0.5);

		$handler->lockSeconds = 1;
		$process = $this->holdLock($id, 4);
		$timer = microtime(true);
		try {
			$handler->read($id);
			$code = 0;
		} catch(WireException $e) {
			$code = $e->getCode();
		}
		$elapsed = microtime(true) - $timer;
		proc_terminate($process);
		proc_close($process);
		$this->check('Read gives up with 429 after lockSeconds', 429, $code);
		$this->check('Read waited for lockSeconds', true, $elapsed >= 0.9 && $elapsed < 3);
	}

	/**
	 * Destroying a session (as when its ID is regenerated at login) lets requests waiting for it proceed
	 *
	 */
	protected function testDestroyReleasesLock() {
		$id = $this->newId();
		$handler = $this->newHandler();
		$database = $this->newDatabase();
		$handler->setDatabase($database);
		$handler->read($id);
		$handler->destroy($id);
		$query = $database->prepare('SELECT IS_FREE_LOCK(:id)');
		$query->execute([':id' => $id]);
		$this->check('Destroy releases the lock', 1, (int) $query->fetchColumn());
	}

	/**
	 * Session changes do not depend on whether the request's own transaction is committed
	 *
	 */
	protected function testTransaction() {
		$database = $this->wire()->database;
		if($database->dialect()->name() === 'sqlite') {
			$this->ok('Transaction tests skipped: SQLite allows only one connection to write at a time');
			return;
		}
		$table = WireTest_SessionHandlerDBHandler::dbTableName;
		if(!$database->supportsTransaction($table)) return;
		$handler = $this->handler;
		$written = $this->newId();
		$destroyed = $this->newId();
		$handler->write($destroyed, 'x|i:1;');
		$database->beginTransaction();
		try {
			$database->query("SELECT COUNT(*) FROM `$table`")->fetchColumn(); // starts a snapshot
			$this->check('Write inside a transaction', true, $handler->write($written, 'x|i:2;'));
			$this->check('Read inside the transaction has data written since it began', 'x|i:2;', $this->read($written));
			$handler->destroy($destroyed);
			$this->check('The transaction is still open', true, $database->inTransaction());
		} finally {
			$database->rollBack();
		}
		$this->check('Session written inside a transaction survives its rollback', 'x|i:2;', $this->read($written));
		$this->check('Session destroyed inside a transaction stays destroyed after its rollback', false, $handler->validateId($destroyed));
	}

	/**
	 * Losing the database connection during a request (i.e. MySQL's wait_timeout) does not lose the session
	 *
	 */
	protected function testLostConnection() {
		$type = $this->wire()->database->dialect()->name();
		if($type === 'sqlite') return;
		$handler = $this->newHandler();
		$database = $this->newDatabase();
		$handler->setDatabase($database);

		$disconnect = function() use($database, $type) {
			$pdo = $this->wire()->database->pdo();
			if($type === 'pgsql') {
				$id = (int) $database->pdo()->query('SELECT pg_backend_pid()')->fetchColumn();
				$pdo->query("SELECT pg_terminate_backend($id)")->fetchAll();
			} else {
				$id = (int) $database->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
				$pdo->exec("KILL $id");
			}
			usleep(200000);
		};

		$id = $this->newId();
		$handler->read($id);
		$disconnect();
		$this->check('Write after the connection is lost', true, @$handler->write($id, 'x|i:3;'));
		$this->check('Session written after the connection is lost', 'x|i:3;', $this->read($id));

		$disconnect();
		$this->check('Read after the connection is lost', 'x|i:3;', @$handler->read($id));

		$disconnect();
		@$handler->destroy($id);
		$this->check('Destroy after the connection is lost', false, $this->handler->validateId($id));
	}

	/**
	 * Start another process that holds the lock for a session
	 *
	 * @param string $id
	 * @param float $seconds
	 * @return resource|null
	 *
	 */
	protected function holdLock($id, $seconds) {
		if(!is_callable('proc_open')) {
			$this->ok('Lock tests skipped: proc_open unavailable');
			return null;
		}
		$index = $this->wire()->config->paths->root . 'index.php';
		$command = [PHP_BINARY, __DIR__ . '/SessionHandlerDB.lock.php', '--session-lock-fixture', $index, $id, (string) $seconds];
		$process = proc_open($command, [1 => ['pipe', 'w']], $this->pipes);
		$this->check('Another process holds the lock', "locked\n", fgets($this->pipes[1]));
		return $process;
	}

	/** Another connection to the site's database */
	protected function newDatabase() {
		$config = clone $this->wire()->config;
		$options = $config->dbOptions;
		$options[\PDO::ATTR_PERSISTENT] = false;
		$config->dbOptions = $options;
		return WireDatabasePDO::getInstance($config);
	}

	/**
	 * Upgrading from version 6 keeps existing sessions
	 *
	 */
	protected function testUpgrade() {
		$database = $this->wire()->database;
		$table = WireTest_SessionHandlerDBHandler::dbTableName;
		// no emoji here, as the version 6 table can't store one when $config->dbCharset is 3-byte utf8
		$data = 'x|O:15:"ProcessWire\\Foo":0:{}y|s:4:"Zoë";';
		$id = $this->newId();
		$query = $database->prepare("INSERT INTO `$table` (id, user_id, pages_id, data) VALUES(:id, 41, 1, :data)");
		$query->execute([':id' => $id, ':data' => $data]);
		$this->check('Version 6 session is readable before the upgrade', $data, $this->read($id));
		$pending = $this->newId();
		$this->handler->write($pending, $data);
		$this->check('Session written before the upgrade is readable', $data, $this->read($pending));
		$this->handler->___upgrade(6, 7);
		$this->check('Version 6 session is kept by the upgrade', $data, $this->read($id));
		$this->check('Session written before the upgrade is kept by it', $data, $this->read($pending));
		$this->check('Other columns are kept by the upgrade', 41, (int) $this->column($id, 'user_id'));
	}

	protected function newHandler() {
		return $this->wire(new WireTest_SessionHandlerDBHandler());
	}

	/** Session ID of given length, in the characters PHP uses for them */
	protected function newId($length = 32) {
		return substr(bin2hex(random_bytes(128)), 0, $length);
	}

	/** Read session data and release the lock that reading obtains */
	protected function read($id) {
		$data = $this->handler->read($id);
		$this->handler->unlock($id);
		return $data;
	}

	protected function column($id, $column) {
		$table = WireTest_SessionHandlerDBHandler::dbTableName;
		$query = $this->wire()->database->prepare("SELECT $column FROM `$table` WHERE id=:id");
		$query->execute([':id' => $id]);
		$value = $query->fetchColumn();
		$query->closeCursor();
		return $value;
	}

	protected function dropTable() {
		$this->wire()->database->exec('DROP TABLE IF EXISTS `' . WireTest_SessionHandlerDBHandler::dbTableName . '`');
	}

	protected function createVersion6Table() {
		$charset = $this->wire()->config->dbCharset;
		$this->wire()->database->exec(
			"CREATE TABLE `" . WireTest_SessionHandlerDBHandler::dbTableName . "` (" .
			"id CHAR(32) NOT NULL, user_id INT UNSIGNED NOT NULL, pages_id INT UNSIGNED NOT NULL, " .
			"data MEDIUMTEXT NOT NULL, ts TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, " .
			"ip INT UNSIGNED NOT NULL DEFAULT 0, ua VARCHAR(250) NOT NULL DEFAULT '', " .
			"PRIMARY KEY (id), INDEX (pages_id), INDEX (user_id), INDEX (ts)) ENGINE=InnoDB DEFAULT CHARSET=$charset"
		);
	}
}
