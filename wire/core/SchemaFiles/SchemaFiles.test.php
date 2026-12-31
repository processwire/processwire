<?php namespace ProcessWire;

/**
 * Tests for SchemaFiles (experimental feature)
 *
 * Uses a temporary schema directory under /site/assets/cache/, never /site/schema/, and a state
 * table of its own, never the schema_state table. An installation that uses schema files has
 * state there, and with that state every one of its fields and templates would look to these
 * tests like an item whose file was removed, which the delete tests would then delete.
 *
 */
class WireTest_SchemaFiles extends WireTest {

	protected $prefix = WireTests::fieldPrefix . 'schema_';
	protected $path = '';
	protected $configBefore = null;
	protected $stateTable = 'schema_state_wire_test';

	/** @var SchemaFiles */
	protected $schema;

	public function init() {
		$config = $this->wire()->config;
		$this->path = $config->paths->cache . 'WireTestSchemaFiles/';
		$this->configBefore = $config->schemaFiles;
		$config->schemaFiles = [ 'enabled' => true, 'mode' => 'dev', 'path' => $this->path, 'stateTable' => $this->stateTable ];
		$this->schema = $this->wire(new SchemaFiles());
		SchemaFiles::hooksOnly($this->schema);
		$this->cleanup();
	}

	public function execute() {
		$this->testFile();
		$this->testExport();
		$this->testApply();
		$this->testConflict();
		$this->testClone();
		$this->testWriteBack();
		$this->testOptions();
		$this->testRepeater();
		$this->testCustomFields();
		$this->testDelete();
		$this->testTemplates();
		$this->testTemplateWriteBack();
		$this->testTemplateDelete();
		$this->testLock();
		$this->testNames();
		$this->testUnreadable();
		$this->testPagePath();
		$this->testCli();
	}

	/**
	 * Output and exit status of the commands
	 *
	 */
	protected function testCli() {
		$p = $this->prefix;
		$cli = function(array $args) {
			ob_start();
			$exit = $this->schema->executeCli($args);
			return [ $exit, ob_get_clean() ];
		};
		$path = $this->file('cli');
		$this->schema->file()->write($path, [ 'name' => "{$p}cli", 'type' => 'FieldtypeText', 'label' => 'CLI' ]);

		list($exit, $out) = $cli([ 'diff', "{$p}cli" ]);
		$this->check('cli: diff names an item that only has a file', [ 0, true ], [ $exit, strpos($out, "field {$p}cli [new]\n  file only") === 0 ]);
		list($exit, $out) = $cli([ 'apply', "{$p}cli" ]);
		$this->check('cli: apply exits with 0', [ 0, true ], [ $exit, strpos($out, 'created') === 0 ]);
		list($exit, $out) = $cli([ 'diff', "{$p}cli" ]);
		$this->check('cli: diff of a synced item', [ 0, 'No differences' ], [ $exit, $out ]);
		list($exit) = $cli([ 'apply', "{$p}nosuch" ]);
		$this->check('cli: unknown name exits with 1', 1, $exit);

		$good = file_get_contents($path);
		file_put_contents($path, "<<<<<<< HEAD\n$good");
		list($exit, $out) = $cli([ 'diff', "{$p}cli" ]);
		$this->check('cli: diff names a file that cannot be read', true, strpos($out, 'file cannot be read') !== false);
		$exits = [];
		foreach([ 'status', 'apply', 'lint' ] as $command) {
			list($exit) = $cli([ $command ]);
			$exits[] = $exit;
		}
		$this->check('cli: status, apply and lint exit with 1 while a file cannot be read', [ 1, 1, 1 ], $exits);
		file_put_contents($path, $good);

		$fp = fopen($this->schema->lockFile(), 'c');
		flock($fp, LOCK_EX | LOCK_NB);
		list($exit) = $cli([ 'apply' ]);
		flock($fp, LOCK_UN);
		fclose($fp);
		$this->check('cli: apply exits with 2 when another apply has the lock', 2, $exit);
		list($exit) = $cli([ 'bogus' ]);
		$this->check('cli: unknown command exits with 1', 1, $exit);

		// settings: what the array does not have is the default, and true is enabled with the defaults
		$config = $this->wire()->config;
		$settings = $config->schemaFiles;
		$get = function() {
			return [ $this->schema->enabled(), $this->schema->getSetting('writeBack'), $this->schema->getSetting('path'), $this->schema->getSetting('nope') ];
		};
		$config->schemaFiles = true;
		$this->check('settings: true is enabled with defaults', [ true, false, '', null ], $get());
		$config->schemaFiles = [ 'writeBack' => true ];
		$this->check('settings: not enabled unless it says so', [ false, true, '', null ], $get());
		$config->schemaFiles = false;
		$this->check('settings: false is disabled', [ false, false, '', null ], $get());
		// the mode says whether files are written, unless writeBack says otherwise
		$mode = function($settings) use($config) {
			$config->schemaFiles = $settings;
			return $this->schema->getSetting('mode') . ' ' . ($this->schema->getSetting('writeBack') ? 'writes' : 'reads');
		};
		$this->check('mode: live unless it says dev', 'live reads', $mode([ 'enabled' => true ]));
		$this->check('mode: dev writes files', 'dev writes', $mode([ 'enabled' => true, 'mode' => 'dev' ]));
		$this->check('mode: live reads files', 'live reads', $mode([ 'enabled' => true, 'mode' => 'live' ]));
		$this->check('mode: an unknown one is live', 'live reads', $mode([ 'enabled' => true, 'mode' => 'development' ]));
		$this->check('mode: writeBack overrides it', 'live writes', $mode([ 'mode' => 'live', 'writeBack' => true ]));
		$this->check('mode: writeBack false overrides dev', 'dev reads', $mode([ 'mode' => 'dev', 'writeBack' => false ]));
		$this->check('mode: writeBack alone implies the mode', 'dev writes', $mode([ 'writeBack' => true ]));
		$config->schemaFiles = $settings;
	}

	/**
	 * A file that cannot be read never leads to a delete
	 *
	 */
	protected function testUnreadable() {
		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$file = $this->schema->file();
		$p = $this->prefix;
		$all = [ 'allowDelete' => true, 'allowDestructive' => true, 'force' => true ];

		$file->write($this->file('bad_a'), [ 'name' => "{$p}bad_a", 'type' => 'FieldtypeText', 'label' => 'A' ]);
		$file->write($this->file('bad_b'), [ 'name' => "{$p}bad_b", 'type' => 'FieldtypeText', 'label' => 'B' ]);
		$templatePath = $this->schema->path('templates') . "{$p}bad.php";
		$file->write($templatePath, [ 'name' => "{$p}bad", 'fields' => [ 'title', "{$p}bad_b" ] ]);
		$this->schema->apply();
		$this->check('unreadable: set up', [ true, true, true ], [
			$fields->get("{$p}bad_a") instanceof Field, $fields->get("{$p}bad_b") instanceof Field, $templates->get("{$p}bad") instanceof Template,
		]);

		// as a merge leaves it
		$good = file_get_contents($this->file('bad_a'));
		file_put_contents($this->file('bad_a'), "<<<<<<< HEAD\n$good=======\n$good>>>>>>> other\n");
		$results = $this->schema->apply($all + [ 'dryRun' => true ]);
		$this->check('unreadable: dry run does not offer to delete the field of a file that cannot be read', false, strpos(json_encode($results), 'would delete'));
		$results = $this->schema->apply($all);
		$this->check('unreadable: its field is not deleted', [ true, false ], [ $fields->get("{$p}bad_a") instanceof Field, strpos(json_encode($results), '"deleted"') ]);

		// nor is anything else while the file is in that state: it might be the file that lists the other item
		unlink($this->file('bad_b'));
		file_put_contents($templatePath, "<<<<<<< HEAD\n" . file_get_contents($templatePath));
		$results = $this->schema->apply($all);
		$this->check('unreadable: nothing else is deleted either', [ true, true, true ], [
			$fields->get("{$p}bad_b") instanceof Field, $templates->get("{$p}bad") instanceof Template,
			strpos($this->action($results, 'bad_b'), 'blocked: not deleted while a schema file cannot be read') === 0,
		]);

		// once the files can be read again, deletes work as before
		file_put_contents($this->file('bad_a'), $good);
		unlink($templatePath);
		$results = $this->schema->apply($all);
		$this->check('unreadable: deletes resume when every file can be read', [ true, null, null ], [
			$fields->get("{$p}bad_a") instanceof Field, $fields->get("{$p}bad_b"), $templates->get("{$p}bad"),
		]);
	}

	/**
	 * A page is found by its whole path only
	 *
	 */
	protected function testPagePath() {
		$fields = $this->wire()->fields;
		$p = $this->prefix;
		$home = $this->wire()->pages->get('/');
		$child = $home->children('include=all')->first();
		$segment = $child->name;

		$this->check('page path: there is a page to mistake it for', true, $child->id > 0);
		$data = [ 'name' => "{$p}path", 'type' => 'FieldtypePage', 'label' => 'Path', 'parent_id' => "/no/such/$segment/" ];
		$this->schema->file()->write($this->file('path'), $data);
		$results = $this->schema->apply();
		$this->check('page path: a path that does not exist blocks the file', [ true, null ], [
			strpos($this->action($results, 'path'), 'blocked') === 0, $fields->get("{$p}path"),
		]);
		$languages = $this->wire()->languages;
		if($languages) $languages->setDefault();
		$data['parent_id'] = $child->path();
		if($languages) $languages->unsetDefault();
		$this->schema->file()->write($this->file('path'), $data);
		$this->schema->apply();
		$field = $fields->get("{$p}path");
		$this->check('page path: the path of a page is found', $child->id, $field ? (int) $field->parent_id : 0);
	}

	/**
	 * Names that select what a command is for
	 *
	 */
	protected function testNames() {
		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$name = $this->prefix . 'names';

		// a field and a template of the same name
		$field = $fields->newField('FieldtypeText', $name, 'Names');
		$fields->save($field);
		$template = $templates->add($name);
		$kinds = function(array $results) use($name) {
			$kinds = [];
			foreach($results as $result) {
				if($result['name'] === $name && $result['action'] !== 'skipped') $kinds[] = $result['kind'];
			}
			sort($kinds);
			return implode(',', $kinds);
		};
		$skipped = function(array $results) {
			$out = [];
			foreach($results as $result) {
				if($result['action'] === 'skipped') $out[] = "$result[kind] $result[name]: $result[note]";
			}
			return $out;
		};

		$this->check('names: a name is the field and the template', 'field,template', $kinds($this->schema->export([ $name ])));
		$this->check('names: field:name is only the field', 'field', $kinds($this->schema->export([ "field:$name" ])));
		$this->check('names: template:name is only the template', 'template', $kinds($this->schema->export([ "template:$name" ])));
		$results = $this->schema->export([ 'templates' ]);
		$other = 0;
		foreach($results as $result) if($result['kind'] !== 'template') $other++;
		$this->check('names: "templates" is all templates and nothing else', [ 'template', 0, [] ], [ $kinds($results), $other, $skipped($results) ]);
		$this->check('names: unknown names are reported by export', [ 'name nosuch: no such field or template', 'template nosuch: no such template' ], $skipped($this->schema->export([ 'nosuch', 'template:nosuch' ])));

		$file = $this->schema->file();
		foreach([ 'fields' => 'field', 'templates' => 'template' ] as $dir => $kind) {
			$path = $this->schema->path($dir) . "$name.php";
			$data = $file->read($path);
			$data['label'] = 'Names changed';
			$file->write($path, $data);
		}
		$dry = [ 'dryRun' => true ];
		$this->check('names: apply by name', 'field,template', $kinds($this->schema->apply($dry + [ 'names' => [ $name ] ])));
		$this->check('names: apply one kind of a name', 'template', $kinds($this->schema->apply($dry + [ 'names' => [ "template:$name" ] ])));
		$this->check('names: apply all fields', 'field', $kinds($this->schema->apply($dry + [ 'names' => [ 'fields' ] ])));
		$this->check('names: apply all templates and one field', 'field,template', $kinds($this->schema->apply($dry + [ 'names' => [ 'templates', "field:$name" ] ])));
		$results = $this->schema->apply($dry + [ 'names' => [ 'nosuch', "field:$name" ] ]);
		$this->check('names: unknown names are reported by apply', [ 'field', [ 'name nosuch: no such field or template' ] ], [ $kinds($results), $skipped($results) ]);
		$results = $this->schema->apply([ 'names' => [ 'nosuch' ] ]);
		$this->check('names: and nothing else is applied', [ 1, 'Names' ], [ count($results), $fields->get($name)->label ]);
	}

	/**
	 * Only one apply at a time
	 *
	 */
	protected function testLock() {
		$fields = $this->wire()->fields;
		$name = $this->prefix . 'lock';
		$path = $this->schema->path('fields') . "$name.php";
		$this->schema->file()->write($path, [ 'name' => $name, 'type' => 'FieldtypeText', 'label' => 'Lock' ]);
		$lockFile = $this->schema->lockFile();

		// stand in for another process: a lock on a handle of its own shuts out even this process
		$fp = fopen($lockFile, 'c');
		$this->check('lock: test holds the lock', true, flock($fp, LOCK_EX | LOCK_NB));

		$results = $this->schema->apply();
		$this->check('lock: apply does nothing while another holds the lock', [ 1, 'locked', null ], [
			count($results), $results[0]['action'], $fields->get($name),
		]);
		$this->check('lock: dry run needs no lock', 'would create', $this->action($this->schema->apply([ 'dryRun' => true ]), 'lock'));
		$start = microtime(true);
		$results = $this->schema->apply([ 'wait' => 1 ]);
		$this->check('lock: waits as long as asked, then gives up', [ 'locked', true ], [ $results[0]['action'], microtime(true) - $start >= 1 ]);

		flock($fp, LOCK_UN);
		$this->check('lock: applies once the lock is free', 'created', $this->action($this->schema->apply(), 'lock'));
		$this->check('lock: released after apply', true, flock($fp, LOCK_EX | LOCK_NB));
		flock($fp, LOCK_UN);

		// an apply that fails part way releases it as well
		$this->schema->file()->write($path, [ 'name' => $name, 'type' => 'FieldtypeText', 'label' => 'Lock 2' ]);
		$hook = $this->wire()->addHookBefore('Fields::save', function() { throw new \RuntimeException('stop'); });
		$result = $this->action($this->schema->apply(), 'lock');
		$this->wire()->removeHook($hook);
		$this->check('lock: a save that fails is reported', 'blocked: stop', $result);
		$this->check('lock: released after an apply that failed', true, flock($fp, LOCK_EX | LOCK_NB));
		flock($fp, LOCK_UN);
		fclose($fp);
		$label = function() use($name) {
			$query = $this->wire()->database->prepare('SELECT label FROM fields WHERE name=:name');
			$query->execute([ ':name' => $name ]);
			return $query->fetchColumn();
		};
		$this->check('lock: and is not taken for applied', 'Lock', $label());
		$this->check('lock: applies afterwards', [ 'updated', 'Lock 2', [] ], [ $this->action($this->schema->apply(), 'lock'), $label(), $this->schema->apply() ]);
	}

	public function finish() {
		$this->schema->removeHooks();
		SchemaFiles::hooksOnly(null);
		$this->cleanup();
		$this->wire()->config->schemaFiles = $this->configBefore;
	}

	protected function cleanup() {
		$fields = $this->wire()->fields;
		$database = $this->wire()->database;
		$templates = $this->wire()->templates;
		$names = [];
		foreach($templates as $template) {
			$name = preg_replace('/^field-(x-)?/', '', $template->name);
			if(strpos($name, $this->prefix) === 0) $names[] = $template->name;
		}
		foreach($names as $name) {
			$template = $templates->get($name);
			foreach($this->wire()->pages->find("template=$name, include=all") as $page) $page->delete(true);
			$fieldgroup = $template->fieldgroup;
			$templates->delete($template);
			// a fieldgroup under another name stays behind when its last template goes
			if($fieldgroup && $fieldgroup->name !== $name && !count($fieldgroup->getTemplates())) $this->wire()->fieldgroups->delete($fieldgroup);
		}
		$items = [];
		foreach($fields->getAll() as $field) {
			if(strpos($field->name, $this->prefix) !== 0) continue;
			// repeaters first, since they contain other fields
			if(wireInstanceOf($field->type, 'FieldtypeRepeater')) array_unshift($items, $field); else $items[] = $field;
		}
		foreach($items as $field) {
			foreach($field->getFieldgroups() as $fieldgroup) {
				$fieldgroup->remove($field);
				$fieldgroup->save();
			}
			$fields->delete($field);
		}
		if(is_dir($this->path)) $this->wire()->files->rmdir($this->path, true);
		if($database->tableExists($this->stateTable)) $database->exec("DROP TABLE `$this->stateTable`");
	}

	protected function file($name) {
		return $this->schema->path('fields') . "$this->prefix$name.php";
	}

	protected function tfile($name) {
		return $this->schema->path('templates') . "$this->prefix$name.php";
	}

	protected function status($name) {
		foreach($this->schema->getItems() as $item) {
			if($item['name'] === $this->prefix . $name) return $item['status'];
		}
		return '';
	}

	protected function action(array $results, $name) {
		foreach($results as $result) {
			if($result['name'] === $this->prefix . $name) return $result['action'] . ($result['note'] !== '' ? ": $result[note]" : '');
		}
		return '';
	}

	/**
	 * The file writer and reader
	 *
	 */
	protected function testFile() {
		$file = $this->schema->file();
		$data = [
			'zeta' => [ 'b' => 1, 'a' => [ 'x', 'y' ] ],
			'label.de' => 'Zusammenfassung',
			'notes' => "Line one\nIt's \"two\" with a \\ backslash and \$dollar",
			'name' => 'summary',
			'flags' => 0,
			'uid' => 'f.abc',
			'alpha' => -3,
			'float' => 1.5,
			'whole' => 2.0,
			'yes' => true,
			'nothing' => null,
			'empty' => [],
			'label' => 'Summary',
			'type' => 'FieldtypeTextarea',
			5 => 'five',
		];
		$out = $file->render($data, 'a comment');
		$parsed = $file->parse($out);
		$this->check('file: parse(render()) returns the same values', true, $parsed == $data && $parsed['whole'] === 2.0 && $parsed['yes'] === true && $parsed['nothing'] === null);
		$this->check('file: canonical key order', [ 'uid', 'name', 'type', 'label', 'label.de', 'notes', 'flags' ], array_slice(array_keys($parsed), 0, 7));
		$this->check('file: render is stable', $out, $file->render($parsed, 'a comment'));
		$this->check('file: real newline kept in output', true, strpos($out, "Line one\nIt\\'s") !== false);
		$this->check('file: executing the file gives the same values', true, eval(substr($out, 5)) == $data);

		$bad = [
			'function call' => "<?php return [ 'a' => getenv('X') ];",
			'variable' => "<?php return [ 'a' => \$x ];",
			'concatenation' => "<?php return [ 'a' => 'b' . 'c' ];",
			'constant' => "<?php return [ 'a' => PHP_EOL ];",
			'interpolated string' => "<?php return [ 'a' => \"b \$c\" ];",
			'second statement' => "<?php return [ 'a' => 1 ]; echo 1;",
			'statement before' => "<?php unlink('x'); return [ 'a' => 1 ];",
			'not an array' => "<?php return 'a';",
			'duplicate key' => "<?php return [ 'a' => 1, 'a' => 2 ];",
			'unclosed' => "<?php return [ 'a' => 1",
		];
		foreach($bad as $label => $contents) {
			$error = '';
			try {
				$file->parse($contents);
			} catch(WireException $e) {
				$error = $e->getMessage();
			}
			$this->check("file: rejects $label", true, $error !== '');
		}
		$this->check('file: accepts array() free hand edits', [ 'a' => [ 1, -2 ], 'b' => 'c"d' ], $file->parse("<?php\n// note\nreturn [\n 'a' => [ 1, -2, ], /* x */ \"b\" => \"c\\\"d\"\n];\n"));
	}

	/**
	 * Export of a field with references
	 *
	 */
	protected function testExport() {
		$fields = $this->wire()->fields;
		$api = $this->schema->fields();
		$home = $this->wire()->pages->get('/');
		$template = $home->template;
		$guest = $this->wire()->roles->get('guest');

		$field = $fields->newField('FieldtypePage', $this->prefix . 'page', 'Schema page');
		$field->parent_id = $home->id;
		$field->template_ids = [ $template->id ];
		$field->description = 'Described';
		$field->addFlag(Field::flagAccess);
		$field->viewRoles = [ $guest->id ];
		$fields->save($field);

		$this->check('export: status before export', SchemaFiles::statusUntracked, $this->status('page'));
		$this->check('export: no uid before export', '', $api->uid($field));

		$results = $this->schema->export([ $field->name ]);
		$this->check('export: file written', 'written', $this->action($results, 'page'));
		$data = $this->schema->file()->read($this->file('page'));
		$uid = isset($data['uid']) ? $data['uid'] : '';
		$this->check('export: uid assigned and stored', true, (bool) preg_match('/^f\.[a-z0-9]{12}$/', $uid) && $fields->get($field->name)->get('uid') === $uid);
		$this->check('export: page as path', '/', $data['parent_id']);
		$this->check('export: templates as names', [ $template->name ], $data['template_ids']);
		$this->check('export: roles as names', [ 'guest' ], $data['viewRoles']);
		$this->check('export: no id in file', false, array_key_exists('id', $data));
		$this->check('export: status after export', SchemaFiles::statusSynced, $this->status('page'));
		$this->check('export: second export changes nothing', 'unchanged', $this->action($this->schema->export([ $field->name ]), 'page'));
		$this->check('export: system field uid', 'f.core.title', $api->uid($fields->get('title')));
		$this->check('export: lint finds no problems', [], $this->schema->lint());

		$results = $this->schema->export([ $this->prefix . 'nope' ]);
		$this->check('export: unknown name reported', 'skipped: no such field or template', $this->action($results, 'nope'));
	}

	/**
	 * Apply: create, update, rename, and what is refused
	 *
	 */
	protected function testApply() {
		$fields = $this->wire()->fields;
		$database = $this->wire()->database;
		$file = $this->schema->file();
		$name = $this->prefix . 'page';
		$data = $file->read($this->file('page'));
		$uid = $data['uid'];

		// create: the field is gone from the database and its file remains
		$fields->delete($fields->get($name));
		$this->schema->state()->remove('field', $uid);
		$this->check('apply: status of a file with no field', SchemaFiles::statusNew, $this->status('page'));
		$results = $this->schema->apply([ 'names' => [ $name ], 'dryRun' => true ]);
		$this->check('apply: dry run reports create', 'would create', $this->action($results, 'page'));
		$this->check('apply: dry run creates nothing', null, $fields->get($name));
		$results = $this->schema->apply([ 'names' => [ $name ] ]);
		$this->check('apply: created', 'created', $this->action($results, 'page'));
		$field = $fields->get($name);
		$this->check('apply: created field has the file uid', $uid, $field ? $field->get('uid') : null);
		$this->check('apply: page path resolved to ID', (int) $this->wire()->pages->get('/')->id, $field ? (int) $field->parent_id : null);
		$this->check('apply: role name resolved to ID', [ (int) $this->wire()->roles->get('guest')->id ], $field ? $field->viewRoles : null);
		$this->check('apply: synced after create', SchemaFiles::statusSynced, $this->status('page'));

		// update: a setting changed, one added and one removed in the file
		$data['label'] = 'Schema page changed';
		$data['notes'] = 'Added in file';
		unset($data['description']);
		$file->write($this->file('page'), $data);
		$this->check('apply: status after a file edit', SchemaFiles::statusPending, $this->status('page'));
		$results = $this->schema->apply([ 'names' => [ $name ] ]);
		$field = $fields->get($name);
		$this->check('apply: updated', 'updated', $this->action($results, 'page'));
		$this->check('apply: setting changed, added and removed', [ 'Schema page changed', 'Added in file', '' ], [ $field->label, $field->notes, (string) $field->description ]);

		// rename: same uid, new name
		$id = $field->id;
		$data['name'] = $this->prefix . 'renamed';
		$this->wire()->files->unlink($this->file('page'));
		$file->write($this->file('renamed'), $data);
		$results = $this->schema->apply();
		$field = $fields->get($this->prefix . 'renamed');
		$this->check('apply: renamed', true, strpos($this->action($results, 'renamed'), 'renamed') === 0);
		$this->check('apply: rename kept the field', $id, $field ? $field->id : 0);
		$this->check('apply: rename moved the table', [ true, false ], [ $database->tableExists("field_{$this->prefix}renamed"), $database->tableExists("field_$name") ]);

		// refused: unresolved reference, type change, unsupported type, expression in file
		$data['template_ids'] = [ 'no-such-template' ];
		$file->write($this->file('renamed'), $data);
		$results = $this->schema->apply();
		$this->check('apply: unresolved reference blocks the item', true, strpos($this->action($results, 'renamed'), 'blocked: unresolved') === 0);
		$this->check('apply: blocked item left unchanged', false, in_array('no-such-template', (array) $fields->get($this->prefix . 'renamed')->template_ids, true));

		$data['template_ids'] = [ $this->wire()->pages->get('/')->template->name ];
		$data['type'] = 'FieldtypeText';
		$file->write($this->file('renamed'), $data);
		$results = $this->schema->apply();
		$this->check('apply: type change refused', true, strpos($this->action($results, 'renamed'), 'blocked: type change') === 0);
		$data['type'] = 'FieldtypePage';
		$file->write($this->file('renamed'), $data);

		$text = $this->wire()->fieldtypes->get('FieldtypeText');
		$hookId = $text->addHookAfter('getSchemaData', function(HookEvent $event) { $event->return = false; });
		$file->write($this->file('opted_out'), [ 'name' => $this->prefix . 'opted_out', 'type' => 'FieldtypeText', 'label' => 'Text' ]);
		$results = $this->schema->apply();
		$text->removeHook($hookId);
		$this->check('apply: type that opts out refused', true, strpos($this->action($results, 'opted_out'), 'blocked: FieldtypeText does not support') === 0);
		$this->check('apply: type that opts out not created', null, $fields->get($this->prefix . 'opted_out'));
		$this->wire()->files->unlink($this->file('opted_out'));

		file_put_contents($this->file('bad'), "<?php return [ 'name' => getenv('HOME'), 'type' => 'FieldtypeText' ];");
		$results = $this->schema->apply();
		$this->check('apply: file with an expression is invalid', true, strpos($this->action($results, 'bad'), 'invalid') === 0);
		$this->wire()->files->unlink($this->file('bad'));

		// a hand-written file with no uid
		$file->write($this->file('hand'), [ 'name' => $this->prefix . 'hand', 'type' => 'FieldtypeText', 'label' => 'Hand written', 'maxlength' => 100 ]);
		$this->check('apply: lint reports the missing uid', true, strpos(implode(' ', $this->schema->lint()), 'no uid') !== false);
		$results = $this->schema->apply();
		$field = $fields->get($this->prefix . 'hand');
		$hand = $file->read($this->file('hand'));
		$this->check('apply: hand-written file created', 'created', $this->action($results, 'hand'));
		$this->check('apply: uid written back to the file', true, $field && !empty($hand['uid']) && $hand['uid'] === $field->get('uid'));
		$this->check('apply: nothing left to apply', [], $this->schema->apply());
	}

	/**
	 * Drift and conflict
	 *
	 */
	protected function testConflict() {
		$fields = $this->wire()->fields;
		$file = $this->schema->file();
		$name = $this->prefix . 'hand';

		$field = $fields->get($name);
		$field->label = 'Changed in database';
		$fields->save($field);
		$this->check('conflict: database change is drift', SchemaFiles::statusDrift, $this->status('hand'));
		$results = $this->schema->apply();
		$this->check('conflict: apply leaves drift alone', 'Changed in database', $fields->get($name)->label);
		$this->check('conflict: apply reports drift', true, strpos($this->action($results, 'hand'), 'drift') === 0);

		$data = $file->read($this->file('hand'));
		$data['maxlength'] = 50;
		$file->write($this->file('hand'), $data);
		$this->check('conflict: both changed is a conflict', SchemaFiles::statusConflict, $this->status('hand'));
		$this->schema->apply();
		$this->check('conflict: apply leaves a conflict alone', 100, (int) $fields->get($name)->maxlength);

		$results = $this->schema->apply([ 'force' => true ]);
		$field = $fields->get($name);
		$this->check('conflict: forced apply takes the file', [ 'Hand written', 50 ], [ $field->label, (int) $field->maxlength ]);
		$this->check('conflict: synced after forced apply', SchemaFiles::statusSynced, $this->status('hand'));

		$this->wire()->files->unlink($this->file('hand'));
		$this->check('conflict: removed file is reported as missing', SchemaFiles::statusMissing, $this->status('hand'));
		$this->schema->apply();
		$this->check('conflict: a missing file never deletes the field', true, (bool) $fields->get($name));
	}

	/**
	 * A cloned field does not keep the uid of the original
	 *
	 */
	protected function testClone() {
		$fields = $this->wire()->fields;
		$api = $this->schema->fields();
		$field = $fields->get($this->prefix . 'hand');
		$uid = $api->uid($field);
		$clone = $fields->clone($field, $this->prefix . 'clone');
		$this->check('clone: original has a uid', true, $uid !== '');
		$this->check('clone: clone has no uid', '', $clone ? $api->uid($clone) : null);
		$this->schema->export([ $clone->name ]);
		$cloneUid = $api->uid($fields->get($clone->name));
		$this->check('clone: export gives the clone its own uid', true, $cloneUid !== '' && $cloneUid !== $uid);
	}

	/**
	 * Files follow fields as they are saved, renamed and deleted
	 *
	 */
	protected function testWriteBack() {
		$fields = $this->wire()->fields;
		$file = $this->schema->file();
		$api = $this->schema->fields();
		$this->schema->addHooks();

		$field = $fields->newField('FieldtypeText', $this->prefix . 'wb', 'Write back');
		$field->maxlength = 80;
		$fields->save($field);
		$data = is_file($this->file('wb')) ? $file->read($this->file('wb')) : [];
		$uid = isset($data['uid']) ? $data['uid'] : '';
		$this->check('write-back: new field gets a file', [ $field->name, 80 ], [ $data['name'] ?? '', $data['maxlength'] ?? 0 ]);
		$this->check('write-back: uid assigned in the same save', true, $uid !== '' && $uid === $fields->get($field->name)->get('uid'));
		$this->check('write-back: synced after save', SchemaFiles::statusSynced, $this->status('wb'));

		$field->label = 'Write back changed';
		$field->columnWidth = 100;
		$field->set('stripTags', 0);
		$field->set('placeholder', '');
		$fields->save($field);
		$data = $file->read($this->file('wb'));
		$this->check('write-back: file holds what the database stores (0 kept, blank and default width dropped)', [ true, 0, false, false ], [ array_key_exists('stripTags', $data), $data['stripTags'] ?? null, array_key_exists('placeholder', $data), array_key_exists('columnWidth', $data) ]);
		$this->check('write-back: file follows a change', 'Write back changed', $data['label']);

		$field->name = $this->prefix . 'wb2';
		$fields->save($field);
		$data = is_file($this->file('wb2')) ? $file->read($this->file('wb2')) : [];
		$this->check('write-back: rename moves the file', [ true, false, $uid ], [ is_file($this->file('wb2')), is_file($this->file('wb')), $data['uid'] ?? '' ]);
		$this->check('write-back: synced after rename', SchemaFiles::statusSynced, $this->status('wb2'));

		// a file edit that was not applied is not overwritten by a save
		$data['maxlength'] = 40;
		$file->write($this->file('wb2'), $data);
		$field->label = 'Saved over a pending file';
		$fields->save($field);
		$after = $file->read($this->file('wb2'));
		$this->check('write-back: pending file edit is kept', [ 40, 'Write back changed' ], [ $after['maxlength'], $after['label'] ]);
		$this->check('write-back: that is reported as a conflict', SchemaFiles::statusConflict, $this->status('wb2'));
		$this->schema->export([ $field->name ]);
		$this->check('write-back: export resolves it for the database', SchemaFiles::statusSynced, $this->status('wb2'));

		// apply does not trigger a second write of its own file
		$data = $file->read($this->file('wb2'));
		$data['notes'] = 'From file';
		$file->write($this->file('wb2'), $data);
		$results = $this->schema->apply([ 'names' => [ $field->name ] ]);
		$this->check('write-back: apply still works with hooks on', 'updated', $this->action($results, 'wb2'));

		// clone and delete
		$clone = $fields->clone($fields->get($field->name), $this->prefix . 'wb3');
		$cloneData = is_file($this->file('wb3')) ? $file->read($this->file('wb3')) : [];
		$this->check('write-back: clone gets its own file and uid', true, !empty($cloneData['uid']) && $cloneData['uid'] !== $uid);
		$fields->delete($clone);
		$this->check('write-back: delete removes the file', false, is_file($this->file('wb3')));
		$this->check('write-back: deleted field is not reported', '', $this->status('wb3'));

		// the field editor submits "collapsed" as the string "0", which is stored, where integer 0 is not
		$field = $fields->get($this->prefix . 'wb2');
		$field->set('collapsed', '0');
		$fields->save($field);
		$data = $file->read($this->file('wb2'));
		$fresh = $api->export($fields->getFresh($field->id));
		$this->check('write-back: collapsed of 0 is in neither the file nor a later export', [ false, false ], [ array_key_exists('collapsed', $data), array_key_exists('collapsed', $fresh) ]);
		$file->write($this->file('wb2'), array_merge($data, [ 'collapsed' => 0, 'columnWidth' => 100 ]));
		$this->check('write-back: a file with collapsed 0 and columnWidth 100 is the same', SchemaFiles::statusSynced, $this->status('wb2'));
		$file->write($this->file('wb2'), $data);

		// a type that opts out is left alone
		$text = $this->wire()->fieldtypes->get('FieldtypeText');
		$hookId = $text->addHookAfter('getSchemaData', function(HookEvent $event) { $event->return = false; });
		$optedOut = $fields->newField('FieldtypeText', $this->prefix . 'wbout', 'Opted out');
		$fields->save($optedOut);
		$text->removeHook($hookId);
		$this->check('write-back: type that opts out gets no file or uid', [ false, '' ], [ is_file($this->file('wbout')), $api->uid($optedOut) ]);

		$this->schema->removeHooks();
		$field = $fields->get($this->prefix . 'wb2');
		$field->label = 'Hooks removed';
		$fields->save($field);
		$this->check('write-back: no hooks means drift', SchemaFiles::statusDrift, $this->status('wb2'));
	}

	/**
	 * Options: configuration outside the field's row, through the Fieldtype schema interface
	 *
	 */
	protected function testOptions() {
		$fields = $this->wire()->fields;
		$file = $this->schema->file();
		$name = $this->prefix . 'opt';
		$titles = function($field) {
			$a = [];
			foreach($field->type->manager->getOptions($field) as $option) $a[$option->id] = trim("$option->value|$option->title", '|');
			return $a;
		};

		// create from a file
		$data = [
			'name' => $name, 'type' => 'FieldtypeOptions', 'label' => 'Options', 'inputfieldClass' => 'InputfieldRadios',
			'options' => [ 2 => [ 'title' => 'Two', 'value' => 'b' ], 1 => [ 'title' => 'One' ], 5 => [ 'title' => 'Five' ] ],
		];
		$file->write($this->file('opt'), $data);
		$results = $this->schema->apply();
		$field = $fields->get($name);
		$this->check('options: created', 'created', $this->action($results, 'opt'));
		$this->check('options: IDs, values and order as in the file', [ 2 => 'b|Two', 1 => 'One', 5 => 'Five' ], $field ? $titles($field) : null);
		$this->check('options: synced after create', SchemaFiles::statusSynced, $this->status('opt'));
		$data = $file->read($this->file('opt'));

		// a page value, to show what a deleted option takes with it
		$page = $this->getTestPage();
		$template = $page->template;
		$template->fieldgroup->add($field);
		$template->fieldgroup->save();
		$page->of(false);
		$page->set($name, 5);
		$page->save($name);

		// change a title, reorder, add
		$data['options'] = [ 1 => [ 'title' => 'Uno' ], 2 => [ 'title' => 'Two', 'value' => 'b' ], 5 => [ 'title' => 'Five' ], 6 => [ 'title' => 'Six' ] ];
		$file->write($this->file('opt'), $data);
		$this->check('options: file edit is pending', SchemaFiles::statusPending, $this->status('opt'));
		$results = $this->schema->apply();
		$this->check('options: updated', 'updated', $this->action($results, 'opt'));
		$this->check('options: retitled, reordered and added', [ 1 => 'Uno', 2 => 'b|Two', 5 => 'Five', 6 => 'Six' ], $titles($fields->get($name)));

		// removing an option is refused unless destructive changes are allowed
		unset($data['options'][5]);
		$file->write($this->file('opt'), $data);
		$results = $this->schema->apply([ 'dryRun' => true ]);
		$this->check('options: dry run reports the delete as blocked', true, strpos($this->action($results, 'opt'), 'blocked: would delete option 5') === 0);
		$results = $this->schema->apply();
		$this->check('options: delete refused', true, strpos($this->action($results, 'opt'), 'blocked: would delete option 5') === 0);
		$this->check('options: option and page value still there', [ true, 5 ], [ isset($titles($fields->get($name))[5]), (int) $this->wire()->pages->getFresh($page->id)->getUnformatted($name)->first()->id ]);
		$results = $this->schema->apply([ 'allowDestructive' => true ]);
		$this->check('options: delete applied when allowed', 'updated', $this->action($results, 'opt'));
		$this->check('options: option and page value gone', [ false, 0 ], [ isset($titles($fields->get($name))[5]), count($this->wire()->pages->getFresh($page->id)->getUnformatted($name)) ]);

		// language titles, on a site that has languages
		$languages = $this->wire()->languages;
		$language = null;
		if($languages) foreach($languages as $l) if(!$l->isDefault()) $language = $l;
		if($language) {
			$data['options'][1]["title.$language->name"] = 'Uno translated';
			$data['options'][8] = [ 'title' => 'Eight', "title.$language->name" => 'Eight translated' ];
			$file->write($this->file('opt'), $data);
			$results = $this->schema->apply();
			$this->check('options: language titles applied to existing and new options', 'updated', $this->action($results, 'opt'));
			$option = $fields->get($name)->type->manager->getOptions($fields->get($name))->get('id=8');
			$this->check('options: language title stored', 'Eight translated', $option ? $option->get("title$language->id") : null);
			$data['options'][1]['title.nolanguage'] = 'x';
			$file->write($this->file('opt'), $data);
			$results = $this->schema->apply();
			$this->check('options: unknown language refused', true, strpos($this->action($results, 'opt'), 'blocked: option 1 has unknown') === 0);
			unset($data['options'][1]['title.nolanguage']);
			$file->write($this->file('opt'), $data);
		}

		// invalid option data
		$bad = $data;
		$bad['options'][7] = [ 'title' => '' ];
		$file->write($this->file('opt'), $bad);
		$results = $this->schema->apply();
		$this->check('options: option without a title refused', true, strpos($this->action($results, 'opt'), 'blocked: option 7 needs a title') === 0);
		$file->write($this->file('opt'), $data);

		// a change made through the API shows as drift, and write-back follows a save
		$field = $fields->get($name);
		$field->type->manager->addOptions($field, [ [ 'id' => 9, 'title' => 'Nine', 'sort' => 9 ] ]);
		$this->check('options: option added in the database is drift', SchemaFiles::statusDrift, $this->status('opt'));
		$this->schema->addHooks();
		$fields->save($field);
		$this->schema->removeHooks();
		$after = $file->read($this->file('opt'));
		$this->check('options: write-back includes the new option', 'Nine', $after['options'][9]['title'] ?? '');

		$template->fieldgroup->remove($field);
		$template->fieldgroup->save();
	}

	/**
	 * Repeater: fields and contexts in the fieldgroup of a generated template
	 *
	 */
	protected function testRepeater() {

		if(!$this->wire()->modules->isInstalled('FieldtypeRepeater')) return;

		$fields = $this->wire()->fields;
		$file = $this->schema->file();
		$p = $this->prefix;
		$state = function($name) use($fields) {
			$field = $fields->get($name);
			$template = $field ? $this->wire()->templates->get((int) $field->get('template_id')) : null;
			if(!$template) return null;
			$names = [];
			$ids = [];
			foreach($template->fieldgroup as $f) {
				$names[] = $f->name;
				$ids[] = (int) $f->id;
			}
			return [ $names, $ids === array_map('intval', (array) $field->get('repeaterFields')) ];
		};
		$context = function($name, $in) use($fields) {
			$fieldgroup = $fields->get($name)->getRepeaterFieldgroup();
			return $fieldgroup->getFieldContextArray($fields->get($in)->id);
		};

		// a repeater and the fields it contains, all new, with the repeater's file sorting first
		$file->write($this->file('rp_a'), [ 'name' => "{$p}rp_a", 'type' => 'FieldtypeText', 'label' => 'A' ]);
		$file->write($this->file('rp_b'), [ 'name' => "{$p}rp_b", 'type' => 'FieldtypeText', 'label' => 'B' ]);
		$data = [
			'name' => "{$p}rp", 'type' => 'FieldtypeRepeater', 'label' => 'Repeater', 'repeaterTitle' => "{{$p}rp_a}",
			'repeaterFields' => [ "{$p}rp_b", "{$p}rp_a" ],
			'fieldContexts' => [ "{$p}rp_a" => [ 'columnWidth' => 50, 'label' => 'A in repeater' ] ],
		];
		$file->write($this->file('rp'), $data);
		$results = $this->schema->apply([ 'dryRun' => true ]);
		$this->check('repeater: dry run accepts fields that are created in the same run', 'would create', $this->action($results, 'rp'));
		$results = $this->schema->apply();
		$this->check('repeater: created after the fields it contains', 'created', $this->action($results, 'rp'));
		$field = $fields->get("{$p}rp");
		$this->check('repeater: fields in file order, and the row agrees', [ [ "{$p}rp_b", "{$p}rp_a" ], true ], $state("{$p}rp"));
		$this->check('repeater: template and parent generated', [ "repeater_{$p}rp", true ], [ $field->getRepeaterTemplate()->name, $field->get('parent_id') > 0 ]);
		$this->check('repeater: context applied', [ 'columnWidth' => 50, 'label' => 'A in repeater' ], $context("{$p}rp", "{$p}rp_a"));
		$this->check('repeater: synced after create', SchemaFiles::statusSynced, $this->status('rp'));
		$data = $file->read($this->file('rp'));
		$this->check('repeater: generated template and parent are not in the file', [ false, false ], [ isset($data['template_id']), isset($data['parent_id']) ]);

		// reorder, change one context, remove another, add a field
		$data['repeaterFields'] = [ "{$p}rp_a", 'title', "{$p}rp_b" ];
		$data['fieldContexts'] = [ "{$p}rp_b" => [ 'required' => 1 ] ];
		$file->write($this->file('rp'), $data);
		$results = $this->schema->apply();
		$this->check('repeater: updated', 'updated', $this->action($results, 'rp'));
		$this->check('repeater: reordered and added', [ [ "{$p}rp_a", 'title', "{$p}rp_b" ], true ], $state("{$p}rp"));
		$this->check('repeater: contexts replaced', [ [], [ 'required' => 1 ] ], [ $context("{$p}rp", "{$p}rp_a"), $context("{$p}rp", "{$p}rp_b") ]);
		$this->check('repeater: synced after update', SchemaFiles::statusSynced, $this->status('rp'));

		// a language label in a context, on a site that has languages
		$languages = $this->wire()->languages;
		$language = null;
		if($languages) foreach($languages as $l) if(!$l->isDefault()) $language = $l;
		if($language) {
			$data['fieldContexts']["{$p}rp_b"]["label.$language->name"] = 'B translated';
			$file->write($this->file('rp'), $data);
			$results = $this->schema->apply();
			$stored = $context("{$p}rp", "{$p}rp_b");
			$this->check('repeater: language label in context', [ 'updated', 'B translated' ], [ $this->action($results, 'rp'), $stored["label$language->id"] ?? null ]);
			$this->check('repeater: synced with language label', SchemaFiles::statusSynced, $this->status('rp'));
		}

		// a field that has no values is removed without asking
		$data['repeaterFields'] = [ "{$p}rp_a", "{$p}rp_b" ];
		$file->write($this->file('rp'), $data);
		$results = $this->schema->apply();
		$this->check('repeater: field without values removed', [ 'updated', [ [ "{$p}rp_a", "{$p}rp_b" ], true ] ], [ $this->action($results, 'rp'), $state("{$p}rp") ]);

		// a repeater item with a value, to show what removing a field takes with it
		$page = $this->getTestPage();
		$template = $page->template;
		$template->fieldgroup->add($field);
		$template->fieldgroup->save();
		$page->of(false);
		$item = $page->get("{$p}rp")->getNew();
		$item->set("{$p}rp_a", 'kept');
		$item->save();
		$page->get("{$p}rp")->add($item);
		$page->save("{$p}rp");

		// a field whose rows are all blank, which a language field stores for an empty value, has no values
		$data['repeaterFields'] = [ "{$p}rp_a", "{$p}rp_b", 'title' ];
		$file->write($this->file('rp'), $data);
		$this->schema->apply();
		$this->wire()->pages->getFresh($item->id)->save();
		$data['repeaterFields'] = [ "{$p}rp_a", "{$p}rp_b" ];
		$file->write($this->file('rp'), $data);
		$results = $this->schema->apply();
		$this->check('repeater: field with only blank values removed', [ 'updated', [ [ "{$p}rp_a", "{$p}rp_b" ], true ] ], [ $this->action($results, 'rp'), $state("{$p}rp") ]);

		$data['repeaterFields'] = [ "{$p}rp_b" ];
		$file->write($this->file('rp'), $data);
		$results = $this->schema->apply([ 'dryRun' => true ]);
		$this->check('repeater: dry run reports removing a field with values as blocked', true, strpos($this->action($results, 'rp'), "blocked: would remove field \"{$p}rp_a\"") === 0);
		$results = $this->schema->apply();
		$this->check('repeater: removing a field with values refused', true, strpos($this->action($results, 'rp'), "blocked: would remove field \"{$p}rp_a\"") === 0);
		$this->check('repeater: field and value still there', [ [ [ "{$p}rp_a", "{$p}rp_b" ], true ], 'kept' ], [ $state("{$p}rp"), $this->wire()->pages->getFresh($item->id)->get("{$p}rp_a") ]);
		$results = $this->schema->apply([ 'allowDestructive' => true ]);
		$this->check('repeater: removed when allowed', [ 'updated', [ [ "{$p}rp_b" ], true ] ], [ $this->action($results, 'rp'), $state("{$p}rp") ]);
		$this->check('repeater: value gone', 0, (int) $fields->getNumRows($fields->get("{$p}rp_a"), [ 'template' => $fields->get("{$p}rp")->getRepeaterTemplate() ]));

		// data that cannot be applied
		$bad = $data;
		$bad['repeaterFields'][] = "{$p}nofield";
		$file->write($this->file('rp'), $bad);
		$results = $this->schema->apply();
		$this->check('repeater: unknown field refused', true, strpos($this->action($results, 'rp'), 'blocked: repeaterFields: field') === 0);
		$bad = $data;
		$bad['repeaterFields'][] = "{$p}rp";
		$file->write($this->file('rp'), $bad);
		$results = $this->schema->apply();
		$this->check('repeater: containing itself refused', true, strpos($this->action($results, 'rp'), 'blocked: repeaterFields: a field cannot contain itself') === 0);
		$bad = $data;
		$bad['fieldContexts']["{$p}rp_a"] = [ 'label' => 'x' ];
		$file->write($this->file('rp'), $bad);
		$results = $this->schema->apply();
		$this->check('repeater: context for a field it does not contain refused', true, strpos($this->action($results, 'rp'), 'blocked: fieldContexts:') === 0);
		$file->write($this->file('rp'), $data);
		$this->check('repeater: synced again', SchemaFiles::statusSynced, $this->status('rp'));

		// changes made through the API: drift without the hooks, written back with them
		$field = $fields->get("{$p}rp");
		$fieldgroup = $field->getRepeaterFieldgroup();
		$fieldgroup->add($fields->get("{$p}rp_a"));
		$fieldgroup->save();
		$this->check('repeater: field added in the database is drift', SchemaFiles::statusDrift, $this->status('rp'));
		$this->schema->addHooks();
		$fieldgroup->save();
		$after = $file->read($this->file('rp'));
		$this->check('repeater: write-back follows a fieldgroup save', [ "{$p}rp_b", "{$p}rp_a" ], $after['repeaterFields']);
		$inContext = $fieldgroup->getFieldContext("{$p}rp_a");
		$inContext->label = 'Context by API';
		$fieldgroup->saveFieldContext($inContext);
		$after = $file->read($this->file('rp'));
		$this->check('repeater: write-back follows a context save', 'Context by API', $after['fieldContexts']["{$p}rp_a"]['label'] ?? '');

		// renaming a contained field, and the repeater itself
		$inner = $fields->get("{$p}rp_a");
		$inner->name = "{$p}rp_c";
		$fields->save($inner);
		$after = $file->read($this->file('rp'));
		$this->check('repeater: write-back follows the rename of a contained field', [ "{$p}rp_b", "{$p}rp_c" ], $after['repeaterFields']);
		$this->schema->removeHooks();
		$after['name'] = "{$p}rp2";
		$this->wire()->files->unlink($this->file('rp'));
		$file->write($this->file('rp2'), $after);
		$results = $this->schema->apply();
		$field = $fields->get("{$p}rp2");
		$this->check('repeater: renamed, and its template with it', [ true, "repeater_{$p}rp2" ], [ strpos($this->action($results, 'rp2'), 'renamed') === 0, $field ? $field->getRepeaterTemplate()->name : '' ]);
		$this->check('repeater: synced after rename', SchemaFiles::statusSynced, $this->status('rp2'));

		// FieldsetPage works the same way
		if($this->wire()->modules->isInstalled('FieldtypeFieldsetPage')) {
			$file->write($this->file('fsp'), [ 'name' => "{$p}fsp", 'type' => 'FieldtypeFieldsetPage', 'label' => 'Fieldset page', 'repeaterFields' => [ 'title', "{$p}rp_b" ], 'fieldContexts' => [] ]);
			$results = $this->schema->apply();
			$this->check('fieldset page: created with its fields', [ 'created', [ [ 'title', "{$p}rp_b" ], true ] ], [ $this->action($results, 'fsp'), $state("{$p}fsp") ]);
			$this->check('fieldset page: synced', SchemaFiles::statusSynced, $this->status('fsp'));
		}

		$field = $fields->get("{$p}rp2");
		if($field) {
			$template->fieldgroup->remove($field);
			$template->fieldgroup->save();
		}
	}

	/**
	 * Deletes: a field whose file was removed since the last sync
	 *
	 */
	protected function testDelete() {
		$fields = $this->wire()->fields;
		$file = $this->schema->file();
		$files = $this->wire()->files;
		$p = $this->prefix;

		foreach([ 'del_a', 'del_b', 'del_c' ] as $name) {
			$file->write($this->file($name), [ 'name' => "$p$name", 'type' => 'FieldtypeText', 'label' => $name ]);
		}
		$this->schema->apply();

		// a field that never had a file is not a candidate
		$never = $fields->newField('FieldtypeText', "{$p}del_never", 'Never had a file');
		$fields->save($never);

		// in use by a template, with a value
		$page = $this->getTestPage();
		$template = $page->template;
		$template->fieldgroup->add($fields->get("{$p}del_a"));
		$template->fieldgroup->save();
		$page->of(false);
		$page->set("{$p}del_a", 'value');
		$page->save("{$p}del_a");

		$files->unlink($this->file('del_a'));
		$this->check('delete: removed file shows as missing', SchemaFiles::statusMissing, $this->status('del_a'));
		$results = $this->schema->apply();
		$this->check('delete: reported and left alone without the option', [ true, true ], [ strpos($this->action($results, 'del_a'), 'missing: its schema file was removed') === 0, $fields->get("{$p}del_a") instanceof Field ]);
		$this->check('delete: field that never had a file is not reported', '', $this->action($results, 'del_never'));
		$results = $this->schema->apply([ 'allowDelete' => true, 'dryRun' => true ]);
		$this->check('delete: dry run names the templates', "would delete: and be removed from $template->name", $this->action($results, 'del_a'));
		$this->check('delete: dry run deletes nothing', true, $fields->get("{$p}del_a") instanceof Field);

		// changed in the database since the last sync
		$field = $fields->get("{$p}del_b");
		$field->label = 'Changed here';
		$fields->save($field);
		$files->unlink($this->file('del_b'));
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('delete: deleted, and removed from its template', [ "deleted: removed from $template->name", null, false ], [ $this->action($results, 'del_a'), $fields->get("{$p}del_a"), $template->fieldgroup->hasField("{$p}del_a") ]);
		$this->check('delete: field changed in the database is kept', [ true, true ], [ strpos($this->action($results, 'del_b'), 'missing: not deleted because the database changed') === 0, $fields->get("{$p}del_b") instanceof Field ]);
		$this->check('delete: others untouched', [ true, true ], [ $fields->get("{$p}del_c") instanceof Field, $fields->get("{$p}del_never") instanceof Field ]);
		$this->check('delete: no longer reported', '', $this->status('del_a'));
		$results = $this->schema->apply([ 'allowDelete' => true, 'force' => true ]);
		$this->check('delete: changed field deleted with force', [ 'deleted', null ], [ $this->action($results, 'del_b'), $fields->get("{$p}del_b") ]);

		if(!$this->wire()->modules->isInstalled('FieldtypeRepeater')) return;

		// a field that a repeater contains
		$file->write($this->file('del_rp'), [ 'name' => "{$p}del_rp", 'type' => 'FieldtypeRepeater', 'label' => 'Repeater', 'repeaterFields' => [ "{$p}del_c" ], 'fieldContexts' => [] ]);
		$this->schema->apply();
		$data = $file->read($this->file('del_rp'));
		$files->unlink($this->file('del_c'));
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('delete: field a repeater still lists is kept', [ true, true ], [ strpos($this->action($results, 'del_c'), 'blocked: not deleted because field') === 0, $fields->get("{$p}del_c") instanceof Field ]);
		$data['repeaterFields'] = [];
		$file->write($this->file('del_rp'), $data);
		$results = $this->schema->apply([ 'allowDelete' => true, 'dryRun' => true ]);
		$this->check('delete: dry run sees that the repeater file lets go of it', 'would delete', $this->action($results, 'del_c'));
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('delete: deleted once the repeater lets go of it', [ 'deleted', null ], [ $this->action($results, 'del_c'), $fields->get("{$p}del_c") ]);

		// the repeater itself, with what it generated
		$templateName = $fields->get("{$p}del_rp")->getRepeaterTemplate()->name;
		$files->unlink($this->file('del_rp'));
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('delete: repeater deleted with its template', [ 'deleted', null, null ], [ $this->action($results, 'del_rp'), $fields->get("{$p}del_rp"), $this->wire()->templates->get($templateName) ]);
	}

	/**
	 * File and Image: the custom fields, which are those of the template named after the field
	 *
	 */
	protected function testCustomFields() {

		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$files = $this->wire()->files;
		$file = $this->schema->file();
		$p = $this->prefix;
		$names = function($templateName) use($templates) {
			$template = $templates->get($templateName);
			if(!$template) return null;
			$names = [];
			foreach($template->fieldgroup as $f) $names[] = $f->name;
			return $names;
		};
		$listed = function() use($p) {
			$found = [];
			foreach($this->schema->getItems('template') as $item) {
				if(strpos($item['name'], "field-$p") === 0 || strpos($item['name'], "field-x-$p") === 0) $found[] = $item['name'];
			}
			return $found;
		};

		// a file field without custom fields says nothing about them
		$file->write($this->file('cf_plain'), [ 'name' => "{$p}cf_plain", 'type' => 'FieldtypeFile', 'label' => 'Plain', 'extensions' => 'pdf' ]);
		$file->write($this->file('cf_a'), [ 'name' => "{$p}cf_a", 'type' => 'FieldtypeText', 'label' => 'A' ]);
		$file->write($this->file('cf_b'), [ 'name' => "{$p}cf_b", 'type' => 'FieldtypeText', 'label' => 'B' ]);
		$data = [
			'name' => "{$p}cf_img", 'type' => 'FieldtypeImage', 'label' => 'Images', 'extensions' => 'gif jpg jpeg png',
			'customFields' => [ "{$p}cf_b", "{$p}cf_a" ],
			'fieldContexts' => [ "{$p}cf_a" => [ 'columnWidth' => 50, 'label' => 'A for an image' ] ],
		];
		$file->write($this->file('cf_img'), $data);
		$results = $this->schema->apply([ 'dryRun' => true ]);
		$this->check('custom fields: dry run accepts fields that are created in the same run', 'would create', $this->action($results, 'cf_img'));
		$results = $this->schema->apply();
		$this->check('custom fields: created', [ 'created', 'created' ], [ $this->action($results, 'cf_img'), $this->action($results, 'cf_plain') ]);
		$after = $file->read($this->file('cf_plain'));
		$this->check('custom fields: none for a field without them', [ false, null, SchemaFiles::statusSynced ], [ array_key_exists('customFields', $after), $templates->get("field-{$p}cf_plain"), $this->status('cf_plain') ]);
		$template = $templates->get("field-{$p}cf_img");
		$this->check('custom fields: template created as the field editor does', [ 1, 1 ], $template ? [ (int) $template->noGlobal, (int) $template->noParents ] : null);
		$this->check('custom fields: fields in file order', [ "{$p}cf_b", "{$p}cf_a" ], $names("field-{$p}cf_img"));
		$context = $template ? $template->fieldgroup->getFieldContextArray($fields->get("{$p}cf_a")->id) : null;
		$this->check('custom fields: context applied', [ 'columnWidth' => 50, 'label' => 'A for an image' ], $context);
		$this->check('custom fields: synced, and the template has no file of its own', [ SchemaFiles::statusSynced, [] ], [ $this->status('cf_img'), $listed() ]);
		$fieldtype = $fields->get("{$p}cf_img")->type;
		$this->check('custom fields: in use by the field', "field-{$p}cf_img", (string) $fieldtype->getFieldsTemplate($fields->get("{$p}cf_img")));
		$data = $file->read($this->file('cf_img'));
		$this->check('custom fields: file unchanged by apply', [ [ "{$p}cf_b", "{$p}cf_a" ], false ], [ $data['customFields'], isset($data['customFieldsDisabled']) ]);

		// order, removal and a field that is not a new one
		$data['customFields'] = [ 'title', "{$p}cf_a" ];
		$file->write($this->file('cf_img'), $data);
		$results = $this->schema->apply();
		$this->check('custom fields: changed', [ 'updated', [ 'title', "{$p}cf_a" ] ], [ $this->action($results, 'cf_img'), $names("field-{$p}cf_img") ]);

		// invalid data
		$bad = $data;
		$bad['customFields'][] = "{$p}nofield";
		$file->write($this->file('cf_img'), $bad);
		$results = $this->schema->apply();
		$this->check('custom fields: unknown field refused', true, strpos($this->action($results, 'cf_img'), 'blocked: customFields: field') === 0);
		$bad = $data;
		unset($bad['customFields']);
		$file->write($this->file('cf_img'), $bad);
		$results = $this->schema->apply();
		$this->check('custom fields: contexts without fields refused', true, strpos($this->action($results, 'cf_img'), 'blocked: fieldContexts requires') === 0);

		// disabled keeps the template under its other name
		$data['customFieldsDisabled'] = true;
		$file->write($this->file('cf_img'), $data);
		$results = $this->schema->apply();
		$field = $fields->get("{$p}cf_img");
		$this->check('custom fields: disabled', [ 'updated', null, [ 'title', "{$p}cf_a" ], null ], [
			$this->action($results, 'cf_img'), $templates->get("field-{$p}cf_img"), $names("field-x-{$p}cf_img"), $fieldtype->getFieldsTemplate($field),
		]);
		$this->check('custom fields: synced while disabled', [ SchemaFiles::statusSynced, [] ], [ $this->status('cf_img'), $listed() ]);

		// taken out of the file
		unset($data['customFields'], $data['fieldContexts'], $data['customFieldsDisabled']);
		$file->write($this->file('cf_img'), $data);
		$results = $this->schema->apply();
		$this->check('custom fields: template deleted when the file has none', [ 'updated', null, null, SchemaFiles::statusSynced ], [
			$this->action($results, 'cf_img'), $templates->get("field-{$p}cf_img"), $templates->get("field-x-{$p}cf_img"), $this->status('cf_img'),
		]);

		// what the field editor does, written back
		$this->schema->addHooks();
		$template = $templates->add("field-{$p}cf_img", [ 'noGlobal' => true, 'noParents' => true ]);
		$after = $file->read($this->file('cf_img'));
		$this->check('custom fields: write-back follows the template being added', [], $after['customFields'] ?? null);
		$template->fieldgroup->add($fields->get("{$p}cf_a"));
		$template->fieldgroup->add($fields->get("{$p}cf_b"));
		$template->fieldgroup->save();
		$inContext = $template->fieldgroup->getFieldContext("{$p}cf_b");
		$inContext->label = 'Context by API';
		$template->fieldgroup->saveFieldContext($inContext);
		$after = $file->read($this->file('cf_img'));
		$this->check('custom fields: write-back follows fields and contexts', [ [ "{$p}cf_a", "{$p}cf_b" ], 'Context by API' ], [ $after['customFields'] ?? null, $after['fieldContexts']["{$p}cf_b"]['label'] ?? '' ]);
		$templates->rename($template, "field-x-{$p}cf_img");
		$after = $file->read($this->file('cf_img'));
		$this->check('custom fields: write-back follows disabling', true, $after['customFieldsDisabled'] ?? null);
		$templates->rename($template, "field-{$p}cf_img");
		$after = $file->read($this->file('cf_img'));
		$this->check('custom fields: write-back follows enabling', false, isset($after['customFieldsDisabled']));
		$inner = $fields->get("{$p}cf_a");
		$inner->name = "{$p}cf_c";
		$fields->save($inner);
		$after = $file->read($this->file('cf_img'));
		$this->check('custom fields: write-back follows the rename of a custom field', [ "{$p}cf_c", "{$p}cf_b" ], $after['customFields']);
		$field = $fields->get("{$p}cf_img");
		$field->name = "{$p}cf_pics";
		$fields->save($field);
		$after = is_file($this->file('cf_pics')) ? $file->read($this->file('cf_pics')) : [];
		$this->check('custom fields: write-back follows the rename of the field', [ false, [ "{$p}cf_c", "{$p}cf_b" ], [ "{$p}cf_c", "{$p}cf_b" ] ], [
			is_file($this->file('cf_img')), $after['customFields'] ?? null, $names("field-{$p}cf_pics"),
		]);
		$this->check('custom fields: no template files written', [ [], SchemaFiles::statusSynced ], [ $listed(), $this->status('cf_pics') ]);
		$this->schema->removeHooks();

		// renamed by a file, with a change to the custom fields in the same run
		$after['name'] = "{$p}cf_img";
		$after['customFields'] = [ "{$p}cf_b", "{$p}cf_c" ];
		$files->unlink($this->file('cf_pics'));
		$file->write($this->file('cf_img'), $after);
		$results = $this->schema->apply();
		$this->check('custom fields: renamed, and its template with it', [ true, [ "{$p}cf_b", "{$p}cf_c" ], null ], [
			strpos($this->action($results, 'cf_img'), 'renamed') === 0, $names("field-{$p}cf_img"), $templates->get("field-{$p}cf_pics"),
		]);
		$this->check('custom fields: synced after rename', SchemaFiles::statusSynced, $this->status('cf_img'));

		// deletes
		$files->unlink($this->file('cf_b'));
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('custom fields: a field still listed is kept', [ true, true ], [ strpos($this->action($results, 'cf_b'), 'blocked: not deleted because field') === 0, $fields->get("{$p}cf_b") instanceof Field ]);
		$files->unlink($this->file('cf_img'));
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('custom fields: field deleted with its template, then what it listed', [ 'deleted', 'deleted', null, null, null ], [
			$this->action($results, 'cf_img'), $this->action($results, 'cf_b'), $fields->get("{$p}cf_img"), $fields->get("{$p}cf_b"), $templates->get("field-{$p}cf_img"),
		]);
	}

	/**
	 * Templates: settings, references, and the fields and contexts of the fieldgroup
	 *
	 */
	protected function testTemplates() {

		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$fieldgroups = $this->wire()->fieldgroups;
		$file = $this->schema->file();
		$api = $this->schema->templates();
		$p = $this->prefix;
		$names = function($name) use($templates) {
			$template = $templates->get($name);
			$names = [];
			foreach($template ? $template->fieldgroup : [] as $f) $names[] = $f->name;
			return $names;
		};

		// what is exported for existing templates
		$home = $this->wire()->pages->get('/')->template;
		$data = $api->export($home);
		$this->check('template: export has uid, name and the fields in order', [ true, 'home', $names('home') ], [ strpos($data['uid'], 't.') === 0 || $data['uid'] === '', $data['name'], $data['fields'] ]);
		$this->check('template: roles exported by name', true, isset($data['roles']) && in_array('guest', $data['roles'], true));
		$this->check('template: local and default settings left out', [ false, false, false, false ], [ isset($data['modified']), isset($data['ns']), isset($data['compile']), isset($data['slashUrls']) ]);
		$user = $templates->get('user');
		$data = $api->export($user);
		$this->check('template: system template has a uid from its name', [ 't.core.user', [ 'admin' ] ], [ $data['uid'], $data['parentTemplates'] ]);
		$this->check('template: admin template is not managed', true, $api->getUnsupportedReason($templates->get('admin')) !== '');

		// two new templates that refer to each other, a new field in both and a Page field that
		// selects by one of them, which only works out if the templates are created first
		$file->write($this->file('tp_text'), [ 'name' => "{$p}tp_text", 'type' => 'FieldtypeText', 'label' => 'Text' ]);
		$file->write($this->file('tp_ref'), [ 'name' => "{$p}tp_ref", 'type' => 'FieldtypePage', 'label' => 'Ref', 'template_id' => "{$p}tp_b", 'inputfield' => 'InputfieldSelect', 'derefAsPage' => 0 ]);
		$dataA = [
			'name' => "{$p}tp_a", 'label' => 'Template A', 'label.zz' => 'unused',
			'fields' => [ 'title', "{$p}tp_text", "{$p}tp_ref" ],
			'fieldContexts' => [ "{$p}tp_text" => [ 'columnWidth' => 50, 'label' => 'Text in A' ] ],
			'childTemplates' => [ "{$p}tp_b" ],
			'useRoles' => 1, 'roles' => [ 'guest' ],
			'sortfield' => "-{$p}tp_text",
			'noChildren' => 0, 'tags' => 'schema',
		];
		unset($dataA['label.zz']);
		$dataB = [
			'name' => "{$p}tp_b", 'label' => 'Template B',
			'fields' => [ "{$p}tp_text", 'title' ],
			'parentTemplates' => [ "{$p}tp_a" ],
			'noChildren' => 1,
		];
		$file->write($this->tfile('tp_a'), $dataA);
		$file->write($this->tfile('tp_b'), $dataB);

		$this->check('template: file with no item is new', SchemaFiles::statusNew, $this->status('tp_a'));
		$results = $this->schema->apply([ 'dryRun' => true ]);
		$this->check('template: dry run accepts what the same run creates', [ 'would create', 'would create', 'would create' ], [ $this->action($results, 'tp_a'), $this->action($results, 'tp_b'), $this->action($results, 'tp_ref') ]);
		$this->check('template: dry run creates nothing', null, $templates->get("{$p}tp_a"));

		$results = $this->schema->apply();
		$this->check('template: created along with what they refer to', [ 'created', 'created', 'created', 'created' ], [ $this->action($results, 'tp_a'), $this->action($results, 'tp_b'), $this->action($results, 'tp_ref'), $this->action($results, 'tp_text') ]);
		$a = $templates->get("{$p}tp_a");
		$b = $templates->get("{$p}tp_b");
		$text = $fields->get("{$p}tp_text");
		$this->check('template: fields in file order', [ [ 'title', "{$p}tp_text", "{$p}tp_ref" ], [ "{$p}tp_text", 'title' ] ], [ $names("{$p}tp_a"), $names("{$p}tp_b") ]);
		$this->check('template: fieldgroup has the name of the template', "{$p}tp_a", $a->fieldgroup->name);
		$this->check('template: context applied', [ 'columnWidth' => 50, 'label' => 'Text in A' ], $a->fieldgroup->getFieldContextArray($text->id));
		$this->check('template: references stored as IDs', [ [ $b->id ], [ $a->id ], "-$text->id" ], [ $a->childTemplates, $b->parentTemplates, (string) $templates->getFresh($a->id)->getTableData()['data']['sortfield'] ]);
		$this->check('template: settings applied', [ 'Template A', 1, 'schema', 1 ], [ $a->label, (int) $a->useRoles, $a->tags, (int) $b->noChildren ]);
		$this->check('template: roles applied', true, $a->hasRole('guest'));
		$this->check('template: Page field selects by the new template', $b->id, (int) $fields->get("{$p}tp_ref")->get('template_id'));
		$this->check('template: uid written to the file', true, strpos((string) ($file->read($this->tfile('tp_a'))['uid'] ?? ''), 't.') === 0);
		$this->check('template: synced after create', [ SchemaFiles::statusSynced, SchemaFiles::statusSynced ], [ $this->status('tp_a'), $this->status('tp_b') ]);
		$this->check('template: nothing left to apply', [], $this->schema->apply());

		// order, a changed context, a removed context and a removed setting
		$dataA = $file->read($this->tfile('tp_a'));
		$dataA['fields'] = [ "{$p}tp_ref", 'title', "{$p}tp_text" ];
		$dataA['fieldContexts'] = [ 'title' => [ 'label' => 'Headline' ] ];
		unset($dataA['tags']);
		$dataA['label'] = 'Template A2';
		$file->write($this->tfile('tp_a'), $dataA);
		$this->check('template: edited file is pending', SchemaFiles::statusPending, $this->status('tp_a'));
		$results = $this->schema->apply();
		$a = $templates->get("{$p}tp_a");
		$this->check('template: updated', 'updated', $this->action($results, 'tp_a'));
		$this->check('template: fields reordered', [ "{$p}tp_ref", 'title', "{$p}tp_text" ], $names("{$p}tp_a"));
		$this->check('template: contexts replaced', [ [ 'label' => 'Headline' ], [] ], [ $a->fieldgroup->getFieldContextArray($fields->get('title')->id), $a->fieldgroup->getFieldContextArray($text->id) ]);
		$this->check('template: setting removed from the file goes back to its default', [ '', 'Template A2' ], [ $a->tags, $a->label ]);
		$this->check('template: synced after update', SchemaFiles::statusSynced, $this->status('tp_a'));

		// a hand-written file that spells out defaults and has contexts in another order is the same
		$hand = $dataA;
		$hand['slashUrls'] = 1;
		$hand['noParents'] = 0;
		$hand['fieldgroup'] = "{$p}tp_a";
		$hand['fieldContexts'] = [ 'title' => [ 'label' => 'Headline' ] ];
		$file->write($this->tfile('tp_a'), $hand);
		$this->check('template: defaults spelled out are not a change', SchemaFiles::statusSynced, $this->status('tp_a'));
		$file->write($this->tfile('tp_a'), $dataA);

		// removing a field that has values
		$parent = $this->getTestPage();
		$page = $this->wire()->pages->newPage([ 'template' => $a, 'parent' => $parent, 'name' => "{$p}tp-page", 'title' => 'Schema page' ]);
		$page->set("{$p}tp_text", 'a value');
		$page->save();
		$dataA['fields'] = [ 'title', "{$p}tp_ref" ];
		$file->write($this->tfile('tp_a'), $dataA);
		$results = $this->schema->apply([ 'dryRun' => true ]);
		$this->check('template: dry run refuses to remove a field that has values', true, strpos($this->action($results, 'tp_a'), "blocked: would remove field \"{$p}tp_text\"") === 0);
		$results = $this->schema->apply();
		$this->check('template: removal refused without the option', [ true, true ], [ strpos($this->action($results, 'tp_a'), 'blocked: would remove field') === 0, $a->fieldgroup->hasField($text) ]);
		$results = $this->schema->apply([ 'allowDestructive' => true ]);
		$this->check('template: removed with the option, order as in the file', [ 'updated', [ 'title', "{$p}tp_ref" ] ], [ $this->action($results, 'tp_a'), $names("{$p}tp_a") ]);
		$this->check('template: a field with no values is removed without the option', true, (function() use($file, $dataA, $p, $names) {
			$dataA['fields'] = [ 'title' ];
			$file->write($this->tfile('tp_a'), $dataA);
			$this->schema->apply();
			return $names("{$p}tp_a") === [ 'title' ];
		})());

		// invalid data changes nothing
		$bad = $dataA;
		$bad['fields'] = [ 'title', "{$p}nope" ];
		$file->write($this->tfile('tp_a'), $bad);
		$results = $this->schema->apply();
		$this->check('template: unknown field blocks', "blocked: fields: field \"{$p}nope\" not found", $this->action($results, 'tp_a'));
		$bad = $dataA;
		$bad['fields'] = [ 'title' ];
		$bad['parentTemplates'] = [ "{$p}nope" ];
		$bad['label'] = 'Not applied';
		$file->write($this->tfile('tp_a'), $bad);
		$results = $this->schema->apply();
		$this->check('template: unknown template reference blocks, nothing saved', [ true, 'Template A2' ], [ strpos($this->action($results, 'tp_a'), 'blocked: unresolved: parentTemplates') === 0, $templates->get("{$p}tp_a")->label ]);
		$dataA['fields'] = [ 'title' ];
		$file->write($this->tfile('tp_a'), $dataA);
		$this->check('template: synced again', SchemaFiles::statusSynced, $this->status('tp_a'));

		// rename: the file under the new name with the same uid
		$dataB = $file->read($this->tfile('tp_b'));
		$dataB['name'] = "{$p}tp_b2";
		$dataB['fields'][] = "{$p}tp_ref2"; // a field renamed in the same run, which itself refers to this template by its new name
		$this->wire()->files->unlink($this->tfile('tp_b'));
		$file->write($this->tfile('tp_b2'), $dataB);
		$dataA['childTemplates'] = [ "{$p}tp_b2" ];
		$file->write($this->tfile('tp_a'), $dataA);
		$refData = $file->read($this->file('tp_ref'));
		$refData['template_id'] = "{$p}tp_b2";
		$refData['name'] = "{$p}tp_ref2";
		$this->wire()->files->unlink($this->file('tp_ref'));
		$file->write($this->file('tp_ref2'), $refData);
		$results = $this->schema->apply([ 'dryRun' => true ]);
		$this->check('template: dry run of renames that refer to each other', [ true, true ], [ strpos($this->action($results, 'tp_b2'), 'would rename') === 0, strpos($this->action($results, 'tp_ref2'), 'would rename') === 0 ]);
		$results = $this->schema->apply();
		$this->check('template: field renamed in the same run and added to the template', [ true, [ "{$p}tp_text", 'title', "{$p}tp_ref2" ] ], [ strpos($this->action($results, 'tp_ref2'), 'renamed') === 0, $names("{$p}tp_b2") ]);
		$this->check('template: renamed, with its fieldgroup', [ true, null, "{$p}tp_b2" ], [ strpos($this->action($results, 'tp_b2'), 'renamed') === 0, $templates->get("{$p}tp_b"), $templates->get("{$p}tp_b2")->fieldgroup->name ]);
		$this->check('template: files that refer to the renamed template are in sync', [ SchemaFiles::statusSynced, SchemaFiles::statusSynced, SchemaFiles::statusSynced ], [ $this->status('tp_a'), $this->status('tp_b2'), $this->status('tp_ref2') ]);
		$this->check('template: nothing left after the rename', [], $this->schema->apply());

		// a field renamed in a template that lists it, with another change to that template: the
		// field's new name in the database is apply's own doing, and not a conflict
		$textData = $file->read($this->file('tp_text'));
		$textData['name'] = "{$p}tp_text2";
		$this->wire()->files->unlink($this->file('tp_text'));
		$file->write($this->file('tp_text2'), $textData);
		$dataB = $file->read($this->tfile('tp_b2'));
		$dataB['fields'] = [ 'title', "{$p}tp_text2", "{$p}tp_ref2" ];
		$dataB['label'] = 'Template B2';
		$file->write($this->tfile('tp_b2'), $dataB);
		$dataA['sortfield'] = "-{$p}tp_text2";
		$file->write($this->tfile('tp_a'), $dataA);
		$results = $this->schema->apply();
		$this->check('template: a template that sorts by the renamed field is in sync', [ '', SchemaFiles::statusSynced ], [ $this->action($results, 'tp_a'), $this->status('tp_a') ]);
		$this->check('template: renamed field and changed template in one run', [ true, 'updated', [ 'title', "{$p}tp_text2", "{$p}tp_ref2" ] ], [ strpos($this->action($results, 'tp_text2'), 'renamed') === 0, $this->action($results, 'tp_b2'), $names("{$p}tp_b2") ]);
		$this->check('template: nothing left after that', [], $this->schema->apply());
		$dataB['label'] = 'Template B3';
		$file->write($this->tfile('tp_b2'), $dataB);
		$this->check('template: a later edit is pending, not a conflict', SchemaFiles::statusPending, $this->status('tp_b2'));
		$this->schema->apply();

		// a run that renames a field and cannot apply the template that lists it leaves the
		// template pending for the next run, not in conflict
		$tb = $templates->get("{$p}tp_b2");
		$pageB = $this->wire()->pages->newPage([ 'template' => $tb, 'parent' => $parent, 'name' => "{$p}tp-page-b", 'title' => 'Schema page B' ]);
		$pageB->set("{$p}tp_text2", 'a value');
		$pageB->save();
		$textData['name'] = "{$p}tp_text3";
		$this->wire()->files->unlink($this->file('tp_text2'));
		$file->write($this->file('tp_text3'), $textData);
		$dataA['sortfield'] = "-{$p}tp_text3";
		$file->write($this->tfile('tp_a'), $dataA);
		$dataB['fields'] = [ 'title', "{$p}tp_text3", "{$p}tp_ref2" ];
		$file->write($this->tfile('tp_b2'), $dataB);
		$results = $this->schema->apply([ 'dryRun' => true ]);
		$this->check('template: dry run does not take a field listed by its new name as removed', 'would update', $this->action($results, 'tp_b2'));
		$dataB['fields'] = [ 'title', "{$p}tp_ref2" ];
		$file->write($this->tfile('tp_b2'), $dataB);
		$results = $this->schema->apply();
		$this->check('template: field renamed while the template that drops it is refused', [ true, true ], [ strpos($this->action($results, 'tp_text3'), 'renamed') === 0, strpos($this->action($results, 'tp_b2'), 'blocked: would remove field') === 0 ]);
		$this->check('template: which is then pending and not a conflict', SchemaFiles::statusPending, $this->status('tp_b2'));
		$results = $this->schema->apply([ 'allowDestructive' => true ]);
		$this->check('template: and applied by the next run', [ 'updated', [ 'title', "{$p}tp_ref2" ] ], [ $this->action($results, 'tp_b2'), $names("{$p}tp_b2") ]);
		$pageB->delete();
		$textData['name'] = "{$p}tp_text2";
		$this->wire()->files->unlink($this->file('tp_text3'));
		$file->write($this->file('tp_text2'), $textData);
		$dataA['sortfield'] = "-{$p}tp_text2";
		$file->write($this->tfile('tp_a'), $dataA);
		$this->schema->apply();
		$this->check('template: nothing left after renaming back', [], $this->schema->apply());

		// a template that uses the fieldgroup of another
		$file->write($this->tfile('tp_c'), [ 'name' => "{$p}tp_c", 'fieldgroup' => "{$p}tp_a", 'label' => 'Shares A' ]);
		$results = $this->schema->apply();
		$c = $templates->get("{$p}tp_c");
		$this->check('template: created on the fieldgroup of another', [ 'created', "{$p}tp_a", null ], [ $this->action($results, 'tp_c'), $c ? $c->fieldgroup->name : '', $fieldgroups->get("{$p}tp_c") ]);
		$data = $file->read($this->tfile('tp_c'));
		$this->check('template: its file names the fieldgroup and has no fields', [ "{$p}tp_a", false ], [ $data['fieldgroup'] ?? '', isset($data['fields']) ]);
		$this->check('template: owner of a shared fieldgroup', [ true, false ], [ $api->ownsFieldgroup($templates->get("{$p}tp_a")), $api->ownsFieldgroup($c) ]);
		$this->check('template: synced with a shared fieldgroup', SchemaFiles::statusSynced, $this->status('tp_c'));

		// adopted by name
		$t = $templates->new("{$p}tp_d");
		$t->label = 'D';
		$templates->save($t);
		$file->write($this->tfile('tp_d'), [ 'uid' => 't.testadopt1234', 'name' => "{$p}tp_d", 'label' => 'D', 'fields' => [] ]);
		$this->check('template: same name and settings is adopt', SchemaFiles::statusAdopt, $this->status('tp_d'));
		$results = $this->schema->apply();
		$this->check('template: adopted with the uid of the file', [ 'adopted: matched by name', 't.testadopt1234' ], [ $this->action($results, 'tp_d'), $api->uid($templates->get("{$p}tp_d")) ]);

		// references that have a form of their own, there and back
		$d = $templates->get("{$p}tp_d");
		$guest = $this->wire()->roles->get('guest');
		$edit = $this->wire()->permissions->get('page-edit');
		$loginPage = $this->wire()->pages->get($this->wire()->config->loginPageID);
		$d->useRoles = 1;
		$d->setRoles([ $guest->id ], 'view');
		$d->set('rolesPermissions', [ $guest->id => [ "-$edit->id" ] ]);
		$d->redirectLogin = $loginPage->id;
		$d->sortfield = 'title';
		$d->cache_time = 60;
		$d->cacheExpire = Template::cacheExpireSpecific;
		$d->cacheExpirePages = [ 1 ];
		$d->urlSegments = [ 'a', 'b' ];
		$d->slashUrls = 0;
		$templates->save($d);
		$this->check('template: change in the database is drift', SchemaFiles::statusDrift, $this->status('tp_d'));
		$this->schema->export([ "template:{$p}tp_d" ]);
		$data = $file->read($this->tfile('tp_d'));
		$this->check(
			'template: references exported in portable form',
			[ [ 'guest' ], [ 'guest' => [ '-page-edit' ] ], [ 'page' => $loginPage->path ], 'title', 60, [ '/' ], [ 'a', 'b' ], 0 ],
			[ $data['roles'] ?? null, $data['rolesPermissions'] ?? null, $data['redirectLogin'] ?? null, $data['sortfield'] ?? null, $data['cache_time'] ?? null, $data['cacheExpirePages'] ?? null, $data['urlSegments'] ?? null, $data['slashUrls'] ?? null ]
		);
		$before = $templates->getFresh($d->id)->getTableData();
		$d->set('rolesPermissions', []);
		$d->redirectLogin = 0;
		$d->sortfield = '';
		$d->cache_time = 0;
		$d->cacheExpirePages = [];
		$d->urlSegments = 0;
		$d->slashUrls = 1;
		$templates->save($d);
		$results = $this->schema->apply([ 'force' => true ]);
		$after = $templates->getFresh($d->id)->getTableData();
		unset($before['data']['modified'], $after['data']['modified']);
		ksort($before['data']);
		ksort($after['data']);
		$this->check('template: updated by the round trip', 'updated', $this->action($results, 'tp_d'));
		$this->check('template: applying the file stores what was there before', json_encode($before), json_encode($after));
		$this->check('template: synced after the round trip', SchemaFiles::statusSynced, $this->status('tp_d'));

		// system templates
		$file->write($this->tfile('tp_sys'), [ 'uid' => 't.core.nope', 'name' => "{$p}tp_sys", 'fields' => [ 'title' ] ]);
		$results = $this->schema->apply();
		$this->check('template: system template is not created', 'blocked: system templates are not created by apply', $this->action($results, 'tp_sys'));
		$this->wire()->files->unlink($this->tfile('tp_sys'));

		// export, and what lint says
		$results = $this->schema->export([ "template:{$p}tp_d", "{$p}tp_text2" ]);
		$kinds = [];
		foreach($results as $result) $kinds[] = "$result[kind] $result[name]";
		$this->check('template: export by name takes both kinds', [ "field {$p}tp_text2", "template {$p}tp_d" ], $kinds);
		$this->check('template: lint finds nothing', [], $this->schema->lint());
	}

	/**
	 * Templates: files kept current as templates and their fieldgroups are saved
	 *
	 */
	protected function testTemplateWriteBack() {

		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$file = $this->schema->file();
		$p = $this->prefix;

		$this->schema->addHooks();

		$t = $templates->new("{$p}tw");
		$t->label = 'Written back';
		$templates->save($t);
		$data = is_file($this->tfile('tw')) ? $file->read($this->tfile('tw')) : [];
		$this->check('template write-back: new template gets a uid and a file', [ true, 'Written back', [] ], [ strpos((string) ($data['uid'] ?? ''), 't.') === 0, $data['label'] ?? '', $data['fields'] ?? null ]);
		$this->check('template write-back: synced', SchemaFiles::statusSynced, $this->status('tw'));

		$t->noChildren = 1;
		$templates->save($t);
		$data = $file->read($this->tfile('tw'));
		$this->check('template write-back: saved setting is in the file', 1, $data['noChildren'] ?? 0);

		$title = $fields->get('title');
		$t->fieldgroup->add($title);
		$t->fieldgroup->save();
		$data = $file->read($this->tfile('tw'));
		$this->check('template write-back: field added to the fieldgroup is in the file', [ 'title' ], $data['fields']);

		$t->fieldgroup->setFieldContextArray($title->id, [ 'label' => 'In context', 'columnWidth' => 40 ]);
		$t->fieldgroup->saveContext();
		$data = $file->read($this->tfile('tw'));
		$this->check('template write-back: context is in the file', [ 'title' => [ 'columnWidth' => 40, 'label' => 'In context' ] ], $data['fieldContexts'] ?? []);
		$this->check('template write-back: still synced', SchemaFiles::statusSynced, $this->status('tw'));

		// a field rename changes the files of the templates that list the field
		$field = $fields->newField('FieldtypeText', "{$p}tw_f", 'F');
		$fields->save($field);
		$t->fieldgroup->add($field);
		$t->fieldgroup->save();
		$field->name = "{$p}tw_g";
		$fields->save($field);
		$data = $file->read($this->tfile('tw'));
		$this->check('template write-back: renamed field is renamed in the template file', [ 'title', "{$p}tw_g" ], $data['fields']);

		// a file with changes that were not applied is left alone
		$data['label'] = 'Edited in the file';
		$file->write($this->tfile('tw'), $data);
		$t->tags = 'x';
		$templates->save($t);
		$data = $file->read($this->tfile('tw'));
		$this->check('template write-back: file with its own changes is left alone', [ 'Edited in the file', SchemaFiles::statusConflict ], [ $data['label'], $this->status('tw') ]);
		$this->wire()->notices->removeAll();
		$this->schema->export([ "{$p}tw" ]);

		// rename and delete
		$templates->rename($t, "{$p}tw2");
		$this->check('template write-back: rename moves the file', [ false, true ], [ is_file($this->tfile('tw')), is_file($this->tfile('tw2')) ]);
		$this->check('template write-back: synced after rename', SchemaFiles::statusSynced, $this->status('tw2'));
		$t->fieldgroup->remove($field);
		$t->fieldgroup->save();
		$templates->delete($t);
		$this->check('template write-back: delete removes the file and the state', [ false, '' ], [ is_file($this->tfile('tw2')), $this->status('tw2') ]);

		// the template a repeater generates gets no file
		if($this->wire()->modules->isInstalled('FieldtypeRepeater')) {
			$rp = $fields->newField('FieldtypeRepeater', "{$p}tw_rp", 'Repeater');
			$fields->save($rp);
			$name = $rp->type->getRepeaterTemplate($rp)->name;
			$this->check('template write-back: no file for the template of a repeater', [ false, '' ], [ is_file($this->schema->path('templates') . "$name.php"), $this->status(substr($name, strlen($p))) ]);
			$listed = false;
			foreach($this->schema->getItems('template') as $item) {
				if($item['name'] === $name) $listed = true;
			}
			$this->check('template write-back: the template of a repeater is not listed', false, $listed);
		}

		$this->schema->removeHooks();
	}

	/**
	 * Templates: deletes, and field deletes when a template file lists the field
	 *
	 */
	protected function testTemplateDelete() {

		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$file = $this->schema->file();
		$files = $this->wire()->files;
		$p = $this->prefix;

		$file->write($this->file('td_f'), [ 'name' => "{$p}td_f", 'type' => 'FieldtypeText', 'label' => 'F' ]);
		$file->write($this->tfile('td_a'), [ 'name' => "{$p}td_a", 'fields' => [ 'title', "{$p}td_f" ] ]);
		$file->write($this->tfile('td_b'), [ 'name' => "{$p}td_b", 'fields' => [ 'title' ] ]);
		$this->schema->apply();

		// a field that a template file still lists
		$files->unlink($this->file('td_f'));
		$results = $this->schema->apply([ 'allowDelete' => true, 'dryRun' => true ]);
		$this->check('template delete: dry run keeps a field that a template file lists', "blocked: not deleted because template \"{$p}td_a\" still contains it", $this->action($results, 'td_f'));
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('template delete: field that a template file lists is kept', [ true, true ], [ strpos($this->action($results, 'td_f'), 'blocked: not deleted because template') === 0, $fields->get("{$p}td_f") instanceof Field ]);
		$data = $file->read($this->tfile('td_a'));
		$data['fields'] = [ 'title' ];
		$file->write($this->tfile('td_a'), $data);
		$results = $this->schema->apply([ 'allowDelete' => true, 'dryRun' => true ]);
		$this->check('template delete: dry run sees that the template file lets go of the field', 'would delete', $this->action($results, 'td_f'));
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('template delete: field deleted once the template lets go of it', [ 'deleted', null ], [ $this->action($results, 'td_f'), $fields->get("{$p}td_f") ]);

		// a template in use
		$page = $this->wire()->pages->newPage([ 'template' => "{$p}td_a", 'parent' => $this->getTestPage(), 'name' => "{$p}td-page", 'title' => 'Schema page' ]);
		$page->save();
		$files->unlink($this->tfile('td_a'));
		$files->unlink($this->tfile('td_b'));
		$this->check('template delete: removed file shows as missing', SchemaFiles::statusMissing, $this->status('td_a'));
		$results = $this->schema->apply();
		$this->check('template delete: reported and left alone without the option', [ true, true ], [ strpos($this->action($results, 'td_b'), 'missing: its schema file was removed') === 0, $templates->get("{$p}td_b") instanceof Template ]);
		$results = $this->schema->apply([ 'allowDelete' => true, 'dryRun' => true ]);
		$this->check('template delete: dry run', [ 'blocked: not deleted because 1 page uses it', 'would delete' ], [ $this->action($results, 'td_a'), $this->action($results, 'td_b') ]);
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('template delete: template in use is kept', [ 'blocked: not deleted because 1 page uses it', true ], [ $this->action($results, 'td_a'), $templates->get("{$p}td_a") instanceof Template ]);
		$this->check('template delete: unused template deleted with its fieldgroup', [ 'deleted', null, null ], [ $this->action($results, 'td_b'), $templates->get("{$p}td_b"), $this->wire()->fieldgroups->get("{$p}td_b") ]);
		$page->delete();
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('template delete: deleted once no page uses it', [ 'deleted', null, '' ], [ $this->action($results, 'td_a'), $templates->get("{$p}td_a"), $this->status('td_a') ]);
		$results = $this->schema->apply([ 'allowDelete' => true ]);
		$this->check('template delete: system and untracked templates are never candidates', [ '', true ], [ $this->action($results, 'tp_d'), $templates->get('user') instanceof Template ]);
	}
}
