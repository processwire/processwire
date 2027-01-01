<?php namespace ProcessWire;

/**
 * Exercise the Fields CLI through its API variable without saving any settings.
 *
 */
class WireTest_FieldsCli extends WireTest {

	public function execute() {
		$fields = $this->wire()->fields;
		$this->check('FieldsCli is a CliModule', true, $this->wire(new FieldsCli()) instanceof CliModule);
		$this->check('$fields is not a CliModule', false, $fields instanceof CliModule);
		$title = $fields->get('title');
		$rows = explode("\n", $this->command([ 'list' ], 0, false));
		$columns = [];
		foreach($rows as $row) {
			$columns[] = strpos($row, '  Fieldtype');
		}
		$this->check('List separates columns with spaces', false, in_array(false, $columns, true));
		$this->check('Fieldtypes start in the same column', 1, count(array_unique($columns)));

		$type = (string) $title->type;
		$list = $this->command([ 'list', "--type=$type" ]);
		$this->check('Filtered list includes title', true, in_array('title', array_column($list, 'name'), true));
		$this->check('Only the requested class is listed', [ $type ], array_values(array_unique(array_column($list, 'type'))));

		$info = $this->command([ 'info', (string) $title->id ]);
		$this->check('Field ID resolves to title', 'title', $info['settings']['name']);
		$templates = $this->command([ 'templates', 'title' ]);
		$template = $this->wire()->templates->get($templates[0]['id']);
		$this->check('Usage includes a template containing title', true, $template->fieldgroup->hasField($title));

		$group = $template->fieldgroup;
		$original = $group->hasFieldContext($title) ? $group->getFieldContextArray($title->id) : null;
		try {
			$overrides = [ 'label' => 'CLI headline', 'required' => 0 ];
			$group->setFieldContextArray($title->id, $overrides);
			$data = $this->command([ 'info', "--template=$template->name", 'title' ]);
			$this->check('Global settings are unchanged', $info['settings'], $data['settings']);
			$this->check('Raw overrides', $overrides, $data['overrides']);
			$this->check('Effective label', 'CLI headline', $data['effective']['label']);
			$this->check('Effective zero value', 0, $data['effective']['required']);
			$this->check('Runtime context flag excluded', $title->flags, $data['effective']['flags']);
		} finally {
			$group->setFieldContextArray($title->id, $original);
		}

		foreach([
			[ 'unknown' ],
			[ 'list', '--type=' ],
			[ 'list', '--template=home' ],
			[ 'templates' ],
			[ 'info', 'missing-field' ],
			[ 'info', 'title', '--template=missing/template' ],
		] as $args) {
			$error = $this->command($args, 1);
			$this->check('JSON error for ' . implode(' ', $args), 'error', $error['status']);
		}
	}

	protected function command(array $args, $expected = 0, $json = true) {
		if($json) $args[] = '--json';
		ob_start();
		try {
			$status = $this->wire(new FieldsCli())->executeCli($args);
		} finally {
			$output = ob_get_clean();
		}
		$this->check('Exit status for fields ' . implode(' ', $args), $expected, $status);
		if(!$json) return $output;
		$data = json_decode($output, true);
		$this->check('Valid JSON', JSON_ERROR_NONE, json_last_error());
		return $data;
	}
}
