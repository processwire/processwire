<?php namespace ProcessWire;

/**
 * Tests for ProcessPageSearch
 *
 */
class WireTest_ProcessPageSearch extends WireTest {

	protected $field;
	protected $fieldgroup;
	protected $role;
	protected $user;
	protected $admin;
	protected $page;

	public function init() {
		$name = 'wire_test_page_search_context';
		$this->admin = $this->wire()->user;
		$this->page = $this->getTestPage();
		$this->fieldgroup = $this->page->template->fieldgroup;

		$this->role = $this->wire()->roles->add($name);
		$this->role->addPermission('page-view');
		$this->role->addPermission('page-edit');
		$this->role->save();

		$this->user = $this->wire()->users->add($name);
		$this->user->pass = bin2hex(random_bytes(12));
		$this->user->addRole($this->role);
		$this->user->save();

		$this->field = $this->wire()->fields->new('FieldtypeText', $name, 'Page search context test');
		$this->field->useRoles = true;
		$this->field->viewRoles = array($this->role->id);
		$this->field->save();
		$this->fieldgroup->add($this->field);
		$this->fieldgroup->save();

		$context = $this->fieldgroup->getFieldContext($this->field);
		$context->viewRoles = array();
		$this->fieldgroup->saveFieldContext($context);

		$this->page->of(false);
		$this->page->set($this->field->name, 'context-restricted-value');
		$this->page->save($this->field->name);
	}

	public function execute() {
		$this->wire()->users->setCurrentUser($this->user);
		$this->wire()->pages->uncacheAll();
		$page = $this->wire()->pages->get($this->page->id);
		$matches = $this->wire(new PageArray());
		$matches->add($page);
		$module = $this->wire(new WireTestable_ProcessPageSearch());

		$this->check('global field access is allowed', true, $this->field->viewable());
		$this->check('template-context field access is denied', false, $page->viewable($this->field));

		$json = $module->renderAjaxForTest($matches, array($this->field->name));
		$this->check('AJAX field output omits context-restricted value', false, strpos($json, 'context-restricted-value') !== false);

		$display = array(
			'name' => 'label',
			'format' => '{' . $this->field->name . '} - {title}',
			'textOnly' => true,
		);
		$json = $module->renderAjaxForTest($matches, $display);
		$this->check('AJAX display format omits context-restricted value', false, strpos($json, 'context-restricted-value') !== false);
		$this->check('AJAX display format retains viewable value', true, strpos($json, $page->title) !== false);

		$html = $module->renderTableForTest($matches, array($this->field->name, 'title'));
		$this->check('HTML field output omits context-restricted value', false, strpos($html, 'context-restricted-value') !== false);
		$this->check('HTML field output retains viewable value', true, strpos($html, $page->title) !== false);
		$this->testLiveFieldSearch();
	}

	protected function testLiveFieldSearch() {
		$wire = $this->wire();
		$templates = $pages = array();
		$hidden = $contextOnly = null;
		$name = uniqid('wiretest_live_');
		$wire->users->setCurrentUser($this->admin);
		try {
			$hidden = $wire->fields->new('FieldtypeText', $name);
			$hidden->useRoles = true;
			$hidden->viewRoles = $hidden->editRoles = array();
			$hidden->save();
			// access control is off for this field, except in context of the 'denied' template
			$contextOnly = $wire->fields->new('FieldtypeText', $name . '_context');
			$contextOnly->save();
			foreach(array('allowed', 'denied') as $access) {
				$template = $wire->templates->add($name . '_' . $access);
				$templates[$access] = $template;
				$template->useRoles = true;
				$template->setRoles(array($this->role->id), 'view');
				$template->setRoles(array($this->role->id), 'edit');
				$template->save();
				$template->fieldgroup->add($wire->fields->get('title'));
				$template->fieldgroup->add($this->field);
				$template->fieldgroup->add($hidden);
				$template->fieldgroup->add($contextOnly);
				$template->fieldgroup->save();
				if($access === 'denied') {
					$context = $template->fieldgroup->getFieldContext($this->field);
					$context->viewRoles = array();
					$template->fieldgroup->saveFieldContext($context);
					$context = $template->fieldgroup->getFieldContext($contextOnly);
					$context->useRoles = true;
					$context->viewRoles = $context->editRoles = array();
					$template->fieldgroup->saveFieldContext($context);
				}
				$p = $wire->pages->newPage(array('template' => $template, 'parent' => 1, 'name' => $name . '_' . $access));
				$pages[$access] = $p;
				$p->title = 'Live search fixture';
				$p->set($this->field->name, 'wiretest-live-match');
				$p->set($hidden->name, 'wiretest-live-match');
				$p->set($contextOnly->name, 'wiretest-live-match');
				$p->save();
			}
			$wire->users->setCurrentUser($this->user);
			$this->check('live-search fixture page is viewable', true, $pages['denied']->viewable(false));
			$this->check('live-search fixture field is context restricted', false, $pages['denied']->viewable($this->field));
			$process = $this->wire(new ProcessPageSearch());
			$live = new WireTestable_ProcessPageSearchLive($process);
			$fieldName = $this->field->name;
			foreach(array('wiretest-live-match', 'wiretest-live-miss') as $value) {
				$matches = $live->searchForTest("pages.$hidden->name^=$value", 1);
				$this->check('globally restricted field yields no matches or pagination: ' . $value, array(), $matches);
				$matches = $live->searchForTest($templates['denied']->name . ".$fieldName^=$value", 1);
				$this->check('context-restricted field yields no matches or pagination: ' . $value, array(), $matches);
			}
			$matches = $live->searchForTest("$hidden->name^=wiretest-live-match", 1, true);
			$this->check('field-name shorthand cannot bypass permissions', array(), $matches);
			$matches = $live->searchForTest(array('type' => 'pages', 'property' => $hidden->name, 'operator' => '^=', 'q' => 'wiretest-live-match'), 1);
			$this->check('separate property parameters cannot bypass permissions', array(), $matches);
			$matches = $live->searchForTest("pages.$fieldName^=wiretest-live-match", 1);
			$this->check('cross-template search only returns the permitted context', array($pages['allowed']->id), array_column($matches, 'id'));
			$this->check('cross-template result count excludes restricted context', '1/1', $matches[0]['n']);
			$matches = $live->searchForTest($templates['allowed']->name . ".$fieldName^=wiretest-live-match");
			$this->check('template-specific permitted field remains searchable', array($pages['allowed']->id), array_column($matches, 'id'));
			$matches = $live->searchForTest('pages.id=' . $pages['allowed']->id);
			$this->check('native property search remains available', array($pages['allowed']->id), array_column($matches, 'id'));
			$info = $live->initForTest('pages.pass^=wiretest-live-match');
			$this->check('password fields are excluded before querying', true, in_array('templates_id=0', $info['selectors']));

			$this->testFieldFilterAccess($templates, $pages, $hidden, $contextOnly);

			// A template context can also grant access denied by the global field settings.
			$wire->users->setCurrentUser($this->admin);
			$context = $templates['allowed']->fieldgroup->getFieldContext($hidden);
			$context->viewRoles = array($this->role->id);
			$templates['allowed']->fieldgroup->saveFieldContext($context);
			$wire->users->setCurrentUser($this->user);
			$matches = $live->searchForTest("pages.$hidden->name^=wiretest-live-match", 1);
			$this->check('a globally restricted field is searchable in an explicitly permitted context', array($pages['allowed']->id), array_column($matches, 'id'));
		} finally {
			$wire->users->setCurrentUser($this->admin);
			foreach($pages as $p) if($p->id) $wire->pages->delete($p, true);
			foreach($templates as $template) {
				$fieldgroup = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($fieldgroup);
			}
			if($hidden && $hidden->id) $wire->fields->delete($hidden);
			if($contextOnly && $contextOnly->id) $wire->fields->delete($contextOnly);
			$wire->users->setCurrentUser($this->user);
		}
	}

	/**
	 * Filters and sorts in non-live searches exclude templates where the field is not viewable
	 * 
	 * @param Template[] $templates Templates indexed by 'allowed' and 'denied'
	 * @param Page[] $pages Pages indexed by 'allowed' and 'denied'
	 * @param Field $hidden Field that is not viewable in any context
	 * @param Field $contextOnly Field with access control enabled only in the 'denied' template context
	 * 
	 */
	protected function testFieldFilterAccess(array $templates, array $pages, Field $hidden, Field $contextOnly) {
		$wire = $this->wire();
		$module = $this->wire(new WireTestable_ProcessPageSearch());
		$allowedID = $templates['allowed']->id;
		$deniedID = $templates['denied']->id;
		$names = [ 'context-overridden' => $this->field->name, 'context-only' => $contextOnly->name ];
		
		$this->check('context-only fixture field has no global access control', false, $contextOnly->useRoles);
		$this->check('context-only fixture field is not viewable in denied context', false, $pages['denied']->viewable($contextOnly));
		$this->check('context-only fixture field is viewable in allowed context', true, $pages['allowed']->viewable($contextOnly));

		foreach($names as $label => $fieldName) {
			$denied = $module->getFieldDeniedTemplateIDsForTest($fieldName);
			$this->check("$label field filter excludes the denied template", true, isset($denied[$deniedID]));
			$this->check("$label field filter retains the allowed template", false, isset($denied[$allowedID]));
			$this->check("$label field of related pages is not filterable", false, $module->getFieldDeniedTemplateIDsForTest("parent.$fieldName"));
			$denied = $module->getFieldDeniedTemplateIDsForTest("title|$fieldName");
			$this->check("$label field in OR condition excludes the denied template", true, isset($denied[$deniedID]));

			foreach([ 'wiretest-live-match' => [ $pages['allowed']->id ], 'wiretest-live-miss' => [] ] as $value => $expected) {
				// operator is part of the GET variable name, i.e. ?field^=value 
				$selector = $module->getForSelectorForTest([ "$fieldName^" => $value ]);
				$ids = $wire->pages->find($selector)->explode('id');
				$this->check("$label field filter only matches the permitted context: $value", $expected, $ids);
				$selector = $module->getForSelectorForTest([ "$fieldName^" => $value, 'template' => $templates['denied']->name ]);
				$this->check("$label field filter matches nothing in the denied template: $value", 0, $wire->pages->count($selector));
			}
			$selector = $module->getForSelectorForTest([ "parent-$fieldName^" => 'wiretest-live-match', 'template' => $templates['allowed']->name ]);
			$this->check("$label field of related pages is removed from filters", false, strpos($selector, $fieldName));

			list($selector) = $module->buildSelectorForTest([ 'q' => 'wiretest-live-match', 'field' => $fieldName ]);
			$this->check("$label field search only matches the permitted context", [ $pages['allowed']->id ], $wire->pages->find($selector)->explode('id'));
			list($selector) = $module->buildSelectorForTest([ 'q' => 'Live search fixture', 'field' => 'title', 'sort' => $fieldName ]);
			$ids = $wire->pages->find($selector)->explode('id');
			$this->check("$label field sort excludes the denied template", false, in_array($pages['denied']->id, $ids));
			$this->check("$label field sort retains the allowed template", true, in_array($pages['allowed']->id, $ids));
		}

		$denied = $module->getFieldDeniedTemplateIDsForTest('title');
		$this->check('unrestricted field excludes no templates', [], $denied);
		$selector = $module->getForSelectorForTest([ 'title' => 'Live search fixture' ]);
		$ids = $wire->pages->find($selector)->explode('id');
		sort($ids);
		$expected = [ $pages['allowed']->id, $pages['denied']->id ];
		sort($expected);
		$this->check('unrestricted field filter matches both templates', $expected, $ids);

		$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));
		$module = $this->wire(new WireTestable_ProcessPageSearch());
		$this->check('superuser field filter excludes no templates', [], $module->getFieldDeniedTemplateIDsForTest("$hidden->name|$contextOnly->name"));
		$wire->users->setCurrentUser($this->user);
	}

	public function finish() {
		if($this->admin) $this->wire()->users->setCurrentUser($this->admin);
		if($this->user && $this->user->id) $this->wire()->users->delete($this->user);
		if($this->role && $this->role->id) $this->wire()->roles->delete($this->role);
		if($this->field && $this->field->id) {
			if($this->fieldgroup && $this->fieldgroup->hasField($this->field)) {
				$this->fieldgroup->remove($this->field);
				$this->fieldgroup->save();
			}
			$this->wire()->fields->delete($this->field);
		}
	}
}

/** Exercises live query construction and page results without rendering the admin UI. */
require_once(__DIR__ . '/ProcessPageSearchLive.php');
class WireTestable_ProcessPageSearchLive extends ProcessPageSearchLive {
	public function initForTest($query, $limit = 15) {
		$presets = is_array($query) ? $query : array('q' => $query);
		$presets['limit'] = $limit;
		return $this->init($presets);
	}

	public function searchForTest($query, $limit = 15, $fullSearch = false) {
		$info = $this->initForTest($query, $limit);
		return $fullSearch ? $this->find($info) : $this->findPages($info);
	}
}

/**
 * Exposes protected render methods required by the test.
 *
 */
class WireTestable_ProcessPageSearch extends ProcessPageSearch {

	public function renderAjaxForTest(PageArray $matches, array $display) {
		return $this->renderMatchesAjax($matches, $display, '');
	}

	public function renderTableForTest(PageArray $matches, array $display) {
		return $this->renderMatchesTable($matches, $display);
	}

	public function getFieldDeniedTemplateIDsForTest($name) {
		return $this->getFieldDeniedTemplateIDs($name);
	}

	/**
	 * Get the selector that executeFor() would find pages with for the given GET variables
	 * 
	 * @param array $get
	 * @return string
	 * 
	 */
	public function getForSelectorForTest(array $get) {
		$selector = '';
		$captured = 'wiretest-selector-captured';
		$restore = $this->setInputForTest($get);
		$hook = $this->addHookBefore('findReady', function(HookEvent $event) use(&$selector, $captured) {
			$selector = $event->arguments(0);
			throw new WireException($captured);
		});
		try {
			$this->executeFor();
		} catch(WireException $e) {
			if($e->getMessage() !== $captured) throw $e;
		} finally {
			$this->removeHook($hook);
			$restore();
		}
		return $selector;
	}

	/**
	 * Get the buildSelector() return value for the given GET variables
	 * 
	 * @param array $get
	 * @return array
	 * 
	 */
	public function buildSelectorForTest(array $get) {
		$restore = $this->setInputForTest($get);
		try {
			$this->fullSetup();
			$this->processInput();
			$result = $this->buildSelector();
		} finally {
			$restore();
		}
		return $result;
	}

	/**
	 * Replace GET variables and whitelist, returning a function that restores them
	 * 
	 * @param array $get
	 * @return \Closure
	 * 
	 */
	protected function setInputForTest(array $get) {
		$input = $this->wire()->input;
		$saved = [ $input->get->getArray(), $input->whitelist->getArray() ];
		$set = function(array $getData, array $whitelist) use($input) {
			$input->get->removeAll();
			$input->get->setArray($getData);
			$input->whitelist->removeAll();
			$input->whitelist->setArray($whitelist);
		};
		$set($get, []);
		return function() use($set, $saved) { $set($saved[0], $saved[1]); };
	}
}
