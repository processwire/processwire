<?php namespace ProcessWire;

/**
 * Tests for FieldtypeComments
 *
 * Runs only when FieldtypeComments is installed.
 *
 */
class WireTest_FieldtypeComments extends WireTest {

	protected $fieldName = WireTests::fieldPrefix . 'comments';

	/**
	 * @var array Values to restore to $input->post and $_SERVER
	 *
	 */
	protected $originalPost = [];
	protected $originalRequestMethod = null;

	public function allow() {
		if(!$this->wire()->modules->isInstalled('FieldtypeComments')) {
			$this->li('FieldtypeComments is not installed');
			return false;
		}
		return true;
	}

	public function init() {
		$this->ensureField();
		$this->originalPost = $this->wire()->input->post()->getArray();
		$this->originalRequestMethod = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : null;
	}

	public function execute() {
		$this->testMultipleFormsOnOnePage();
	}

	public function finish() {
		$this->wire()->input->post()->removeAll()->setArray($this->originalPost);
		if($this->originalRequestMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
		}
	}

	/**
	 * When comment forms for multiple pages are rendered on one page, a posted comment is
	 * saved only to the page its form was for
	 *
	 * processwire/processwire-issues#1577
	 *
	 */
	protected function testMultipleFormsOnOnePage() {
		$pages = $this->wire()->pages;
		$input = $this->wire()->input;
		$field = $this->wire()->fields->get($this->fieldName);
		$moderate = $field->get('moderate');
		$items = [];
		try {
			$field->set('moderate', FieldtypeComments::moderateNone); // in memory only
			foreach(['A', 'B', 'C'] as $title) {
				$items[$title] = $pages->add($this->getTestTemplate(), $this->getTestPage(), [
					'name' => uniqid('comments-'), 'title' => "Comments $title",
				]);
			}
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$input->post()->removeAll()->setArray([
				'CommentForm_submit' => 1,
				'page_id' => $items['B']->id,
				'cite' => 'Tester',
				'email' => 'tester@example.com',
				'text' => 'Comment for B',
			]);
			$formOptions = ['redirectAfterPost' => false, 'requireSecurityField' => '', 'requireHoneypotField' => ''];
			$out = [];
			foreach($items as $title => $item) {
				$out[$title] = $item->get($this->fieldName)->getCommentForm($formOptions)->render();
			}
			$input->post()->removeAll();
			$counts = [];
			foreach($items as $title => $item) {
				$counts[$title] = $pages->getFresh($item->id)->get($this->fieldName)->count();
			}
			$this->check('posted comment is saved only to the page its form is for', ['A' => 0, 'B' => 1, 'C' => 0], $counts);
			$this->check('other forms on the page do not show an error', false, strpos($out['A'] . $out['C'], 'CommentForm_error') !== false);

			// processInput() called directly rejects a post for another page
			$input->post()->setArray([
				'page_id' => $items['B']->id,
				'cite' => 'Tester',
				'email' => 'tester@example.com',
				'text' => 'Another comment for B',
			]);
			$result = $items['A']->get($this->fieldName)->getCommentForm($formOptions)->processInput();
			$input->post()->removeAll();
			$this->check('processInput() rejects page_id for another page', false, $result);
			$this->check('rejected comment is not saved', 0, $pages->getFresh($items['A']->id)->get($this->fieldName)->count());
		} finally {
			$input->post()->removeAll();
			$field->set('moderate', $moderate);
			foreach($items as $item) {
				if($item->id) $pages->delete($item, true);
			}
		}
	}

	protected function ensureField() {
		$fields = $this->wire()->fields;
		$field = $fields->get($this->fieldName);
		if(!$field) {
			$field = $fields->new('FieldtypeComments', $this->fieldName, 'Test Comments');
			$this->li("Created field: $field->name");
		}
		$fieldgroup = $this->getTestTemplate()->fieldgroup;
		if(!$fieldgroup->hasField($field)) {
			$fieldgroup->add($field);
			$fieldgroup->save();
			$this->li("Added field to fieldgroup: $field->name");
		}
	}
}
