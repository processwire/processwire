<?php namespace ProcessWire;

/**
 * Tests for the logs CLI (WireLogCli)
 *
 */
class WireTest_WireLogCli extends WireTest {

	/**
	 * Name of log created for this test
	 *
	 * @var string
	 *
	 */
	protected $logName = 'wire-test-log-cli';

	public function execute() {
		$log = $this->wire()->log;
		$name = $this->logName;

		$this->check('WireLogCli is a CliModule', true, $this->wire(new WireLogCli()) instanceof CliModule);

		$log->delete($name);
		$log->save($name, 'First entry apple');
		$log->save($name, 'Second entry banana');
		$log->save($name, 'Third entry apple');

		$list = $this->command([ 'list' ]);
		$names = array_column($list['logs'], 'name');
		$this->check('list includes the test log', true, in_array($name, $names, true));
		$modified = array_column($list['logs'], 'modified');
		$sorted = $modified;
		rsort($sorted);
		$this->check('list is most recently modified first', $sorted, $modified);

		$this->check('count returns number of entries', 3, $this->command([ 'count', $name ])['count']);

		$data = $this->command([ 'get', $name ]);
		$this->check('get returns all entries', 3, count($data['entries']));
		$this->check('get returns newest entry first', 'Third entry apple', $data['entries'][0]['text']);
		$this->check('get has default limit', 20, $data['limit']);
		$this->check('entries have date, user, url and text', [ 'date', 'user', 'url', 'text' ], array_keys($data['entries'][0]));

		$data = $this->command([ 'get', $name, '--limit=2' ]);
		$this->check('--limit limits entries', 2, count($data['entries']));

		$data = $this->command([ 'get', $name, '--find=banana' ]);
		$this->check('--find matches text', [ 'Second entry banana' ], array_column($data['entries'], 'text'));

		$data = $this->command([ 'get', $name, '--since=1h' ]);
		$this->check('--since=1h includes recent entries', 3, count($data['entries']));

		$data = $this->command([ 'get', $name, '--until=1h' ]);
		$this->check('--until=1h excludes recent entries', 0, count($data['entries']));

		$data = $this->command([ 'get', $name, '--since=' . date('Y-m-d', time() - 86400) ]);
		$this->check('--since accepts a date', 3, count($data['entries']));

		$this->command([ 'get' ], 1);
		$this->command([ 'get', 'wire-test-log-cli-does-not-exist' ], 1);
		$this->command([ 'get', '../config' ], 1);
		$this->command([ 'get', $name, '--limit=0' ], 1);
		$this->command([ 'get', $name, '--since=nonsense-time' ], 1);
		$this->command([ 'get', $name, '--nope=1' ], 1);
		$this->command([ 'list', $name ], 1);
		$this->command([ 'delete', $name ], 1);

		$this->check('commands do not change the log', 3, $log->getTotalEntries($name));
	}

	public function finish() {
		$this->wire()->log->delete($this->logName);
	}

	/**
	 * Run a logs command with --json and return the decoded output
	 *
	 * @param array $args
	 * @param int $expected Expected exit status
	 * @return array
	 *
	 */
	protected function command(array $args, $expected = 0) {
		$args[] = '--json';
		ob_start();
		try {
			$status = $this->wire(new WireLogCli())->executeCli($args);
		} finally {
			$output = ob_get_clean();
		}
		$this->check('logs ' . implode(' ', $args), $expected, $status);
		$data = json_decode($output, true);
		$this->check('Valid JSON', JSON_ERROR_NONE, json_last_error());
		if($expected) $this->check('JSON error', 'error', $data['status']);
		return $data;
	}
}
