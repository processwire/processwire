<?php namespace ProcessWire;

/**
 * Read-only tests for the $templates CLI
 *
 */
class WireTest_TemplatesCli extends WireTest {

	public function execute() {
		$templates = $this->wire()->templates;
		$this->check('TemplatesCli is a CliModule', true, $this->wire(new TemplatesCli()) instanceof CliModule);
		$this->check('$templates is not a CliModule', false, $templates instanceof CliModule);
		$home = $templates->get('home');
		$list = $this->command([ 'list' ]);
		$names = array_column($list, 'name');
		$sorted = $names;
		sort($sorted, SORT_STRING);
		$this->check('Templates in name order', $sorted, $names);
		$byName = array_column($list, null, 'name');
		$this->check('Home field count', count($home->fieldgroup), $byName['home']['numFields']);
		$this->check('No matching tag', [], $this->command([ 'list', '--tag=invalid tag' ]));
		$plain = $this->command([ 'list' ], 0, false);
		$this->check('List uses spaces for alignment', false, strpos($plain, "\t"));
		$this->check('List includes field counts', 1, preg_match('/^home  +\d+ fields?$/m', $plain));

		$info = $this->command([ 'info', (string) $home->id ]);
		$this->check('Template ID resolves to home', 'home', $info['settings']['name']);
		$this->check('Runtime settings excluded', false, isset($info['settings']['_lazy']));
		$this->check('Fieldgroup name', $home->fieldgroup->name, $info['fieldgroup']);
		$this->check('Page usage', $templates->getNumPages($home), $info['numPages']);
		$names = [];
		foreach($home->fieldgroup as $field) $names[] = $field->name;
		$this->check('Field names in template order', $names, $info['fields']);
		$fields = $this->command([ 'fields', 'home' ]);
		$this->check('Field list matches info', $names, array_column($fields, 'name'));

		$title = $this->wire()->fields->get('title');
		$template = $this->wire()->fields->getTemplates($title)->first();
		$group = $template->fieldgroup;
		$original = $group->hasFieldContext($title) ? $group->getFieldContextArray($title->id) : null;
		try {
			$overrides = [ 'label' => 'CLI headline' ];
			$group->setFieldContextArray($title->id, $overrides);
			$args = [ 'fields', $template->name ];
			$fields = array_column($this->command($args), null, 'name');
			$this->check('Label in context', 'CLI headline', $fields['title']['label']);
			$this->check('Raw field overrides', $overrides, $fields['title']['overrides']);
			$this->check('Text marks overrides', true, strpos($this->command($args, 0, false), ' (overrides)') !== false);
		} finally {
			$group->setFieldContextArray($title->id, $original);
		}

		foreach([
			[ 'unknown' ],
			[ 'list', '--tag=' ],
			[ 'list', '--unknown' ],
			[ 'info' ],
			[ 'info', 'home', 'extra' ],
			[ 'fields', 'missing/template' ],
		] as $args) {
			$error = $this->command($args, 1);
			$this->check('Error for ' . implode(' ', $args), 'error', $error['status']);
		}
	}

	protected function command(array $args, $expected = 0, $json = true) {
		if($json) $args[] = '--json';
		ob_start();
		try {
			$status = $this->wire(new TemplatesCli())->executeCli($args);
		} finally {
			$output = ob_get_clean();
		}
		$this->check('Exit status for templates ' . implode(' ', $args), $expected, $status);
		if(!$json) return $output;
		$data = json_decode($output, true);
		$this->check('Valid JSON', JSON_ERROR_NONE, json_last_error());
		return $data;
	}
}
