<?php namespace ProcessWire;

/**
 * Tests for FieldtypeRepeater
 *
 */
class WireTest_FieldtypeRepeater extends WireTest {

	protected $fieldName = WireTests::fieldPrefix . 'repeater';
	protected $subFieldName = WireTests::fieldPrefix . 'headline';

	public function init() {
		$this->ensureField();
	}

	public function execute() {
		$pages = $this->wire()->pages;
		$fields = $this->wire()->fields;
		$page = $this->getTestPage();
		$name = $this->fieldName;
		$template = WireTests::templateName;
		$subTextField = $fields->get($this->subFieldName);

		// run before any test deletes a page, which prevents repeater page parents from being created until
		// a new repeater item is requested (FieldtypeRepeater::deletePageField property)
		$this->testImportEmpty($fields->get($name));
		$this->testPreloadWithoutField();

		$page->of(false);
		foreach($page->get($name) as $item) {
			$page->get($name)->remove($item);
		}
		$page->save($name);

		$val = $page->get($name);
		if(!($val instanceof RepeaterPageArray)) $this->fail('Expected RepeaterPageArray, got: ' . get_class($val));
		$this->li('Empty value is RepeaterPageArray verified');

		$item1 = $page->get($name)->getNewItem();
		if(!($item1 instanceof RepeaterPage)) $this->fail('Expected RepeaterPage from getNewItem(), got: ' . get_class($item1));
		$item1->set($subTextField->name, 'First Item');
		$item1->save();
		$page->save($name);
		$this->li('getNewItem() returns RepeaterPage verified');

		$page = $pages->getFresh($page->id);
		$page->of(false);
		$items = $page->get($name);
		if($items->count() !== 1) $this->fail('Expected 1 item after add, got: ' . $items->count());
		if($items->first()->get($subTextField->name) !== 'First Item') {
			$this->fail("Expected 'First Item', got: " . var_export($items->first()->get($subTextField->name), true));
		}
		$this->li("Item value '$subTextField->name' = 'First Item' verified");

		$item2 = $page->get($name)->getNewItem();
		$item2->set($subTextField->name, 'Second Item');
		$item2->save();
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->count() !== 2) {
			$this->fail('Expected 2 items, got: ' . $page->get($name)->count());
		}
		$this->li('Two items added, count=2 verified');

		$item = $page->get($name)->first();
		if($item->getForPage()->id !== $page->id) {
			$this->fail("Expected getForPage() to return page id=$page->id, got: " . $item->getForPage()->id);
		}
		if($item->getForField()->name !== $name) {
			$this->fail("Expected getForField() to return field '$name', got: " . $item->getForField()->name);
		}
		$this->li('getForPage() and getForField() verified');

		// getForPage() must not change the output formatting state of a cached owner (#2352)
		$of = $pages->outputFormatting;
		$pages->of(true);
		$owner = $pages->get($page->id);
		$owner->of(false);
		$item = $owner->get($name)->first();
		if($item->getForPage() !== $owner) $this->fail('Expected getForPage() to return the owner instance set by wakeupValue');
		$item = $pages->getFresh($item->id);
		if($item->getForPage() !== $owner) $this->fail('Expected getForPage() to return the cached owner instance');
		$ownerOf = $owner->of();
		$pages->of($of);
		if($ownerOf) $this->fail('Expected owner output formatting to remain off after getForPage()');
		$this->li('getForPage() leaves owner output formatting unchanged verified');

		$item = $page->get($name)->first();
		$item->addStatus(Page::statusUnpublished);
		$item->save();

		// API unpublish must mean unpublished, not "new item pending publish".
		$item = $pages->getFresh($item->id);
		$this->check('API unpublish retains unpublished status', true, $item->isUnpublished());
		$this->check('API unpublish removes statusOn', false, $item->hasStatus(Page::statusOn));

		$page = $pages->getFresh($page->id);
		$page->of(true);
		$countFormatted = $page->get($name)->count();

		$page->of(false);
		$countUnformatted = $page->get($name)->count();

		if($countFormatted >= $countUnformatted) {
			$this->fail("Expected OF=on to exclude unpublished items (got $countFormatted), OF=off to include all (got $countUnformatted)");
		}
		$this->li("OF=on excludes unpublished: count=$countFormatted; OF=off includes all: count=$countUnformatted");

		$page->of(false);
		$item = $page->get($name)->first();
		$item->removeStatus(Page::statusUnpublished);
		$item->save();

		$item = $pages->getFresh($item->id);
		$this->check('API publish removes unpublished status', false, $item->isUnpublished());
		$this->check('API publish restores statusOn', true, $item->hasStatus(Page::statusOn));

		$item->addStatus('unpublished');
		$this->check('string unpublish matches the constant', Page::statusUnpublished, $item->status);
		$item->removeStatus('unpublished');
		$this->check('string publish matches the constant', Page::statusOn, $item->status);

		$field = $fields->get($name);
		$fieldtype = $field->type;
		$readyPage = $fieldtype->getBlankRepeaterPage($page, $field);
		$this->check('ready page retains all three status flags',
			Page::statusOn | Page::statusHidden | Page::statusUnpublished, $readyPage->status);
		$readyItems = $fieldtype->getBlankValue($page, $field);
		$readyItems->add($readyPage);
		$this->check('getNewItem reuses a ready item', $readyPage, $readyItems->getNewItem());
		$this->check('activating a ready item retains only statusOn', Page::statusOn, $readyPage->status);

		$item->status = Page::statusOn | Page::statusUnpublished;
		$this->check('direct assignment still expresses pending publish', 2049, $item->status);
		$item->status = Page::statusOn;
		$this->testCombinedStatusMasks($item);
		$item->save();
		$this->testPendingPublication($field, $subTextField);
		$this->testImport($field, $subTextField);
		$this->testReplaceValue($field, $subTextField);

		$page = $pages->getFresh($page->id);
		$page->of(false);
		$toRemove = $page->get($name)->first();
		$page->get($name)->remove($toRemove);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->count() !== 1) {
			$this->fail('Expected 1 item after remove, got: ' . $page->get($name)->count());
		}
		$this->li('remove() item verified, count=1');

		$byIndex = $page->get($name)->eq(0);
		if(!($byIndex instanceof RepeaterPage)) $this->fail('Expected RepeaterPage from eq(0), got: ' . get_class($byIndex));
		$this->li("eq(0) index access verified: '" . $byIndex->get($subTextField->name) . "'");

		$page->of(false);
		$items = $page->get($name);
		foreach($items as $item) $items->remove($item);
		$page->save($name);
		$item = $page->get($name)->getNewItem();
		$item->set($subTextField->name, 'Selector Test Item');
		$item->save();
		$page->save($name);
		$sub = $subTextField->name;
		$selectors = array(
			"template=$template, $name.count>0",
			"template=$template, $name.count=1",
			"template=$template, $name.$sub*=Selector Test",
			"template=$template, $name.$sub~=Item",
			"template=$template, $name.$sub^=Selector",
		);
		foreach($selectors as $selector) {
			$p = $pages->get($selector);
			if($p->id !== $page->id) $this->fail("Selector failed: $selector");
			$this->li("Selector passed: $selector");
		}

		$page = $pages->getFresh($page->id);
		$page->of(false);
		$items = $page->get($name);
		foreach($items as $item) $items->remove($item);
		$page->save($name);
		$p = $pages->get("template=$template, $name.count=0");
		if($p->id !== $page->id) $this->fail("Selector failed: $name.count=0");
		$this->li("Selector passed: $name.count=0");

		$field = $fields->get($name);
		$repeaterTitle = $field->repeaterTitle;
		try {
			$field->repeaterTitle = "{{$subTextField->name}} #f5f5f5";
			$field->save();
			$item = $page->get($name)->getNewItem();
			$item->set($subTextField->name, 'Light color test');
			$item->save();
			$page->save($name);

			$this->wire()->wire('adminTheme', $this->wire()->modules->get('AdminThemeUikit'));
			$page = $pages->getFresh($page->id);
			$page->of(false);
			$inputfield = $field->type->getInputfield($page, $field);
			$inputfield->render();
			$styles = $this->wire()->adminTheme->getExtraMarkup();
			if(strpos($styles['head'], 'background-color: #f5f5f5; outline-color: #f5f5f5; color: #111;') === false) {
				$this->fail('Expected light custom repeater color to use dark header text');
			}
			if(strpos($styles['head'], '--pw-text-color: #111;') === false) {
				$this->fail('Expected light custom repeater color to use a dark text color variable');
			}
			$this->li('Light custom repeater colors use dark header text verified');
		} finally {
			$field->repeaterTitle = $repeaterTitle;
			$field->save();
			$page = $pages->getFresh($page->id);
			$page->of(false);
			foreach($page->get($name) as $item) $page->get($name)->remove($item);
			$page->save($name);
		}

		// verify that a "ready" item added to satisfy repeaterMinItems is rendered fully loaded
		// and open, rather than as a collapsed ajax placeholder, so that its required field
		// states are visible without first having to click to open/load it
		$minItems = $field->repeaterMinItems;
		$loading = $field->repeaterLoading;
		$collapse = $field->repeaterCollapse;
		$required = $subTextField->required;
		try {
			$field->repeaterMinItems = 1;
			$field->repeaterLoading = FieldtypeRepeater::loadingAll;
			$field->repeaterCollapse = FieldtypeRepeater::collapseExisting;
			$field->save();
			$subTextField->required = 1;
			$subTextField->save();

			$page = $pages->getFresh($page->id);
			$page->of(false);
			foreach($page->get($name) as $item) $page->get($name)->remove($item);
			$page->save($name);

			$page = $pages->getFresh($page->id);
			$page->of(false);
			$inputfield = $field->type->getInputfield($page, $field);
			$out = $inputfield->render();

			if(strpos($out, 'InputfieldRepeaterMinItem') === false) {
				$this->fail('Expected a min item to be present in rendered markup');
			} else if(strpos($out, 'InputfieldRepeaterMinItem') !== false
				&& preg_match('/InputfieldRepeaterMinItem[^"\']*InputfieldStateCollapsed|InputfieldStateCollapsed[^"\']*InputfieldRepeaterMinItem/', $out)) {
				$this->fail('Expected min item to not be collapsed');
			} else {
				$this->li('Min item not rendered collapsed, verified');
			}

			if(strpos($out, 'InputfieldStateRequired') === false) {
				$this->fail('Expected required field state to be present in min item markup (not ajax deferred)');
			} else {
				$this->li('Min item required field state visible without ajax load, verified');
			}
		} finally {
			$field->repeaterMinItems = $minItems;
			$field->repeaterLoading = $loading;
			$field->repeaterCollapse = $collapse;
			$field->save();
			$subTextField->required = $required;
			$subTextField->save();
			$page = $pages->getFresh($page->id);
			$page->of(false);
			foreach($page->get($name) as $item) $page->get($name)->remove($item);
			$page->save($name);
		}

		$this->testNonAjaxItemSorts();

		// verify item inputfields are built from unformatted values even after something
		// got a formatted value of the repeater field first (issue #2343)
		$loading = $field->repeaterLoading;
		$collapse = $field->repeaterCollapse;
		$textformatters = $subTextField->textformatters;
		try {
			$field->repeaterLoading = FieldtypeRepeater::loadingAll;
			$field->repeaterCollapse = FieldtypeRepeater::collapseNone;
			$field->save();
			if(!in_array('TextformatterEntities', (array) $subTextField->textformatters, true)) {
				$subTextField->textformatters = array_merge((array) $subTextField->textformatters, array('TextformatterEntities'));
				$subTextField->save();
			}

			$page = $pages->getFresh($page->id);
			$page->of(false);
			$item = $page->get($name)->getNewItem();
			$item->set($subTextField->name, 'Ampersand & Test');
			$item->save();
			$page->save($name);

			$page = $pages->getFresh($page->id);
			$page->of(false);
			$page->getFormatted($name);
			$item = $page->getUnformatted($name)->first();
			if(!$item->of()) $this->fail('Formatted get did not enable output formatting on shared item page');

			$inputfield = $field->type->getInputfield($page, $field);
			$out = $inputfield->render();
			if(!$item->of()) $this->fail('Item output formatting state was not restored after rendering inputs');
			if(strpos($out, 'value="Ampersand &amp;amp; Test"') !== false) {
				$this->fail('Item inputfield was built from formatted value');
			} else if(strpos($out, 'value="Ampersand &amp; Test"') === false) {
				$this->fail('Expected raw item value in rendered inputfield markup');
			} else {
				$this->li('Item inputfields built from unformatted value after formatted get, verified');
			}
		} finally {
			$field->repeaterLoading = $loading;
			$field->repeaterCollapse = $collapse;
			$field->save();
			$subTextField->textformatters = $textformatters;
			$subTextField->save();
			$page = $pages->getFresh($page->id);
			$page->of(false);
			foreach($page->get($name) as $item) $page->get($name)->remove($item);
			$page->save($name);
		}
	}

	/**
	 * Non-AJAX additions must use the same zero-based positions as the rendered form (#1845).
	 */
	protected function testNonAjaxItemSorts() {
		$pages = $this->wire()->pages;
		$parent = $this->getTestPage();
		$field = clone $this->wire()->fields->get($this->fieldName);
		$field->repeaterLoading = FieldtypeRepeater::loadingOff;
		$field->repeaterMinItems = 0;
		foreach([0, 2] as $existingCount) {
			$page = $pages->new(['parent' => $parent, 'template' => $parent->template, 'name' => 'wire-test-repeater-sort-' . uniqid()]);
			try {
				$page->of(false);
				for($n = 0; $n < $existingCount; $n++) {
					$item = $page->get($this->fieldName)->getNewItem();
					$item->set($this->subFieldName, "Existing $n");
					$item->status = Page::statusOn;
					$item->sort = $n;
					$item->save();
				}
				$page->save($this->fieldName);
				$page = $pages->getFresh($page->id);
				$page->of(false);
				$data = ["_{$this->fieldName}_add_items" => 2];
				foreach($page->get($this->fieldName) as $item) {
					$data["sort_repeater$item->id"] = $item->sort;
					$data["publish_repeater$item->id"] = 1;
					$data["loaded_repeater$item->id"] = 1;
					$data["{$this->subFieldName}_repeater$item->id"] = $item->get($this->subFieldName);
				}
				$input = new WireInputData($data);
				$field->getInputfield($page)->processInput($input);
				$this->check("Non-AJAX additions after $existingCount items have zero-based sorts", range(0, $existingCount + 1), $page->get($this->fieldName)->explode('sort'));
			} finally {
				$pages->delete($page, true);
			}
		}
	}

	/**
	 * An explicitly supplied statusOn flag takes precedence over automatic normalization.
	 */
	protected function testCombinedStatusMasks(RepeaterPage $item) {
		$on = Page::statusOn;
		$unpublished = Page::statusUnpublished;
		$hidden = Page::statusHidden;
		$locked = Page::statusLocked;
		$cases = [
			['addStatus', $on, $unpublished | $on, $unpublished | $on],
			['addStatus', $on, $unpublished | $on | $locked, $unpublished | $on | $locked],
			['removeStatus', $unpublished, $unpublished | $on, 0],
			['removeStatus', $unpublished | $locked, $unpublished | $on | $locked, 0],
			['addStatus', $on, $unpublished | $locked, $unpublished | $locked],
			['removeStatus', $unpublished | $locked, $unpublished | $locked, $on],
			['addStatus', $on, $unpublished | $hidden, $on | $unpublished | $hidden],
			['removeStatus', $on | $unpublished | $hidden, $unpublished, $on | $hidden],
			['addStatus', $on, 'published', $on],
			['removeStatus', $on, 'published', $unpublished],
			['addStatus', $on, (string) ($unpublished | $on), $unpublished | $on],
		];
		$previous = $item->status;
		try {
			foreach($cases as $case) {
				list($method, $initial, $mask, $expected) = $case;
				$item->status = $initial;
				$item->$method($mask);
				$this->check("$method($mask) from status $initial", $expected, $item->status);
			}
		} finally {
			$item->status = $previous;
		}
	}

	/**
	 * Keep the fieldtype's pending-publish protocol and deliberate unpublishing intact.
	 */
	protected function testPendingPublication(Field $field, Field $subField) {
		$pages = $this->wire()->pages;
		$owner = $pages->add($this->getTestTemplate(), $this->getTestPage(), [
			'name' => uniqid('repeater-status-'), 'title' => 'Repeater status fixture',
		]);
		try {
			$owner->of(false);
			$item = $field->type->getBlankRepeaterPage($owner, $field);
			$item->removeStatus(Page::statusHidden);
			$item->set($subField->name, 'Pending publication');
			$item->save();
			$owner->get($field->name)->add($item);
			$owner->save($field->name);
			$this->check('unprocessed pending item remains pending', 2049, $pages->getFresh($item->id)->status);
			$item->setQuietly('_repeater_processed', true);
			$item->setQuietly('_repeater_errors', 1);
			$owner->save($field->name);
			$this->check('input errors prevent pending publication', 2049, $pages->getFresh($item->id)->status);
			$item->setQuietly('_repeater_errors', 0);
			$owner->save($field->name);
			$this->check('processed error-free item publishes', Page::statusOn, $pages->getFresh($item->id)->status);
			$item->addStatus(Page::statusUnpublished);
			$owner->save($field->name);
			$this->check('owner save does not republish an API-unpublished item', Page::statusUnpublished, $pages->getFresh($item->id)->status);

			$owner = $pages->getFresh($owner->id);
			$owner->of(false);
			$markup = $field->type->getInputfield($owner, $field)->render();
			$pattern = '~<input\b(?=[^>]*\bname=["\']publish_repeater' . $item->id . '["\'])(?=[^>]*\bvalue=["\']-1["\'])[^>]*>~';
			$this->check('editor requests that API-unpublished item stays unpublished', 1, preg_match($pattern, $markup));
		} finally {
			$pages->delete($owner, true);
		}
	}

	/**
	 * Import of repeater items updates, removes and adds items, locating existing items and their
	 * parent by ID rather than by path, which may not resolve (i.e. with a default language segment)
	 *
	 */
	protected function testImport(Field $field, Field $subField) {
		$pages = $this->wire()->pages;
		$owner = $pages->add($this->getTestTemplate(), $this->getTestPage(), [
			'name' => uniqid('repeater-import-'), 'title' => 'Repeater import fixture',
		]);
		try {
			$owner->of(false);
			foreach(array('One', 'Two') as $headline) {
				$item = $owner->get($field->name)->getNew();
				$item->set($subField->name, $headline);
				$item->save();
				$owner->get($field->name)->add($item);
			}
			$owner->save($field->name);

			$importer = $this->wire(new PagesExportImport());
			$a = $importer->pagesToArray($pages->find("id=$owner->id, include=all"));
			$data = $a['pages'][0];
			$items = $data['data'][$field->name]['pages'];
			$items[0]['data'][$subField->name] = 'One changed';
			$new = $items[1];
			$new['settings']['name'] = uniqid('imported-');
			$new['settings']['id'] = 0;
			$new['data'][$subField->name] = 'Three new';
			$data['data'][$field->name]['pages'] = array($items[0], $new); // "Two" removed, "Three new" added
			$data['_importToID'] = $owner->id;

			$importer->arrayToPage($data, array('fieldNames' => array($field->name)));

			$owner = $pages->getFresh($owner->id);
			$owner->of(false);
			$headlines = array();
			foreach($owner->get($field->name) as $item) $headlines[] = (string) $item->get($subField->name);
			$this->check('import updates existing item, removes missing item and adds new item', array('One changed', 'Three new'), $headlines);
			$parent = $field->type->getRepeaterPageParent($owner, $field);
			$this->check('import does not create duplicate repeater items', 2, $pages->count("parent=$parent, include=all"));
		} finally {
			$pages->delete($owner, true);
		}
	}

	/**
	 * Export of an empty repeater is minimal, and import of an empty repeater does not create a page parent
	 *
	 * processwire/processwire-issues#1666
	 *
	 */
	protected function testImportEmpty(Field $field) {
		$pages = $this->wire()->pages;
		$lazyParents = $field->get('lazyParents');
		$field->set('lazyParents', 1); // in memory only
		$parentsAdded = [];
		$hookId = $pages->addHookAfter('added', function(HookEvent $e) use(&$parentsAdded) {
			$p = $e->arguments(0); /** @var Page $p */
			if(strpos($p->name, FieldtypeRepeater::repeaterPageNamePrefix) === 0) $parentsAdded[] = $p->path;
		});
		$owner = null;
		try {
			$owner = $pages->add($this->getTestTemplate(), $this->getTestPage(), [
				'name' => uniqid('repeater-import-empty-'), 'title' => 'Repeater import empty fixture',
			]);
			$owner->of(false);

			$importer = $this->wire(new PagesExportImport());
			$a = $importer->pagesToArray($pages->find("id=$owner->id, include=all"));
			$data = $a['pages'][0];
			$expected = ['type' => 'ProcessWire:PageArray', 'pages' => [], 'fields' => []];
			$this->check('empty repeater exports minimal structure', $expected, $data['data'][$field->name]);

			// as exported by an earlier version or another installation
			$data['data'][$field->name] = array_merge($expected, [
				'created' => '2000-01-01 00:00:00',
				'host' => 'other.example.com',
			]);
			$data['_importToID'] = $owner->id;
			$importer->arrayToPage($data, ['fieldNames' => [$field->name]]);

			$this->check('import of empty repeater does not create page parent', [], $parentsAdded);
			$owner = $pages->getFresh($owner->id);
			$this->check('import of empty repeater leaves value empty', 0, $owner->get($field->name)->count());
		} finally {
			$pages->removeHook($hookId);
			$field->set('lazyParents', $lazyParents);
			if($owner && $owner->id) $pages->delete($owner, true);
		}
	}

	/**
	 * Assigning another page's value replaces the items rather than adding to them
	 * 
	 * processwire/processwire-issues#1959
	 * 
	 */
	protected function testReplaceValue(Field $field, Field $subField) {
		$pages = $this->wire()->pages;
		$name = $field->name;
		$owners = array();
		
		$addOwner = function(array $headlines) use($pages, $field, $subField, &$owners) {
			$owner = $pages->add($this->getTestTemplate(), $this->getTestPage(), [
				'name' => uniqid('repeater-replace-'), 'title' => 'Repeater replace fixture',
			]);
			$owners[] = $owner;
			$owner->of(false);
			foreach($headlines as $headline) {
				$item = $owner->get($field->name)->getNew();
				$item->set($subField->name, $headline);
				$item->save();
				$owner->get($field->name)->add($item);
			}
			$owner->save($field->name);
			return $owner;
		};
		
		$headlines = function(Page $owner) use($pages, $name, $subField) {
			$owner = $pages->getFresh($owner->id);
			$owner->of(false);
			$a = array();
			foreach($owner->get($name) as $item) $a[] = (string) $item->get($subField->name);
			return $a;
		};
		
		$countItems = function(Page $owner) use($pages, $field) {
			$parent = $field->type->getRepeaterPageParent($owner, $field);
			return $pages->count("parent=$parent, include=all, status<" . Page::statusHidden);
		};
		
		try {
			$from = $addOwner(array('F1', 'F2'));
			$to = $addOwner(array('T1', 'T2', 'T3'));
			
			// removeAll() and then assign a clone of another page's value (as in the report)
			$from = $pages->getFresh($from->id);
			$to = $pages->getFresh($to->id);
			$from->of(false);
			$to->of(false);
			$to->get($name)->removeAll();
			$to->set($name, clone $from->get($name));
			$to->save($name);
			$this->check('removeAll then assign clone replaces items', array('F1', 'F2'), $headlines($to));
			$this->check('removeAll then assign clone leaves no old items', 2, $countItems($to));
			$this->check('source items unchanged', array('F1', 'F2'), $headlines($from));
			
			// assign another page's value without accessing the previous value first
			$from = $pages->getFresh($from->id);
			$to = $pages->getFresh($to->id);
			$from->of(false);
			$to->of(false);
			$fromIds = $from->get($name)->implode(',', 'id');
			$to->set($name, $from->get($name));
			$to->save($name);
			$this->check('assigning value replaces items', array('F1', 'F2'), $headlines($to));
			$this->check('assigning value does not accumulate items', 2, $countItems($to));
			$this->check('assigned value of source page is not modified in memory', $fromIds, $from->get($name)->implode(',', 'id'));
			
			// modifying the value in place still works as before
			$to = $pages->getFresh($to->id);
			$to->of(false);
			$to->get($name)->remove($to->get($name)->first());
			$item = $to->get($name)->getNew();
			$item->set($subField->name, 'N1');
			$item->save();
			$to->get($name)->add($item);
			$to->save($name);
			$this->check('in place modification', array('F2', 'N1'), $headlines($to));
			
			// replacing the value does not delete ready pages (hidden + unpublished)
			$to = $pages->getFresh($to->id);
			$to->of(false);
			$readyPage = $field->type->getBlankRepeaterPage($to, $field);
			$pages->save($readyPage);
			$this->check('ready page exists', true, $readyPage->id > 0 && $readyPage->isHidden() && $readyPage->isUnpublished());
			$to = $pages->getFresh($to->id);
			$to->of(false);
			$to->set($name, clone $pages->getFresh($from->id)->get($name));
			$to->save($name);
			$this->check('replacing value keeps ready pages', true, $pages->get("id=$readyPage->id, include=all")->id > 0);
			
		} finally {
			foreach($owners as $owner) $pages->delete($owner, true);
		}
	}

	/**
	 * Preloading assets for a page that doesn't have the repeater field doesn't create ready pages
	 *
	 * For instance a nested repeater in a RepeaterMatrix item whose type doesn't use it, when the
	 * repeater contains a file field with custom fields. processwire/processwire-issues#2392
	 *
	 */
	protected function testPreloadWithoutField() {
		$wire = $this->wire();
		$fields = $wire->fields;
		$templates = $wire->templates;
		$pages = $wire->pages;
		$modules = $wire->modules;
		$suffix = substr(md5(uniqid('', true)), 0, 8);
		$repeaterField = null;
		$imageField = null;
		$customTemplate = null;

		try {
			// image field with custom fields
			$imageField = $wire->wire(new Field());
			$imageField->type = $modules->get('FieldtypeImage');
			$imageField->name = WireTests::fieldPrefix . "preload_images_$suffix";
			$fields->save($imageField);
			$customFieldgroup = $wire->wire(new Fieldgroup());
			$customFieldgroup->name = 'field-' . $imageField->name;
			$customFieldgroup->add($fields->get($this->subFieldName));
			$customFieldgroup->save();
			$customTemplate = $wire->wire(new Template());
			$customTemplate->name = $customFieldgroup->name;
			$customTemplate->fieldgroup = $customFieldgroup;
			$customTemplate->save();
			$this->check('image field has custom fields', true, $imageField->type->getFieldsTemplate($imageField) instanceof Template);

			// repeater field containing it, which no template uses
			$repeaterField = $wire->wire(new RepeaterField());
			$repeaterField->type = $modules->get('FieldtypeRepeater');
			$repeaterField->name = WireTests::fieldPrefix . "preload_repeater_$suffix";
			$fields->save($repeaterField);
			$repeaterTemplate = $repeaterField->type->_getRepeaterTemplate($repeaterField);
			$repeaterTemplate->fieldgroup->add($imageField);
			$repeaterTemplate->fieldgroup->save();
			$repeaterField->repeaterFields = [ $imageField->id ];
			$fields->save($repeaterField);

			$page = $this->getTestPage();
			$this->check('test page does not have the repeater field', false, $page->hasField($repeaterField));
			$countBefore = $pages->count('include=all');
			for($n = 0; $n < 2; $n++) {
				$inputfield = $repeaterField->getInputfield($page);
				$inputfield->renderReady();
			}
			$this->check('preloading for a page without the field creates no pages', $countBefore, $pages->count('include=all'));

		} finally {
			if($repeaterField && $repeaterField->id) {
				$this->getTestPage()->offsetUnset($repeaterField->name); // value set by getInputfield()
				// any for-page parents must lose system status for the field's pages to be deletable
				$parentId = (int) $repeaterField->get('parent_id');
				$children = $parentId ? $pages->find("parent_id=$parentId, include=all") : [];
				foreach($children as $p) {
					$p->addStatus(Page::statusSystemOverride);
					$p->removeStatus(Page::statusSystem);
					$p->save();
				}
				// removes the repeater's template, fieldgroup and its pages
				$fieldtype = $repeaterField->type;
				$repeaterTemplate = $fieldtype->_getRepeaterTemplate($repeaterField);
				if($imageField && $repeaterTemplate) {
					$repeaterTemplate->fieldgroup->remove($imageField);
					$repeaterTemplate->fieldgroup->save();
				}
				$fields->delete($repeaterField);
			}
			if($imageField && $imageField->id) $fields->delete($imageField);
			if($customTemplate && $customTemplate->id) {
				$customFieldgroup = $customTemplate->fieldgroup;
				$templates->delete($customTemplate);
				$wire->fieldgroups->delete($customFieldgroup);
			}
		}
	}

	protected function ensureField() {
		$fields = $this->wire()->fields;
		$modules = $this->wire()->modules;
		$page = $this->getTestPage();
		$fieldtype = $modules->get('FieldtypeRepeater');
		$fieldtype->getFieldClass();
		$modules->get('FieldtypeText');

		$subTextField = $this->ensureTextField();
		$field = $fields->get($this->fieldName);

		if(!$field) {
			$field = new RepeaterField();
			$field->name = $this->fieldName;
			$field->type = $fieldtype;
			$field->label = 'Test Repeater';
			$field->save();
			$this->li("Created field: $field->name");
		}

		$repeaterTemplate = $fieldtype->_getRepeaterTemplate($field);
		$repeaterFieldgroup = $repeaterTemplate->fieldgroup;
		if(!$repeaterFieldgroup->hasField($subTextField)) {
			$repeaterFieldgroup->add($subTextField);
			$repeaterFieldgroup->save();
		}

		$repeaterFields = is_array($field->repeaterFields) ? $field->repeaterFields : array();
		if(!in_array($subTextField->id, $repeaterFields)) {
			$repeaterFields[] = $subTextField->id;
			$field->repeaterFields = $repeaterFields;
			$field->save();
			$this->li("Repeater template: $repeaterTemplate->name, sub-fields: $subTextField->name");
		}

		$fieldgroup = $page->template->fieldgroup;
		if(!$fieldgroup->hasField($field)) {
			$fieldgroup->add($field);
			$fieldgroup->save();
			$this->li("Added field to fieldgroup: $field->name");
		}
	}

	protected function ensureTextField() {
		$fields = $this->wire()->fields;
		$modules = $this->wire()->modules;
		$field = $fields->get($this->subFieldName);

		if($field) return $field;

		$field = new TextField();
		$field->name = $this->subFieldName;
		$field->type = $modules->get('FieldtypeText');
		$field->label = 'Headline';
		$field->textformatters = array('TextformatterEntities');
		$field->save();
		$this->li("Created sub-field: $field->name");

		return $field;
	}
}
