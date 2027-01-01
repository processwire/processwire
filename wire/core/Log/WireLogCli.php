<?php namespace ProcessWire;

/**
 * ProcessWire Log CLI
 *
 * #pw-summary Read-only command line commands for reading the log files that $log manages.
 * #pw-body =
 * ~~~~~
 * php index.php logs list
 * php index.php logs get errors
 * php index.php logs get errors --since=1h --find=Exception --limit=50 --json
 * php index.php logs count errors
 * ~~~~~
 * #pw-body
 *
 * ProcessWire 3.x, Copyright 2027 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.280
 *
 */
class WireLogCli extends Wire implements CliModule {

	/**
	 * Default number of entries that the get command returns
	 *
	 * @var int
	 *
	 */
	protected $defaultLimit = 20;

	/**
	 * Get array of allowed commands
	 *
	 * #pw-internal
	 *
	 * @return array
	 *
	 */
	public function getCliCommands() {
		return [
			':description' => 'Read ProcessWire log files without changing them.',
			'list' => 'List logs, most recently modified first',
			'get <log> [--limit=20] [--since=1h] [--until=<time>] [--find=<text>]' => 'Show entries, newest first',
			'count <log>' => 'Count the entries in a log',
			':note' => [
				'Use a log name from the list command for <log>, i.e. errors, exceptions or messages.',
				'--since and --until accept an amount of time ago (30s, 15m, 1h, 2d, 1w) or a date/time',
				"such as '2027-01-01' or '2027-01-01 14:30'. --find matches text anywhere in an entry.",
				'Append --json for JSON output.',
			],
		];
	}

	/**
	 * Execute given command
	 *
	 * #pw-internal
	 *
	 * @param array $args Command line arguments, excluding the `logs` command name
	 * @return int Exit status, 0 for success or 1 for error
	 *
	 */
	public function executeCli(array $args) {
		$json = in_array('--json', $args, true);
		$args = array_values(array_diff($args, [ '--json' ]));
		$command = strtolower(array_shift($args) ?? '');
		$sanitizer = $this->wire()->sanitizer;

		try {
			$data = $this->run($command, $args);
		} catch(WireException $e) {
			$error = $e->getMessage();
			echo $json ? $sanitizer->json([ 'status' => 'error', 'error' => $error ]) : "FAIL: $error";
			return 1;
		}

		if($json) {
			echo $sanitizer->json($data);
		} else if($command === 'count') {
			echo $data['count'];
		} else if($command === 'list') {
			echo $this->renderList($data);
		} else {
			echo $this->renderEntries($data);
		}

		return 0;
	}

	/**
	 * Run a command and return its data
	 *
	 * @param string $command
	 * @param array $args Arguments following the command, without `--json`
	 * @return array
	 * @throws WireException
	 *
	 */
	protected function run($command, array $args) {
		$log = $this->wire()->log;
		$options = [ 'limit' => $this->defaultLimit, 'since' => '', 'until' => '', 'find' => '' ];
		$name = '';

		if(!in_array($command, [ 'list', 'get', 'count' ], true)) {
			throw new WireException("Expected logs list, get or count. Run 'php index.php logs' for help.");
		}

		foreach($args as $arg) {
			$option = '';
			$value = '';
			if(strpos($arg, '--') === 0) {
				$option = substr($arg, 2);
				if(strpos($option, '=') !== false) list($option, $value) = explode('=', $option, 2);
			}
			if($command === 'get' && $option !== '' && isset($options[$option])) {
				if($value === '') throw new WireException("Missing value for --$option");
				$options[$option] = $value;
			} else if($command !== 'list' && $option === '' && $name === '') {
				$name = $arg;
			} else {
				throw new WireException("Unexpected argument for logs $command: $arg");
			}
		}

		if($command === 'list') {
			$logs = [];
			$infos = array_values($log->getLogs(true));
			// logs modified in the same second are not always returned newest first, so sort them here
			usort($infos, function($a, $b) {
				if($a['modified'] === $b['modified']) return strcmp($a['name'], $b['name']);
				return $a['modified'] < $b['modified'] ? 1 : -1;
			});
			foreach($infos as $info) {
				$logs[] = [
					'name' => $info['name'],
					'modified' => date('Y-m-d H:i:s', $info['modified']),
					'size' => $info['size'],
				];
			}
			return [ 'logs' => $logs ];
		}

		if($name === '') throw new WireException("Missing required <log> for logs $command");
		if($this->wire()->sanitizer->pageName($name) !== $name || !$log->exists($name)) {
			throw new WireException("Log not found: $name. Run 'php index.php logs list' for log names.");
		}

		if($command === 'count') return [ 'name' => $name, 'count' => $log->getTotalEntries($name) ];

		$limit = (int) $options['limit'];
		if($limit < 1 || (string) $limit !== (string) $options['limit']) {
			throw new WireException('Expected a number of 1 or more for --limit');
		}

		$find = [ 'limit' => $limit, 'pageNum' => 1 ];
		if($options['find'] !== '') $find['text'] = $options['find'];
		if($options['since'] !== '') $find['dateFrom'] = $this->parseTime($options['since'], 'since');
		if($options['until'] !== '') {
			$find['dateTo'] = $this->parseTime($options['until'], 'until');
			// FileLog applies a date range only when it has both ends
			if(empty($find['dateFrom'])) $find['dateFrom'] = 1;
		}

		$entries = [];
		foreach($log->getEntries($name, $find) as $entry) {
			$entries[] = [
				'date' => (string) $entry['date'],
				'user' => (string) $entry['user'],
				'url' => (string) $entry['url'],
				'text' => (string) $entry['text'],
			];
		}

		return [ 'name' => $name, 'limit' => $limit, 'entries' => $entries ];
	}

	/**
	 * Convert a --since or --until value to a unix timestamp
	 *
	 * @param string $value Amount of time ago such as `15m`, `1h` or `2d`, or a date/time string
	 * @param string $option Name of the option, for the error message
	 * @return int
	 * @throws WireException
	 *
	 */
	protected function parseTime($value, $option) {
		$units = [ 's' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800 ];
		if(preg_match('/^(\d+)([smhdw])$/', $value, $matches)) {
			return time() - ((int) $matches[1]) * $units[$matches[2]];
		}
		$time = ctype_digit($value) ? false : strtotime($value);
		if($time === false) {
			throw new WireException("Expected a time like 1h, 2d or '2027-01-01 14:30' for --$option");
		}
		return $time;
	}

	/**
	 * Render the data from the list command as text
	 *
	 * @param array $data
	 * @return string
	 *
	 */
	protected function renderList(array $data) {
		if(!$data['logs']) return 'No logs.';
		$width = 0;
		foreach($data['logs'] as $item) $width = max($width, strlen($item['name']));
		$lines = [];
		foreach($data['logs'] as $item) {
			$lines[] = str_pad($item['name'], $width + 2) . $item['modified'] . '  ' . wireBytesStr($item['size']);
		}
		return implode("\n", $lines);
	}

	/**
	 * Render the data from the get command as text
	 *
	 * @param array $data
	 * @return string
	 *
	 */
	protected function renderEntries(array $data) {
		if(!$data['entries']) return 'No matching entries.';
		$lines = [];
		foreach($data['entries'] as $entry) {
			$lines[] = trim("$entry[date]\t$entry[user]\t$entry[url]") . "\n  $entry[text]";
		}
		return implode("\n", $lines);
	}
}
