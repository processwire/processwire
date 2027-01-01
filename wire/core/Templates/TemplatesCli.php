<?php namespace ProcessWire;

/**
 * ProcessWire Templates CLI
 *
 * #pw-summary Read-only command line commands for inspecting templates, their settings and fields.
 * #pw-body =
 * ~~~~~
 * php index.php templates list
 * php index.php templates list --tag=news --json
 * php index.php templates info home
 * php index.php templates fields home
 * ~~~~~
 * #pw-body
 *
 * ProcessWire 3.x, Copyright 2027 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.280
 *
 */
class TemplatesCli extends Wire implements CliModule {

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
			':description' => 'Inspect templates, settings and field assignments.',
			'list [--tag=news]' => 'List templates and field counts, optionally filtered by tag',
			'info <template>' => 'Show template settings, fieldgroup, field names and page count',
			'fields <template>' => 'List fields and types in template order, marking overrides',
			':note' => 'Use a template name or ID. Append --json for machine-readable output.',
		];
	}

	/**
	 * Execute given command
	 *
	 * #pw-internal
	 *
	 * @param array $args Command line arguments, excluding the `templates` command name
	 * @return int Exit status, 0 for success or 1 for error
	 *
	 */
	public function executeCli(array $args) {
		$json = in_array('--json', $args, true);
		$args = array_values(array_diff($args, [ '--json' ]));
		$command = strtolower(array_shift($args) ?? '');
		$arg = $args[0] ?? '';
		$sanitizer = $this->wire()->sanitizer;

		try {
			if(isset($args[1])) throw new WireException("Unexpected argument for templates $command: $args[1]");
			if($command === 'list') {
				if(isset($args[0]) && strpos($arg, '--tag=') !== 0) throw new WireException("Unexpected argument for templates list: $arg");
				if($arg === '--tag=') throw new WireException('Missing value for --tag');
				$data = $this->listTemplates($arg === '' ? '' : substr($arg, 6));
			} else if($command === 'info' || $command === 'fields') {
				if($arg === '') throw new WireException("Missing required <template> for templates $command");
				if(strpos($arg, '--') === 0) throw new WireException("Unexpected option for templates $command: $arg");
				$template = $sanitizer->templateName($arg) === $arg ? $this->wire()->templates->get($arg) : null;
				if(!$template instanceof Template) throw new WireException("Template not found: $arg");
				$data = $command === 'info' ? $this->info($template) : $this->fields($template);
			} else {
				throw new WireException("Expected templates list, info or fields. Run 'php index.php templates' for help.");
			}
		} catch(WireException $e) {
			$error = $e->getMessage();
			echo $json ? $sanitizer->json([ 'status' => 'error', 'error' => $error ]) : "FAIL: $error";
			return 1;
		}

		if($json || $command === 'info') {
			echo $sanitizer->json($data);
		} else {
			echo $this->renderList($data, $command);
		}
		return 0;
	}

	/**
	 * Get the data for the list command
	 *
	 * @param string $tag Tag to limit the list to, or blank for all
	 * @return array
	 *
	 */
	protected function listTemplates($tag) {
		$list = [];
		foreach($this->wire()->templates as $template) {
			if($tag !== '' && !$template->hasTag($tag)) continue;
			$list[$template->name] = [
				'id' => $template->id,
				'name' => $template->name,
				'label' => $template->label,
				'tags' => array_values($template->getTags()),
				'fieldgroup' => $template->fieldgroup->name,
				'numFields' => count($template->fieldgroup),
			];
		}
		ksort($list);
		return array_values($list);
	}

	/**
	 * Get the data for the info command
	 *
	 * @param Template $template
	 * @return array
	 *
	 */
	protected function info(Template $template) {
		$settings = $template->getTableData();
		$data = $settings['data'];
		unset($settings['data']);
		// omit runtime properties such as _lazy
		foreach($data as $key => $value) {
			if(strpos($key, '_') === 0) unset($data[$key]);
		}
		// keep the readable sort field name rather than its storage ID
		$data['sortfield'] = $template->sortfield;
		$names = [];
		foreach($template->fieldgroup as $field) $names[] = $field->name;
		return [
			'settings' => $settings + $data,
			'fieldgroup' => $template->fieldgroup->name,
			'fields' => $names,
			'numPages' => $this->wire()->templates->getNumPages($template),
		];
	}

	/**
	 * Get the data for the fields command
	 *
	 * @param Template $template
	 * @return array
	 *
	 */
	protected function fields(Template $template) {
		$group = $template->fieldgroup;
		$list = [];
		foreach($group as $field) {
			$list[] = [
				'id' => $field->id,
				'name' => $field->name,
				'type' => (string) $field->type,
				'label' => $group->getFieldContext($field)->label,
				'overrides' => $group->getFieldContextArray($field->id),
			];
		}
		return $list;
	}

	/**
	 * Render the data from a list or fields command as text
	 *
	 * @param array $items
	 * @param string $command Either 'list' or 'fields'
	 * @return string
	 *
	 */
	protected function renderList(array $items, $command) {
		if(!$items) return $command === 'list' ? 'No matching templates.' : 'No fields assigned.';
		$width = 0;
		foreach($items as $item) $width = max($width, strlen($item['name']));
		$lines = [];
		foreach($items as $item) {
			if($command === 'list') {
				$value = $item['numFields'] . ($item['numFields'] === 1 ? ' field' : ' fields');
			} else {
				$value = $item['type'] . ($item['overrides'] ? ' (overrides)' : '');
			}
			$lines[] = str_pad($item['name'], $width + 2) . $value;
		}
		return implode("\n", $lines);
	}
}
