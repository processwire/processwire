<?php namespace ProcessWire;

/** Tests bookmark labels produced for the Add New navigation menu. */
class WireTest_ProcessPageAdd extends WireTest {

	public function execute() {
		$this->testBookmarkLabels();
		$this->testCreatePermission();
		$this->testQuickAddCrossSite();
	}

	/**
	 * Quick add (which creates a page from a GET request) asks for confirmation when the browser
	 * reports that the request came from another site, and the confirmation needs the CSRF token
	 *
	 */
	protected function testQuickAddCrossSite() {
		$input = $this->wire()->input;
		$csrf = $this->wire()->session->CSRF();
		$process = $this->wire(new ProcessPageAdd());
		$method = new \ReflectionMethod($process, 'quickAddRequestAllowed');
		if(PHP_VERSION_ID < 80100) $method->setAccessible(true);
		$server = $_SERVER;
		$tokenName = $csrf->getTokenName();
		try {
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$cases = array('' => true, 'same-origin' => true, 'none' => true, 'same-site' => false, 'cross-site' => false, 'Cross-Site' => false);
			foreach($cases as $value => $expected) {
				if($value === '') {
					unset($_SERVER['HTTP_SEC_FETCH_SITE']);
				} else {
					$_SERVER['HTTP_SEC_FETCH_SITE'] = $value;
				}
				$label = $value === '' ? 'no Sec-Fetch-Site header' : "Sec-Fetch-Site: $value";
				$this->check("GET with $label: quick add " . ($expected ? "proceeds" : "asks for confirmation"), $expected, $method->invoke($process));
			}
			$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$input->post->set('submit_quick_add', 'Add page');
			$this->check('confirmation POST without CSRF token is refused', false, $method->invoke($process));
			$input->post->set($tokenName, 'invalid');
			$this->check('confirmation POST with invalid CSRF token is refused', false, $method->invoke($process));
			$input->post->set($tokenName, $csrf->getTokenValue());
			$this->check('confirmation POST with CSRF token is allowed', true, $method->invoke($process));
		} finally {
			$_SERVER = $server;
			$input->post->remove('submit_quick_add');
			$input->post->remove($tokenName);
		}
	}

	/**
	 * Add New navigation and parent selection only offer templates the user has page-create permission
	 * for, whether defined by the template or inherited from the parent (processwire/processwire-issues#1922)
	 *
	 */
	protected function testCreatePermission() {
		$wire = $this->wire();
		$templates = $wire->templates;
		$pages = $wire->pages;
		$roles = $wire->roles;
		$users = $wire->users;
		$session = $wire->session;
		$prefix = 'wire-test-ppa-';
		$names = array('p' => "{$prefix}p", 'q' => "{$prefix}q", 'c1' => "{$prefix}c1", 'c2' => "{$prefix}c2", 'c3' => "{$prefix}c3");
		$cleanup = function() use($templates, $pages, $roles, $users, $names, $prefix) {
			foreach($pages->find("name^=$prefix, include=all") as $p) $pages->delete($p, true);
			$u = $users->get('wire_test_ppa_user');
			if($u->id) $users->delete($u);
			$r = $roles->get('wire-test-ppa-role');
			if($r->id) $roles->delete($r);
			foreach(array_reverse($names) as $name) {
				$t = $templates->get($name);
				if(!$t) continue;
				$fg = $t->fieldgroup;
				$templates->delete($t);
				if($fg) $this->wire()->fieldgroups->delete($fg);
			}
		};
		$cleanup();
		$userPrevious = $wire->user;
		$module = $this->wire(new ProcessPageAdd());
		$navPrevious = $session->getFor($module, 'nav');
		$countPrevious = $session->getFor($module, 'numAddable');
		try {
			$role = $roles->add('wire-test-ppa-role');
			$role->addPermission('page-edit');
			$roles->save($role);
			$guest = $roles->getGuestRole();
			$t = array();
			foreach($names as $key => $name) {
				$t[$key] = $templates->new($name);
				$t[$key]->fieldgroup->add('title');
				$t[$key]->fieldgroup->save();
			}
			// p: role can add children and create pages, q: role can add children but not create pages
			foreach(array('p', 'q') as $key) {
				$t[$key]->useRoles = 1;
				$t[$key]->setRoles(array($guest, $role), 'view');
				$t[$key]->setRoles(array($role), 'edit');
				$t[$key]->setRoles(array($role), 'add');
				$t[$key]->childTemplates = array($t['c1']->id, $t['c2']->id, $t['c3']->id);
				$templates->save($t[$key]);
			}
			$t['p']->setRoles(array($role), 'create');
			$templates->save($t['p']);
			// c1 and c2 define access, and role can create only c2, c3 inherits access from its parent
			foreach(array('c1', 'c2') as $key) {
				$t[$key]->useRoles = 1;
				$t[$key]->setRoles(array($guest, $role), 'view');
				$t[$key]->setRoles(array($role), 'edit');
			}
			$t['c2']->setRoles(array($role), 'create');
			foreach(array('c1', 'c2', 'c3') as $key) {
				$t[$key]->parentTemplates = array($t['p']->id);
				$templates->save($t[$key]);
			}
			$home = $pages->get('/');
			$p1 = $pages->new(array('template' => $t['p'], 'parent' => $home, 'name' => "{$prefix}p1", 'title' => 'PPA P1'));
			$user = $users->add('wire_test_ppa_user');
			$user->addRole($role);
			$users->save($user);
			$users->setCurrentUser($user);
			$navTemplates = function() use($module, $session, $templates) {
				$session->removeFor($module, 'nav');
				$data = $module->executeNavJSON(array('getArray' => true));
				$a = array();
				foreach($data['list'] as $item) {
					if(!empty($item['template_id'])) $a[] = $templates->get($item['template_id'])->name . ($item['parent_id'] ? '' : '*');
				}
				sort($a);
				return implode(' ', $a);
			};
			$this->check('Add New with one parent lists only templates user can create', "{$names['c2']} {$names['c3']}", $navTemplates());
			// with two possible parents, c3 is listed since its access depends on the parent chosen
			$p2 = $pages->new(array('template' => $t['p'], 'parent' => $home, 'name' => "{$prefix}p2", 'title' => 'PPA P2'));
			$this->check('Add New with multiple parents lists only templates user can create', "{$names['c2']}* {$names['c3']}*", $navTemplates());
			// parent selection for c3 includes parents where its inherited access allows create (p, not q)
			$users->setCurrentUser($userPrevious);
			foreach(array('c1', 'c2', 'c3') as $key) {
				$t[$key]->parentTemplates = array($t['p']->id, $t['q']->id);
				$templates->save($t[$key]);
			}
			$q1 = $pages->new(array('template' => $t['q'], 'parent' => $home, 'name' => "{$prefix}q1", 'title' => 'PPA Q1'));
			$users->setCurrentUser($user);
			$wire->input->get->template_id = $t['c3']->id;
			$out = $this->wire(new ProcessPageAdd())->executeTemplate();
			$this->check('parent selection includes parents where template can be created', true, strpos($out, "value='$p1->id'") !== false && strpos($out, "value='$p2->id'") !== false);
			$this->check('parent selection excludes parents where template cannot be created', false, strpos($out, "value='$q1->id'") !== false);
		} finally {
			$wire->input->get->template_id = null;
			$users->setCurrentUser($userPrevious);
			if($navPrevious === null) $session->removeFor($module, 'nav');
				else $session->setFor($module, 'nav', $navPrevious);
			if($countPrevious === null) $session->removeFor($module, 'numAddable');
				else $session->setFor($module, 'numAddable', $countPrevious);
			$cleanup();
		}
	}

	/**
	 * Bookmark labels in the Add New navigation are entity encoded
	 *
	 */
	protected function testBookmarkLabels() {
		$wire = $this->wire();
		$module = $this->wire(new WireTestable_ProcessPageAdd());
		$userPrevious = $wire->user;
		$session = $wire->session;
		$navPrevious = $session->getFor($module, 'nav');
		$countPrevious = $session->getFor($module, 'numAddable');
		$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

		try {
			// Isolate shortcut caching and bookmark selection; exercise the real label producer.
			$session->setFor($module, 'nav', array('url' => './', 'label' => 'Add New', 'list' => array()));
			$bookmark = $this->wire(new Page($this->getTestPage()->template));
			$bookmark->id = 123456;
			$bookmark->name = 'bookmark-fallback';
			$bookmark->of(false);
			$module->bookmark = $bookmark;
			$cases = array(
				'<strong>News</strong>' => '&lt;strong&gt;News&lt;/strong&gt;',
				'News & "Updates"' => 'News &amp; &quot;Updates&quot;',
				'News &amp; Updates' => 'News &amp; Updates',
				'' => 'bookmark-fallback',
			);
			foreach($cases as $title => $expected) {
				$bookmark->title = $title;
				$data = $module->executeNavJSON(array('getArray' => true));
				$this->check('bookmark title is encoded with generated ellipsis preserved: ' . var_export($title, true), $expected . ' &hellip;', $data['list'][0]['label']);
				$json = json_decode($module->executeNavJSON(), true);
				$this->check('JSON and array navigation labels agree', $data['list'][0]['label'], $json['list'][0]['label']);
			}
		} finally {
			$wire->users->setCurrentUser($userPrevious);
			if($navPrevious === null) $session->removeFor($module, 'nav');
				else $session->setFor($module, 'nav', $navPrevious);
			if($countPrevious === null) $session->removeFor($module, 'numAddable');
				else $session->setFor($module, 'numAddable', $countPrevious);
		}
	}
}

class WireTestable_ProcessPageAdd extends ProcessPageAdd {
	public $bookmark;

	protected function getPageBookmarks() {
		return new WireTest_ProcessPageAddBookmarks($this->bookmark);
	}
}

/** Supplies a selected bookmark without changing stored bookmark configuration. */
class WireTest_ProcessPageAddBookmarks {
	protected $bookmark;

	public function __construct(Page $bookmark) {
		$this->bookmark = $bookmark;
	}

	public function initNavJSON(array $options = array()) {
		return array('items' => array($this->bookmark));
	}
}
