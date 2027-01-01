<?php namespace ProcessWire;

/**
 * ProcessWire Pages CLI
 *
 * #pw-summary Command line commands for finding, inspecting, creating and updating pages.
 * #pw-body =
 * ~~~~~
 * // commands that read
 * php index.php pages list 'template=blog-post, sort=-created, limit=10'
 * php index.php pages find 'template=blog-post' --fields=id,title,url --json
 * php index.php pages count 'template=blog-post'
 * php index.php pages info /about/
 * php index.php pages get 1234 --fields=title,body --formatted
 * php index.php pages children / 'include=hidden'
 *
 * // commands that write
 * php index.php pages new 'template=blog-post, parent=/blog/, title=Hello'
 * php index.php pages update 1234 'title=New title' --dry-run
 * php index.php pages update /about/ --data='{"summary":"Text, with commas"}' --user=ryan
 * php index.php pages update --data=@changes.json --dry-run
 * php index.php pages trash 1234
 * ~~~~~
 * Password fields and the two-factor authentication field are left out of all output
 * and cannot be set. The new and update commands are recorded in the `pages-cli` log.
 * #pw-body
 *
 * ProcessWire 3.x, Copyright 2027 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.280
 *
 */
class PagesCli extends Wire implements CliModule {

	/**
	 * Manager used for all lookups and selectors
	 *
	 * This is $pages here, and a PagesType ($users, $roles, $permissions) in PagesTypeCli.
	 *
	 * @var Pages|PagesType|null
	 *
	 */
	protected $manager = null;

	/**
	 * Property shown after the ID in text lists
	 *
	 * @var string
	 *
	 */
	protected $listColumn = 'template';

	/**
	 * Command name, also the name of the items array in JSON output
	 *
	 * @var string
	 *
	 */
	protected $name = 'pages';

	/**
	 * Name for one item, as used in help and error messages
	 *
	 * @var string
	 *
	 */
	protected $itemName = 'page';

	/**
	 * Name of the log that the new and update commands are recorded in
	 *
	 * @var string
	 *
	 */
	const logName = 'pages-cli';

	/**
	 * Page statuses that the new and update commands can set, by name
	 *
	 * @var array
	 *
	 */
	protected $statuses = [
		'hidden' => Page::statusHidden,
		'unpublished' => Page::statusUnpublished,
		'locked' => Page::statusLocked,
	];

	/**
	 * Native page properties that the new and update commands can set
	 *
	 * @var array
	 *
	 */
	protected $writeProperties = [ 'name', 'parent', 'template', 'status', 'sort' ];

	/**
	 * Names of fields whose given value is added to the value the page has (name+=value) rather than replacing it
	 *
	 * @var array Indexed by field name, for the page being written
	 *
	 */
	protected $addNames = [];

	/**
	 * Changes to make to file and image fields when the page is saved
	 *
	 * These are planned rather than made when values are set, as adding a file to a page copies it
	 * there at once, which a dry run must not do, and which a page that is not saved yet cannot do.
	 *
	 * @var array Plans from the planFiles() method indexed by field name, for the page being written
	 *
	 */
	protected $filePlans = [];

	/**
	 * Stands in for the '+' of name+=value while Selectors parses the string, as it has no such operator
	 *
	 */
	const addMarker = '__pages_cli_add';

	/**
	 * Get the manager used for all lookups and selectors
	 *
	 * @return Pages|PagesType
	 *
	 */
	protected function manager() {
		if($this->manager === null) $this->manager = $this->wire()->pages;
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
		return [
			':description' => 'Find and inspect pages using ProcessWire selectors, and create, update or trash them.',
			'list [selector]' => 'List matching page summaries',
			'find [selector] [--fields=id,title,url] [--formatted]' => 'Return matching page values',
			'count [selector]' => 'Count matching pages without loading them',
			'info <page>' => 'Show page metadata and field names',
			'get <page> [--fields=id,title,url] [--formatted]' => 'Return values for one page',
			'children <page> [selector]' => 'List direct children in page order unless sorted',
			"new 'template=t, parent=/p/, title=Hello' [--data=<json>]" => 'Create a page (writes)',
			"update <page> 'title=New title' [--data=<json>]" => 'Change values of a page (writes)',
			'trash <page> [--children]' => 'Move a page to the trash (writes)',
			':note' => [
				'All commands are read-only except for new, update and trash.',
				'Use a page ID, path or selector for <page>. Direct lookups include hidden and unpublished pages.',
				'find and get exclude password and two-factor fields. Use --formatted to apply page output formatting.',
				'Quote selectors, e.g. pages find "template=home, sort=id, limit=10".',
				'Lists default to 50 results. Use start and limit in the selector. Append --json for JSON output.',
				'',
				'new and update set field values plus name, parent, template, sort and status, where status is',
				'published or any of hidden|unpublished|locked. Use name+=value to add to a field that holds',
				'more than one page or option (or to status) and keep what it has. Use --data for values that a selector string',
				"cannot hold: a JSON object, @file or @- for stdin, i.e. --data='{\"title\":\"Hello, world\"}'.",
				'Options: --dry-run shows what would happen without saving, --user=<name> saves as that user',
				'(default is guest), --force skips the family setting checks for a new page or a change of template.',
				'A value replaces the one the page has, including for page reference and options fields.',
				'The result shows the old and new value of everything changed, so use --dry-run to check first.',
				'For many pages at once give --data a list of objects, each with an id or path for update.',
				'File and image fields take the path of a local file, or a list of them, which are copied to the page.',
				'Use {"file":"photo.jpg","description":"Text"} in --data to set a description. Name a file the field',
				'has to keep it, as name=value replaces the files it has and name+=value adds to them.',
				'Repeater fields cannot be set. Each change is recorded in the ' . self::logName . ' log.',
				'',
				'trash moves a page to the trash, where it can be restored from the admin. It accepts --dry-run and',
				'--user, and needs --children when the page has pages below it, as they go to the trash with it.',
				'There is no command that deletes pages permanently.',
			],
		];
	}

	/**
	 * Execute given command
	 *
	 * #pw-internal
	 *
	 * @param array $args Command line arguments, excluding the `pages` command name
	 * @return int Exit status, 0 for success or 1 for error
	 *
	 */
	public function executeCli(array $args) {
		$json = in_array('--json', $args, true);
		$args = array_values(array_diff($args, [ '--json' ]));
		$command = strtolower(array_shift($args) ?? '');
		$sanitizer = $this->wire()->sanitizer;

		$isWrite = in_array($command, [ 'new', 'update', 'trash' ], true) && $this->manager() instanceof Pages;

		try {
			$data = $isWrite ? $this->runWrite($command, $args) : $this->run($command, $args);
		} catch(\Exception $e) {
			// writes can throw exceptions other than WireException, i.e. from the database
			if(!$isWrite && !$e instanceof WireException) throw $e;
			$error = $e->getMessage();
			echo $json ? $sanitizer->json([ 'status' => 'error', 'error' => $error ]) : "FAIL: $error";
			return 1;
		}

		if($isWrite) {
			echo $this->renderWriteJson($data);
		} else if($json || in_array($command, [ 'info', 'find', 'get' ], true)) {
			echo $sanitizer->json($data);
		} else if($command === 'count') {
			echo $data['count'];
		} else {
			echo $this->renderList($data);
		}

		return 0;
	}

	/**
	 * Is given field one that is excluded from all output?
	 *
	 * This is the case for password fields, and for the field that holds the two-factor
	 * authentication type and secret of a user.
	 *
	 * @param Field $field
	 * @return bool
	 *
	 */
	protected function isExcludedField(Field $field) {
		return $field->type instanceof FieldtypePassword || $field->name === Tfa::userFieldName;
	}

	/**
	 * Parse and validate the arguments for a command
	 *
	 * @param string $command
	 * @param array $args Arguments following the command, without `--json`
	 * @return array Array of `[ $args, $fields, $formatted ]` where `$args` has the remaining positional
	 *   arguments, `$fields` the names from `--fields` and `$formatted` is true when `--formatted` was present.
	 * @throws WireException
	 *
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
		if(!$this->manager() instanceof Pages) unset($maxArgs['children']);

		if(!isset($maxArgs[$command])) {
			throw new WireException("Unknown $this->name command. Run 'php index.php $this->name' for help.");
		}

		foreach($args as $n => $arg) {
			if($n >= $maxArgs[$command] || strpos($arg, '--') === 0) {
				throw new WireException("Unexpected argument for $this->name $command: $arg. Quote selectors containing spaces.");
			}
			if(trim($arg) === '') throw new WireException("Empty argument for $this->name $command");
		}

		// PagesRaw accepts field IDs and nested field names as well as simple names
		$allFields = $this->wire()->fields;
		foreach($fields as $name) {
			foreach(preg_split('/[.\[\]]+/', $name) as $part) {
				$part = trim($part);
				if(!ctype_digit($part) && !$allFields->fieldNameExists($part)) continue;
				$field = $allFields->get($part);
				if($field && $this->isExcludedField($field)) {
					throw new WireException('Password and two-factor fields are excluded from CLI output');
				}
			}
		}

		return [ $args, $fields, $formatted ];
	}

	/**
	 * Run a command and return its data
	 *
	 * @param string $command
	 * @param array $args Arguments following the command, without `--json`
	 * @return array
	 * @throws WireException
	 *
	 */
	protected function run($command, array $args) {
		list($args, $fields, $formatted) = $this->parseArgs($command, $args);
		$manager = $this->manager();
		$parent = null;

		if($command === 'info' || $command === 'get' || $command === 'children') {
			if(!$args) throw new WireException("Missing required <$this->itemName> for $this->name $command");
			$key = array_shift($args);
			if($command === 'get' && !$formatted) {
				$id = $this->rawID($key);
				if(!$id) throw new WireException(ucfirst($this->itemName) . " not found: $key");
				return $this->rawRows([ $id ], $fields)[0];
			}
			$parent = $manager->get($key);
			if(!$parent || !$parent->id) throw new WireException(ucfirst($this->itemName) . " not found: $key");
			if($command === 'get') return $this->formattedRow($parent, $fields);
			if($command === 'info') return $this->info($parent);
		}

		// use the same find() visibility rules even for a count with no selector
		$selector = $args[0] ?? 'id>0';
		if(ctype_digit($selector)) $selector = "id=$selector";
		if($selector[0] === '/') $selector = "path=$selector";
		if($command === 'count') return [ 'count' => $manager->count($selector) ];
		if(!Selectors::selectorHasField($selector, 'limit')) $selector .= ', limit=50';

		if($command === 'find' && !$formatted) {
			list($items, $ids) = $this->rawIDs($selector);
			$rows = $this->rawRows($ids, $fields);
		} else {
			$items = $parent ? $parent->children($selector) : $manager->find($selector);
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

	/**
	 * Run the new or update command and return its data
	 *
	 * @param string $command Either 'new' or 'update'
	 * @param array $args Arguments following the command, without `--json`
	 * @return array For one page, an array with these keys:
	 *  - `action` (string): Either 'new' or 'update'.
	 *  - `dryRun` (bool): True when nothing was saved because of `--dry-run`.
	 *  - `changes` (array): Names of the fields and properties that were (or would be) set or changed.
	 *  - `values` (array): For each name in changes, an array with its `old` and `new` value.
	 *  - `page` (array): Same as the info command returns for the page.
	 *  When --data is a list of pages: `action`, `dryRun`, `count` and `results`, which has the above for each page.
	 * @throws WireException
	 *
	 */
	protected function runWrite($command, array $args) {
		$users = $this->wire()->users;
		$options = [ 'data' => null, 'user' => null, 'dry-run' => false, 'force' => false ];
		if($command === 'trash') $options = [ 'user' => null, 'dry-run' => false, 'children' => false ];
		$positional = [];

		foreach($args as $arg) {
			if(strpos($arg, '--') !== 0) {
				$positional[] = $arg;
				continue;
			}
			$name = substr($arg, 2);
			$value = null;
			if(strpos($name, '=') !== false) list($name, $value) = explode('=', $name, 2);
			if(!array_key_exists($name, $options)) throw new WireException("Unexpected option for pages $command: --$name");
			if(is_bool($options[$name])) {
				if($value !== null) throw new WireException("Option --$name does not accept a value");
				$options[$name] = true;
			} else {
				if($value === null || $value === '') throw new WireException("Missing value for --$name");
				if($options[$name] !== null) throw new WireException("Specify --$name only once");
				$options[$name] = $value;
			}
		}

		$user = null;
		if($options['user'] !== null) {
			$user = $users->get('name=' . $this->wire()->sanitizer->selectorValue($options['user']));
			if(!$user || !$user->id) throw new WireException("User not found: $options[user]");
		}
		$prevUser = $this->wire()->user;

		if($command === 'trash') {
			if(count($positional) !== 1) throw new WireException('Expected one <page> for pages trash');
			if($user) $users->setCurrentUser($user);
			try {
				return $this->writeTrash($positional[0], $options['dry-run'], $options['children']);
			} finally {
				if($user) $users->setCurrentUser($prevUser);
			}
		}

		$data = $options['data'] === null ? [] : $this->decodeData($options['data']);
		$isList = $data && array_keys($data) === range(0, count($data) - 1);

		$key = '';
		if($command === 'update' && !$isList) {
			if(!$positional) throw new WireException('Missing required <page> for pages update');
			$key = array_shift($positional);
		}
		if(count($positional) > 1) {
			$hint = $isList ? 'When --data is a list, each item names its page with id or path.' : 'Quote the values as one argument.';
			throw new WireException("Unexpected argument for pages $command: $positional[1]. $hint");
		}

		$values = $this->parseValues($positional[0] ?? '', $command);

		if($user) $users->setCurrentUser($user);

		try {
			if($isList) {
				$result = $this->writeList($command, $data, $values, $options['dry-run'], $options['force']);
			} else {
				foreach($data as $name => $value) $values[$name] = $value;
				$result = $this->write($command, $key, $values, $options['dry-run'], $options['force']);
			}
		} finally {
			if($user) $users->setCurrentUser($prevUser);
		}

		return $result;
	}

	/**
	 * Create or update one page
	 *
	 * @param string $command Either 'new' or 'update'
	 * @param string $key Page ID, path or selector for update, or blank for new
	 * @param array $values
	 * @param bool $dryRun
	 * @param bool $force
	 * @return array
	 * @throws WireException
	 *
	 */
	protected function write($command, $key, array $values, $dryRun, $force) {
		// same aliases as Pages::new()
		foreach([ 'parent_id' => 'parent', 'templates_id' => 'template' ] as $alias => $name) {
			if(!array_key_exists($alias, $values)) continue;
			if(!array_key_exists($name, $values)) $values[$name] = $values[$alias];
			unset($values[$alias]);
		}
		if(!$values) throw new WireException("No values given for pages $command");

		// name+=value (or "name+" in --data) adds to the value rather than replacing it
		$this->addNames = [];
		$this->filePlans = [];
		foreach(array_keys($values) as $name) {
			$name = (string) $name;
			if(substr($name, -1) !== '+') continue;
			$baseName = substr($name, 0, -1);
			if(array_key_exists($baseName, $values)) throw new WireException("Use either $baseName= or $baseName+= but not both");
			// keep the position among the values
			$keys = array_keys($values);
			$keys[array_search($name, array_map('strval', $keys), true)] = $baseName;
			$values = array_combine($keys, array_values($values));
			$this->addNames[$baseName] = true;
		}

		if($command === 'new') return $this->writeNew($values, $dryRun, $force);
		return $this->writeUpdate($key, $values, $dryRun, $force);
	}

	/**
	 * Create or update the pages in a list
	 *
	 * All items are checked first, so that nothing is saved when any of them has an error.
	 *
	 * @param string $command Either 'new' or 'update'
	 * @param array $items Values for each page, where those for update also have an `id` or `path`
	 * @param array $common Values for every page, which those of an item replace
	 * @param bool $dryRun
	 * @param bool $force
	 * @return array
	 * @throws WireException
	 *
	 */
	protected function writeList($command, array $items, array $common, $dryRun, $force) {
		$keys = [];

		foreach($items as $n => $item) {
			$label = 'Item ' . ($n + 1);
			if(!is_array($item) || !$item || array_keys($item) === range(0, count($item) - 1)) {
				throw new WireException("$label of --data is not an object of values");
			}
			$key = '';
			if($command === 'update') {
				$id = isset($item['id']) && is_scalar($item['id']) ? (string) $item['id'] : '';
				$path = isset($item['path']) && is_scalar($item['path']) ? (string) $item['path'] : '';
				unset($item['id'], $item['path']);
				if($id !== '' && $path !== '') {
					// both identify the page, so they have to agree, i.e. IDs can differ between two copies of a site
					$page = ctype_digit($id) ? $this->wire()->pages->get((int) $id) : null;
					$idPath = $page && $page->id ? $page->path : 'not found';
					if($idPath !== '/' . ltrim(trim($path, '/') . '/', '/')) {
						throw new WireException("$label of --data has an id and path for different pages: id $id is $idPath, path is $path");
					}
				}
				$key = $id !== '' ? $id : $path;
				if($key === '') throw new WireException("$label of --data needs an id or path to identify its page");
				// compare the pages found rather than what was given, as one can be by id and another by path
				$pageID = $this->wire()->pages->get($key)->id;
				$seen = $pageID ? "id:$pageID" : "key:$key";
				if(isset($keys[$seen])) throw new WireException("$label of --data is for a page that {$keys[$seen]} is also for: $key");
				$keys[$seen] = $label;
			}
			$items[$n] = [ $key, array_merge($common, $item), $label . ($key === '' ? '' : " ($key)") ];
		}

		$results = [];

		// first pass saves nothing and finds any errors, second pass saves
		foreach($dryRun ? [ true ] : [ true, false ] as $dry) {
			$results = [];
			$names = [];
			foreach($items as $item) {
				list($key, $values, $label) = $item;
				try {
					$result = $this->write($command, $key, $values, $dry, $force);
					if($command === 'new' && $dry && $result['page']['name'] !== '') {
						// two new pages of the same name and parent would pass this pass, as neither exists yet
						$seen = $result['page']['parent_id'] . '/' . $result['page']['name'];
						if(isset($names[$seen])) {
							throw new WireException("{$names[$seen]} is also for a new page named '{$result['page']['name']}' with the same parent.");
						}
						$names[$seen] = $label;
					}
					$results[] = $result;
				} catch(\Exception $e) {
					$saved = $dry ? 'Nothing was saved.' : count($results) . ' page(s) before it were saved.';
					throw new WireException("$label: " . $e->getMessage() . " $saved");
				}
			}
		}

		return [ 'action' => $command, 'dryRun' => $dryRun, 'count' => count($results), 'results' => $results ];
	}

	/**
	 * Get the values to set from a selector-style string
	 *
	 * @param string $str Values like `title=Hello, parent=/blog/`, or a path when creating a page
	 * @param string $command Either 'new' or 'update'
	 * @return array Values indexed by field or property name
	 * @throws WireException
	 *
	 */
	protected function parseValues($str, $command) {
		$values = [];
		$str = trim($str);

		if($str === '') return $values;

		if(strpos($str, '=') === false) {
			if($command !== 'new' || strpos($str, '/') !== 0) {
				throw new WireException("Expected values like 'title=Hello' for pages $command");
			}
			$values['path'] = $str;
			return $values;
		}

		// name+=value becomes a name that Selectors accepts, and any other use of it is put back afterwards
		$marker = self::addMarker . '=';
		$str = preg_replace('/(^|,)(\s*[_a-zA-Z0-9]+)\+=/', '$1$2' . $marker, $str);

		$selectors = $this->wire(new Selectors($str));
		foreach($selectors as $selector) {
			if($selector->operator !== '=') {
				throw new WireException("Use name=value or name+=value to set values (found the '$selector->operator' operator). Use --data for other values.");
			}
			$name = (string) $selector->field();
			$value = $selector->value;
			if(substr($name, -strlen(self::addMarker)) === self::addMarker) $name = substr($name, 0, -strlen(self::addMarker)) . '+';
			if(is_string($value)) {
				$value = str_replace($marker, '+=', $value);
			} else if(is_array($value)) {
				foreach($value as $k => $v) if(is_string($v)) $value[$k] = str_replace($marker, '+=', $v);
			}
			$values[$name] = $value;
		}

		return $values;
	}

	/**
	 * Decode the value of the --data option
	 *
	 * @param string $data JSON, `@file` or `@-` for stdin
	 * @return array Either values indexed by name, or a list of those for more than one page
	 * @throws WireException
	 *
	 */
	protected function decodeData($data) {
		if($data === '@-') {
			$data = (string) stream_get_contents(STDIN);
		} else if(strpos($data, '@') === 0) {
			$file = substr($data, 1);
			if(!is_file($file)) throw new WireException("File not found: $file");
			$data = (string) file_get_contents($file);
		}
		$data = json_decode($data, true);
		if(!is_array($data) || !$data) {
			throw new WireException('Expected a JSON object for --data, i.e. {"title":"Hello"}, or a list of them for more than one page');
		}
		return $data;
	}

	/**
	 * Create a new page from given values
	 *
	 * @param array $values
	 * @param bool $dryRun Report what would be created without saving?
	 * @param bool $force Skip the family setting checks?
	 * @return array
	 * @throws WireException
	 *
	 */
	protected function writeNew(array $values, $dryRun, $force) {
		$pages = $this->wire()->pages;

		// let Pages identify template and parent, as it can detect one from the other or from a path
		$structure = [];
		foreach([ 'template', 'parent', 'path', 'name' ] as $name) {
			if(!array_key_exists($name, $values)) continue;
			if(!is_scalar($values[$name])) throw new WireException("Expected a single value for $name");
			$structure[$name] = $values[$name];
			unset($values[$name]);
		}
		if(isset($structure['parent'])) $structure['parent'] = $this->getParent($structure['parent']);

		$structure = $pages->editor()->newPageOptions($structure);
		$template = $structure['template'] ?? null;
		$parent = $structure['parent'] ?? null;
		$name = (string) ($structure['name'] ?? '');

		if(!$template instanceof Template) throw new WireException('A new page needs a template, i.e. template=basic-page');
		if(is_int($parent)) $parent = $pages->get($parent);
		if(!$parent instanceof Page || !$parent->id) throw new WireException('A new page needs an existing parent, i.e. parent=/about/');

		$this->checkTemplate($template);
		if(!$force) $this->checkFamily($template, $parent);

		if($name !== '') {
			// a name that was asked for is not quietly changed to another, so that repeating a command cannot duplicate a page
			$existing = $pages->get("parent_id=$parent->id, name=" . $this->wire()->sanitizer->selectorValue($name) . ', include=all');
			if($existing->id) {
				throw new WireException("Parent $parent->path already has a page named '$name' (page $existing->id). Use pages update to change it, or another name.");
			}
		}

		$page = $pages->newPage([ 'template' => $template, 'parent' => $parent ]);
		if($name !== '') $page->name = $name;
		$this->setValues($page, $values);

		$changes = [ 'template', 'parent' ];
		if($name !== '') $changes[] = 'name';
		$changes = array_merge($changes, array_keys($values));
		$newValues = [];
		foreach($changes as $key) {
			$newValue = isset($this->filePlans[$key]) ? $this->filePlans[$key]['value'] : $this->plainValue($page, $key);
			$newValues[$key] = [ 'old' => null, 'new' => $newValue ];
		}

		if(!$dryRun) {
			// Pages::add() gives the page a name when it has none, and makes the name unique
			$set = [];
			foreach(array_keys($values) as $key) {
				if(isset($this->filePlans[$key])) continue;
				$set[$key] = $key === 'status' ? $page->status : $page->getUnformatted($key);
			}
			$page = $pages->add($template, $parent, $name, $set);
			$page = $pages->getFresh($page->id); // for dates and anything else set when saved
			if($this->filePlans) {
				// files can be added now that the page has an ID
				$page->of(false);
				foreach($this->filePlans as $key => $plan) {
					$this->applyFiles($page, $key, $plan);
					$newValues[$key]['new'] = $this->plainValue($page, $key);
				}
				$pages->save($page);
				$page = $pages->getFresh($page->id);
			}
			$this->log("Created page $page->id $page->path (template $template->name) with: " . implode(', ', $changes));
		}

		$data = [ 'action' => 'new', 'dryRun' => $dryRun, 'changes' => $changes, 'values' => $newValues ];
		if(!$dryRun) $data = $this->checkSaved($page, $data);
		$data['page'] = $this->info($page);

		return $data;
	}

	/**
	 * Update a page with given values
	 *
	 * @param string $key Page ID, path or selector
	 * @param array $values
	 * @param bool $dryRun Report what would change without saving?
	 * @param bool $force Skip the family setting checks?
	 * @return array
	 * @throws WireException
	 *
	 */
	protected function writeUpdate($key, array $values, $dryRun, $force) {
		$pages = $this->wire()->pages;
		$cached = $pages->get($key);

		if(!$cached->id) throw new WireException("Page not found: $key");
		if(array_key_exists('path', $values)) throw new WireException('To move or rename a page set its parent or name');

		// Work on a copy that no cache has. A dry run changes the page without saving it, and a page
		// that a cache has would be found again with those changes, i.e. by the saving pass of a list.
		$page = $pages->getFresh($cached->id);

		// allows for values that came from the get or find command
		if(isset($values['id']) && (string) $values['id'] === (string) $page->id) unset($values['id']);
		if(!$values) throw new WireException('No values given for pages update');

		$this->checkTemplate($page->template);
		$page->of(false);

		$prevParent = $page->parent;
		$prevTemplate = $page->template;
		$oldValues = [];

		if(array_key_exists('template', $values)) {
			$template = is_scalar($values['template']) ? $this->wire()->templates->get($values['template']) : null;
			if(!$template instanceof Template) throw new WireException('Template not found');
			$this->checkTemplate($template);
			if(!$force && $template->id !== $prevTemplate->id && $prevTemplate->noChangeTemplate) {
				throw new WireException("Template '$prevTemplate->name' does not allow pages to change template (--force to skip this check)");
			}
			$oldValues['template'] = $this->plainValue($page, 'template');
			$page->template = $template;
			unset($values['template']);
		}

		if(array_key_exists('parent', $values)) {
			if(!$prevParent->id) throw new WireException('The homepage cannot have a parent');
			$oldValues['parent'] = $this->plainValue($page, 'parent');
			$page->parent = $this->getParent($values['parent']);
			unset($values['parent']);
		}

		if($page->parent->id !== $prevParent->id) {
			// the rules that saving the page applies to a move, checked here so that a dry run reports them too
			$reason = '';
			if(!$pages->editor()->isMoveable($page, $prevParent, $page->parent, $reason)) {
				$pages->uncache($page);
				throw new WireException($reason);
			}
		}
		if($page->template->id !== $prevTemplate->id && !$force && $page->parent->id) {
			// a page that changes template has to be one that its parent could have been given as a new page
			$this->checkFamily($page->template, $page->parent);
		}

		try {
			foreach(array_keys($values) as $name) {
				// a name the template does not have is reported by setValues()
				$known = in_array($name, $this->writeProperties, true) || $page->template->fieldgroup->getField((string) $name);
				if($known) $oldValues[$name] = $this->plainValue($page, (string) $name);
			}

			$this->setValues($page, $values);

			$changes = [];
			$changedValues = [];
			foreach($oldValues as $name => $oldValue) {
				$newValue = isset($this->filePlans[$name]) ? $this->filePlans[$name]['value'] : $this->plainValue($page, $name);
				if($this->isSameValue($oldValue, $newValue)) {
					unset($this->filePlans[$name]);
					continue;
				}
				$changes[] = $name;
				$changedValues[$name] = [ 'old' => $oldValue, 'new' => $newValue ];
				// some values change in place, so make sure the page knows to save them
				$page->trackChange($name);
			}
		} catch(\Exception $e) {
			$pages->uncache($page);
			throw $e;
		}

		$data = [
			'action' => 'update',
			'dryRun' => $dryRun,
			'changes' => $changes,
			'values' => $changedValues,
		];

		if($dryRun || !$changes) {
			$data['page'] = $this->info($page);
			$pages->uncache($page);
			return $data;
		}

		foreach($this->filePlans as $name => $plan) {
			$this->applyFiles($page, $name, $plan);
			$data['values'][$name]['new'] = $this->plainValue($page, $name); // file names are final once added
		}

		$pages->save($page);
		$pages->uncache($cached); // as it does not have what was saved
		$page = $pages->getFresh($page->id);
		$this->log("Updated page $page->id $page->path, changed: " . implode(', ', $changes));
		$data = $this->checkSaved($page, $data);
		$data['page'] = $this->info($page);

		return $data;
	}

	/**
	 * Move a page to the trash
	 *
	 * @param string $key Page ID, path or selector
	 * @param bool $dryRun Report what would be trashed without doing it?
	 * @param bool $children Allow a page that has pages below it, which go to the trash with it?
	 * @return array With these keys:
	 *  - `action` (string): Always 'trash'.
	 *  - `dryRun` (bool): True when nothing was trashed because of `--dry-run`.
	 *  - `path` (string): Path the page had before it was trashed.
	 *  - `descendants` (int): Number of pages below it, that go to the trash with it.
	 *  - `page` (array): Same as the info command returns for the page, as it is after the command.
	 * @throws WireException
	 *
	 */
	protected function writeTrash($key, $dryRun, $children) {
		$pages = $this->wire()->pages;
		$config = $this->wire()->config;
		$page = $pages->get($key);

		if(!$page->id) throw new WireException("Page not found: $key");
		if($page->isTrash()) throw new WireException("Page $page->id is already in the trash");

		$this->checkTemplate($page->template);

		$protected = [ $config->rootPageID, $config->adminRootPageID, $config->trashPageID, $config->http404PageID, $config->loginPageID ];
		if(in_array($page->id, $protected, true) || $page->hasStatus(Page::statusSystem) || $page->hasStatus(Page::statusSystemID)) {
			throw new WireException("Page $page->id $page->path is a system page, which cannot be trashed");
		}
		if($page->isLocked()) {
			throw new WireException("Page $page->id $page->path is locked. Unlock it first, i.e. pages update $page->id status=published");
		}

		$path = $page->path;
		$descendants = $pages->count("has_parent=$page->id, include=all");

		if($descendants && !$children) {
			throw new WireException("Page $page->id $path has $descendants page(s) below it that would go to the trash with it (--children to allow)");
		}
		if($descendants) {
			$systemTemplates = [];
			foreach($this->wire()->templates as $template) {
				if($template->flags & Template::flagSystem) $systemTemplates[] = $template->id;
			}
			if($systemTemplates && $pages->count("has_parent=$page->id, include=all, templates_id=" . implode('|', $systemTemplates))) {
				throw new WireException("Page $page->id $path has pages below it that use a system template, which cannot be trashed from the CLI");
			}
		}

		if(!$dryRun) {
			if(!$pages->trash($page)) throw new WireException("Page $page->id $path was not trashed");
			$page = $pages->getFresh($page->id);
			$this->log("Trashed page $page->id $path" . ($descendants ? " and $descendants page(s) below it" : ''));
		}

		return [
			'action' => 'trash',
			'dryRun' => $dryRun,
			'path' => $path,
			'descendants' => $descendants,
			'page' => $this->info($page),
		];
	}

	/**
	 * Set given values to a page
	 *
	 * @param Page $page Page with its template already set
	 * @param array $values Values indexed by field or property name, without template and parent
	 * @throws WireException
	 *
	 */
	protected function setValues(Page $page, array $values) {
		$template = $page->template;

		foreach($values as $name => $value) {
			$name = (string) $name;
			$field = $template->fieldgroup->getField($name);

			if(isset($this->addNames[$name]) && $name !== 'status' && in_array($name, $this->writeProperties, true)) {
				throw new WireException("$name+= is not available, as '$name' does not hold more than one value");
			} else if($name === 'status') {
				$this->setStatus($page, $value, isset($this->addNames[$name]));
			} else if($name === 'name' || $name === 'sort') {
				if(!is_scalar($value)) throw new WireException("Expected a single value for $name");
				$page->set($name, $name === 'sort' ? (int) $value : (string) $value);
			} else if(!$field) {
				$allowed = implode(', ', array_merge($this->writeProperties, $this->fieldNames($page)));
				throw new WireException("Template '$template->name' has no field '$name'. It has: $allowed");
			} else if($this->isExcludedField($field)) {
				throw new WireException('Password and two-factor fields cannot be set from the CLI');
			} else if(wireInstanceOf($field->type, 'FieldtypeFile')) {
				$this->filePlans[$name] = $this->planFiles($page, $field, $value, isset($this->addNames[$name]));
			} else if(wireInstanceOf($field->type, [ 'FieldtypeRepeater', 'FieldtypeFieldsetOpen' ])) {
				throw new WireException("Field '$name' is of a type that cannot be set from the CLI ({$field->type})");
			} else {
				$this->setFieldValue($page, $field, $value);
			}
		}
	}

	/**
	 * Set the value of one field to a page, so that the value given replaces the one the page has
	 *
	 * Setting a value to a page does not always do that: a page reference field adds the page given
	 * to those it has, an options field drops a value that is not one of its options, and a field
	 * with an object for a value can drop an array that it does not know what to do with.
	 *
	 * @param Page $page
	 * @param Field $field
	 * @param mixed $value
	 * @throws WireException
	 *
	 */
	protected function setFieldValue(Page $page, Field $field, $value) {
		$name = $field->name;
		$languages = $this->wire()->languages;
		$current = $page->getUnformatted($name);
		$isEmpty = $value === null || $value === '' || $value === [];
		$isMap = is_array($value) && $value && array_keys($value) !== range(0, count($value) - 1);
		$add = isset($this->addNames[$name]);

		if($field->type instanceof FieldtypePage) {
			$this->setPageFieldValue($page, $field, $isEmpty ? [] : (array) $value, $add);

		} else if(wireInstanceOf($field->type, 'FieldtypeOptions')) {
			$this->setOptionsFieldValue($page, $field, $isEmpty ? [] : (array) $value, $add);

		} else if($add) {
			throw new WireException("$name+= is not available, as '$name' ($field->type) is not a field that holds more than one page or option");

		} else if($isMap && $languages && $field->type instanceof FieldtypeLanguageInterface) {
			// value for each language, indexed by language name
			foreach($value as $languageName => $languageValue) {
				$language = $languages->get($this->wire()->sanitizer->pageNameUTF8((string) $languageName));
				if(!$language || !$language->id) throw new WireException("Language not found for field '$name': $languageName");
				$page->setLanguageValue($language, $name, $languageValue);
			}

		} else if($isMap && $current instanceof WireData && !$current instanceof Page) {
			// set named properties of the object that is the value, i.e. lat and lng of a map marker
			$object = clone $current;
			$properties = $object->getArray();
			foreach($value as $property => $propertyValue) {
				if(!array_key_exists($property, $properties)) {
					$allowed = implode(', ', array_keys($properties));
					throw new WireException("Field '$name' has no property '$property'. It has: $allowed");
				}
				$object->set($property, $propertyValue);
			}
			$page->set($name, $object);

		} else if(is_array($value) && $value && $field->type instanceof FieldtypeLanguageInterface) {
			throw new WireException("Field '$name' takes one value, or an object of values by language name, i.e. {\"default\":\"Hello\"}");

		} else if(is_array($value) && $value && ($current === null || is_scalar($current))) {
			throw new WireException("Field '$name' ($field->type) holds one value, but more than one was given");

		} else {
			$page->set($name, $value);
			// catch a value that the field dropped rather than kept
			if(!$isEmpty && $value !== 0 && $value !== '0' && $value !== false && $this->isEmptyValue($this->plainValue($page, $name))) {
				throw new WireException("Field '$name' ($field->type) did not accept the value given, it would be left empty");
			}
		}
	}

	/**
	 * Plan the change to a file or image field, without adding or removing any files
	 *
	 * @param Page $page
	 * @param Field $field
	 * @param mixed $value One or more files, each the path of a local file to add, the name of a file the
	 *  field has to keep it, or an array with `file` as one of those plus `description` and/or `tags`.
	 * @param bool $add Keep the files the field has and add those given, rather than replacing them?
	 * @return array With these keys:
	 *  - `items` (array): The files the field is to have, each an array with `existing` (name of a file it has, or null),
	 *    `path` (file to add, or null), and `description` and `tags` (string to set, or null to leave as is).
	 *  - `value` (array): The value to expect afterwards, in the form that plainValue() returns.
	 * @throws WireException
	 *
	 */
	protected function planFiles(Page $page, Field $field, $value, $add) {
		$name = $field->name;
		$useTags = (bool) $field->get('useTags');
		$maxFiles = (int) $field->get('maxFiles');
		$extensions = preg_split('/\s+/', strtolower(trim((string) $field->get('extensions'))), -1, PREG_SPLIT_NO_EMPTY);
		$current = $page->id ? $this->plainValue($page, $name) : []; // a page that is not saved has no files
		$pagefiles = $page->id ? $page->getUnformatted($name) : null;
		$example = "Expected a file for field '$name': a path, or an object like {\"file\":\"photo.jpg\",\"description\":\"Text\"}";

		if($value === null || $value === '' || $value === []) {
			$given = [];
		} else if(is_string($value) || (is_array($value) && array_key_exists('file', $value))) {
			$given = [ $value ];
		} else if(is_array($value) && array_keys($value) === range(0, count($value) - 1)) {
			$given = $value;
		} else {
			throw new WireException($example);
		}

		// files the field has, by name
		$existing = [];
		foreach($current as $info) $existing[$info['file']] = $info;

		$items = [];
		if($add) {
			foreach($existing as $basename => $info) {
				$items[$basename] = [ 'existing' => $basename, 'path' => null, 'description' => null, 'tags' => null ];
			}
		}

		foreach($given as $n => $item) {
			if(is_string($item)) $item = [ 'file' => $item ];
			if(!is_array($item) || !isset($item['file']) || !is_string($item['file']) || $item['file'] === '') throw new WireException($example);
			foreach($item as $key => $itemValue) {
				if(!in_array($key, [ 'file', 'description', 'tags' ], true)) {
					throw new WireException("Unknown property '$key' for a file of field '$name'. Use file, description" . ($useTags ? ', tags' : ''));
				}
				if($itemValue !== null && !is_scalar($itemValue)) throw new WireException("Expected text for '$key' of a file of field '$name'");
			}
			if(isset($item['tags']) && !$useTags) throw new WireException("Field '$name' does not use tags");

			$file = $item['file'];
			$entry = [
				'existing' => null,
				'path' => null,
				'description' => isset($item['description']) ? (string) $item['description'] : null,
				'tags' => isset($item['tags']) ? (string) $item['tags'] : null,
			];

			if(isset($existing[$file])) {
				// name of a file that the field has
				$entry['existing'] = $file;
				$items[$file] = $entry;
				continue;
			}

			if(preg_match('!^[a-z][a-z0-9+.-]*://!i', $file)) {
				throw new WireException("Field '$name' takes local files, so download this first: $file");
			}
			if(!is_file($file) || !is_readable($file)) {
				$hint = strpos($file, '/') === false && $existing ? ' It is also not a file the field has: ' . implode(', ', array_keys($existing)) : '';
				throw new WireException("File not found for field '$name': $file.$hint");
			}
			$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
			if(!in_array($extension, $extensions, true)) {
				throw new WireException("Field '$name' does not allow .$extension files. It allows: " . implode(' ', $extensions));
			}
			if(!filesize($file)) throw new WireException("File for field '$name' is empty: $file");

			$entry['path'] = realpath($file);
			$items["path:$n"] = $entry;
		}

		$items = array_values($items);

		if($maxFiles > 0 && count($items) > $maxFiles) {
			throw new WireException("Field '$name' holds $maxFiles file(s), but it would have " . count($items) . ($add ? ". Use $name= to replace what it has." : ''));
		}

		// the value to expect, with files the field keeps ahead of those added, as that is how they are saved
		$expect = [];
		foreach([ true, false ] as $kept) {
			foreach($items as $entry) {
				if(($entry['existing'] !== null) !== $kept) continue;
				if($kept) {
					$info = $existing[$entry['existing']];
				} else {
					$basename = basename($entry['path']);
					$info = [ 'file' => $pagefiles ? $pagefiles->cleanBasename($basename, false, false, true) : strtolower($basename), 'description' => '' ];
					if($useTags) $info['tags'] = '';
				}
				if($entry['description'] !== null) $info['description'] = $entry['description'];
				if($entry['tags'] !== null) $info['tags'] = $entry['tags'];
				$expect[] = $info;
			}
		}
		if($expect) {
			// in the order the field has its files
			$order = array_flip(array_keys($existing));
			usort($expect, function($a, $b) use($order) {
				$a = $order[$a['file']] ?? PHP_INT_MAX;
				$b = $order[$b['file']] ?? PHP_INT_MAX;
				return $a <=> $b;
			});
		}

		return [ 'items' => $items, 'value' => $expect ];
	}

	/**
	 * Make the change to a file or image field that planFiles() planned
	 *
	 * @param Page $page Page that has an ID, with output formatting off
	 * @param string $name Field name
	 * @param array $plan
	 * @throws WireException
	 *
	 */
	protected function applyFiles(Page $page, $name, array $plan) {
		$files = $page->getUnformatted($name);
		if(!$files instanceof Pagefiles) throw new WireException("Field '$name' does not have files on page $page->id");

		$keep = [];
		foreach($plan['items'] as $entry) {
			if($entry['existing'] !== null) $keep[$entry['existing']] = true;
		}

		$remove = [];
		foreach($files as $file) {
			if(!isset($keep[$file->basename])) $remove[] = $file;
		}
		foreach($remove as $file) $files->delete($file);

		foreach($plan['items'] as $entry) {
			if($entry['existing'] !== null) {
				$file = $files->getFile($entry['existing']);
			} else {
				$files->add($entry['path']); // copies the file, leaving the one given where it is
				$file = $files->last();
			}
			if(!$file) throw new WireException("File was not added to field '$name': " . ($entry['path'] ?? $entry['existing']));
			if($entry['description'] !== null) $file->description = $entry['description'];
			if($entry['tags'] !== null) $file->tags = $entry['tags'];
		}

		$page->trackChange($name);
	}

	/**
	 * Set the value of a page reference field to the pages given, replacing those it has
	 *
	 * @param Page $page
	 * @param Field $field
	 * @param array $items Each a page ID, path, or other value that the field can identify a page from
	 * @param bool $add Add the pages given to those the field has, rather than replacing them?
	 * @throws WireException
	 *
	 */
	protected function setPageFieldValue(Page $page, Field $field, array $items, $add = false) {
		$name = $field->name;
		$blank = $field->type->getBlankValue($page, $field);
		$single = !$blank instanceof PageArray;
		$previous = $page->getUnformatted($name);
		$found = [];

		if($add && $single) throw new WireException("$name+= is not available, as field '$name' holds one page");

		$this->wire()->modules->get('InputfieldPage'); // for its isValidPage() method

		foreach($items as $item) {
			if(!is_scalar($item) || is_bool($item) || $item === '') throw new WireException("Expected a page ID, path or title for field '$name'");

			// let the field identify the page, as it can do so from more than an ID or path
			$page->set($name, $field->type->getBlankValue($page, $field));
			$page->set($name, $item);
			$value = $page->getUnformatted($name);
			if($value instanceof Page) $value = $value->id ? [ $value ] : [];
			if(!$value instanceof PageArray && !is_array($value)) $value = [];
			if(!count($value)) {
				$page->set($name, $previous);
				throw new WireException("No page was found for field '$name' from: $item");
			}

			foreach($value as $item) {
				if(isset($found[$item->id])) continue; // same page given more than once
				if(!InputfieldPage::isValidPage($item, $field, $page)) {
					$page->set($name, $previous);
					throw new WireException("Page $item->path is not one that field '$name' allows");
				}
				$found[$item->id] = $item;
			}
		}

		if($single) {
			if(count($found) > 1) {
				$page->set($name, $previous);
				throw new WireException("Field '$name' holds one page, but more than one was given");
			}
			$page->set($name, $field->type->getBlankValue($page, $field));
			if($found) $page->set($name, reset($found));
			return;
		}

		$value = $field->type->getBlankValue($page, $field);
		if($add && $previous instanceof PageArray) $value->import($previous);
		foreach($found as $item) {
			if(!$value->has($item)) $value->add($item);
		}
		$page->set($name, $value);
	}

	/**
	 * Set the value of an options field to the options given, replacing those it has
	 *
	 * @param Page $page
	 * @param Field $field
	 * @param array $items Each an option ID, value or title
	 * @param bool $add Add the options given to those the field has, rather than replacing them?
	 * @throws WireException
	 *
	 */
	protected function setOptionsFieldValue(Page $page, Field $field, array $items, $add = false) {
		$name = $field->name;
		$options = $field->type->getOptions($field);
		$value = $field->type->getBlankValue($page, $field);
		$single = in_array($field->get('inputfieldClass'), [ 'InputfieldSelect', 'InputfieldRadios' ], true);

		if($add) {
			if($single) throw new WireException("$name+= is not available, as field '$name' holds one option");
			foreach($page->getUnformatted($name) as $option) $value->add($option);
		}

		foreach($items as $item) {
			$found = null;
			$item = is_scalar($item) ? trim((string) $item) : '';
			foreach($options as $option) {
				if($item === '') break;
				$matches = [ (string) $option->id, strtolower((string) $option->value), strtolower((string) $option->title) ];
				if(in_array(strtolower($item), $matches, true) && ($item !== (string) $option->id || ctype_digit($item))) {
					$found = $option;
					break;
				}
			}
			if(!$found) {
				$allowed = [];
				foreach($options as $option) {
					$label = strlen((string) $option->value) ? "$option->value ($option->title)" : (string) $option->title;
					$allowed[] = $label;
				}
				throw new WireException("Field '$name' has no option '$item'. It has: " . implode(', ', $allowed));
			}
			$has = false;
			foreach($value as $option) {
				if((int) $option->id === (int) $found->id) $has = true;
			}
			if(!$has) $value->add($found);
		}

		if(count($value) > 1 && $single) {
			throw new WireException("Field '$name' holds one option, but more than one was given");
		}

		$page->set($name, $value);
	}

	/**
	 * Get a value of a page in a plain form, for showing what it is before and after a change
	 *
	 * @param Page $page
	 * @param string $name Field name, or one of: name, parent, template, status, sort
	 * @return mixed Scalar, array or null
	 *
	 */
	protected function plainValue(Page $page, $name) {
		if($name === 'parent') return $page->parent->id ? $page->parent->path : null;
		if($name === 'template') return $page->template ? $page->template->name : null;
		if($name === 'status') {
			$names = [];
			foreach($this->statuses as $statusName => $status) {
				if($page->hasStatus($status)) $names[] = $statusName;
			}
			return $names ? $names : [ 'published' ];
		}

		if(!$page->id && isset($this->filePlans[$name])) return []; // files of a page need it to be saved

		$value = $page->getUnformatted($name);
		$languages = $this->wire()->languages;

		if($value === null || is_scalar($value) || is_array($value)) return $value;
		if($value instanceof Page) return $value->id ? $value->path : null;
		if($value instanceof PageArray) return array_values($value->explode('path'));

		if($languages && $value instanceof LanguagesValueInterface) {
			$values = [];
			foreach($languages as $language) $values[$language->name] = $value->getLanguageValue($language->id);
			return $values;
		}

		if(wireInstanceOf($value, 'SelectableOptionArray')) {
			$titles = [];
			foreach($value as $option) $titles[] = strlen((string) $option->title) ? (string) $option->title : (string) $option->value;
			return $titles;
		}

		if($value instanceof Pagefiles) {
			$files = [];
			$useTags = (bool) $value->getField()->get('useTags');
			foreach($value as $file) {
				$info = [ 'file' => $file->basename, 'description' => (string) $file->description ];
				if($useTags) $info['tags'] = (string) $file->tags;
				$files[] = $info;
			}
			return $files;
		}
		if($value instanceof WireData) return $value->getArray();
		if(method_exists($value, '__toString')) return (string) $value;

		return wireClassName($value);
	}

	/**
	 * Are two plain values the same, without regard to whether a number is a string, integer or float?
	 *
	 * @param mixed $a Value from the plainValue() method
	 * @param mixed $b
	 * @return bool
	 *
	 */
	protected function isSameValue($a, $b) {
		$normalize = function($value) use(&$normalize) {
			if(is_array($value)) return array_map($normalize, $value);
			if(is_bool($value)) return $value ? '1' : '';
			if(is_int($value) || is_float($value) || (is_string($value) && is_numeric($value) && strlen($value) < 16)) {
				return (string) round((float) $value, 8);
			}
			return (string) $value;
		};
		return json_encode($normalize($a)) === json_encode($normalize($b));
	}

	/**
	 * Compare a saved page with the values it was given, and add a warning for any that it does not have
	 *
	 * A value can read back differently when a field or a hook changes or drops it during the save,
	 * and when the name of a new page was changed because its parent already had a page with that name.
	 *
	 * @param Page $page Page as freshly loaded after the save
	 * @param array $data Result data with `values`
	 * @return array Result data, with a `saved` value and a `warnings` entry for each value that differs
	 *
	 */
	protected function checkSaved(Page $page, array $data) {
		foreach($data['values'] as $name => $value) {
			$saved = $this->plainValue($page, $name);
			if($this->isSameValue($value['new'], $saved)) continue;
			// i.e. a number field that stores 0 as blank
			if($this->isEmptyValue($value['new']) && $this->isEmptyValue($saved)) continue;
			$data['values'][$name]['saved'] = $saved;
			if($name === 'name' && $data['action'] === 'new') {
				$warning = "The parent already had a page named '$value[new]', so this page was named '$saved'";
			} else {
				$warning = "The value saved for '$name' is not the value given, see 'saved' in values";
			}
			if(!isset($data['warnings'])) $data['warnings'] = [];
			$data['warnings'][] = $warning;
		}
		return $data;
	}

	/**
	 * Render the result of a new or update command as JSON
	 *
	 * @param array $data
	 * @return string
	 *
	 */
	protected function renderWriteJson(array $data) {
		// so that values without any changes is {} rather than [], the same type as when it has them
		$empty = '__pages_cli_empty_object__';
		if(isset($data['values']) && $data['values'] === []) $data['values'] = $empty;
		if(isset($data['results'])) {
			foreach($data['results'] as $n => $result) {
				if($result['values'] === []) $data['results'][$n]['values'] = $empty;
			}
		}
		return str_replace("\"$empty\"", '{}', $this->wire()->sanitizer->json($data));
	}

	/**
	 * Is given plain value an empty one?
	 *
	 * @param mixed $value Value from the plainValue() method
	 * @return bool
	 *
	 */
	protected function isEmptyValue($value) {
		if(is_array($value)) {
			foreach($value as $item) {
				if(!$this->isEmptyValue($item)) return false;
			}
			return true;
		}
		return $value === null || $value === '' || $value === false || $value === 0 || $value === 0.0 || $value === '0';
	}

	/**
	 * Set the hidden, unpublished and locked statuses of a page to those named
	 *
	 * @param Page $page
	 * @param string|array $value One or more of hidden, unpublished, locked, or 'published' for none of them
	 * @param bool $add Add the statuses named and keep any others the page has?
	 * @throws WireException
	 *
	 */
	protected function setStatus(Page $page, $value, $add = false) {
		if(is_string($value)) $value = preg_split('/[|,\s]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
		if(!is_array($value)) throw new WireException('Expected status names: published, or any of ' . implode('|', array_keys($this->statuses)));

		$set = [];
		foreach($value as $statusName) {
			$statusName = strtolower((string) $statusName);
			if($statusName === 'published' || $statusName === 'on') continue;
			if(!isset($this->statuses[$statusName])) {
				throw new WireException("Unknown status '$statusName'. Use published, or any of " . implode('|', array_keys($this->statuses)));
			}
			$set[$statusName] = true;
		}

		foreach($this->statuses as $statusName => $status) {
			if(isset($set[$statusName])) {
				$page->addStatus($status);
			} else if(!$add) {
				$page->removeStatus($status);
			}
		}
	}

	/**
	 * Get the parent page for given ID or path
	 *
	 * @param mixed $value
	 * @return Page
	 * @throws WireException
	 *
	 */
	protected function getParent($value) {
		$pages = $this->wire()->pages;
		if(!is_scalar($value) || $value === '' || is_bool($value)) throw new WireException('Expected a page ID or path for parent');
		$parent = ctype_digit("$value") ? $pages->get((int) $value) : $pages->getByPath((string) $value);
		if(!$parent->id) throw new WireException("Parent not found: $value");
		return $parent;
	}

	/**
	 * Throw exception if pages using given template are not for the new and update commands
	 *
	 * @param Template $template
	 * @throws WireException
	 *
	 */
	protected function checkTemplate(Template $template) {
		if($template->flags & Template::flagSystem) {
			throw new WireException("Pages using system template '$template->name' cannot be created or changed from the CLI");
		}
	}

	/**
	 * Check that family settings allow a page of the given template to be created under the given parent
	 *
	 * @param Template $template
	 * @param Page $parent
	 * @throws WireException
	 *
	 */
	protected function checkFamily(Template $template, Page $parent) {
		$result = $this->wire()->templates->allowRelationship($parent, $template);
		if($result['allowed']) return;
		throw new WireException(implode('. ', $result['reasons']) . ' (--force to skip this check)');
	}

	/**
	 * Record a new or update command in the log
	 *
	 * @param string $text
	 *
	 */
	protected function log($text) {
		$this->wire()->log->save(self::logName, $text, [ 'url' => 'cli' ]);
	}

	/**
	 * Get ID of the item matching given ID, path or selector
	 *
	 * @param string $key
	 * @return int Item ID or 0 if not found
	 *
	 */
	protected function rawID($key) {
		return $this->wire()->pages->getID($key);
	}

	/**
	 * Find IDs of items matching selector
	 *
	 * @param string $selector
	 * @return array Array of `[ PageArray $items, array $ids ]` where `$items` has the pagination
	 *   info and `$ids` the matching IDs in the order the selector asked for.
	 *
	 */
	protected function rawIDs($selector) {
		// PagesLoader mode 3 returns rows keyed by ID plus a PageArray with pagination
		$matches = $this->wire()->pages->find($selector, [ 'findIDs' => 3 ]);
		$items = $matches['pageArray'];
		unset($matches['pageArray']);
		return [ $items, array_keys($matches) ];
	}

	/**
	 * Get raw (unformatted) values for given page IDs, in the order given
	 *
	 * @param array $ids
	 * @param array $fields Names of fields to get or empty array for all
	 * @return array
	 *
	 */
	protected function rawRows(array $ids, array $fields) {
		if(!$ids) return [];

		$pages = $this->wire()->pages;
		$paths = array_intersect($fields, [ 'url', 'path' ]);
		if($paths && $this->wire()->modules->isInstalled('PagePaths')) $paths = [];
		$names = array_values(array_diff($fields, $paths));

		if($fields && !$names) {
			$values = [];
		} else {
			$values = $pages->findRaw($ids, $names, [ 'nulls' => true, 'excludePasswordFields' => true ]);
		}

		$rows = [];

		foreach($ids as $id) {
			$row = $values[$id] ?? [];
			if($paths) {
				// PagesRaw needs PagePaths for these properties, while Page itself does not
				$page = $pages->get($id);
				foreach($paths as $name) $row[$name] = $page->get($name);
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Get values for a page as a template file would see them, with output formatting on
	 *
	 * @param Page $page
	 * @param array $fields Names of fields to get or empty array for all
	 * @return array
	 * @throws WireException
	 *
	 */
	protected function formattedRow(Page $page, array $fields) {
		$native = $this->wire()->pages->loader()->getNativeColumns();
		$allFields = $this->wire()->fields;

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
					&& !$allFields->fieldNameExists($name)) {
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
	 * Get the summary of a page that list commands return
	 *
	 * @param Page $page
	 * @return array
	 *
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
	 * Get names of the fields a page has, without those excluded from output
	 *
	 * @param Page $page
	 * @return array
	 *
	 */
	protected function fieldNames(Page $page) {
		$fields = [];
		foreach($page->template->fieldgroup as $field) {
			if(!$this->isExcludedField($field)) $fields[] = $field->name;
		}
		return $fields;
	}

	/**
	 * Get the data that the info command returns for a page
	 *
	 * @param Page $page
	 * @return array
	 *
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

	/**
	 * Get the last column of a row in a text list
	 *
	 * @param array $row
	 * @return string
	 *
	 */
	protected function listDetail(array $row) {
		return $row['path'];
	}

	/**
	 * Render the data from a list or children command as text
	 *
	 * @param array $data
	 * @return string
	 *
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
