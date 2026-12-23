<?php namespace ProcessWire;

/**
 * SessionHandlerDB with its own table, for SessionHandlerDB.test.php
 *
 */
class WireTest_SessionHandlerDBHandler extends SessionHandlerDB {

	const dbTableName = 'wiretest_sessions';

	/** Release the lock that read() obtained, without writing */
	public function unlock($id) {
		$query = $this->database->prepare('DO RELEASE_LOCK(:id)');
		$query->bindValue(':id', $this->lockName($id));
		$this->database->execute($query);
		$query->closeCursor();
	}
}
