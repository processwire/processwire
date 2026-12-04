<?php namespace ProcessWire;

/**
 * Tests for FieldtypeModule
 *
 */
class WireTest_FieldtypeModule extends WireTest {

	protected $fieldName = WireTests::fieldPrefix . 'module';

	public function init() {
		$this->ensureField();
	}

	public function execute() {
		$this->testCustomColumnMatch();
	}

	/**
	 * Selectors on a custom column (like the 'settings' column Tfa adds to tfa_type)
	 *
	 * processwire/processwire-issues#1489
	 *
	 */
	protected function testCustomColumnMatch() {
		$pages = $this->wire()->pages;
		$database = $this->wire()->database;
		$field = $this->wire()->fields->get($this->fieldName);
		$table = $database->escapeTable($field->getTable());
		$moduleID = $this->wire()->modules->getModuleID('ProcessHome');
		$items = [];
		try {
			foreach(['A' => null, 'B' => 'abc'] as $title => $settings) {
				$p = $pages->add($this->getTestTemplate(), $this->getTestPage(), [
					'name' => uniqid('module-'), 'title' => "Module $title",
				]);
				$items[$title] = $p;
				$query = $database->prepare("INSERT INTO $table (pages_id, data, settings) VALUES (:id, :data, :settings)");
				$query->bindValue(':id', $p->id, \PDO::PARAM_INT);
				$query->bindValue(':data', $moduleID, \PDO::PARAM_INT);
				$query->bindValue(':settings', $settings, $settings === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR);
				$query->execute();
			}
			$parentID = $this->getTestPage()->id;
			$find = function($selector) use($pages, $parentID) {
				return $pages->find("parent_id=$parentID, $selector, sort=title, include=all")->implode(',', 'title');
			};
			$f = $this->fieldName;
			$this->check("$f>0 matches both", 'Module A,Module B', $find("$f>0"));
			$this->check("$f.settings!='' matches populated column", 'Module B', $find("$f>0, $f.settings!=''"));
			$this->check("$f.settings='' matches NULL column", 'Module A', $find("$f>0, $f.settings=''"));
			$this->check("$f.settings=abc matches custom column value", 'Module B', $find("$f.settings=abc"));
			$this->check("$f=ProcessHome matches by module name", 'Module A,Module B', $find("$f=ProcessHome"));
		} finally {
			foreach($items as $item) {
				if($item->id) $pages->delete($item, true);
			}
		}
	}

	protected function ensureField() {
		$fields = $this->wire()->fields;
		$database = $this->wire()->database;
		$field = $fields->get($this->fieldName);
		if(!$field) {
			$field = $fields->new('FieldtypeModule', $this->fieldName, 'Test Module');
			$this->li("Created field: $field->name");
		}
		$table = $database->escapeTable($field->getTable());
		if(!$database->columnExists($table, 'settings')) {
			$database->exec("ALTER TABLE $table ADD settings TEXT");
			$this->li("Added settings column to: $table");
		}
		$fieldgroup = $this->getTestTemplate()->fieldgroup;
		if(!$fieldgroup->hasField($field)) {
			$fieldgroup->add($field);
			$fieldgroup->save();
			$this->li("Added field to fieldgroup: $field->name");
		}
	}
}
