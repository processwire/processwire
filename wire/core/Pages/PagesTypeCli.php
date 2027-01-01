<?php namespace ProcessWire;

require_once(__DIR__ . '/PagesCli.php');

/**
 * Read-only commands scoped to a Users, Roles or Permissions manager.
 *
 */
class PagesTypeCli extends PagesCli {

	protected $listColumn = 'name';

	public function __construct(PagesType $manager) {
		parent::__construct($manager->wire()->pages);
		$this->manager = $manager;
		$this->name = strtolower($manager->className());
		$this->itemName = rtrim($this->name, 's');
	}

	/** @return array */
	public function getCliCommands() {
		$item = $this->itemName;
		$name = $this->name;
		return [
			':description' => "Inspect $name using ProcessWire selectors.",
			'list [selector]' => "List matching $name",
			'find [selector] [--fields=id,name] [--formatted]' => "Return matching $item values",
			'count [selector]' => "Count matching $name",
			"info <$item>" => "Show $item metadata and field names",
			"get <$item> [--fields=id,name] [--formatted]" => "Return values for one $item",
			':note' => [
				"Use a name, ID or selector for <$item>. Password fields are excluded.",
				'find and get return raw values by default. Use --formatted to apply output formatting.',
				"Lists default to 50 results. Example: $name find \"sort=name, limit=10\" --fields=id,name --json",
			],
		];
	}

	/** @return int */
	protected function rawID($key) {
		$page = $this->manager->get($key);
		return $page ? $page->id : 0;
	}

	/** @return array Use PagesType to enforce parent, template and class constraints */
	protected function rawIDs($selector) {
		$items = $this->manager->find($selector);
		return [ $items, array_values($items->explode('id')) ];
	}

	/**
	 * @param Page $page
	 * @return array
	 */
	protected function summary(Page $page) {
		$row = parent::summary($page);
		if($page instanceof User) $row['roles'] = array_values($page->roles->explode('name'));
		if($page instanceof Role) $row['permissions'] = array_values($page->permissions->explode('name'));
		return $row;
	}

	/** @return string */
	protected function listDetail(array $row) {
		if(isset($row['roles'])) return implode(', ', $row['roles']);
		if(isset($row['permissions'])) return implode(', ', $row['permissions']);
		return $row['title'];
	}
}
