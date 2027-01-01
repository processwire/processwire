<?php namespace ProcessWire;

/**
 * Tests for ProcessWire $templates API variable
 *
 */
class WireTest_Templates extends WireTest {

	protected $prefix = WireTests::fieldPrefix . 'templates';
	protected $templateName = '';

	public function init() {
		$this->templateName = $this->name('basic');
		$this->cleanup();
	}

	public function execute() {
		$templates = $this->wire()->templates;

		$this->check('$templates is Templates', true, $templates instanceof Templates);
		$this->check('$templates->get(home) returns Template', true, $templates->get('home') instanceof Template);
		$this->check('$templates->get(missing) returns null', null, $templates->get($this->name('missing')));
		$this->check('$templates is iterable over Template objects', true, $this->firstTemplateIsTemplate());

		$this->testCreateSaveDelete();
		$this->testRawAndFresh();
		$this->testExportImport();
		$this->testAllowRelationship();
	}

	/**
	 * Test the allowRelationship() method, using family settings that are set for the test but not saved
	 *
	 */
	protected function testAllowRelationship() {
		$templates = $this->wire()->templates;
		$pages = $this->wire()->pages;
		$home = $pages->get('/');
		$child = $home->children('include=all')->first();
		if(!$child || !$child->id) return;

		$parentTemplate = $home->template;
		$childTemplate = $child->template;
		$settings = [ 'noChildren', 'childTemplates', 'parentTemplates', 'noParents', 'noMove' ];
		$saved = [];
		foreach([ $parentTemplate, $childTemplate ] as $template) {
			foreach($settings as $name) $saved[$template->id][$name] = $template->get($name);
		}
		$reset = function() use($parentTemplate, $childTemplate, $settings) {
			foreach([ $parentTemplate, $childTemplate ] as $template) {
				foreach($settings as $name) $template->set($name, $name === 'childTemplates' || $name === 'parentTemplates' ? [] : 0);
			}
		};
		$allowed = function($parent, $child, array $options = []) use($templates) {
			return $templates->allowRelationship($parent, $child, array_merge([ 'verbose' => false ], $options));
		};

		try {
			$reset();
			$result = $templates->allowRelationship($parentTemplate, $childTemplate);
			$this->check('allowRelationship() returns allowed and reasons', [ 'allowed', 'reasons' ], array_keys($result));
			$this->check('allowRelationship() allows when no family settings', true, $result['allowed']);
			$this->check('allowRelationship() verbose=false returns bool', true, $allowed($parentTemplate, $childTemplate));

			$parentTemplate->noChildren = 1;
			$result = $templates->allowRelationship($parentTemplate, $childTemplate);
			$this->check('allowRelationship() noChildren disallows', false, $result['allowed']);
			$this->check('allowRelationship() reason names the parent template', true, strpos($result['reasons'][0], "“{$parentTemplate->name}”") !== false);
			$this->check('allowRelationship() allows a relationship that exists', true, $allowed($home, $child));
			$this->check('allowRelationship() strict disallows a relationship that exists', false, $allowed($home, $child, [ 'strict' => true ]));
			$reset();

			// a template that is neither of the two, as an ID that is not a template is not kept
			$other = 0;
			foreach($templates as $template) {
				if($template->id !== $parentTemplate->id && $template->id !== $childTemplate->id) $other = $template->id;
			}
			$parentTemplate->childTemplates = [ $other ];
			$this->check('allowRelationship() childTemplates disallows another template', false, $allowed($parentTemplate, $childTemplate));
			$parentTemplate->childTemplates = [ $childTemplate->id ];
			$this->check('allowRelationship() childTemplates allows a listed template', true, $allowed($parentTemplate, $childTemplate));
			$reset();

			$childTemplate->parentTemplates = [ $other ];
			$this->check('allowRelationship() parentTemplates disallows another template', false, $allowed($parentTemplate, $childTemplate));
			$childTemplate->parentTemplates = [ $parentTemplate->id ];
			$this->check('allowRelationship() parentTemplates allows a listed template', true, $allowed($parentTemplate, $childTemplate));
			$reset();

			$childTemplate->noParents = 1;
			$this->check('allowRelationship() noParents=1 disallows a new page', false, $allowed($home, $childTemplate));
			$this->check('allowRelationship() noParents=1 does not apply to an existing page', true, $allowed($home, $child, [ 'strict' => true ]));
			$childTemplate->noParents = -1;
			$this->check('allowRelationship() noParents=-1 disallows a second page', false, $allowed($home, $childTemplate));
			$reset();

			$grandchild = $child->child('include=all');
			$childTemplate->noMove = 1;
			$this->check('allowRelationship() noMove does not apply to a new page', true, $allowed($home, $childTemplate));
			$this->check('allowRelationship() noMove does not apply where the page is', true, $allowed($home, $child, [ 'strict' => true ]));
			if($grandchild->id && $grandchild->template->id === $childTemplate->id) {
				$this->check('allowRelationship() noMove disallows a move', false, $allowed($home, $grandchild));
			}
			$reset();

			$thrown = false;
			try {
				$templates->allowRelationship('home', $childTemplate);
			} catch(WireException $e) {
				$thrown = true;
			}
			$this->check('allowRelationship() throws for an invalid argument', true, $thrown);

		} finally {
			foreach([ $parentTemplate, $childTemplate ] as $template) {
				foreach($settings as $name) $template->set($name, $saved[$template->id][$name]);
				$template->resetTrackChanges();
			}
		}
	}

	public function finish() {
		$this->cleanup();
	}

	protected function testCreateSaveDelete() {
		$templates = $this->wire()->templates;
		$template = $templates->add($this->templateName, array(
			'label' => 'WireTests Template',
			'tags' => 'wiretests',
		));

		$this->check('add() returns Template', true, $template instanceof Template);
		$this->check('add() saves template', true, $template->id > 0);
		$this->check('add() uses requested name', $this->templateName, $template->name);
		$this->check('add() creates matching fieldgroup', $this->templateName, $template->fieldgroup->name);
		$this->check('add() applies label', 'WireTests Template', $template->label);
		$this->check('add() applies tags', 'wiretests', $template->tags);

		$template->label = 'Updated WireTests Template';
		$template->cache_time = 123;
		$this->check('save() updates template', true, $templates->save($template));
		$this->check('save() persisted updated label', 'Updated WireTests Template', $templates->get($this->templateName)->label);
	}

	protected function testRawAndFresh() {
		$templates = $this->wire()->templates;
		$template = $templates->get($this->templateName);
		$savedLabel = $template->label;
		$rawByName = $templates->getRaw($template->name);
		$rawById = $templates->getRaw($template->id);
		$freshByName = $templates->getFresh($template->name);
		$freshById = $templates->getFresh($template->id);

		$this->check('getRaw(name) returns template row array', true, is_array($rawByName));
		$this->check('getRaw(name) includes template ID', $template->id, (int) $rawByName['id']);
		$this->check('getRaw(id) includes template name', $template->name, $rawById['name']);
		$this->check('getRaw() leaves data column encoded', true, is_string($rawByName['data']));
		$this->check('getRaw() includes fieldgroups_id', $template->fieldgroup->id, (int) $rawByName['fieldgroups_id']);
		$this->check('getFresh(name) returns Template', true, $freshByName instanceof Template);
		$this->check('getFresh(id) returns Template', true, $freshById instanceof Template);
		$this->check('getFresh() preserves template name', $template->name, $freshByName->name);
		$this->check('getFresh() decodes template data settings', $savedLabel, $freshByName->label);
		$this->check('getFresh() preserves native columns', 123, $freshById->cache_time);
		$this->check('getFresh() returns a separate instance', true, $freshByName !== $template);

		$template->label = 'Unsaved cached label';
		$template->cache_time = 456;
		$freshAfterMutation = $templates->getFresh($template->name);
		$this->check('getFresh() bypasses unsaved cached data changes', $savedLabel, $freshAfterMutation->label);
		$this->check('getFresh() bypasses unsaved cached column changes', 123, $freshAfterMutation->cache_time);
		$this->check('getRaw(missing) returns null', null, $templates->getRaw($this->name('missing_raw')));
		$this->check('getFresh(missing) returns null', null, $templates->getFresh($this->name('missing_fresh')));

		$template->label = $savedLabel;
		$template->cache_time = 123;
	}

	protected function testExportImport() {
		$templates = $this->wire()->templates;
		$template = $templates->get($this->templateName);
		$role = $this->wire()->roles->get('guest');
		$permission = $this->wire()->permissions->get('page-edit');
		$field = $this->wire()->fields->get('title');

		$template->useRoles = 1;
		$template->set('roles', array($role->id));
		$template->set('rolesPermissions', array("$role->id" => array("-$permission->id")));
		$template->set('sortfield', '-title');
		$template->set('connectedFieldID', $field->id);
		$templates->save($template);

		$tableData = $template->getTableData();
		$this->check('sortfield stored as field ID', "-$field->id", (string) $tableData['data']['sortfield']);

		$data = $templates->getExportData($template);
		$this->check('export converts rolesPermissions to names', array('guest' => array('-page-edit')), $data['rolesPermissions']);
		$this->check('export converts sortfield to field name', '-title', $data['sortfield']);
		$this->check('export converts connectedFieldID to field name', 'title', $data['connectedFieldID']);
		$this->check('export omits ns', false, array_key_exists('ns', $data));
		$this->check('export omits childrenTemplatesID', false, array_key_exists('childrenTemplatesID', $data));

		$changes = $templates->setImportData($template, $data);
		$this->check('import of own export has no changes', array(), $changes);
		$tableData = $template->getTableData();
		$this->check('import leaves no _importMode in data', false, array_key_exists('_importMode', $tableData['data']));
		$this->check('import leaves no _exportMode in data', false, array_key_exists('_exportMode', $tableData['data']));

		// names convert back to IDs on import
		$template->set('rolesPermissions', array());
		$template->set('sortfield', '');
		$template->set('connectedFieldID', 0);
		$changes = $templates->setImportData($template, $data);
		$this->check('import reports rolesPermissions change', true, isset($changes['rolesPermissions']));
		$this->check('import converts rolesPermissions names to IDs', array("$role->id" => array("-$permission->id")), $template->rolesPermissions);
		$this->check('import converts sortfield name', '-title', $template->sortfield);
		$this->check('import converts connectedFieldID name to ID', $field->id, $template->connectedFieldID);

		// unknown names are reported
		$changes = $templates->setImportData($template, array(
			'rolesPermissions' => array($this->name('missing_role') => array('page-edit')),
			'connectedFieldID' => $this->name('missing_field'),
		));
		$this->check('import reports unknown role in rolesPermissions', 1, count($changes['rolesPermissions']['error']));
		$this->check('import reports unknown connected field', 1, count($changes['connectedFieldID']['error']));
	}

	protected function firstTemplateIsTemplate() {
		foreach($this->wire()->templates as $template) return $template instanceof Template;
		return false;
	}

	protected function cleanup() {
		$templates = $this->wire()->templates;
		$template = $templates->get($this->templateName);
		if($template && $template->id) {
			try {
				$templates->delete($template);
			} catch(\Exception $e) {
				// Leave failures visible in assertions if cleanup affects the next run.
			}
		}
	}

	protected function name($suffix) {
		return $this->prefix . '_' . $suffix;
	}
}
