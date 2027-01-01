<?php namespace ProcessWire;

/**
 * ProcessWire PagesType CLI
 *
 * #pw-summary Read-only command line commands for a PagesType manager such as $users, $roles or $permissions.
 * #pw-body =
 * This class is the base for UsersCli, RolesCli and PermissionsCli, each of which names
 * the API variable that it is for. The commands are those of PagesCli without `children`,
 * limited to the items that the manager holds.
 * #pw-body
 *
 * ProcessWire 3.x, Copyright 2027 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.280
 *
 */
abstract class PagesTypeCli extends PagesCli {

	/**
	 * Property shown after the ID in text lists
	 *
	 * @var string
	 *
	 */
	protected $listColumn = 'name';

	/**
	 * Name of the API variable that this is for, i.e. 'users'
	 *
	 * Descending classes specify this. It is also the command name.
	 *
	 * @var string
	 *
	 */
	protected $name = '';

	/**
	 * Construct
	 *
	 */
	public function __construct() {
		parent::__construct();
		$this->itemName = rtrim($this->name, 's');
	}

	/**
	 * Get the manager used for all lookups and selectors
	 *
	 * @return PagesType
	 *
	 */
	protected function manager() {
		if($this->manager === null) $this->manager = $this->wire($this->name);
		return $this->manager;
	}

	/**
	 * Get array of allowed commands
	 *
	 * #pw-internal
	 *
	 * @return array
	 *
	 */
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
				"Use a name, ID or selector for <$item>. Password and two-factor fields are excluded.",
				'find and get return raw values by default. Use --formatted to apply output formatting.',
				"Lists default to 50 results. Example: $name find \"sort=name, limit=10\" --fields=id,name --json",
			],
		];
	}

	/**
	 * Get ID of the item matching given name, ID or selector
	 *
	 * @param string $key
	 * @return int Item ID or 0 if not found
	 *
	 */
	protected function rawID($key) {
		$page = $this->manager()->get($key);
		return $page ? $page->id : 0;
	}

	/**
	 * Find IDs of items matching selector
	 *
	 * This uses the manager so that its parent, template and class constraints apply.
	 *
	 * @param string $selector
	 * @return array Array of `[ PageArray $items, array $ids ]`
	 *
	 */
	protected function rawIDs($selector) {
		$items = $this->manager()->find($selector);
		return [ $items, array_values($items->explode('id')) ];
	}

	/**
	 * Get the summary of an item that list commands return
	 *
	 * @param Page $page
	 * @return array
	 *
	 */
	protected function summary(Page $page) {
		$row = parent::summary($page);
		if($page instanceof User) $row['roles'] = array_values($page->roles->explode('name'));
		if($page instanceof Role) $row['permissions'] = array_values($page->permissions->explode('name'));
		return $row;
	}

	/**
	 * Get the last column of a row in a text list
	 *
	 * @param array $row
	 * @return string
	 *
	 */
	protected function listDetail(array $row) {
		if(isset($row['roles'])) return implode(', ', $row['roles']);
		if(isset($row['permissions'])) return implode(', ', $row['permissions']);
		return $row['title'];
	}
}
