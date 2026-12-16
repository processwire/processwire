<?php namespace ProcessWire;

/**
 * Tests for SchemaFiles (work in progress feature)
 *
 * Uses a temporary schema directory under /site/assets/cache/, never /site/schema/. The
 * schema_state table is dropped afterwards if this test was what created it.
 *
 */
class WireTest_SchemaFiles extends WireTest {

	protected $prefix = WireTests::fieldPrefix . 'schema_';
	protected $path = '';
	protected $configBefore = null;
	protected $hadStateTable = false;

	/** @var SchemaFiles */
	protected $schema;

	public function init() {
		$config = $this->wire()->config;
		$this->path = $config->paths->cache . 'WireTestSchemaFiles/';
		$this->configBefore = $config->schemaFiles;
		$this->hadStateTable = $this->wire()->database->tableExists(SchemaFilesState::table);
		$config->schemaFiles = [ 'path' => $this->path ];
		$this->schema = $this->wire(new SchemaFiles());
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
	}

	public function finish() {
		$this->schema->removeHooks();
		$this->cleanup();
		$this->wire()->config->schemaFiles = $this->configBefore;
	}

	protected function cleanup() {
		$fields = $this->wire()->fields;
		$database = $this->wire()->database;
		foreach($fields->getAll() as $field) {
			if(strpos($field->name, $this->prefix) !== 0) continue;
			foreach($field->getFieldgroups() as $fieldgroup) {
				$fieldgroup->remove($field);
				$fieldgroup->save();
			}
			$fields->delete($field);
		}
		if(is_dir($this->path)) $this->wire()->files->rmdir($this->path, true);
		if($database->tableExists(SchemaFilesState::table)) {
			if($this->hadStateTable) {
				$database->exec('DELETE FROM `' . SchemaFilesState::table . "` WHERE name LIKE '" . $this->prefix . "%'");
			} else {
				$database->exec('DROP TABLE `' . SchemaFilesState::table . '`');
			}
		}
	}

	protected function file($name) {
		return $this->schema->path('fields') . "$this->prefix$name.php";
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
		$this->check('export: unknown name reported', 'skipped: no such field', $this->action($results, 'nope'));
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

		$file->write($this->file('rep'), [ 'name' => $this->prefix . 'rep', 'type' => 'FieldtypeRepeater', 'label' => 'Repeater' ]);
		$results = $this->schema->apply();
		$this->check('apply: unsupported type refused', true, strpos($this->action($results, 'rep'), 'blocked: FieldtypeRepeater') === 0);
		$this->check('apply: unsupported type not created', null, $fields->get($this->prefix . 'rep'));
		$this->wire()->files->unlink($this->file('rep'));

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

		// unsupported types and system fields are left alone
		$repeater = $fields->newField('FieldtypeRepeater', $this->prefix . 'wbrep', 'Repeater');
		$fields->save($repeater);
		$this->check('write-back: unsupported type gets no file or uid', [ false, '' ], [ is_file($this->file('wbrep')), $api->uid($repeater) ]);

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
}
