<?php namespace ProcessWire;

/**
 * Tests for FieldtypeFile
 *
 */
class WireTest_FieldtypeFile extends WireTest {

	protected $fieldName = WireTests::fieldPrefix . 'file';
	protected $fieldNameSingle = WireTests::fieldPrefix . 'file_single';

	public function init() {
		$this->ensureFields();
	}

	public function execute() {
		$pages = $this->wire()->pages;
		$page = $this->getTestPage();
		$name = $this->fieldName;
		$template = WireTests::templateName;
		$nameSingle = $this->fieldNameSingle;
		$pdf1 = __DIR__ . '/tests/files/php-cheat-sheet.pdf';
		$pdf2 = __DIR__ . '/tests/files/test.pdf';

		foreach(array($pdf1, $pdf2) as $file) {
			if(!is_file($file)) $this->fail("Test file not found: $file");
		}

		$page->of(false);
		$page->get($name)->deleteAll();
		$page->save($name);
		$this->cleanupFixtureFiles($page, array('php-cheat-sheet', 'test'), 'pdf');

		$page->get($name)->add($pdf1);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$files = $page->get($name);
		if(!($files instanceof Pagefiles)) $this->fail('Expected Pagefiles, got: ' . get_class($files));
		if($files->count() !== 1) $this->fail('Expected 1 file, got: ' . $files->count());
		$this->li('Add file verified, count=1');

		$file = $files->first();
		if($file->ext !== 'pdf') $this->fail("Expected ext 'pdf', got: " . var_export($file->ext, true));
		if($file->filesize < 1) $this->fail('Expected filesize > 0, got: ' . $file->filesize);
		if(!$file->url || !$file->filename) $this->fail('Expected url and filename to be set');
		$this->li("Pagefile properties verified: name=$file->name, ext=$file->ext, size=$file->filesizeStr");

		$page->of(false);
		$page->get($name)->first()->description = 'PHP Cheat Sheet';
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->first()->description !== 'PHP Cheat Sheet') {
			$this->fail('Description mismatch: ' . var_export($page->get($name)->first()->description, true));
		}
		$this->li('File description set/get verified');

		$page->of(false);
		$page->get($name)->add($pdf2);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->count() !== 2) {
			$this->fail('Expected 2 files, got: ' . $page->get($name)->count());
		}
		$this->li('Add second file verified, count=2');

		$page->of(false);
		$byName = $page->get($name)->get('php-cheat-sheet.pdf');
		if(!$byName || !($byName instanceof Pagefile)) {
			$this->fail("Expected to find file by name 'php-cheat-sheet.pdf'");
		}
		$this->li("Get file by name verified: $byName->name");

		$this->li('File rename skipped (known core bug: hook not registered due to queue-order issue)');

		$page->of(false);
		$toDelete = $page->get($name)->get('cheatsheet.pdf');
		if($toDelete) {
			$page->get($name)->delete($toDelete);
			$page->save($name);
			$page = $pages->getFresh($page->id);
			$page->of(false);
			if($page->get($name)->count() !== 1) {
				$this->fail('Expected 1 file after delete, got: ' . $page->get($name)->count());
			}
			$this->li('Delete one file verified, count=1');
		}

		$page->of(false);
		$page->get($name)->deleteAll();
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->count() !== 0) {
			$this->fail('Expected 0 files after deleteAll, got: ' . $page->get($name)->count());
		}
		$this->li('deleteAll() verified, count=0');

		$page->of(false);
		$page->get($nameSingle)->deleteAll();
		$page->save($nameSingle);

		$page->of(true);
		$val = $page->get($nameSingle);
		if($val !== null) {
			$this->fail('Expected null for empty single-file field (OF on), got: ' . var_export($val, true));
		}
		$this->li('Empty single-file field returns null (OF on) verified');

		$page->of(false);
		$page->get($nameSingle)->add($pdf1);
		$page->save($nameSingle);
		$page = $pages->getFresh($page->id);
		$page->of(true);
		$val = $page->get($nameSingle);
		if(!($val instanceof Pagefile)) {
			$this->fail('Expected Pagefile for single-file field (OF on), got: ' . gettype($val));
		}
		$this->li("Single-file field returns Pagefile (OF on) verified: $val->name");

		$page->of(false);
		$page->get($nameSingle)->deleteAll();
		$page->save($nameSingle);

		$page->of(false);
		$page->get($name)->add($pdf1);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$page->get($name)->first()->description = 'PHP Cheat Sheet';
		$page->save($name);
		$selectors = array(
			"template=$template, $name=php-cheat-sheet.pdf",
			"template=$template, $name%^=php-cheat",
			"template=$template, $name%\$=sheet.pdf",
			"template=$template, $name.description%=Cheat",
			"template=$template, $name.filesize>0",
			"template=$template, $name.count>0",
			"template=$template, $name!=\"\"",
		);
		foreach($selectors as $selector) {
			$p = $pages->get($selector);
			if($p->id !== $page->id) $this->fail("Selector failed: $selector");
			$this->li("Selector passed: $selector");
		}

		$page->get($name)->deleteAll();
		$page->save($name);
		$p = $pages->get("template=$template, $name=\"\"");
		if($p->id !== $page->id) $this->fail("Selector failed: $name=\"\"");
		$this->li("Selector passed: $name=\"\"");

		$this->testFormatValueKeepsModified($pdf1);
		$this->testCustomFieldsTemplateUpgrade();
		$this->testCustomFieldsTemplateDelete();
		$this->testCrossFieldCopy($pdf1);
	}

	/**
	 * A file added to another field on the same page must have independent ownership (#1863).
	 */
	protected function testCrossFieldCopy($filename) {
		$pages = $this->wire()->pages;
		$parent = $this->getTestPage();
		foreach(['source', 'destination'] as $deleteFrom) {
			$page = $pages->new(['parent' => $parent, 'template' => $parent->template, 'name' => 'wire-test-file-copy-' . uniqid()]);
			try {
				$page->of(false);
				$source = $page->get($this->fieldName);
				$destination = $page->get($this->fieldNameSingle);
				$source->add($filename);
				$page->save($this->fieldName);
				$file = $source->first();
				$file->description = 'Copied description';
				$source->add($file);
				$this->check('Re-adding to the same file field does not duplicate', 1, $source->count());
				$destination->add($file);
				$copy = $destination->first();
				$this->check('Cross-field file is a separate object', false, $copy === $file);
				$this->check('Cross-field file has a unique filename', false, $copy->filename === $file->filename);
				$this->check('Cross-field file belongs to destination field', $this->fieldNameSingle, $copy->field->name);
				$this->check('Cross-field file preserves description', $file->description, $copy->description);
				$page->save();
				$page = $pages->getFresh($page->id);
				$page->of(false);
				$source = $page->get($this->fieldName);
				$destination = $page->get($this->fieldNameSingle);
				$this->check('Both file copies exist after reload', true, is_file($source->first()->filename) && is_file($destination->first()->filename));
				$remove = $deleteFrom === 'source' ? $source : $destination;
				$keep = $deleteFrom === 'source' ? $destination : $source;
				$keepFilename = $keep->first()->filename;
				$remove->delete($remove->first());
				$page->save($remove->field->name);
				$this->check("Deleting $deleteFrom file preserves the other field's file", true, is_file($keepFilename));
			} finally {
				$pages->delete($page, true);
			}
		}
	}

	/**
	 * Formatting descriptions and tags for output does not change file modified time or mark the page changed
	 * (processwire/processwire-issues#2371)
	 *
	 * @param string $pdf
	 *
	 */
	protected function testFormatValueKeepsModified($pdf) {
		$pages = $this->wire()->pages;
		$database = $this->wire()->database;
		$field = $this->wire()->fields->get($this->fieldName);
		$name = $this->fieldName;
		$page = $this->getTestPage();
		$textformatters = $field->get('textformatters');
		$useTags = $field->get('useTags');

		try {
			$field->set('textformatters', array('TextformatterEntities'));
			$field->set('useTags', 1);
			$page->of(false);
			$page->get($name)->deleteAll();
			$page->get($name)->add($pdf);
			$page->save($name);
			$file = $page->get($name)->first();
			$file->description = "Let's talk";
			$file->tags = 'rock&roll';
			$page->save($name);

			// saving always sets modified to the current time, so set an earlier stored time directly
			$modified = '2020-01-02 03:04:05';
			$query = $database->prepare('UPDATE ' . $field->getTable() . ' SET modified=:modified WHERE pages_id=:id');
			$query->bindValue(':modified', $modified);
			$query->bindValue(':id', $page->id, \PDO::PARAM_INT);
			$query->execute();

			$page = $pages->getFresh($page->id);
			$page->of(true);
			$file = $page->get($name)->first();
			$this->check('formatValue() entity encodes description', 'Let&#039;s talk', $file->description);
			$this->check('formatValue() entity encodes tags', 'rock&amp;roll', $file->tags);
			$this->check('formatValue() keeps stored modified time', strtotime($modified), $file->modified);
			$this->check('formatValue() does not mark the page changed', false, $page->isChanged($name));
		} finally {
			$field->set('textformatters', $textformatters);
			$field->set('useTags', $useTags);
			$page = $pages->getFresh($page->id);
			$page->of(false);
			$page->get($name)->deleteAll();
			$page->save($name);
		}
	}

	protected function testCustomFieldsTemplateUpgrade() {
		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$fieldgroups = $this->wire()->fieldgroups;
		$fieldtype = $this->wire()->modules->get('FieldtypeFile');
		$suffix = substr(md5(microtime(true)), 0, 8);
		$fieldNames = array(
			'FieldtypeFile' => WireTests::fieldPrefix . "file_custom_$suffix",
			'FieldtypeImage' => WireTests::fieldPrefix . "image_custom_$suffix",
		);
		$templateNames = array(
			"field-{$fieldNames['FieldtypeFile']}",
			"field-x-{$fieldNames['FieldtypeFile']}",
			"field-{$fieldNames['FieldtypeImage']}",
		);
		$customFields = array();
		$customTemplates = array();

		try {
			foreach($fieldNames as $type => $fieldName) {
				$field = $fields->newField($type, $fieldName, 'Test Custom Fields');
				$field->save();
				$customFields[] = $field;
			}

			foreach($templateNames as $templateName) {
				$customTemplates[] = $templates->add($templateName, array('noGlobal' => true));
			}

			$wire = $this->wire();
			$fuel = $wire->fuel();
			$deferred = false;
			try {
				$fuel->remove('fields');
				$fuel->remove('templates');
				$fieldtype->upgrade(107, 108);
				$deferred = true;
			} finally {
				$fuel->set('fields', $fields, true);
				$fuel->set('templates', $templates, true);
			}
			$this->check('upgrade defers when fields and templates API variables are unavailable', true, $deferred);

			$customTemplates[0]->noGlobal = 0;
			$customTemplates[0]->save();
			$fieldtype->upgrade(107, 108);
			$this->check('upgrade ignores field-* template without noGlobal', 0, (int) $customTemplates[0]->noParents);
			$this->check('upgrade sets noParents on field-x-* template', 1, (int) $customTemplates[1]->noParents);
			$this->check('upgraded field-x-* template disallows new pages', false, $customTemplates[1]->allowNewPages());
			$this->check('upgrade sets noParents on image field template', 1, (int) $customTemplates[2]->noParents);
			$this->check('upgraded image field template disallows new pages', false, $customTemplates[2]->allowNewPages());

			$customTemplates[0]->noGlobal = 1;
			$customTemplates[0]->save();
			$fieldtype->upgrade(107, 108);
			$this->check('upgrade sets noParents on field-* template', 1, (int) $customTemplates[0]->noParents);
			$this->check('upgraded field-* template disallows new pages', false, $customTemplates[0]->allowNewPages());
		} finally {
			foreach($customTemplates as $template) {
				if(!$template->id) continue;
				$fieldgroup = $template->fieldgroup;
				$templates->delete($template);
				if($fieldgroup && $fieldgroup->id) $fieldgroups->delete($fieldgroup);
			}
			foreach($customFields as $field) {
				if($field->id) $fields->delete($field);
			}
		}
	}

	protected function testCustomFieldsTemplateDelete() {
		$fields = $this->wire()->fields;
		$templates = $this->wire()->templates;
		$fieldgroups = $this->wire()->fieldgroups;
		$suffix = substr(md5(microtime(true)), 0, 8);
		$names = array(
			'FieldtypeFile' => WireTests::fieldPrefix . "file_del_$suffix",
			'FieldtypeImage' => WireTests::fieldPrefix . "image_del_$suffix",
		);
		// enabled custom fields for the file field, disabled for the image field
		$templateNames = array(
			'FieldtypeFile' => "field-{$names['FieldtypeFile']}",
			'FieldtypeImage' => "field-x-{$names['FieldtypeImage']}",
		);
		$other = null;
		try {
			// a template that only shares the naming, for a field of another type, is left alone
			$other = $templates->add("field-title", array('noGlobal' => true, 'noParents' => true));
			foreach($names as $type => $name) {
				$field = $fields->newField($type, $name, 'Test Custom Fields Delete');
				$field->save();
				$templates->add($templateNames[$type], array('noGlobal' => true, 'noParents' => true));
				$fields->delete($field);
				$this->check("$type: deleting the field deletes its custom fields template", array(null, null), array(
					$templates->get($templateNames[$type]), $fieldgroups->get($templateNames[$type])
				));
			}
			$this->check('custom fields template of another field is kept', true, $templates->get('field-title') instanceof Template);
		} finally {
			foreach($names as $name) {
				$field = $fields->get($name);
				if($field) $fields->delete($field);
			}
			$templateNames[] = 'field-title';
			foreach($templateNames as $templateName) {
				$template = $templateName === 'field-title' && !$other ? null : $templates->get($templateName);
				if(!$template) continue;
				$fieldgroup = $template->fieldgroup;
				$templates->delete($template);
				if($fieldgroup && $fieldgroup->id && $fieldgroups->get($fieldgroup->name)) $fieldgroups->delete($fieldgroup);
			}
		}
	}

	protected function ensureFields() {
		$fields = $this->wire()->fields;
		$modules = $this->wire()->modules;
		$page = $this->getTestPage();
		$fieldtype = $modules->get('FieldtypeFile');
		$field = $fields->get($this->fieldName);
		$fieldSingle = $fields->get($this->fieldNameSingle);

		if(!$field) {
			$field = new FileField();
			$field->name = $this->fieldName;
			$field->type = $fieldtype;
			$field->label = 'Test File';
			$field->extensions = 'pdf';
			$field->maxFiles = 0;
			$field->outputFormat = FieldtypeFile::outputFormatArray;
			$field->save();
			$this->li("Created field: $field->name");
		}

		if(!$fieldSingle) {
			$fieldSingle = new FileField();
			$fieldSingle->name = $this->fieldNameSingle;
			$fieldSingle->type = $fieldtype;
			$fieldSingle->label = 'Test File Single';
			$fieldSingle->extensions = 'pdf';
			$fieldSingle->maxFiles = 1;
			$fieldSingle->outputFormat = FieldtypeFile::outputFormatSingle;
			$fieldSingle->save();
			$this->li("Created field: $fieldSingle->name");
		}

		$fieldgroup = $page->template->fieldgroup;
		foreach(array($field, $fieldSingle) as $f) {
			if(!$fieldgroup->hasField($f)) {
				$fieldgroup->add($f);
				$fieldgroup->save();
				$this->li("Added field to fieldgroup: $f->name");
			}
		}
	}

	protected function cleanupFixtureFiles(Page $page, array $basenames, $extension) {
		$path = $page->filesPath();
		if(!is_dir($path)) return;
		foreach($basenames as $basename) {
			foreach(glob($path . $basename . '*.' . $extension) as $filename) {
				$this->wire()->files->unlink($filename);
			}
		}
	}
}
