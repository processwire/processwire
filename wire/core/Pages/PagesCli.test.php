<?php namespace ProcessWire;

/**
 * Read-only tests for the $pages CLI
 *
 */
class WireTest_PagesCli extends WireTest {

	public function execute() {
		$pages = $this->wire()->pages;
		$this->check('Pages supplies CLI commands', true, $pages instanceof CliModule);
		$home = $pages->get('/');
		$info = $this->command([ 'info', '/' ]);
		$this->check('Lookup by path', $home->id, $info['id']);
		$this->check('Lookup by ID', $info, $this->command([ 'info', (string) $home->id ]));
		$this->check('Lookup by selector', $info, $this->command([ 'info', "id=$home->id" ]));
		$this->check('Template name', $home->template->name, $info['template']);
		$this->check('Status names', array_values($home->status(true)), $info['statusNames']);
		$names = [];
		foreach($home->template->fieldgroup as $field) $names[] = $field->name;
		$this->check('Assigned fields', $names, $info['fields']);

		$this->testValues($home);

		$list = $this->command([ 'list' ]);
		$this->check('Default limit', 50, $list['limit']);
		$this->check('Default count uses list visibility', $list['total'], $this->command([ 'count' ])['count']);
		$selector = 'include=all, sort=id';
		$all = $this->command([ 'list', "$selector, limit=2" ]);
		$next = $this->command([ 'list', "$selector, start=1, limit=1" ]);
		$this->check('Total before pagination', $pages->count('include=all'), $next['total']);
		$this->check('Explicit limit', 1, $next['limit']);
		$this->check('Offset', 1, $next['start']);
		$this->check('Second row in ID order', [ $all['pages'][1] ], $next['pages']);
		$this->check('Count by selector', 1, $this->command([ 'count', "id=$home->id, include=all" ])['count']);
		$this->check('Empty result is valid', [], $this->command([ 'list', 'id=0' ])['pages']);

		$children = $this->command([ 'children', '/', 'include=all, limit=5' ]);
		$ids = [];
		foreach($home->children('include=all, limit=5') as $child) $ids[] = $child->id;
		$this->check('Direct children in page order', $ids, array_column($children['pages'], 'id'));
		$this->check('Parent excluded', [], $this->command([ 'children', '/', "id=$home->id" ])['pages']);
		$text = $this->command([ 'list', "$selector, limit=2" ], 0, false);
		$this->check('Space-aligned output', false, strpos($text, "\t"));
		$this->check('Text includes result range', true, strpos($text, "Showing 1-2 of $all[total]") !== false);
		$this->check('Text count', '0', $this->command([ 'count', 'id=0' ], 0, false));

		foreach([
			[ 'unknown' ],
			[ 'get', '0' ],
			[ 'get', '/', '--fields=' ],
			[ 'get', '/', '--fields=id,,title' ],
			[ 'get', '/', '--fields=id', '--fields=name' ],
			[ 'get', '/', '--fields=missing_field_9906' ],
			[ 'get', '/', '--fields=missing_field_9906', '--formatted' ],
			[ 'list', '--fields=id' ],
			[ 'info', '/', '--formatted' ],
			[ 'info' ],
			[ 'info', '0' ],
			[ 'list', '--unknown' ],
			[ 'find', 'id=1', 'extra' ],
			[ 'count', 'invalid selector' ],
			[ 'children', '0' ],
		] as $args) {
			$error = $this->command($args, 1);
			$this->check('Error for ' . implode(' ', $args), 'error', $error['status']);
		}
	}

	protected function testValues(Page $home) {
		$pages = $this->wire()->pages;
		$of = $home->of();
		$raw = $this->command([ 'get', '/' ]);
		$this->check('All raw fields by default', $pages->getRaw($home->id, '', [ 'nulls' => true ]), $raw);
		$selector = "id=$home->id, include=all";
		$this->check('Find defaults to all fields', [ $raw ], $this->command([ 'find', $selector ])['pages']);
		$this->check('Single field retains its key', [ 'id' => $home->id ], $this->command([ 'get', '/', '--fields=id' ]));
		$fields = '--fields=id,title,url';
		$selected = $this->command([ 'get', (string) $home->id, $fields ]);
		$this->check('Only requested fields', [ 'id', 'title', 'url' ], array_keys($selected));
		$this->check('URL', $home->url, $selected['url']);
		$this->check('Find matches get', [ $selected ], $this->command([ 'find', $fields, $selector ])['pages']);
		$this->check('No matches', [], $this->command([ 'find', 'id=0', $fields ])['pages']);
		$sort = 'include=all, sort=-id, start=1, limit=2';
		$result = $this->command([ 'find', $sort, '--fields=id' ]);
		$this->check('Raw selector order', $pages->findIDs($sort), array_column($result['pages'], 'id'));
		$this->check('Raw offset', 1, $result['start']);
		$this->check('Raw total', $pages->count('include=all'), $result['total']);

		$titleType = $this->wire()->fields->get('title')->type;
		$hook = $titleType->addHookAfter('formatValue', function(HookEvent $event) {
			$event->return = 'Formatted title';
		});
		try {
			$formatted = $this->command([ 'get', '/', '--formatted', $fields ]);
			$this->check('Get applies field formatter', 'Formatted title', $formatted['title']);
			$this->check('Find applies field formatter', [ $formatted ], $this->command([ 'find', $selector, $fields, '--formatted' ])['pages']);
			$this->check('Raw title bypasses formatter', $selected, $this->command([ 'get', '/', $fields ]));
		} finally {
			$titleType->removeHook($hook);
		}
		$this->check('Original output formatting restored', $of, $home->of());
	}

	protected function command(array $args, $expected = 0, $json = true) {
		if($json) $args[] = '--json';
		ob_start();
		try {
			$status = $this->wire()->pages->executeCli($args);
		} finally {
			$output = ob_get_clean();
		}
		$this->check('Exit status for pages ' . implode(' ', $args), $expected, $status);
		if(!$json) return $output;
		$data = json_decode($output, true);
		$this->check('Valid JSON', JSON_ERROR_NONE, json_last_error());
		return $data;
	}
}
