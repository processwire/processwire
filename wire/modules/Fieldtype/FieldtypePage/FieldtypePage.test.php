<?php namespace ProcessWire;

/**
 * Tests for FieldtypePage
 *
 */
class WireTest_FieldtypePage extends WireTest {

	protected $fieldName = WireTests::fieldPrefix . 'page';
	protected $fieldNameOrFalse = WireTests::fieldPrefix . 'page_or_false';
	protected $fieldNameOrNull = WireTests::fieldPrefix . 'page_or_null';

	public function init() {
		$this->ensureFields();
	}

	public function execute() {
		$pages = $this->wire()->pages;
		$page = $this->getTestPage();
		$refPage = $pages->get(1);
		if(!$refPage->id) $this->fail('Could not load reference page (id=1)');

		$name = $this->fieldName;
		$template = WireTests::templateName;
		$page->of(false);
		$page->set($name, $refPage);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$val = $page->get($name);
		if(!($val instanceof PageArray)) $this->fail('Expected PageArray, got: ' . get_class($val));
		if($val->count() !== 1 || $val->first()->id !== $refPage->id) {
			$this->fail("Expected PageArray with id=$refPage->id, got count=$val->count()");
		}
		$this->li('derefAsPage=0: set by Page object, got PageArray with 1 item verified');

		$page->set($name, $refPage->id);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$val = $page->get($name);
		if($val->count() !== 1 || $val->first()->id !== $refPage->id) {
			$this->fail("Expected page id=$refPage->id, got: " . $val->count());
		}
		$this->li('derefAsPage=0: set by page ID verified');

		$page->set($name, null);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$val = $page->get($name);
		if(!($val instanceof PageArray) || $val->count() !== 0) {
			$this->fail('Expected empty PageArray, got: ' . var_export($val, true));
		}
		$this->li('derefAsPage=0: empty value returns empty PageArray verified');

		$page->of(false);
		$page->get($name)->add($refPage);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->count() !== 1) {
			$this->fail('Expected 1 after add(), got: ' . $page->get($name)->count());
		}
		$this->li('derefAsPage=0: add() verified');

		$page->of(false);
		$page->get($name)->remove($refPage);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->count() !== 0) {
			$this->fail('Expected 0 after remove(), got: ' . $page->get($name)->count());
		}
		$this->li('derefAsPage=0: remove() verified');

		$name1 = $this->fieldNameOrFalse;
		$page->set($name1, $refPage->id);
		$page->save($name1);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$val = $page->get($name1);
		if(!($val instanceof Page) || $val->id !== $refPage->id) {
			$this->fail("Expected Page with id=$refPage->id, got: " . var_export($val, true));
		}
		$this->li('derefAsPage=1: populated returns Page verified');

		$page->set($name1, null);
		$page->save($name1);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$val = $page->get($name1);
		if($val !== false) {
			$this->fail('Expected false when empty with derefAsPage=1, got: ' . var_export($val, true));
		}
		$this->li('derefAsPage=1: empty returns false verified');

		$name2 = $this->fieldNameOrNull;
		$page->set($name2, $refPage->id);
		$page->save($name2);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$val = $page->get($name2);
		if(!($val instanceof Page) || $val->id !== $refPage->id) {
			$this->fail("Expected Page with id=$refPage->id, got: " . var_export($val, true));
		}
		$this->li('derefAsPage=2: populated returns Page verified');

		$page->set($name2, null);
		$page->save($name2);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$val = $page->get($name2);
		if(!($val instanceof NullPage)) {
			$this->fail('Expected NullPage when empty with derefAsPage=2, got: ' . get_class($val));
		}
		$this->li('derefAsPage=2: empty returns NullPage verified');

		$name = $this->fieldName;
		$page->of(false);
		$page->set($name, $refPage);
		$page->save($name);
		$refTemplateName = $refPage->template->name;
		$selectors = array(
			"template=$template, $name=$refPage->id",
			"template=$template, $name=$refPage->name",
			"template=$template, $name=$refPage->path",
			"template=$template, $name.count>0",
			"template=$template, $name!=\"\"",
			"template=$template, $name.template=$refTemplateName",
		);
		foreach($selectors as $selector) {
			$p = $pages->get($selector);
			if($p->id !== $page->id) $this->fail("Selector failed: $selector");
			$this->li("Selector passed: $selector");
		}

		$field = $this->wire()->fields->get($name);
		$otherRefPage = $pages->get($this->wire()->config->adminRootPageID);
		$references = $pages->newPageArray();
		$references->add($refPage)->add($otherRefPage);
		try {
			$page->set($name, $references);
			$page->save($name);
			$notSelectors = array(
				"$name!=$refPage->name",
				"$name!=$refPage->path",
				"$name.name!=$refPage->name",
				"$name!=$refPage->name|$otherRefPage->name",
			);
			foreach($notSelectors as $selector) {
				$count = $pages->count("id=$page->id, $selector, include=all");
				if($count !== 0) $this->fail("Selector should exclude test page: $selector");
				$this->li("Not-equals selector excluded matching reference: $selector");
			}

			$page = $pages->getFresh($page->id);
			$page->of(false);
			$page->set($name, null);
			$page->save($name);
			$page = $pages->getFresh($page->id);
			$page->of(false);
			$page->set($name, $otherRefPage);
			$page->save($name);
			$selector = "$name!=$refPage->name";
			$count = $pages->count("id=$page->id, $selector, include=all");
			if($count !== 1) $this->fail("Selector should include test page: $selector");
			$this->li("Not-equals selector included non-matching reference: $selector");
			$page->set($name1, $refPage);
			$page->save($name1);
			$multiSelector = "$name|$name1!=$refPage->name";
			$count = $pages->count("id=$page->id, $multiSelector, include=all");
			if($count !== 1) $this->fail("Multi-field selector should include test page: $multiSelector");
			$this->li("Multi-field not-equals selector retains OR behavior: $multiSelector");

			$finder = $this->wire(new PageFinder());
			$query = $finder->find(new Selectors("$selector, include=all"), array('returnQuery' => true));
			$sql = $query->getQuery();
			if(strpos($sql, 'SELECT COUNT(*) FROM ' . $field->getTable()) !== false) {
				$this->fail('Not-equals selector should not use a correlated subquery');
			}
			$join = 'LEFT JOIN ' . $field->getTable() . ' AS ' . $field->getTable() . '__not';
			if(strpos($sql, $join) === false || strpos($sql, '.pages_id IS NULL') === false) {
				$this->fail('Not-equals selector should use an anti-join');
			}
			$this->li('Not-equals page-name selector uses anti-join verified');

		} finally {
			$page->set($name, null);
			$page->set($name1, null);
			$page->save($name);
			$page->save($name1);
		}

		$p = $pages->get("template=$template, $name=\"\"");
		if($p->id !== $page->id) $this->fail("Selector failed: $name=\"\"");
		$this->li("Selector passed: $name=\"\"");
		$p = $pages->get("id=$page->id, $name!=$refPage->name, include=all");
		if($p->id !== $page->id) $this->fail("Selector failed for page without field value: $name!=$refPage->name");
		$this->li('Not-equals selector includes page without field value verified');

		// export converts template IDs to names, import converts them back
		$templates = $this->wire()->templates;
		$ids = array($templates->get('home')->id, $templates->get('admin')->id);
		$exportField = $this->wire()->fields->newField('FieldtypePage', $this->fieldName . '_export');
		$exportField->set('template_ids', $ids);
		$data = $exportField->getExportData();
		$names = array_merge((array) $data['template_id'], array_values((array) $data['template_ids']));
		sort($names);
		$this->check('export converts template_id and template_ids to names', array('admin', 'home'), $names);
		$data = $exportField->type->importConfigData($exportField, $data);
		$importIds = array_merge((array) $data['template_id'], array_values((array) $data['template_ids']));
		sort($importIds);
		sort($ids);
		$this->check('import converts template names back to IDs', $ids, array_map('intval', $importIds));

		$this->testCountValidRefs();
		$this->testTrashPageRefs();
		$this->testTrashPageRefsChunkBoundary();
		$this->testOrOfNames();
		$this->testSetValueTypes();
		$this->testDerefAsPageContext();
	}

	/**
	 * Setting a multi-page field to a PageArray replaces its value, while setting it to a page ID, Page,
	 * array or string adds to it (processwire/processwire-issues#1900), including a string of multiple paths
	 *
	 */
	protected function testSetValueTypes() {
		$pages = $this->wire()->pages;
		$name = $this->fieldName;
		$page = $this->getTestPage();
		$ids = $pages->findIDs("has_parent!=2, id>1, id!=$page->id, template!=user|role|permission|language, include=hidden, sort=id, limit=4");
		if(count($ids) < 4) {
			$this->li('Skipped set value type checks: fewer than 4 pages to reference');
			return;
		}
		list($a, $b, $c, $d) = $ids;
		$pathC = $pages->get($c)->path;
		$pathD = $pages->get($d)->path;
		$cases = array(
			'PageArray replaces' => array($pages->getById(array($c, $d)), "$c,$d"),
			'Page adds' => array($pages->get($c), "$a,$b,$c"),
			'page ID adds' => array($c, "$a,$b,$c"),
			'pipe-separated IDs add' => array("$c|$d", "$a,$b,$c,$d"),
			'array of IDs adds' => array(array($c, $d), "$a,$b,$c,$d"),
			'-ID removes' => array("-$b", "$a"),
			'newline-separated paths add' => array("$pathC\n$pathD", "$a,$b,$c,$d"),
			'pipe-separated paths add' => array("$pathC|$pathD", "$a,$b,$c,$d"),
		);
		try {
			foreach($cases as $label => $case) {
				list($value, $expected) = $case;
				$page->of(false);
				$page->set($name, $pages->getById(array($a, $b)));
				$page->save($name);
				$page = $pages->getFresh($page->id);
				$page->of(false);
				$page->set($name, $value);
				$page->save($name);
				$page = $pages->getFresh($page->id);
				$this->check("set value type: $label", $expected, $page->get($name)->implode(',', 'id'));
			}
		} finally {
			$page->of(false);
			$page->set($name, null);
			$page->save($name);
		}
	}

	/**
	 * An OR of page names (i.e. roles=superuser|guest) finds the same pages as the same pages by ID
	 *
	 * The names are first checked against the pages table, with a query that must also be valid
	 * where every selected column has to be grouped or aggregated (PostgreSQL, ONLY_FULL_GROUP_BY).
	 *
	 */
	protected function testOrOfNames() {
		$pages = $this->wire()->pages;
		$roles = $this->wire()->roles;
		$superuser = $roles->get('superuser');
		$guest = $roles->getGuestRole();
		$byID = $pages->findIDs("template=user, roles=$superuser->id|$guest->id, include=all");
		$error = '';
		try {
			$byName = $pages->findIDs('template=user, roles=superuser|guest, include=all');
		} catch(\Exception $e) {
			$byName = array();
			$error = $e->getMessage();
		}
		$this->check('an OR of names runs', '', $error);
		$this->check('an OR of names finds the same pages as by ID', $byID, $byName);
		$this->check('an OR of names with one that does not exist ignores it', $byID, $pages->findIDs('template=user, roles=superuser|guest|no-such-role, include=all'));
	}

	/**
	 * Test that 'count' subfield selectors count countable pages rather than stored rows
	 *
	 * A row referencing a trashed page (or an unpublished page, unless the field has
	 * allowUnpub set) is not part of the field's value, so it must not match a count
	 * selector either. See processwire/processwire-issues#1519
	 *
	 */
	protected function testCountValidRefs() {
		$pages = $this->wire()->pages;
		$fields = $this->wire()->fields;
		$source = $this->getTestPage();
		$template = $source->template;
		$field = $fields->get($this->fieldName);
		$name = $field->name;
		$trashPageRefs = $field->get('trashPageRefs');
		$allowUnpub = $field->get('allowUnpub');
		$targets = array();

		try {
			// keep rows referencing trashed pages stored in the field table for this test
			$field->set('trashPageRefs', FieldtypePage::trashPageRefsKeep);
			$field->set('allowUnpub', 0);
			$field->save();

			foreach(array(1, 2, 3) as $num) {
				$targets[$num] = $pages->new(array(
					'template' => $template,
					'parent' => $source,
					'title' => "FieldtypePage count target $num",
				));
			}

			$source->of(false);
			$source->set($name, null);
			foreach($targets as $target) $source->get($name)->add($target);
			$source->save($name);

			$this->check('Count matches with all referenced pages countable', 1,
				$pages->count("id=$source->id, $name.count=3, include=all"));

			$pages->trash($targets[3]);
			$source = $pages->getFresh($source->id);
			$source->of(false);

			$this->check('Loaded value excludes trashed reference', 2, $source->get($name)->count());
			$this->check('count=N matches count of loaded value, not stored rows', 1,
				$pages->count("id=$source->id, $name.count=2, include=all"));
			$this->check('count>N does not count trashed references', 0,
				$pages->count("id=$source->id, $name.count>2, include=all"));
			$this->check('Same field may use count twice in one selector', 1,
				$pages->count("id=$source->id, $name.count>1, $name.count<3, include=all"));

			$targets[2]->of(false);
			$targets[2]->addStatus(Page::statusUnpublished);
			$targets[2]->save();

			$this->check('Unpublished reference not counted by default', 1,
				$pages->count("id=$source->id, $name.count=1, include=all"));

			$field->set('allowUnpub', 1);
			$field->save();

			$this->check('Unpublished reference counted when field allows unpublished pages', 1,
				$pages->count("id=$source->id, $name.count=2, include=all"));
			$this->check('Trashed reference still not counted when field allows unpublished pages', 0,
				$pages->count("id=$source->id, $name.count=3, include=all"));

			$field->set('allowUnpub', 0);
			$field->save();

			$pages->trash($targets[1]);

			$this->check('count=0 matches when no countable references remain', 1,
				$pages->count("id=$source->id, $name.count=0, include=all"));
			$this->check('count>0 does not match when no countable references remain', 0,
				$pages->count("id=$source->id, $name.count>0, include=all"));

		} finally {
			$field->set('trashPageRefs', $trashPageRefs);
			$field->set('allowUnpub', $allowUnpub);
			$field->save();
			$source = $pages->getFresh($source->id);
			$source->of(false);
			$source->set($name, null);
			$source->save($name);
			foreach($targets as $target) {
				$target = $pages->get((int) $target->id);
				if($target->id) $pages->delete($target, true);
			}
		}
	}

	/**
	 * Test optional removal and restoration of references to trashed pages
	 *
	 */
	protected function testTrashPageRefs() {
		$pages = $this->wire()->pages;
		$fields = $this->wire()->fields;
		$source = $this->getTestPage();
		$template = $source->template;
		$fieldMulti = $fields->get($this->fieldName);
		$fieldSingle = $fields->get($this->fieldNameOrFalse);
		$settings = array(
			$fieldMulti->id => (int) $fieldMulti->get('trashPageRefs'),
			$fieldSingle->id => (int) $fieldSingle->get('trashPageRefs'),
		);
		$targetParent = null;
		$targetChild = null;

		try {
			$fieldMulti->trashPageRefs = FieldtypePage::trashPageRefsRemove;
			$fieldSingle->trashPageRefs = FieldtypePage::trashPageRefsRemove;
			$fieldMulti->save();
			$fieldSingle->save();

			$targetParent = $pages->new(array(
				'template' => $template,
				'parent' => $source,
				'title' => 'FieldtypePage trash reference parent',
			));
			$targetChild = $pages->new(array(
				'template' => $template,
				'parent' => $targetParent,
				'title' => 'FieldtypePage trash reference child',
			));

			$source->of(false);
			$source->set($fieldMulti->name, null);
			$source->get($fieldMulti->name)->add($targetParent)->add($targetChild);
			$source->set($fieldSingle->name, $targetParent);
			$source->save($fieldMulti->name);
			$source->save($fieldSingle->name);

			$this->check('Trash branch succeeds', true, $pages->trash($targetParent));
			$source = $pages->getFresh($source->id);
			$source->of(false);
			$this->check('Trashed branch references removed from multi field', 0, $source->get($fieldMulti->name)->count());
			$this->check('Trashed page reference removed from single field', false, $source->get($fieldSingle->name));
			$this->check(
				'Empty-count selector matches after references are removed',
				1,
				$pages->count("id=$source->id, $fieldMulti->name.count=0, include=all")
			);

			$current = $pages->get(1);
			$source->get($fieldMulti->name)->add($current);
			$source->set($fieldSingle->name, $current);
			$source->save($fieldMulti->name);
			$source->save($fieldSingle->name);

			// Defining a parent also supports test pages whose initial sort value cannot
			// be parsed from their temporary trash name by getRestoreInfo().
			$targetParent->parent = $source;
			$this->check('Restore branch succeeds', true, $pages->restore($targetParent));
			$source = $pages->getFresh($source->id);
			$source->of(false);
			$this->check(
				'Restored branch references retain order before current multi value',
				array($targetParent->id, $targetChild->id, $current->id),
				$source->get($fieldMulti->name)->explode('id')
			);
			$this->check(
				'Current single value takes precedence over restored reference',
				$current->id,
				$source->get($fieldSingle->name)->id
			);
			$this->check(
				'Restored parent reference metadata removed',
				null,
				$targetParent->meta(FieldtypePageTrash::metaKey)
			);
			$this->check(
				'Restored child reference metadata removed',
				null,
				$targetChild->meta(FieldtypePageTrash::metaKey)
			);

		} finally {
			$source = $pages->getFresh($source->id);
			$source->of(false);
			$source->set($fieldMulti->name, null);
			$source->set($fieldSingle->name, null);
			$source->save($fieldMulti->name);
			$source->save($fieldSingle->name);

			foreach(array($targetChild, $targetParent) as $target) {
				if(!$target instanceof Page || !$target->id) continue;
				$target = $pages->get($target->id);
				if($target->id) $pages->delete($target, true);
			}

			$fieldMulti->trashPageRefs = $settings[$fieldMulti->id];
			$fieldSingle->trashPageRefs = $settings[$fieldSingle->id];
			$fieldMulti->save();
			$fieldSingle->save();
		}
	}

	/**
	 * Test trash reference handling across the 500-page chunk boundary
	 *
	 */
	protected function testTrashPageRefsChunkBoundary() {
		$pages = $this->wire()->pages;
		$database = $this->wire()->database;
		$source = $this->getTestPage();
		$field = $this->wire()->fields->get($this->fieldName);
		$setting = (int) $field->get('trashPageRefs');
		$numTargets = FieldtypePage::deleteChunkSize + 1;
		$branch = null;
		$targetIds = array();

		try {
			$field->trashPageRefs = FieldtypePage::trashPageRefsRemove;
			$field->save();
			$branch = $pages->new(array(
				'template' => $source->template,
				'parent' => $source,
				'title' => 'FieldtypePage trash chunk branch',
			));
			$value = $pages->newPageArray();
			for($n = 1; $n <= $numTargets; $n++) {
				$target = $pages->new(array(
					'template' => $source->template,
					'parent' => $branch,
					'name' => "wire-test-trash-ref-$n",
					'title' => "FieldtypePage trash reference $n",
				));
				$value->add($target);
				$targetIds[] = $target->id;
			}

			$source->of(false);
			$source->set($field->name, $value);
			$source->save($field->name);
			$this->check('Chunk-boundary branch trash succeeds', true, $pages->trash($branch));
			$source = $pages->getFresh($source->id);
			$source->of(false);
			$this->check('Chunk-boundary references removed', 0, $source->get($field->name)->count());

			$ids = implode(',', $targetIds);
			$query = $database->prepare(
				"SELECT COUNT(*) FROM pages_meta WHERE name=:name AND source_id IN($ids)"
			);
			$query->bindValue(':name', FieldtypePageTrash::metaKey);
			$query->execute();
			$this->check('Chunk-boundary metadata saved for every target', $numTargets, (int) $query->fetchColumn());

			$branch->parent = $source;
			$this->check('Chunk-boundary branch restore succeeds', true, $pages->restore($branch));
			$source = $pages->getFresh($source->id);
			$source->of(false);
			$value = $source->get($field->name);
			$this->check('Chunk-boundary references restored', $numTargets, $value->count());
			$this->check('Chunk-boundary first reference retains order', reset($targetIds), $value->first()->id);
			$this->check('Chunk-boundary last reference retains order', end($targetIds), $value->last()->id);
			$query->execute();
			$this->check('Chunk-boundary metadata removed after restore', 0, (int) $query->fetchColumn());

		} finally {
			$source = $pages->getFresh($source->id);
			$source->of(false);
			$source->set($field->name, null);
			$source->save($field->name);
			if($branch instanceof Page && $branch->id) {
				$branch = $pages->get($branch->id);
				if($branch->id) $pages->delete($branch, true);
			}
			$field->trashPageRefs = $setting;
			$field->save();
		}
	}

	/**
	 * A derefAsPage override in template context applies to blank, set, save and load
	 * (processwire/processwire-issues#1798)
	 *
	 */
	protected function testDerefAsPageContext() {
		$pages = $this->wire()->pages;
		$fields = $this->wire()->fields;
		$refPage = $pages->get(1);
		$fieldgroup = $this->getTestPage()->template->fieldgroup;

		$setContext = function($name, $derefAsPage) use($fields, $fieldgroup) {
			$field = $fieldgroup->getFieldContext($fields->get($name));
			$field->set('derefAsPage', $derefAsPage);
			$fields->saveFieldgroupContext($field, $fieldgroup);
		};

		$tests = array(
			// field name => [ base derefAsPage, context derefAsPage ]
			$this->fieldName => array(FieldtypePage::derefAsPageArray, FieldtypePage::derefAsPageOrNullPage),
			$this->fieldNameOrNull => array(FieldtypePage::derefAsPageOrNullPage, FieldtypePage::derefAsPageArray),
		);

		foreach($tests as $name => $settings) {
			list($base, $context) = $settings;
			$setContext($name, $context);
			try {
				$page = $pages->getFresh($this->getTestPage()->id);
				$page->of(false);
				$page->set($name, null);
				$blank = $page->get($name);
				$blankType = $blank instanceof PageArray && !$blank->count() ? 'PageArray' : get_class($blank);
				$set = $page->set($name, $refPage)->get($name);
				$page->save($name);
				$loaded = $pages->getFresh($page->id)->get($name);
				if($context == FieldtypePage::derefAsPageArray) {
					$this->check("context derefAsPage=$context: blank value is PageArray", 'PageArray', $blankType);
					$this->check("context derefAsPage=$context: set value is PageArray", true, $set instanceof PageArray && $set->has($refPage));
					$this->check("context derefAsPage=$context: loaded value is PageArray", true, $loaded instanceof PageArray && $loaded->has($refPage));
				} else {
					$this->check("context derefAsPage=$context: blank value is NullPage", 'ProcessWire\\NullPage', $blankType);
					$this->check("context derefAsPage=$context: set value is Page", $refPage->id, $set instanceof Page ? $set->id : null);
					$this->check("context derefAsPage=$context: loaded value is Page", $refPage->id, $loaded instanceof Page ? $loaded->id : null);
				}
				$page->set($name, null);
				$page->save($name);
			} finally {
				$setContext($name, $base);
			}
		}
	}

	protected function ensureFields() {
		$fields = $this->wire()->fields;
		$modules = $this->wire()->modules;
		$page = $this->getTestPage();
		$fieldtype = $modules->get('FieldtypePage');
		$this->ensureField($fields, $fieldtype, $this->fieldName, 'Test Page', FieldtypePage::derefAsPageArray);
		$this->ensureField($fields, $fieldtype, $this->fieldNameOrFalse, 'Test Page Or False', FieldtypePage::derefAsPageOrFalse);
		$this->ensureField($fields, $fieldtype, $this->fieldNameOrNull, 'Test Page Or NullPage', FieldtypePage::derefAsPageOrNullPage);

		$fieldgroup = $page->template->fieldgroup;
		foreach(array($this->fieldName, $this->fieldNameOrFalse, $this->fieldNameOrNull) as $name) {
			$field = $fields->get($name);
			if(!$fieldgroup->hasField($field)) {
				$fieldgroup->add($field);
				$fieldgroup->save();
				$this->li("Added field to fieldgroup: $field->name");
			}
		}
	}

	protected function ensureField(Fields $fields, Fieldtype $fieldtype, $name, $label, $derefAsPage) {
		$field = $fields->get($name);
		if($field) return;

		$field = new PageField();
		$field->name = $name;
		$field->type = $fieldtype;
		$field->label = $label;
		$field->derefAsPage = $derefAsPage;
		$field->save();
		$this->li("Created field: $field->name");
	}
}
