<?php namespace ProcessWire;

/**
 * Tests for InputfieldPageTable
 *
 */
class WireTest_InputfieldPageTable extends WireTest {

	public function allow() {
		if(!$this->wire()->modules->isInstalled('InputfieldPageTable')) {
			$this->li('InputfieldPageTable is not installed');
			return false;
		}
		return true;
	}

	public function execute() {
		$this->testOrphanLabels();
	}

	/** Labels in the list of children that may be added to the table are page titles, so they are entity encoded. */
	protected function testOrphanLabels() {
		$wire = $this->wire();
		$sanitizer = $wire->sanitizer;
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_pagetable_');
		$title = 'Tom & Jerry <b>child</b> "title"';
		$template = $parent = null;
		try {
			$wire->users->setCurrentUser($superuser);
			$template = $wire->templates->add($name);
			$template->fieldgroup->add($wire->fields->get('title'));
			$template->fieldgroup->save();
			$template->save();
			$parent = $wire->pages->newPage([ 'template' => $template, 'parent' => 1, 'name' => $name, 'title' => 'Parent' ]);
			$parent->save();
			$titled = $wire->pages->newPage([ 'template' => $template, 'parent' => $parent, 'name' => 'titled', 'title' => $title ]);
			$titled->save();
			$untitled = $wire->pages->newPage([ 'template' => $template, 'parent' => $parent, 'name' => 'untitled' ]);
			$untitled->save();
			$this->check('fixture child title is stored as entered', $title, (string) $wire->pages->getFresh($titled->id)->getUnformatted('title'));

			$orphans = $wire->pages->newPageArray();
			$orphans->add($titled);
			$orphans->add($untitled);

			/** @var InputfieldPageTable $inputfield */
			$inputfield = $wire->modules->get('InputfieldPageTable');
			$inputfield->attr('name', $name);
			$inputfield->set('template_id', [ $template->id ]);
			$inputfield->set('columns', 'title');
			$inputfield->attr('value', $wire->pages->newPageArray());
			$inputfield->setOrphans($orphans);
			$out = $inputfield->render();

			$found = preg_match('!<p class=.InputfieldPageTableOrphans.>.*?</p>!s', $out, $matches);
			$list = $found ? $matches[0] : '';
			$this->check('orphans list is rendered', 1, $found);
			$this->check('orphans list has a checkbox for each child', 2, substr_count($list, "name='{$name}__add_orphan[]'"));
			$this->check('orphans list has the encoded child title', true, strpos($list, $sanitizer->entities1($title)) !== false);
			$this->check('orphans list has no child title markup', false, strpos($list, '<b>'));
			$this->check('orphans list uses the page name when there is no title', true, strpos($list, "<span class='detail'>$untitled->name</span>") !== false);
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
