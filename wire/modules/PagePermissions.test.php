<?php namespace ProcessWire;

/** Tests page-cloning access and secure image-file permissions. */
class WireTest_PagePermissions extends WireTest {

	public function execute() {
		$this->testOptionalPermissionChanges();
		$this->testTrashMoveDescendants();
		$this->testCloneAccess();
		$this->testUserSortAccess();
		$this->testLanguageStatusAccess();
		$this->testContextOnlyFieldAccess();
		$wire = $this->wire();
		$admin = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_secure_');
		$template = $page = $reader = null;
		$fields = $files = $images = array();
		try {
			$wire->users->setCurrentUser($superuser);
			$template = $wire->templates->add($name);
			$template->pagefileSecure = 2;
			$template->useRoles = true;
			$template->setRoles(array($wire->config->guestUserRolePageID), 'view');
			$template->setRoles(array($wire->roles->get('superuser')->id), 'edit');
			$template->save();
			foreach(array('hidden', 'permitted', 'context') as $access) {
				$field = $wire->fields->new('FieldtypeImage', $name . '_' . $access);
				$fields[$access] = $field;
				$field->useRoles = true;
				$field->viewRoles = $access === 'hidden' ? array() : array($wire->config->guestUserRolePageID);
				$field->editRoles = array();
				$field->save();
				$template->fieldgroup->add($field);
			}
			$template->fieldgroup->save();
			$context = $template->fieldgroup->getFieldContext($fields['context']);
			$context->viewRoles = array();
			$template->fieldgroup->saveFieldContext($context);
			$page = $wire->pages->newPage(array('template' => $template, 'parent' => 1, 'name' => $name));
			$page->save();
			$fixturePath = __DIR__ . '/Fieldtype/FieldtypeImage/tests/images/';
			foreach($fields as $access => $field) {
				$value = $page->getUnformatted($field->name);
				$value->add($fixturePath . ($access === 'permitted' ? 'test2.png' : 'test1.jpg'));
				$image = $value->last();
				$image->rename($access . '.sample.' . $image->ext);
				$page->save($field->name);
			}
			$page = $wire->pages->getFresh($page->id);
			$page->of(false);
			foreach($fields as $access => $field) {
				$image = $page->getUnformatted($field->name)->first();
				$images[$access] = $image;
				$variation = $image->width(24);
				$nested = $variation->width(16);
				$files[$access] = array('original' => $image->basename, 'variation' => $variation->basename, 'nested variation' => $nested->basename);
				foreach(array('original' => $image, 'variation' => $variation) as $kind => $source) {
					$shortFile = '';
					foreach(array(false, true) as $useSrcExt) {
						$extra = $source->webp(array('useSrcExt' => $useSrcExt));
						$extra->url(false);
						// Also exercise existing long-name files when the resize engine uses short names.
						if(!$extra->exists() && $useSrcExt && $shortFile) $wire->files->copy($shortFile, $extra->filename());
						if(!$extra->exists()) continue;
						if(!$useSrcExt) $shortFile = $extra->filename();
						$key = $kind . ($useSrcExt ? ' long WebP' : ' short WebP');
						$files[$access][$key] = basename($extra->filename());
					}
				}
			}
			$reader = $wire->users->add($name);
			$guest = $wire->users->get($wire->config->guestUserPageID);
			$request = $this->wire(new WireTestable_PagesRequestImageAccess($wire->pages));
			$before = glob($page->filesPath() . '*');
			foreach(array('guest' => $guest, 'reader' => $reader, 'admin' => $superuser) as $label => $user) {
				$wire->users->setCurrentUser($user);
				$this->check("$label can view the fixture page", true, $page->viewable(false));
				foreach($files as $access => $names) {
					foreach($names as $kind => $filename) {
						$expected = $access === 'permitted' || $label === 'admin';
						$this->check("$label access to $access $kind", $expected, $request->allowsForTest($page, $user, $filename));
					}
				}
			}
			$this->check('permission checks do not generate extra files', $before, glob($page->filesPath() . '*'));

			$wire->users->setCurrentUser($guest);
			$unknown = 'unmanaged-image.jpg';
			$wire->files->copy($images['permitted']->filename, $page->filesPath() . $unknown);
			$this->check('unrecognized existing files retain undecided field access', null, $page->viewable($unknown));
			$this->check('nonexistent filenames retain undecided field access', null, $page->viewable('missing-image.jpg'));
			$wire->files->copy($images['permitted']->filename, $page->filesPath() . 'hidden.sample-unrelated.jpg');
			$this->check('filename prefixes alone do not imply image ownership', null, $page->viewable('hidden.sample-unrelated.jpg'));
			$page->of(true);
			$this->check('formatted pages still deny restricted variations', false, $request->allowsForTest($page, $guest, $files['hidden']['variation']));
			$this->check('permission checks preserve output formatting', true, $page->of());
			$page->of(false);
			$images['permitted']->isTemp(true);
			$this->check('guest cannot access a variation of a temporary image', false, $request->allowsForTest($page, $guest, $files['permitted']['variation']));
			$images['permitted']->isTemp(false);
			$upper = strtoupper($files['hidden']['original']);
			if($upper !== $files['hidden']['original'] && is_file($page->filesPath() . $upper)) {
				// file system is not case sensitive, so a name with different case refers to the same file
				foreach(array('original', 'variation') as $kind) {
					$this->check("guest cannot access a restricted $kind by a name with different case", false, $request->allowsForTest($page, $guest, strtoupper($files['hidden'][$kind])));
					$this->check("guest can access a permitted $kind by a name with different case", true, $request->allowsForTest($page, $guest, strtoupper($files['permitted'][$kind])));
				}
				$this->check('unrecognized files remain undecided by a name with different case', null, $page->viewable(strtoupper($unknown)));
			}

			// Short WebP names omit source extensions, so multiple fields can claim the same file.
			$wire->users->setCurrentUser($superuser);
			foreach(array('hidden' => 'test1.jpg', 'permitted' => 'test2.png') as $access => $fixture) {
				$value = $page->getUnformatted($fields[$access]->name);
				$value->add($fixturePath . $fixture);
				$image = $value->last();
				$image->rename('shared.' . $image->ext);
				$page->save($fields[$access]->name);
				$extra = $image->webp(array('useSrcExt' => false));
				$extra->url(false);
			}
			if($extra->exists()) {
				$wire->users->setCurrentUser($guest);
				$this->check('ambiguous short WebP is denied if any possible owner is restricted', false, $request->allowsForTest($page, $guest, basename($extra->filename())));
			}
		} finally {
			$wire->users->setCurrentUser($admin);
			if($page && $page->id) $wire->pages->delete($page, true);
			if($template && $template->id) {
				$fieldgroup = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($fieldgroup);
			}
			foreach($fields as $field) $wire->fields->delete($field);
			if($reader && $reader->id) $wire->users->delete($reader);
		}
	}

	/** Field access enabled only in template context applies the same as access enabled on the field. */
	protected function testContextOnlyFieldAccess() {
		$wire = $this->wire();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$guest = $wire->users->get($wire->config->guestUserPageID);
		$name = uniqid('wiretest_context_');
		$template = $page = $role = $user = null;
		$fields = [];
		try {
			$wire->users->setCurrentUser($superuser);
			$role = $wire->roles->add($name);
			$role->addPermission('page-view');
			$role->addPermission('page-edit');
			$role->save();
			$user = $wire->users->add($name);
			$user->addRole($role);
			$user->save();
			$template = $wire->templates->add($name);
			$template->pagefileSecure = 2;
			$template->useRoles = true;
			$template->setRoles([ $wire->config->guestUserRolePageID ], 'view');
			$template->setRoles([ $role->id ], 'edit');
			$template->save();
			$fields['text'] = $wire->fields->new('FieldtypeText', $name . '_text');
			$fields['file'] = $wire->fields->new('FieldtypeFile', $name . '_file');
			$fields['file']->extensions = 'jpg';
			foreach($fields as $field) {
				$field->save();
				$template->fieldgroup->add($field);
			}
			$template->fieldgroup->save();
			$page = $wire->pages->newPage([ 'template' => $template, 'parent' => 1, 'name' => $name ]);
			$page->set($fields['text']->name, 'context-only-value');
			$page->save();
			$page->getUnformatted($fields['file']->name)->add(__DIR__ . '/Fieldtype/FieldtypeImage/tests/images/test1.jpg');
			$page->save($fields['file']->name);
			$basename = $page->getUnformatted($fields['file']->name)->first()->basename;
			
			$setContext = function(array $viewRoles, array $editRoles) use($wire, $template, $fields) {
				$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));
				foreach($fields as $field) {
					$context = $template->fieldgroup->getFieldContext($field);
					$context->useRoles = true;
					$context->viewRoles = $viewRoles;
					$context->editRoles = $editRoles;
					$template->fieldgroup->saveFieldContext($context);
				}
				$wire->pages->uncacheAll();
			};
			$getPage = function(User $u) use($wire, $page) {
				$wire->users->setCurrentUser($u);
				return $wire->pages->getFresh($page->id);
			};
			$textName = $fields['text']->name;

			$p = $getPage($guest);
			$this->check('guest can view field without access control', true, $p->viewable($textName));
			$this->check('guest can view file without access control', true, $p->viewable($basename));

			$setContext([], []);
			$this->check('field access remains off outside of template context', false, $wire->fields->get($textName)->useRoles);
			foreach([ 'guest' => $guest, 'editor' => $user ] as $label => $u) {
				$p = $getPage($u);
				$this->check("$label can view the context fixture page", true, $p->viewable(false));
				$this->check("$label cannot view context-restricted field by name", false, $p->viewable($textName));
				$this->check("$label cannot view context-restricted field by object", false, $p->viewable($wire->fields->get($textName)));
				$this->check("$label cannot view file in context-restricted field", false, $p->viewable($basename));
				$this->check("$label cannot edit context-restricted field", false, $p->editable($textName));
				$p->of(true);
				$this->check("$label gets blank formatted value for context-restricted field", '', $p->get($textName));
			}
			$p = $getPage($superuser);
			$this->check('superuser can view context-restricted field', true, $p->viewable($textName));
			$this->check('superuser can edit context-restricted field', true, $p->editable($textName));

			$setContext([ $role->id ], []);
			$p = $getPage($user);
			$this->check('editor can view field when permitted in context', true, $p->viewable($textName));
			$this->check('editor can view file when permitted in context', true, $p->viewable($basename));
			$this->check('editor cannot edit field that is view-only in context', false, $p->editable($textName));
			$p = $getPage($guest);
			$this->check('guest still cannot view field permitted to another role in context', false, $p->viewable($textName));

			$setContext([ $role->id ], [ $role->id ]);
			$p = $getPage($user);
			$this->check('editor can edit field when permitted in context', true, $p->editable($textName));
		} finally {
			$wire->users->setCurrentUser($superuser);
			if($page && $page->id) $wire->pages->delete($wire->pages->getFresh($page->id), true);
			if($template && $template->id) {
				$fieldgroup = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($fieldgroup);
			}
			foreach($fields as $field) if($field->id) $wire->fields->delete($field);
			if($user && $user->id) $wire->users->delete($user);
			if($role && $role->id) $wire->roles->delete($role);
			$wire->users->setCurrentUser($previousUser);
		}
	}

	/** Adding or deleting an optional permission applies to editable() checks later in the same request. */
	/** A move to the trash applies to pages below, so it requires delete access to those too. */
	protected function testTrashMoveDescendants() {
		$wire = $this->wire();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_trashmove_');
		$templates = [];
		$parent = $own = $role = $user = null;
		try {
			$wire->users->setCurrentUser($superuser);
			$role = $wire->roles->add($name);
			foreach(['page-view', 'page-edit', 'page-delete'] as $permission) $role->addPermission($permission);
			$role->save();
			$user = $wire->users->add($name);
			$user->addRole($role);
			$user->save();
			foreach(['a', 'b'] as $key) {
				$template = $wire->templates->add("{$name}_$key");
				$template->useRoles = true;
				$template->setRoles([$role->id], 'view');
				if($key === 'a') $template->setRoles([$role->id], 'edit');
				$template->save();
				$templates[$key] = $template;
			}
			$parent = $wire->pages->add($templates['a'], 1, "$name-parent");
			$child = $wire->pages->add($templates['b'], $parent, "$name-child");
			$own = $wire->pages->add($templates['a'], 1, "$name-own");
			$wire->pages->add($templates['a'], $own, "$name-own-child");
			$trash = $wire->pages->get($wire->config->trashPageID);
			/** @var PagePermissions $pagePermissions */
			$pagePermissions = $wire->modules->get('PagePermissions');

			$wire->users->setCurrentUser($user);
			$this->check('editor can delete the parent page itself', true, $parent->deleteable());
			$this->check('editor cannot delete the child using another template', false, $child->deleteable());
			$this->check('pages below are not all deleteable by editor', false, $pagePermissions->deleteableDescendants($parent));
			$this->check('editor cannot move parent to trash when a page below is not deleteable', false, $parent->moveable($trash));
			$this->check('pages below are all deleteable by editor', true, $pagePermissions->deleteableDescendants($own));
			$this->check('editor can move parent to trash when pages below are deleteable', true, $own->moveable($trash));
			$this->check('editor can move a page without children to trash', true, $own->child('include=all')->moveable($trash));

			$wire->users->setCurrentUser($superuser);
			$this->check('superuser can move parent to trash', true, $parent->moveable($trash));
		} finally {
			$wire->users->setCurrentUser($superuser);
			foreach([$parent, $own] as $item) {
				if($item && $item->id) $wire->pages->delete($item, true);
			}
			foreach($templates as $template) {
				$group = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($group);
			}
			if($user && $user->id) $wire->users->delete($user);
			if($role && $role->id) $wire->roles->delete($role);
			$wire->users->setCurrentUser($previousUser);
		}
	}

	protected function testOptionalPermissionChanges() {
		$wire = $this->wire();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_optional_');
		$template = $page = $role = $user = $permission = null;
		if($wire->permissions->has('page-edit-created')) {
			$this->li('Skipping optional permission test because page-edit-created is already installed');
			return;
		}
		try {
			$wire->users->setCurrentUser($superuser);
			$role = $wire->roles->add($name);
			$role->addPermission('page-view');
			$role->addPermission('page-edit');
			$role->save();
			$user = $wire->users->add($name);
			$user->addRole($role);
			$user->save();
			$template = $wire->templates->add($name);
			$template->useRoles = true;
			$template->setRoles(array($role->id), 'view');
			$template->setRoles(array($role->id), 'edit');
			$template->save();
			$page = $wire->pages->newPage(array('template' => $template, 'parent' => 1, 'name' => $name));
			$page->save(); // created by superuser, not $user

			$wire->users->setCurrentUser($user);
			$this->check('editor can edit page created by another user', true, $page->editable());

			$wire->users->setCurrentUser($superuser);
			$permission = $wire->permissions->add('page-edit-created');
			$role->addPermission($permission);
			$role->save();
			$wire->users->setCurrentUser($user);
			$this->check('added page-edit-created limits editor to own pages', false, $page->editable());

			$wire->users->setCurrentUser($superuser);
			$wire->permissions->delete($permission);
			$permission = null;
			$this->check('deleted page-edit-created is no longer installed', false, $wire->permissions->has('page-edit-created'));
			$wire->users->setCurrentUser($user);
			$this->check('deleted page-edit-created no longer limits editor', true, $page->editable());
		} finally {
			$wire->users->setCurrentUser($superuser);
			if($permission && $permission->id) $wire->permissions->delete($permission);
			if($page && $page->id) $wire->pages->delete($page, true);
			if($template && $template->id) {
				$group = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($group);
			}
			if($user && $user->id) $wire->users->delete($user);
			if($role && $role->id) $wire->roles->delete($role);
			$wire->users->setCurrentUser($previousUser);
		}
	}

	/** Cloning may copy viewable content, but must not expose unpublished source content. */
	protected function testCloneAccess() {
		$wire = $this->wire();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_clone_access_');
		$previousPost = $wire->input->post->getArray();
		$role = $user = $template = $root = $copy = null;
		$permissionsCreated = array();
		try {
			$wire->users->setCurrentUser($superuser);
			$role = $wire->roles->add($name);
			foreach(array('page-view', 'page-edit', 'page-clone', 'page-clone-tree', 'page-edit-created') as $permissionName) {
				$permission = $wire->permissions->get($permissionName);
				if(!$permission->id) {
					$permission = $wire->permissions->add($permissionName);
					$permissionsCreated[] = $permission;
				}
				$role->addPermission($permission);
			}
			$role->save();
			$user = $wire->users->add($name);
			$user->addRole($role);
			$user->save();
			$template = $wire->templates->add($name);
			$template->useRoles = true;
			$template->setRoles(array($wire->config->guestUserRolePageID, $role->id), 'view');
			foreach(array('edit', 'create', 'add') as $type) $template->setRoles(array($role->id), $type);
			$template->save();
			$template->fieldgroup->add($wire->fields->get('title'));
			$template->fieldgroup->save();
			$root = $wire->pages->new(array('template' => $template, 'parent' => 1, 'name' => $name, 'title' => 'Clone access test'));
			$published = $wire->pages->new(array('template' => $template, 'parent' => $root, 'name' => 'published', 'title' => 'Synthetic published control'));
			$unpublished = $wire->pages->new(array('template' => $template, 'parent' => $root, 'name' => 'unpublished', 'title' => 'Synthetic unpublished content', 'status' => Page::statusUnpublished));
			$ownDraft = $wire->pages->new(array('template' => $template, 'parent' => $root, 'name' => 'own-draft', 'status' => Page::statusUnpublished, 'created_users_id' => $user->id));
			$tree = $wire->pages->new(array('template' => $template, 'parent' => $root, 'name' => 'tree'));
			$branch = $wire->pages->new(array('template' => $template, 'parent' => $tree, 'name' => 'branch'));
			$secret = $wire->pages->new(array('template' => $template, 'parent' => $branch, 'name' => 'secret', 'status' => Page::statusUnpublished));
			$wire->users->setCurrentUser($user);
			$this->check('clone control user is not superuser', false, $user->isSuperuser());
			$this->check('clone control parent allows adding', true, $root->addable());
			$this->check('published source is viewable without requiring a template file', true, $published->viewable(false));
			$this->check('published source cannot be edited', false, $published->editable());
			$this->check('viewable non-editable source remains cloneable', true, $published->cloneable(false));
			$this->check('other user unpublished source is not viewable', false, $unpublished->viewable(false));
			$this->check('other user unpublished source cannot be cloned', false, $unpublished->cloneable(false));
			$this->check('own editable draft remains viewable', true, $ownDraft->viewable(false));
			$this->check('own editable draft remains cloneable', true, $ownDraft->cloneable(false));
			$this->check('visible root can still be copied without children', true, $tree->cloneable(false));
			$this->check('tree with non-viewable grandchild cannot be copied recursively', false, $tree->cloneable(true));
			$this->check('default clone check also protects descendants', false, $tree->cloneable());
			if($wire->modules->isInstalled('ProcessPageClone')) {
				$module = $wire->modules->get('ProcessPageClone');
				$result = $module->processAjax($unpublished, true);
				$this->check('AJAX clone rejects non-viewable source', false, $result['success']);
				$this->check('rejected AJAX clone creates no page', 0, $result['page']);
				$result = $module->processAjax($published, true);
				$copy = $wire->pages->get($result['page']);
				$this->check('AJAX clone preserves viewable source copying', true, $result['success']);
				$this->check('permitted copy is editable by its creator', true, $copy->editable());
				$formModule = $this->wire(new WireTestable_ProcessPageCloneAccess());
				$post = $wire->input->post;
				$post->removeAll();
				$post->set('clone_page_tree', 1);
				$post->set('clone_page_name', 'denied-tree-copy');
				$post->set('clone_page_title', 'Denied tree copy');
				$post->set($wire->session->CSRF->getTokenName(), $wire->session->CSRF->getTokenValue());
				$count = $wire->pages->count("parent=$root->id, include=all");
				$denied = false;
				try {
					$formModule->processTreeForTest($tree);
				} catch(WirePermissionException $e) {
					$denied = true;
				}
				$this->check('form processor rejects tree containing non-viewable content', true, $denied);
				$this->check('rejected tree form creates no partial copy', $count, $wire->pages->count("parent=$root->id, include=all"));
				$post->removeAll();
				foreach($previousPost as $key => $value) $post->set($key, $value);
			}
			$secret->of(false);
			$secret->removeStatus(Page::statusUnpublished);
			$secret->save();
			$this->check('tree containing only viewable pages remains cloneable', true, $tree->cloneable(true));
			$role->removePermission('page-clone-tree');
			$role->save();
			$this->check('recursive cloning still requires tree permission', false, $tree->cloneable(true));
			$this->check('single-page copying does not require tree permission', true, $tree->cloneable(false));
			$wire->users->setCurrentUser($superuser);
			$this->check('superuser retains unpublished source cloning', true, $unpublished->cloneable(false));
		} finally {
			$wire->users->setCurrentUser($superuser);
			$wire->input->post->removeAll();
			foreach($previousPost as $key => $value) $wire->input->post->set($key, $value);
			if($copy && $copy->id) $wire->pages->delete($copy, true);
			if($root && $root->id) $wire->pages->delete($root, true);
			if($template && $template->id) {
				$group = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($group);
			}
			if($user && $user->id) $wire->users->delete($user);
			if($role && $role->id) $wire->roles->delete($role);
			foreach($permissionsCreated as $permission) $wire->permissions->delete($permission);
			$wire->users->setCurrentUser($previousUser);
		}
	}

	/**
	 * A user administrator can sort users in an alternate users parent without page-sort on that parent
	 *
	 * processwire/processwire-issues#1456 and #1469
	 *
	 */
	protected function testUserSortAccess() {
		$wire = $this->wire();
		$config = $wire->config;
		$previousUser = $wire->user;
		$previousProcess = $wire->process;
		$previousUsersPageIDs = $config->usersPageIDs;
		$superuser = $wire->users->get($config->superUserPageID);
		$name = uniqid('wiretest_user_sort_');
		$role = $admin = $template = $parent = $other = null;
		$items = [];
		try {
			$wire->users->setCurrentUser($superuser);
			$role = $wire->roles->add($name);
			foreach(['page-edit', 'user-admin'] as $permissionName) {
				$role->addPermission($wire->permissions->get($permissionName));
			}
			$role->save();
			$admin = $wire->users->add($name);
			$admin->addRole($role);
			$admin->save();
			$template = $wire->templates->add($name);
			$template->useRoles = true;
			$template->setRoles([$config->guestUserRolePageID, $role->id], 'view');
			$template->setRoles([$role->id], 'edit');
			$template->save();
			$parent = $wire->pages->new(['template' => $template, 'parent' => 1, 'name' => $name]);
			$other = $wire->pages->new(['template' => $template, 'parent' => 1, 'name' => "$name-other"]);
			foreach(['configured' => $parent, 'unconfigured' => $other] as $key => $p) {
				$u = $wire->pages->newPage(['template' => 'user', 'parent' => $p, 'name' => "$name-$key"]);
				$u->addRole('guest');
				$wire->pages->save($u);
				$items[$key] = $u;
			}
			$items['page'] = $wire->pages->new(['template' => $template, 'parent' => $parent, 'name' => "$name-page"]);
			$config->usersPageIDs = array_merge($previousUsersPageIDs, [$parent->id]);

			$wire->users->setCurrentUser($admin);
			$wire->wire('process', $wire->modules->get('ProcessPageList'));
			$this->check('user administrator lacks page-sort on users parent', false, $admin->hasPermission('page-sort', $parent));
			$this->check('user in users parent is editable', true, $items['configured']->editable());
			$this->check('user in users parent is sortable', true, $items['configured']->sortable());
			$this->check('user outside users parents is editable', true, $items['unconfigured']->editable());
			$this->check('user outside users parents is not sortable', false, $items['unconfigured']->sortable());
			$this->check('non-user page in users parent is editable', true, $items['page']->editable());
			$this->check('non-user page in users parent is not sortable', false, $items['page']->sortable());
			$role->removePermission('user-admin');
			$role->save();
			$this->check('user in users parent is not sortable without user-admin', false, $items['configured']->sortable());
		} finally {
			$config->usersPageIDs = $previousUsersPageIDs;
			$wire->wire('process', $previousProcess);
			$wire->users->setCurrentUser($superuser);
			foreach($items as $item) {
				if($item->id) $wire->pages->delete($item, true);
			}
			foreach([$parent, $other] as $p) {
				if($p && $p->id) $wire->pages->delete($p, true);
			}
			if($template && $template->id) {
				$group = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($group);
			}
			if($admin && $admin->id) $wire->users->delete($admin);
			if($role && $role->id) $wire->roles->delete($role);
			$wire->users->setCurrentUser($previousUser);
		}
	}

	/**
	 * Users that can edit languages can also change their hidden/locked status per their roles
	 *
	 * processwire/processwire-issues#1409
	 *
	 */
	protected function testLanguageStatusAccess() {
		$wire = $this->wire();
		$languages = $wire->languages;
		if(!$languages) {
			$this->li('Skipped language status access test: languages not installed');
			return;
		}
		$language = $languages->findNonDefault()->first();
		if(!$language || !$language->id) $language = $languages->getDefault();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_lang_status_');
		$role = $user = null;
		$permissionsCreated = [];
		try {
			$wire->users->setCurrentUser($superuser);
			$role = $wire->roles->add($name);
			foreach([ 'page-edit', 'lang-edit' ] as $permissionName) {
				$permission = $wire->permissions->get($permissionName);
				if(!$permission->id) {
					$permission = $wire->permissions->add($permissionName);
					$permissionsCreated[] = $permission;
				}
				$role->addPermission($permission);
			}
			$role->save();
			$user = $wire->users->add($name);
			$user->addRole($role);
			$user->save();

			$wire->users->setCurrentUser($user);
			$this->check('language is editable by user with page-edit and lang-edit', true, $language->editable());
			$this->check('user can hide language', true, $user->hasPermission('page-hide', $language));
			$this->check('user still cannot delete language', false, $user->hasPermission('page-delete', $language));
			if($wire->permissions->has('page-lock')) {
				$this->check('user cannot lock language without page-lock', false, $user->hasPermission('page-lock', $language));
				$wire->users->setCurrentUser($superuser);
				$role->addPermission('page-lock');
				$role->save();
				$wire->users->setCurrentUser($user);
				$this->check('user with page-lock can lock language', true, $user->hasPermission('page-lock', $language));
			} else {
				$this->check('user can lock language (page-lock delegated to page-edit)', true, $user->hasPermission('page-lock', $language));
			}
			$wire->users->setCurrentUser($superuser);
			$role->removePermission('lang-edit');
			$role->save();
			$wire->users->setCurrentUser($user);
			$this->check('user without lang-edit cannot hide language', false, $user->hasPermission('page-hide', $language));
		} finally {
			$wire->users->setCurrentUser($superuser);
			if($user && $user->id) $wire->users->delete($user);
			if($role && $role->id) $wire->roles->delete($role);
			foreach($permissionsCreated as $permission) $wire->permissions->delete($permission);
			$wire->users->setCurrentUser($previousUser);
		}
	}
}

/** Runs the normal secure-file authorization decision without sending HTTP headers or bytes. */
class WireTestable_PagesRequestImageAccess extends PagesRequest {
	public function allowsForTest(Page $page, User $user, $filename) {
		$this->requestFile = $filename;
		return $this->checkAccess($page, $user) === $page;
	}
}

/** Exposes the normal form processor while retaining CSRF and authorization checks. */
class WireTestable_ProcessPageCloneAccess extends ProcessPageClone {
	public function processTreeForTest(Page $page) {
		$this->page = $page;
		$this->process();
	}
}
