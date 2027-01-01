<?php namespace ProcessWire;

/**
 * Read-only CLI commands for $pages
 *
 */
class PagesCli {

	/** @var Pages */
	protected $pages;

	/** @var Pages|PagesType Manager used for all lookups and selectors */
	protected $manager;

	protected $listColumn = 'template';
	protected $name = 'pages';
	protected $itemName = 'page';

	public function __construct(Pages $pages) {
		$this->manager = $pages;
		$this->pages = $pages;
	}

	/** @return array */
	public function getCliCommands() {
		return [
			':description' => 'Inspect pages using ProcessWire selectors.',
			'list [selector]' => 'List matching page summaries',
			'find [selector] [--fields=id,title,url] [--formatted]' => 'Return matching page values',
			'count [selector]' => 'Count matching pages without loading them',
			'info <page>' => 'Show page metadata and field names',
			'get <page> [--fields=id,title,url] [--formatted]' => 'Return values for one page',
			'children <page> [selector]' => 'List direct children in page order unless sorted',
			':note' => [
				'Use a page ID, path or selector for <page>. Direct lookups include hidden and unpublished pages.',
				'find and get exclude password fields. Use --formatted to apply page output formatting.',
				'Quote selectors, e.g. pages find "template=home, sort=id, limit=10".',
				'Lists default to 50 results. Use start and limit in the selector. Append --json for JSON output.',
			],
		];
	}

	/**
	 * @param array $args
	 * @return int
	 */
	public function executeCli(array $args) {
		$json = in_array('--json', $args, true);
		$args = array_values(array_diff($args, [ '--json' ]));
		$command = strtolower(array_shift($args) ?? '');
		$sanitizer = $this->pages->wire()->sanitizer;

		try {
			$data = $this->run($command, $args);
		} catch(WireException $e) {
			$error = $e->getMessage();
			echo $json ? $sanitizer->json([ 'status' => 'error', 'error' => $error ]) : "FAIL: $error";
			return 1;
		}

		if($json || in_array($command, [ 'info', 'find', 'get' ], true)) {
			echo $sanitizer->json($data);
		} else if($command === 'count') {
			echo $data['count'];
		} else {
			echo $this->renderList($data);
		}
		return 0;
	}

	/**
	 * @param string $command
	 * @param array $args
	 * @return array
	 * @throws WireException
	 */
	protected function parseArgs($command, array $args) {
		$fields = [];
		$formatted = false;
		if($command === 'find' || $command === 'get') {
			foreach($args as $n => $arg) {
				if($arg === '--formatted') {
					$formatted = true;
				} else if(strpos($arg, '--fields=') === 0) {
					if($fields) throw new WireException('Specify --fields only once');
					$fields = array_map('trim', explode(',', substr($arg, 9)));
					if(in_array('', $fields, true)) throw new WireException('Expected field names like --fields=id,title,url');
				} else {
					continue;
				}
				unset($args[$n]);
			}
			$args = array_values($args);
		}
		$maxArgs = [ 'find' => 1, 'get' => 1, 'list' => 1, 'count' => 1, 'info' => 1, 'children' => 2 ];
		if($this->manager !== $this->pages) unset($maxArgs['children']);
		if(!isset($maxArgs[$command])) throw new WireException("Unknown $this->name command. Run 'php index.php $this->name' for help.");
		foreach($args as $n => $arg) {
			if($n >= $maxArgs[$command] || strpos($arg, '--') === 0) {
				throw new WireException("Unexpected argument for $this->name $command: $arg. Quote selectors containing spaces.");
			}
			if(trim($arg) === '') throw new WireException("Empty argument for $this->name $command");
		}

		// PagesRaw accepts field IDs and nested field names as well as simple names.
		$allFields = $this->pages->wire()->fields;
		foreach($fields as $name) {
			foreach(preg_split('/[.\[\]]+/', $name) as $part) {
				$part = trim($part);
				if(!ctype_digit($part) && !$allFields->fieldNameExists($part)) continue;
				$field = $allFields->get($part);
				if($field && $field->type instanceof FieldtypePassword) {
					throw new WireException('Password fields are excluded from CLI output');
				}
			}
		}
		return [ $args, $fields, $formatted ];
	}

	/**
	 * @param string $command
	 * @param array $args
	 * @return array
	 * @throws WireException
	 */
	protected function run($command, array $args) {
		list($args, $fields, $formatted) = $this->parseArgs($command, $args);
		$parent = null;
		if($command === 'info' || $command === 'get' || $command === 'children') {
			if(!$args) throw new WireException("Missing required <$this->itemName> for $this->name $command");
			$key = array_shift($args);
			if($command === 'get' && !$formatted) {
				$id = $this->rawID($key);
				if(!$id) throw new WireException(ucfirst($this->itemName) . " not found: $key");
				return $this->rawRows([ $id ], $fields)[0];
			}
			$parent = $this->manager->get($key);
			if(!$parent || !$parent->id) throw new WireException(ucfirst($this->itemName) . " not found: $key");
			if($command === 'get') return $this->formattedRow($parent, $fields);
			if($command === 'info') return $this->info($parent);
		}

		// Use the same find() visibility rules even for a count with no selector.
		$selector = $args[0] ?? 'id>0';
		if(ctype_digit($selector)) $selector = "id=$selector";
		if($selector[0] === '/') $selector = "path=$selector";
		if($command === 'count') return [ 'count' => $this->manager->count($selector) ];
		if(!Selectors::selectorHasField($selector, 'limit')) $selector .= ', limit=50';
		if($command === 'find' && !$formatted) {
			list($items, $ids) = $this->rawIDs($selector);
			$rows = $this->rawRows($ids, $fields);
		} else {
			$items = $parent ? $parent->children($selector) : $this->manager->find($selector);
			$rows = [];
			foreach($items as $page) {
				$rows[] = $formatted ? $this->formattedRow($page, $fields) : $this->summary($page);
			}
		}
		return [
			'start' => $items->getStart(),
			'limit' => $items->getLimit(),
			'total' => $items->getTotal(),
			$this->name => $rows,
		];
	}

	/** @return int */
	protected function rawID($key) {
		return $this->pages->getID($key);
	}

	/** @return array PageArray with pagination and ordered page IDs */
	protected function rawIDs($selector) {
		// PagesLoader mode 3 returns rows keyed by ID plus a PageArray with pagination.
		$matches = $this->pages->find($selector, [ 'findIDs' => 3 ]);
		$items = $matches['pageArray'];
		unset($matches['pageArray']);
		return [ $items, array_keys($matches) ];
	}

	/**
	 * Fetch raw values in a batch and restore the selector's order.
	 *
	 * @param array $ids
	 * @param array $fields
	 * @return array
	 */
	protected function rawRows(array $ids, array $fields) {
		if(!$ids) return [];
		$paths = array_intersect($fields, [ 'url', 'path' ]);
		if($paths && $this->pages->wire()->modules->isInstalled('PagePaths')) $paths = [];
		$names = array_values(array_diff($fields, $paths));
		$values = $fields && !$names ? [] : $this->pages->findRaw($ids, $names, [ 'nulls' => true, 'excludePasswordFields' => true ]);
		$rows = [];
		foreach($ids as $id) {
			$row = $values[$id] ?? [];
			if($paths) {
				// PagesRaw needs PagePaths for these properties. Page itself does not.
				$page = $this->pages->get($id);
				foreach($paths as $name) $row[$name] = $page->get($name);
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Read field values as a template would with output formatting enabled.
	 *
	 * @param Page $page
	 * @param array $fields
	 * @return array
	 */
	protected function formattedRow(Page $page, array $fields) {
		$native = $this->pages->loader()->getNativeColumns();
		if(!$fields) {
			$fields = array_values($native);
			$fields[] = 'path';
			$fields[] = 'url';
			$fields = array_merge($fields, $this->fieldNames($page));
		}
		$row = [];
		$of = $page->of(true);
		try {
			foreach($fields as $name) {
				if(!isset($native[$name]) && !in_array($name, [ 'path', 'url', 'template' ], true)
					&& !$this->pages->wire()->fields->fieldNameExists($name)) {
					throw new WireException("Unknown formatted field: $name");
				}
				$value = $page->get($name);
				if($value instanceof Password) continue;
				if(is_object($value) && method_exists($value, '__toString')) $value = (string) $value;
				$row[$name] = $value;
			}
		} finally {
			$page->of($of);
		}
		return $row;
	}

	/**
	 * @param Page $page
	 * @return array
	 */
	protected function summary(Page $page) {
		return [
			'id' => $page->id,
			'name' => $page->name,
			'path' => $page->path,
			'template' => $page->template->name,
			'title' => (string) $page->getUnformatted('title'),
			'status' => $page->status,
			'statusNames' => array_values($page->status(true)),
		];
	}

	/**
	 * @param Page $page
	 * @return array
	 */
	protected function fieldNames(Page $page) {
		$fields = [];
		foreach($page->template->fieldgroup as $field) {
			if(!$field->type instanceof FieldtypePassword) $fields[] = $field->name;
		}
		return $fields;
	}

	/**
	 * @param Page $page
	 * @return array
	 */
	protected function info(Page $page) {
		return $this->summary($page) + [
			'parent_id' => $page->parent_id,
			'numChildren' => $page->numChildren,
			'created' => $page->created,
			'modified' => $page->modified,
			'published' => $page->published,
			'fields' => $this->fieldNames($page),
		];
	}

	/** @return string */
	protected function listDetail(array $row) {
		return $row['path'];
	}

	/**
	 * @param array $data
	 * @return string
	 */
	protected function renderList(array $data) {
		$rows = $data[$this->name];
		$total = $data['total'];
		if(!$rows) return $total ? "No $this->name at this offset ($total total)." : "No matching $this->name.";
		$column = $this->listColumn;
		$idWidth = $width = 0;
		foreach($rows as $row) {
			$idWidth = max($idWidth, strlen((string) $row['id']));
			$width = max($width, strlen($row[$column]));
		}
		$lines = [];
		foreach($rows as $row) {
			$line = str_pad($row['id'], $idWidth, ' ', STR_PAD_LEFT) . '  ';
			$line .= rtrim(str_pad($row[$column], $width + 2) . $this->listDetail($row));
			if($row['statusNames']) $line .= ' [' . implode(', ', $row['statusNames']) . ']';
			$lines[] = $line;
		}
		$first = $data['start'] + 1;
		$last = $data['start'] + count($rows);
		$lines[] = "Showing $first-$last of $total";
		return implode("\n", $lines);
	}
}
