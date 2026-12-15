<?php namespace ProcessWire;

/**
 * Tests for ProcessRecentPages
 *
 */
class WireTest_ProcessRecentPages extends WireTest {

	public function allow() {
		if(!$this->wire()->modules->isInstalled('ProcessRecentPages')) {
			$this->li('ProcessRecentPages is not installed');
			return false;
		}
		return true;
	}

	public function execute() {
		$this->testAddAnotherLabels();
	}

	/** Labels for "add another" navigation items are markup, so page titles in them are entity encoded. */
	protected function testAddAnotherLabels() {
		$wire = $this->wire();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_recent_');
		$title = 'Tom & Jerry <b>parent</b> "title"';
		$template = $parent = $child = null;
		try {
			$wire->users->setCurrentUser($superuser);
			$template = $wire->templates->add($name);
			$template->label = 'Recent <i>template</i>';
			$template->fieldgroup->add($wire->fields->get('title'));
			$template->fieldgroup->save();
			$template->save();
			$parent = $wire->pages->newPage([ 'template' => $template, 'parent' => 1, 'name' => $name, 'title' => $title ]);
			$parent->save();
			$child = $wire->pages->newPage([ 'template' => $template, 'parent' => $parent, 'name' => 'child', 'title' => 'Child' ]);
			$child->save();
			$this->check('fixture parent title is stored as entered', $title, (string) $wire->pages->getFresh($parent->id)->getUnformatted('title'));

			/** @var ProcessRecentPages $module */
			$module = $wire->modules->getModule('ProcessRecentPages', [ 'noInit' => true ]);
			$items = $module->getAddAnotherNavItems(10, (string) (time() - 3600));
			$key = "$parent->id-$template->id";
			$this->check('add another items include the fixture parent and template', true, isset($items[$key]));
			$label = isset($items[$key]) ? (string) $items[$key]->get('_addAnotherLabel') : '';
			$sanitizer = $wire->sanitizer;
			$this->check('add another label has the encoded parent title', true, strpos($label, $sanitizer->entities1($title)) !== false);
			$this->check('add another label has no parent title markup', false, strpos($label, '<b>'));
			$this->check('add another label has the encoded template label', true, strpos($label, $sanitizer->entities($template->label)) !== false);
			$this->check('add another label has no template label markup', false, strpos($label, '<i>'));
			$this->check('add another label keeps its own markup', true, strpos($label, '<small>') !== false && strpos($label, '</small>') !== false);
		} finally {
			$wire->users->setCurrentUser($superuser);
			if($parent && $parent->id) $wire->pages->delete($wire->pages->getFresh($parent->id), true);
			if($template && $template->id) {
				$fieldgroup = $template->fieldgroup;
				$wire->templates->delete($template);
				$wire->fieldgroups->delete($fieldgroup);
			}
			$wire->users->setCurrentUser($previousUser);
		}
	}
}
