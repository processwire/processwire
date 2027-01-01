<?php namespace ProcessWire;

/**
 * Read-only CLI commands for $fields
 *
 */
class FieldsCli {

	/** @var Fields */
	protected $fields;

	public function __construct(Fields $fields) {
		$this->fields = $fields;
	}

	/** @return array */
	public function getCliCommands() {
		return [
			':description' => 'Inspect fields and template usage without changing settings.',
			'list [--type=FieldtypeImage]' => 'List fields, optionally filtered by Fieldtype class',
			'info <field> [--template=home]' => 'Show field settings and optionally template overrides and effective settings',
			'templates <field>' => 'List templates using the field',
			':note' => 'Use a field name or ID. Append --json for machine-readable output.',
		];
	}

	/**
	 * @param array $args
	 * @return int
	 */
	public function executeCli(array $args) {
		$json = in_array('--json', $args, true);
		$sanitizer = $this->fields->wire()->sanitizer;
		$command = strtolower(array_shift($args) ?? '');

		try {
			list($name, $value) = $this->parseArgs($command, $args);
			if($command === 'list') {
				$data = $this->listFields($value);
			} else {
				$field = $sanitizer->fieldName($name) === $name ? $this->fields->get($name) : null;
				if(!$field instanceof Field) throw new WireException("Field not found: $name");
				if($command === 'info') {
					$data = $this->info($field, $value);
				} else {
					$data = [];
					foreach($this->fields->getTemplates($field) as $template) {
						$data[] = [ 'id' => $template->id, 'name' => $template->name ];
					}
				}
			}
		} catch(WireException $e) {
			$error = $e->getMessage();
			echo $json ? $sanitizer->json([ 'status' => 'error', 'error' => $error ]) : "FAIL: $error";
			return 1;
		}

		if($json) {
			echo $sanitizer->json($data);
		} else if($command === 'info') {
			$lines = [];
			foreach($data as $key => $item) {
				$lines[] = ucfirst($key) . ': ' . (is_array($item) ? $sanitizer->json($item) : $item);
			}
			echo implode("\n", $lines);
		} else if($command === 'list') {
			$width = 0;
			foreach($data as $item) {
				$width = max($width, strlen($item['name']));
			}
			$lines = [];
			foreach($data as $item) {
				$lines[] = str_pad($item['name'], $width + 2) . $item['type'];
			}
			echo $lines ? implode("\n", $lines) : "No matching fields.";
		} else {
			echo $data ? implode("\n", array_column($data, 'name')) : "No templates use this field.";
		}
		return 0;
	}

	/**
	 * Get the field argument and optional filter or template value.
	 *
	 * @param string $command
	 * @param array $args
	 * @return array
	 * @throws WireException
	 */
	protected function parseArgs($command, array $args) {
		$options = [ 'list' => '--type=', 'info' => '--template=', 'templates' => '' ];
		if(!isset($options[$command])) {
			throw new WireException("Expected fields list, info or templates. Run 'php index.php fields' for help.");
		}
		$prefix = $options[$command];
		$value = '';
		$name = '';
		foreach($args as $arg) {
			if($arg === '--json') continue;
			if($prefix && strpos($arg, $prefix) === 0 && $value === '') {
				$value = substr($arg, strlen($prefix));
				if($value === '') throw new WireException("Missing value for $prefix");
			} else if($command !== 'list' && $name === '' && strpos($arg, '-') !== 0) {
				$name = $arg;
			} else {
				throw new WireException("Unexpected argument for fields $command: $arg");
			}
		}
		if($command !== 'list' && $name === '') throw new WireException("Missing required <field> for fields $command");
		return [ $name, $value ];
	}

	/**
	 * @param string $type
	 * @return array
	 */
	protected function listFields($type) {
		// Fieldtypes::get() could install a module, so only check installed classes.
		if($type !== '' && (!preg_match('/^Fieldtype\w+$/D', $type) || !$this->fields->wire()->modules->isInstalled($type))) {
			throw new WireException("Unknown Fieldtype class: $type");
		}
		$list = [];
		foreach($this->fields as $field) {
			$class = (string) $field->type;
			if($type !== '' && $class !== $type) continue;
			$list[$field->name] = [
				'id' => $field->id,
				'name' => $field->name,
				'type' => $class,
				'label' => $field->label,
			];
		}
		ksort($list);
		return array_values($list);
	}

	/**
	 * @param Field $field
	 * @param string $name Template name or ID
	 * @return array
	 */
	protected function info(Field $field, $name) {
		$data = [ 'settings' => $this->settings($field) ];
		if($name === '') return $data;

		$wire = $this->fields->wire();
		$template = $wire->sanitizer->templateName($name) === $name ? $wire->templates->get($name) : null;
		if(!$template instanceof Template) throw new WireException("Template not found: $name");
		$group = $template->fieldgroup;
		$context = $group->getFieldContext($field);
		if(!$context) throw new WireException("Template $name does not use field $field");
		$data['template'] = $template->name;
		$data['overrides'] = $group->getFieldContextArray($field->id);
		$data['effective'] = $this->settings($context);
		return $data;
	}

	/**
	 * Flatten stored settings, omitting the runtime context flag.
	 *
	 * @param Field $field
	 * @return array
	 */
	protected function settings(Field $field) {
		$settings = $field->getTableData();
		$data = $settings['data'];
		unset($settings['data']);
		$settings['type'] = (string) $settings['type'];
		$settings['flags'] &= ~Field::flagFieldgroupContext;
		return $settings + $data;
	}
}
