<?php namespace ProcessWire;

/**
 * Read-only checks for the Users, Roles and Permissions CLIs
 *
 */
class WireTest_UsersCli extends WireTest {

	public function execute() {
		$wire = $this->wire();
		foreach([ 'users' => 'guest', 'roles' => 'guest', 'permissions' => 'page-view' ] as $name => $key) {
			$manager = $wire->$name;
			$this->check("$name has a CliModule", true, $this->cli($name) instanceof CliModule);
			$item = $manager->get($key);
			$id = (string) $item->id;
			$selector = "name=$key";
			$info = $this->command($name, [ 'info', $key ]);
			$this->check("$name lookup by name", $item->id, $info['id']);
			$this->check("$name omits password field names", false, in_array('pass', $info['fields'], true));
			if($name === 'users') $this->check('Guest role name', true, in_array('guest', $info['roles'], true));
			if($name === 'roles') $this->check('Guest permissions', array_values($item->permissions->explode('name')), $info['permissions']);
			$list = $this->command($name, [ 'list', 'sort=id, limit=1' ]);
			$this->check("$name respects limit", 1, count($list[$name]));
			$this->check("$name total", $manager->count('id>0'), $list['total']);
			$count = $this->command($name, [ 'count', $selector ]);
			$this->check("$name count by selector", 1, $count['count']);
			foreach([ [], [ '--formatted' ] ] as $options) {
				$args = array_merge([ 'get', $id, '--fields=id,name' ], $options);
				$row = $this->command($name, $args);
				$this->check("$name selected values", [ 'id' => $item->id, 'name' => $key ], $row);
				$args = array_merge([ 'find', $selector, '--fields=id,name' ], $options);
				$found = $this->command($name, $args);
				$this->check("$name find matches get", [ $row ], $found[$name]);
			}
			$root = (string) $wire->config->rootPageID;
			$this->command($name, [ 'get', $root, '--fields=id' ], 1);
			$this->command($name, [ 'info', "id=$root" ], 1);
			$this->command($name, [ 'children', $id ], 1);
			$outside = $this->command($name, [ 'find', "id=$root, include=all", '--fields=id' ]);
			$this->check("$name stays scoped with include=all", [], $outside[$name]);
		}

		$guest = $wire->users->getGuestUser();
		$pass = $wire->fields->get('pass');
		foreach([ 'users', 'pages' ] as $name) {
			foreach([ [], [ '--formatted' ] ] as $options) {
				$get = array_merge([ 'get', (string) $guest->id ], $options);
				$find = array_merge([ 'find', "id=$guest->id, include=all" ], $options);
				$row = $this->command($name, $get);
				$this->check("$name get omits password", false, array_key_exists('pass', $row));
				$this->check("$name get retains other fields", true, array_key_exists('roles', $row));
				$result = $this->command($name, $find);
				$this->check("$name find omits password", false, array_key_exists('pass', $result[$name][0]));
				$this->command($name, array_merge($get, [ '--fields=id,pass' ]), 1);
				$this->command($name, array_merge($find, [ '--fields=pass' ]), 1);
			}
			foreach([ 'pass.data', 'parent.pass', 'roles.pass', (string) $pass->id ] as $field) {
				$this->command($name, [ 'get', (string) $guest->id, "--fields=$field" ], 1);
			}
		}
		
		$tfa = $wire->fields->get(Tfa::userFieldName);
		if($tfa) {
			foreach([ 'users', 'pages' ] as $name) {
				foreach([ [], [ '--formatted' ] ] as $options) {
					$row = $this->command($name, array_merge([ 'get', (string) $guest->id ], $options));
					$this->check("$name get omits two-factor field", false, array_key_exists($tfa->name, $row));
					$this->check("$name get without two-factor field retains others", true, array_key_exists('roles', $row));
				}
				foreach([ $tfa->name, "$tfa->name.*", "$tfa->name.settings", "roles.$tfa->name", (string) $tfa->id ] as $field) {
					$this->command($name, [ 'get', (string) $guest->id, "--fields=id,$field" ], 1);
				}
				$info = $this->command($name, [ 'info', (string) $guest->id ]);
				$this->check("$name info omits two-factor field name", false, in_array($tfa->name, $info['fields'], true));
			}
			$raw = $wire->pages->findRaw("id=$guest->id, include=all", [], [ 'excludePasswordFields' => true ]);
			$raw = reset($raw);
			$this->check('findRaw excludePasswordFields omits two-factor field', false, array_key_exists($tfa->name, $raw));
			$this->check('findRaw excludePasswordFields omits password field', false, array_key_exists('pass', $raw));
		}
	}

	/**
	 * Get the CLI handler for the pages, users, roles or permissions command
	 *
	 * @param string $name
	 * @return PagesCli
	 *
	 */
	protected function cli($name) {
		$class = __NAMESPACE__ . '\\' . ucfirst($name) . 'Cli';
		return $this->wire(new $class());
	}

	protected function command($name, array $args, $expected = 0) {
		$args[] = '--json';
		ob_start();
		try {
			$status = $this->cli($name)->executeCli($args);
		} finally {
			$output = ob_get_clean();
		}
		$this->check("$name " . implode(' ', $args), $expected, $status);
		$data = json_decode($output, true);
		$this->check('Valid JSON', JSON_ERROR_NONE, json_last_error());
		if($expected) $this->check('JSON error', 'error', $data['status']);
		return $data;
	}
}
