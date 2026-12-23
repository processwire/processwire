<?php namespace ProcessWire;

/**
 * Tests for WireSessionHandler
 *
 */
class WireTest_WireSessionHandler extends WireTest {

	public function execute() {
		if(!is_callable('proc_open')) {
			$this->ok('Session shutdown tests skipped: proc_open unavailable');
			return;
		}
		$saved = "early|i:1;late|i:1;\n";
		$this->check('Session changes in a later shutdown function are saved', $saved, $this->runCase('shutdown'));
		$this->check('They are saved when that function calls exit', $saved, $this->runCase('exit'));
		$this->check('They are saved after a fatal error', $saved, $this->runCase('fatal'));
		$this->check('A session closed manually is saved once, without later changes', "early|i:1;\n", $this->runCase('close'));
	}

	/**
	 * Get the session data written by a separate process
	 *
	 * @param string $case
	 * @return string
	 *
	 */
	protected function runCase($case) {
		$command = [PHP_BINARY, __DIR__ . '/WireSessionHandler.fixture.php', '--session-handler-fixture', $case];
		$process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		proc_close($process);
		return $output;
	}
}
