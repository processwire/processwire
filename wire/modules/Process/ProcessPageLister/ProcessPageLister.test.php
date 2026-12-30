<?php namespace ProcessWire;

/**
 * Tests for ProcessPageLister bookmark ownership and sharing.
 *
 */
class WireTest_ProcessPageLister extends WireTest {

	public function execute() {
		$this->testSelectorAccess();
		$this->testUnpublishedWithoutTemplate();
		require_once(__DIR__ . '/ListerBookmarks.php');
		$users = $this->wire()->users;
		$owner = null;
		$reader = null;

		try {
			$owner = $users->add(uniqid('wiretest_lister_owner_'));
			$reader = $users->add(uniqid('wiretest_lister_reader_'));
			$ownerBookmarks = new ListerBookmarks($this->getTestPage(), $owner);
			$readerBookmarks = new ListerBookmarks($this->getTestPage(), $reader);
			$ownerBookmarks->saveOwnedBookmarks(array(
				'O1' => array('title' => 'Shared bookmark', 'desc' => 'Shared description', 'share' => true, 'type' => ListerBookmarks::typeOwned),
				'O2' => array('title' => 'Unshared bookmark', 'share' => false, 'type' => ListerBookmarks::typeOwned),
			));

			$sharedID = $owner->id . 'O1';
			$shared = $readerBookmarks->getBookmark($sharedID);
			$this->check('shared bookmark can still be opened by another user', true, is_array($shared));
			$this->check('shared bookmark remains viewable', true, $readerBookmarks->isBookmarkViewable($shared));
			$this->check('another user cannot edit a shared bookmark', false, $readerBookmarks->isBookmarkEditable($shared));
			$this->check('another user cannot delete a shared bookmark', false, $readerBookmarks->deleteBookmarkByID($sharedID));
			$this->check('unshared bookmark is not returned to another user', null, $readerBookmarks->getBookmark($owner->id . 'O2'));

			$own = $ownerBookmarks->getBookmark('O1');
			$this->check('owner can edit their bookmark', true, $ownerBookmarks->isBookmarkEditable($own));
			$this->check('owner can use an explicitly prefixed bookmark URL', true, $ownerBookmarks->isBookmarkEditable($ownerBookmarks->getBookmark($sharedID)));
			$this->check('non-superuser cannot edit public bookmarks', false, $readerBookmarks->isBookmarkEditable(array('type' => ListerBookmarks::typePublic)));

			$superuser = $users->get($this->wire()->config->superUserPageID);
			$adminBookmarks = new ListerBookmarks($this->getTestPage(), $superuser);
			$this->check('superuser can edit public bookmarks', true, $adminBookmarks->isBookmarkEditable(array('type' => ListerBookmarks::typePublic)));
			$this->check('shared private bookmarks are not edited through another account', false, $adminBookmarks->isBookmarkEditable($adminBookmarks->getBookmark($sharedID)));

			$stored = $ownerBookmarks->getUserSettings();
			$this->check('runtime bookmark ownership is not persisted', false, isset($stored['bookmarks']['O1']['owner']));
			$this->check('shared bookmark remains unchanged', 'Shared description', $ownerBookmarks->getBookmark('O1')['desc']);
		} finally {
			if($reader && $reader->id) $users->delete($reader);
			if($owner && $owner->id) $users->delete($owner);
		}
	}

	/**
	 * Without a template in the selector, a user with page-edit but not page-publish can list
	 * unpublished pages of templates they can edit, and published pages of all templates
	 * (processwire/processwire-issues#1926)
	 *
	 */
	protected function testUnpublishedWithoutTemplate() {
		$wire = $this->wire();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_lister_unpub_');
		$role = $user = $root = $publishPermission = null;
		$templates = $pages = $createdPermissions = array();
		try {
			$wire->users->setCurrentUser($superuser);
			$role = $wire->roles->add($name);
			foreach(array('page-view', 'page-edit', 'page-lister') as $permissionName) {
				$permission = $wire->permissions->get($permissionName);
				if(!$permission->id) {
					$permission = $wire->permissions->add($permissionName);
					$createdPermissions[] = $permission;
				}
				$role->addPermission($permission);
			}
			$role->save();
			$user = $wire->users->add($name);
			$user->addRole($role);
			$user->save();
			foreach(array('editable', 'readonly') as $kind) {
				$template = $wire->templates->add($name . '_' . $kind);
				$templates[$kind] = $template;
				$template->useRoles = true;
				$template->setRoles(array($wire->config->guestUserRolePageID, $role->id), 'view');
				$template->setRoles($kind === 'editable' ? array($role->id) : array(), 'edit');
				$template->save();
				$template->fieldgroup->add($wire->fields->get('title'));
				$template->fieldgroup->save();
			}
			$root = $wire->pages->new(array('template' => $templates['readonly'], 'parent' => 1, 'name' => $name));
			foreach(array('editable', 'readonly') as $kind) {
				foreach(array('published', 'unpublished') as $state) {
					$page = $wire->pages->new(array('template' => $templates[$kind], 'parent' => $root, 'name' => "$kind-$state"));
					if($state === 'unpublished') $page->addStatus(Page::statusUnpublished);
					$page->save();
					$pages["$kind-$state"] = $page;
				}
			}
			$expected = array($pages['editable-published']->id, $pages['editable-unpublished']->id, $pages['readonly-published']->id);
			sort($expected);
			$selector = "parent=$root->id";
			$lister = $this->wire(new WireTestable_ProcessPageListerAccess());
			foreach(array(false, true) as $usePublish) {
				$wire->users->setCurrentUser($superuser);
				if($usePublish && !$wire->permissions->has('page-publish')) {
					$publishPermission = $wire->permissions->add('page-publish');
				}
				$label = $wire->permissions->has('page-publish') ? 'with page-publish installed' : 'without page-publish installed';
				$wire->users->setCurrentUser($user);
				$this->check("no template ($label): unpublished pages of editable templates only", $expected, $lister->idsForTest($selector));
				$this->check("no template, include=unpublished ($label): same result", $expected, $lister->idsForTest("$selector, include=unpublished"));
				$this->check("no template, include=hidden ($label): published only", 
					array($pages['editable-published']->id, $pages['readonly-published']->id), $lister->idsForTest("$selector, include=hidden"));
				$this->check("no template, user OR-groups ($label): remain separate", 
					array($pages['editable-unpublished']->id), $lister->idsForTest("$selector, (name=editable-unpublished), (name=readonly-unpublished)"));
			}
		} finally {
			$wire->users->setCurrentUser($superuser);
			foreach(array_reverse($pages) as $page) if($page && $page->id) $wire->pages->delete($page, true);
			if($root && $root->id) $wire->pages->delete($root, true);
			foreach($templates as $template) {
				$group = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($group);
			}
			if($user && $user->id) $wire->users->delete($user);
			if($role && $role->id) $wire->roles->delete($role);
			if($publishPermission && $publishPermission->id) $wire->permissions->delete($publishPermission);
			foreach($createdPermissions as $permission) $wire->permissions->delete($permission);
			$wire->users->setCurrentUser($previousUser);
		}
	}

	/** Verify that field restrictions apply before results or totals are selected. */
	protected function testSelectorAccess() {
		$wire = $this->wire();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_lister_access_');
		$role = $user = $root = null;
		$fields = $templates = $pages = $createdPermissions = array();
		try {
			$wire->users->setCurrentUser($superuser);
			$role = $wire->roles->add($name);
			foreach(array('page-view', 'page-edit', 'page-lister') as $permissionName) {
				$permission = $wire->permissions->get($permissionName);
				if(!$permission->id) {
					$permission = $wire->permissions->add($permissionName);
					$createdPermissions[] = $permission;
				}
				$role->addPermission($permission);
			}
			$role->save();
			$user = $wire->users->add($name);
			$user->addRole($role);
			$user->save();
			foreach(array('normal', 'global', 'context', 'inverse', 'refs') as $kind) {
				$field = $wire->fields->new($kind === 'refs' ? 'FieldtypePage' : 'FieldtypeText', $name . '_' . $kind);
				$fields[$kind] = $field;
				if($kind === 'global' || $kind === 'inverse') {
					$field->useRoles = true;
					$field->viewRoles = array();
					$field->editRoles = array();
				}
				if($kind === 'context') $field->tags = $name . '_tag';
				$field->save();
			}
			foreach(array('allowed', 'denied', 'private') as $kind) {
				$template = $wire->templates->add($name . '_' . $kind);
				$templates[$kind] = $template;
				$template->useRoles = true;
				$template->setRoles($kind === 'private' ? array($wire->config->superUserRolePageID) : array($wire->config->guestUserRolePageID, $role->id), 'view');
				$template->setRoles(array($wire->config->superUserRolePageID), 'edit');
				$template->save();
				$template->fieldgroup->add($wire->fields->get('title'));
				foreach($fields as $field) $template->fieldgroup->add($field);
				$template->fieldgroup->save();
			}
			$context = $templates['denied']->fieldgroup->getFieldContext($fields['context']);
			$context->useRoles = true;
			$context->viewRoles = array();
			$context->editRoles = array();
			$templates['denied']->fieldgroup->saveFieldContext($context);
			$context = $templates['allowed']->fieldgroup->getFieldContext($fields['inverse']);
			$context->viewRoles = array($role->id);
			$templates['allowed']->fieldgroup->saveFieldContext($context);
			$root = $wire->pages->new(array('template' => $templates['allowed'], 'parent' => 1, 'name' => $name));
			foreach(array('allowed', 'denied', 'private', 'draft', 'trash') as $kind) {
				$template = $templates[isset($templates[$kind]) ? $kind : 'allowed'];
				$page = $wire->pages->new(array('template' => $template, 'parent' => $root, 'name' => $kind, 'title' => 'Synthetic Lister control'));
				$pages[$kind] = $page;
				foreach($fields as $field) if($field->type instanceof FieldtypeText) $page->set($field->name, 'SYNTHETIC-LISTER-MARKER');
				if($kind === 'draft') $page->addStatus(Page::statusUnpublished);
				$page->save();
				if($kind === 'trash') $wire->pages->trash($page);
			}
			$pages['allowed']->getUnformatted($fields['refs']->name)->add($pages['denied']);
			$pages['allowed']->save($fields['refs']->name);
			$wire->users->setCurrentUser($user);
			$lister = $this->wire(new WireTestable_ProcessPageListerAccess());
			$this->check('Lister access test account is non-superuser', false, $user->isSuperuser());
			$this->check('Lister access test account has required permission', true, $user->hasPermission('page-lister'));
			foreach(array('private', 'draft', 'trash') as $kind) {
				foreach(array('', ', include=all', ', check_access=0', ', status=unpublished', ', status>=' . Page::statusTrash,
					', status!=published', ', include=unpublished, include=all') as $modifier) {
					$this->check("Lister excludes $kind source with modifier '$modifier'", 0, $lister->countForTest('id=' . $pages[$kind]->id . $modifier));
				}
			}
			// without page-edit no include mode is added, so status selectors must not raise the max status
			$role->removePermission('page-edit');
			$role->save();
			$this->check('Lister access test account lacks page-edit', false, $user->hasPermission('page-edit'));
			foreach(array('draft', 'trash') as $kind) {
				foreach(array(', status=unpublished', ', status>=' . Page::statusTrash, ', status!=published',
					', status<' . Page::statusTrash . ', name!=x\\, include=all') as $modifier) {
					$this->check("Lister without page-edit excludes $kind source with modifier '$modifier'", 0, $lister->countForTest('id=' . $pages[$kind]->id . $modifier));
				}
			}
			$role->addPermission('page-edit');
			$role->save();
			$ids = $pages['allowed']->id . '|' . $pages['denied']->id;
			$base = "id=$ids";
			$normal = $fields['normal']->name;
			$global = $fields['global']->name;
			$contextName = $fields['context']->name;
			$inverse = $fields['inverse']->name;
			$refs = $fields['refs']->name;
			$this->check('normal filters retain permitted pages', 2, $lister->countForTest("$base, $normal%=SYNTHETIC-LISTER-MARKER"));
			$this->check('normal result membership remains unchanged', array($pages['allowed']->id, $pages['denied']->id), $lister->idsForTest("$base, $normal%=SYNTHETIC-LISTER-MARKER"));
			foreach(array('SYNTHETIC-LISTER-MARKER', 'SYNTHETIC-ABSENT') as $value) {
				$this->check('globally restricted matching and nonmatching counts stay zero', 0, $lister->countForTest("$base, $global%=$value"));
			}
			$this->check('template context excludes restricted field matches only', 1, $lister->countForTest("$base, $contextName%=SYNTHETIC-LISTER-MARKER"));
			$this->check('restricted contexts do not influence result membership', array($pages['allowed']->id), $lister->idsForTest("$base, $contextName%=SYNTHETIC-LISTER-MARKER"));
			$this->check('globally restricted fields return no page IDs', array(), $lister->idsForTest("$base, $global%=SYNTHETIC-LISTER-MARKER"));
			$this->check('explicit permitted context remains searchable', 1, $lister->countForTest("$base, template={$templates['allowed']->name}, $contextName%=SYNTHETIC-LISTER-MARKER"));
			$this->check('explicit restricted context contributes no results', 0, $lister->countForTest("$base, template={$templates['denied']->name}, $contextName%=SYNTHETIC-LISTER-MARKER"));
			$this->check('context override may grant access to a globally restricted field', 1, $lister->countForTest("$base, $inverse%=SYNTHETIC-LISTER-MARKER"));
			$this->check('OR field filters cannot use restricted contexts', 1, $lister->countForTest("$base, $normal|$contextName%=SYNTHETIC-LISTER-MARKER"));
			$this->check('OR groups cannot use restricted contexts', 1, $lister->countForTest("$base, choice=($contextName%=SYNTHETIC-LISTER-MARKER), choice=($normal%=SYNTHETIC-ABSENT)"));
			$this->check('OR values retain field-context protection', 1, $lister->countForTest("$base, $contextName=SYNTHETIC-LISTER-MARKER|SYNTHETIC-ABSENT"));
			$this->check('OR values inside groups retain context protection', 1, $lister->countForTest("$base, choice=($contextName=SYNTHETIC-LISTER-MARKER|SYNTHETIC-ABSENT)"));
			$this->check('negative comparisons cannot reveal denied contexts', 1, $lister->countForTest("$base, $contextName!=SYNTHETIC-ABSENT"));
			$this->check('named grouped fields retain context protection', 1, $lister->countForTest("$base, choice@$contextName%=SYNTHETIC-LISTER-MARKER"));
			$this->check('field tag filters cannot bypass context checks', 1, $lister->countForTest("$base, {$name}_tag%=SYNTHETIC-LISTER-MARKER"));
			$this->check('sorting cannot use restricted contexts', 1, $lister->countForTest("$base, sort=$contextName"));
			// a Fieldtype name refers to all fields of that type, so it gets the checks of each of them
			$typeFields = "$normal|$global|$contextName";
			$this->check('Fieldtype name filter gets the checks of the fields it refers to', $lister->idsForTest("$base, $typeFields%=SYNTHETIC-LISTER-MARKER"), $lister->idsForTest("$base, FieldtypeText.extends%=SYNTHETIC-LISTER-MARKER"));
			$this->check('Fieldtype name sorting gets the checks of the fields it refers to', $lister->idsForTest("$base, sort=$global, sort=$contextName"), $lister->idsForTest("$base, sort=FieldtypeText"));
			$this->check('Fieldtype name in a custom filter gets the same checks', $lister->idsForTest("$base, $typeFields%=SYNTHETIC-LISTER-MARKER"), $lister->idsForTest("$base, _custom=\"FieldtypeText.extends%=SYNTHETIC-LISTER-MARKER\""));
			// OR-groups from filters are kept separate from those of the initSelector
			$grouped = $lister->configuredSelectorForTest('choice=(id>0), (id>1)', "$base, choice=(id=1), (id=2)");
			$this->check('filter OR-groups do not join initSelector OR-groups', true, 
				strpos($grouped, 'lister_filter_choice=(id>0)') !== false && strpos($grouped, 'lister_filter=(id>1)') !== false && strpos($grouped, ', choice=(id>0)') === false);
			foreach(array('choice@(id>0)', 'choice@=(id>0)') as $prefixed) {
				$grouped = $lister->configuredSelectorForTest($prefixed, "$base, choice=(id=1), (id=2)");
				$this->check("filter OR-group named by prefix does not join initSelector OR-groups: $prefixed", true,
					strpos($grouped, 'lister_filter_choice@=(id>0)') !== false && strpos($grouped, ', choice@') === false);
			}
			// _custom values are selector strings that PageFinder adds to the selector, so they get the same checks
			$this->check('custom filter retains permitted pages', 2, $lister->countForTest("$base, _custom=\"$normal%=SYNTHETIC-LISTER-MARKER\""));
			foreach(array('SYNTHETIC-LISTER-MARKER', 'SYNTHETIC-ABSENT') as $value) {
				$this->check('custom filter on globally restricted field stays zero', 0, $lister->countForTest("$base, _custom=\"$global%=$value\""));
			}
			$this->check('custom filter cannot use restricted contexts', array($pages['allowed']->id), $lister->idsForTest("$base, _custom=\"$contextName%=SYNTHETIC-LISTER-MARKER\""));
			$this->check('custom filter with multiple conditions retains context protection', 1, $lister->countForTest("$base, _custom=\"$normal%=SYNTHETIC-LISTER-MARKER, $contextName%=SYNTHETIC-LISTER-MARKER\""));
			$this->check('custom OR groups cannot use restricted contexts', 1, $lister->countForTest("$base, _custom=\"choice=($contextName%=SYNTHETIC-LISTER-MARKER), choice=($normal%=SYNTHETIC-ABSENT)\""));
			$this->check('custom sorting cannot use restricted contexts', 1, $lister->countForTest("$base, _custom=\"sort=$contextName\""));
			$this->check('permitted related field query remains usable', 1, $lister->countForTest("$base, $refs.$normal%=SYNTHETIC-LISTER-MARKER"));
			$this->check('permitted subselector remains usable', 1, $lister->countForTest("$base, $refs=[$normal%=SYNTHETIC-LISTER-MARKER]"));
			$this->check('configured permitted predicate retains allowed contexts', 1, $wire->pages->count($lister->configuredSelectorForTest($base, "$contextName%=SYNTHETIC-LISTER-MARKER")));
			$this->check('configured restricted predicate does not bypass field access', 0, $wire->pages->count($lister->configuredSelectorForTest($base, "$global%=SYNTHETIC-LISTER-MARKER")));
			foreach(array("$refs.$contextName%=SYNTHETIC-LISTER-MARKER", "parent.$global%=SYNTHETIC-LISTER-MARKER", "$refs=[$contextName%=SYNTHETIC-LISTER-MARKER]", 'choice=(check_access=0)', 'pass%=SYNTHETIC',
				"_custom=\"$refs.$contextName%=SYNTHETIC-LISTER-MARKER\"", '_custom="include=all"', '_custom="check_access=0"') as $query) {
				$lister->errors('clear');
				$this->check('unsafe related/nested filter produces no matches: ' . $query, 0, $lister->countForTest("$base, $query"));
				$this->check('rejected filter records an error notice', true, count($lister->errors('clear')) > 0);
			}
			$this->check('getSelector fails closed for bookmark callers without throwing', 'id=0', $lister->configuredSelectorForTest("$base, $refs.$contextName%=SYNTHETIC-LISTER-MARKER"));
			$this->check('configured related-field rejection also fails closed', 'id=0', $lister->configuredSelectorForTest($base, "parent.$global%=SYNTHETIC-LISTER-MARKER"));
			$rejectedOutput = $lister->configuredSelectorForTest("$base, $refs.$contextName%=SYNTHETIC-LISTER-MARKER", '', true);
			$this->check('AJAX renderer displays rejected query as no results', true, strpos($rejectedOutput, 'No results.') !== false);
			$this->check('AJAX renderer includes normal error notice markup', true, strpos($rejectedOutput, 'ui-state-error-text') !== false);
			$lister->errors('clear');
			$wire->users->setCurrentUser($superuser);
			foreach(array('allowed', 'denied') as $kind) {
				$pages[$kind]->of(false);
				$pages[$kind]->setAndSave($contextName, 'SYNTHETIC-LISTER-MARKER title=');
			}
			$wire->users->setCurrentUser($user);
			$this->check('named group with parenthesized selector-like value retains field checks', 1, $lister->countForTest("$base, choice@$contextName%=(title=)"));
			$this->check('named group with literal parenthesized value remains usable', 1, $lister->countForTest("$base, choice@$contextName%=(SYNTHETIC-LISTER-MARKER)"));
			$this->check('empty group follows PageFinder nested-selector semantics', 2, $lister->countForTest("$base, @$contextName=(title=Synthetic Lister control)"));
			$this->check('zero group follows PageFinder nested-selector semantics', 2, $lister->countForTest("$base, 0@$contextName=(title=Synthetic Lister control)"));
			$wire->users->setCurrentUser($superuser);
			$this->check('superuser retains restricted field queries', 2, $lister->countForTest("$base, $global%=SYNTHETIC-LISTER-MARKER"));
		} finally {
			$wire->users->setCurrentUser($superuser);
			foreach(array_reverse($pages) as $page) if($page && $page->id) $wire->pages->delete($page, true);
			if($root && $root->id) $wire->pages->delete($root, true);
			foreach($templates as $template) {
				$group = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($group);
			}
			foreach(array_reverse($fields) as $field) $wire->fields->delete($field);
			if($user && $user->id) $wire->users->delete($user);
			if($role && $role->id) $wire->roles->delete($role);
			foreach($createdPermissions as $permission) $wire->permissions->delete($permission);
			$wire->users->setCurrentUser($previousUser);
		}
	}
}

/** Runs the normal Lister validator before querying or counting. */
class WireTestable_ProcessPageListerAccess extends ProcessPageLister {
	public function countForTest($selector) {
		$selector = $this->validateSelector($selector);
		return $this->wire()->pages->count($selector, array('allowCustom' => true));
	}
	public function idsForTest($selector) {
		$ids = $this->wire()->pages->findIDs($this->validateSelector($selector));
		sort($ids);
		return $ids;
	}
	public function configuredSelectorForTest($selector, $initSelector = '', $render = false) {
		$previousInit = $this->initSelector;
		$previousTotal = $this->knownTotal;
		$sessionValues = array();
		foreach(array('selector', 'sort', 'knownTotal', 'loadedFiles', 'loadedJSConfig') as $key) $sessionValues[$key] = $this->sessionGet($key);
		try {
			$this->initSelector = $initSelector;
			$this->sessionSet('selector', $selector);
			$this->sessionSet('sort', 'name');
			return $render ? $this->renderResults() : $this->getSelector(0);
		} finally {
			$this->initSelector = $previousInit;
			$this->knownTotal = $previousTotal;
			foreach($sessionValues as $key => $value) $this->sessionSet($key, $value);
		}
	}
}
