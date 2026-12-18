<?php namespace ProcessWire;

/**
 * Schema files support for templates
 *
 * Converts a template to and from the data held in its schema file. The file data is the
 * template's stored row (`Template::getTableData()`) with IDs converted to names and paths,
 * without the settings that have their default value, and with the fields of the template's
 * fieldgroup and their contexts.
 *
 * A fieldgroup has no file of its own. Its fields are in the file of the template that has
 * the same name. A template that uses another template's fieldgroup names it in `fieldgroup`.
 *
 * EXPERIMENTAL: part of the schema files feature, which may still change between versions.
 *
 * #pw-internal
 *
 * ProcessWire 3.x, Copyright 2026 by Ryan Cramer
 * https://processwire.com
 *
 * @method array getReferences(Template $template)
 * @method array getLocalKeys(Template $template)
 * @method string getUnsupportedReason(Template $template)
 *
 * @since 3.0.279
 *
 */
class SchemaFilesTemplates extends SchemaFilesItems {

	/**
	 * Flags that are runtime state and never part of a schema file
	 *
	 * @var int
	 *
	 */
	protected $runtimeFlags = Template::flagSystemOverride;

	/**
	 * Schema file keys that are not settings stored with the template
	 *
	 * @var array
	 *
	 */
	protected $fileKeys = [ 'uid', 'name', 'flags', 'cache_time', 'fieldgroup', 'fields', 'fieldContexts' ];

	/**
	 * @var array|null Default value of each template setting
	 *
	 */
	protected $defaults = null;

	/**
	 * @return string
	 *
	 */
	public function kind() {
		return 'template';
	}

	/**
	 * @return string
	 *
	 */
	public function dir() {
		return 'templates';
	}

	/**
	 * @return string
	 *
	 */
	protected function prefix() {
		return 't';
	}

	/**
	 * @return array
	 *
	 */
	public function getAll() {
		$items = [];
		foreach($this->wire()->templates as $template) $items[] = $template;
		return $items;
	}

	/**
	 * @param int|string $key
	 * @return Template|null
	 *
	 */
	public function getItem($key) {
		$template = $this->wire()->templates->get($key);
		return $template instanceof Template ? $template : null;
	}

	/**
	 * Is the given template a system template?
	 *
	 * @param Template $item
	 * @return bool
	 *
	 */
	public function isSystem($item) {
		return (bool) ($item->flags & Template::flagSystem);
	}

	/**
	 * @param Template $item
	 *
	 */
	protected function save($item) {
		$this->wire()->templates->save($item);
	}

	/**
	 * The template a Repeater or FieldsetPage field generates belongs to that field's file,
	 * and so does the template for the custom fields of a File or Image field
	 *
	 * @param Template $item
	 * @return bool
	 *
	 */
	public function isListed($item) {
		if($this->isSystem($item) && strpos($item->name, 'repeater_') === 0) return false;
		return $this->schemaFiles->getTemplateOwner($item) === null;
	}

	/**
	 * Why can't the given template be managed by schema files?
	 *
	 * @param Template $template
	 * @return string Blank if it can be managed
	 *
	 */
	public function ___getUnsupportedReason($template) {
		if($template->name === 'admin') return 'the admin template is not managed';
		return '';
	}

	/**
	 * Get the settings of the given template that refer to something by ID
	 *
	 * Not included are those with a form of their own: sortfield, rolesPermissions and redirectLogin.
	 *
	 * @param Template $template
	 * @return array Kind of reference ('template', 'field', 'role' or 'page') indexed by setting name
	 *
	 */
	public function ___getReferences(Template $template) {
		return [
			'roles' => 'role', 'editRoles' => 'role', 'addRoles' => 'role', 'createRoles' => 'role',
			'parentTemplates' => 'template', 'childTemplates' => 'template',
			'connectedFieldID' => 'field',
			'cacheExpirePages' => 'page',
		];
	}

	/**
	 * Get the settings of the given template that describe only this installation
	 *
	 * These are never written to a schema file, and apply leaves them as they are.
	 *
	 * @param Template $template
	 * @return array
	 *
	 */
	public function ___getLocalKeys(Template $template) {
		return [
			'modified', // time the template or its file last changed here
			'ns', // namespace found in the template file
			'childrenTemplatesID', // deprecated
		];
	}

	/**
	 * Get the default value of each template setting
	 *
	 * @return array
	 *
	 */
	protected function defaults() {
		if($this->defaults === null) {
			$template = new Template();
			$this->wire($template);
			$this->defaults = $template->getArray();
		}
		return $this->defaults;
	}

	/**
	 * Remove the settings that have their default value
	 *
	 * Templates stores `slashUrls` and `compile` whatever their value, and a hand-written file
	 * may spell out other defaults. A file may also have an empty `fieldContexts`.
	 *
	 * @param array $data Template settings, stored or from a schema file
	 * @return array
	 *
	 */
	public function withoutDefaults(array $data) {
		foreach($this->defaults() as $key => $default) {
			if(!array_key_exists($key, $data) || in_array($key, $this->fileKeys, true)) continue;
			$value = $data[$key];
			$empty = $value === null || $value === '' || $value === 0 || $value === '0' || $value === [] || $value === false;
			$emptyDefault = $default === null || $default === '' || $default === 0 || $default === [];
			if(($empty && $emptyDefault) || (!is_array($value) && !$emptyDefault && (string) $value === (string) $default)) unset($data[$key]);
		}
		if(isset($data['fieldContexts']) && $data['fieldContexts'] === []) unset($data['fieldContexts']);
		if(isset($data['fieldgroup'], $data['name']) && $data['fieldgroup'] === $data['name']) unset($data['fieldgroup']);
		if(array_key_exists('cache_time', $data) && !(int) $data['cache_time']) unset($data['cache_time']);
		return $data;
	}

	/**
	 * Get the data stored for a template, as it would be read back from the database
	 *
	 * @param Template $template
	 * @return array
	 *
	 */
	protected function storedData(Template $template) {
		$row = $template->getTableData();
		$data = $row['data'];
		foreach($data as $key => $value) {
			// runtime settings begin with an underscore
			if(strpos($key, '_') === 0) unset($data[$key]);
		}
		// encoded the same way as Templates::encodeData()
		$data = wireDecodeJSON(wireEncodeJSON($data, [ 'slashUrls', 'compile' ]));
		return is_array($data) ? $data : [];
	}

	/**
	 * Does the given template's file hold the fields of its fieldgroup?
	 *
	 * It does when the fieldgroup has the template's name. A fieldgroup that has the name of
	 * none of the templates using it belongs to the first of them by name.
	 *
	 * @param Template $template
	 * @return bool
	 *
	 */
	public function ownsFieldgroup(Template $template) {
		$fieldgroup = $template->fieldgroup;
		if(!$fieldgroup) return false;
		if($fieldgroup->name === $template->name) return true;
		$names = [];
		foreach($fieldgroup->getTemplates() as $t) {
			if($t->name === $fieldgroup->name) return false;
			$names[] = $t->name;
		}
		sort($names, SORT_STRING);
		return count($names) && $names[0] === $template->name;
	}

	/**
	 * Get the schema file data for the given template
	 *
	 * @param Template $template
	 * @return array
	 *
	 */
	public function export($template) {

		$data = $this->storedData($template);
		unset($data['uid']);
		foreach($this->getLocalKeys($template) as $key) unset($data[$key]);

		if(!empty($data['sortfield'])) {
			$data['sortfield'] = $this->wire()->pages->sortfields()->decode($data['sortfield'], '');
		}
		if(isset($data['rolesPermissions'])) {
			$data['rolesPermissions'] = $this->rolesPermissions($data['rolesPermissions'], true);
		}
		if(isset($data['redirectLogin']) && is_int($data['redirectLogin']) && $data['redirectLogin'] > 1) {
			// an integer above 1 is a page ID, where a string is a URL
			$page = $this->wire()->pages->get($data['redirectLogin']);
			if($page->id) $data['redirectLogin'] = [ 'page' => $this->schemaFiles->references()->toPortable([ 'p' => $page->id ], [ 'p' => 'page' ])['p'] ];
		}

		$data = $this->schemaFiles->references()->toPortable($data, $this->getReferences($template));
		$data = $this->withoutDefaults($data);

		$head = [
			'uid' => $this->uid($template),
			'name' => $template->name,
			'flags' => (int) $template->flags & ~$this->runtimeFlags,
		];
		if((int) $template->cache_time) $head['cache_time'] = (int) $template->cache_time;

		$fieldgroup = $template->fieldgroup;
		if($fieldgroup) {
			if($fieldgroup->name !== $template->name) $head['fieldgroup'] = $fieldgroup->name;
			if($this->ownsFieldgroup($template)) {
				list($names, $contexts) = $this->schemaFiles->fields()->exportFieldgroup($fieldgroup);
				$head['fields'] = $names;
				if(count($contexts)) $head['fieldContexts'] = $contexts;
			}
		}

		foreach($head as $key => $value) unset($data[$key]);

		return $this->schemaFiles->file()->orderKeys($head + $data);
	}

	/**
	 * Convert permission overrides by role between their stored and schema file forms
	 *
	 * Stored: `[ role ID => [ permission ID, or negative permission ID to revoke ] ]`.
	 * In a file: `[ role name => [ permission name, or -name to revoke ] ]`.
	 *
	 * @param mixed $value
	 * @param bool $portable True to convert IDs to names, false for the reverse
	 * @param array $unresolved Populated with a description of each name that could not be found
	 * @return array
	 *
	 */
	protected function rolesPermissions($value, $portable, array &$unresolved = []) {
		$roles = $this->wire()->roles;
		$permissions = $this->wire()->permissions;
		$result = [];
		if(!is_array($value)) return $result;
		foreach($value as $roleKey => $items) {
			$role = $roles->get($portable ? (int) $roleKey : 'name=' . $this->wire()->sanitizer->pageName($roleKey));
			if(!$role->id) {
				if(!$portable) $unresolved[] = "rolesPermissions: role \"$roleKey\" not found";
				continue;
			}
			$converted = [];
			foreach(is_array($items) ? $items : [] as $item) {
				$item = (string) $item;
				$revoke = strpos($item, '-') === 0;
				$key = ltrim($item, '-');
				$permission = $permissions->get($portable ? (int) $key : 'name=' . $this->wire()->sanitizer->pageName($key));
				if(!$permission->id) {
					if(!$portable) $unresolved[] = "rolesPermissions: permission \"$key\" not found";
					continue;
				}
				if($portable) {
					$converted[] = ($revoke ? '-' : '') . $permission->name;
				} else {
					$converted[] = $revoke ? "-$permission->id" : (string) $permission->id;
				}
			}
			if(count($converted)) $result[$portable ? $role->name : (int) $role->id] = $converted;
		}
		return $result;
	}

	/**
	 * Check that the given schema file data can be applied, without changing anything
	 *
	 * @param array $data Data from a schema file
	 * @param Template|null $template Existing template, or null if apply would create one
	 * @param array $options
	 *  - `allowDestructive` (bool): Allow changes that remove page data, such as removing a field that has values (default=false)
	 *  - `pendingFields` (array): Names of fields that have a schema file, accepted though they do not exist yet
	 *  - `pendingTemplates` (array): Names of templates that have a schema file, likewise
	 *  - `pendingFieldgroups` (array): Names of fieldgroups that a template file would create
	 * @return array The template (unsaved if new), its settings converted for storage, the fieldgroup
	 *   to use or its name if it does not exist yet, and the plan for its fields or null if this
	 *   template's file does not hold them: `[ Template, array, Fieldgroup|string, array|null ]`
	 * @throws WireException if the data cannot be applied, with the reason as the message
	 *
	 */
	public function check(array $data, $template = null, array $options = []) {

		$templates = $this->wire()->templates;
		$fieldgroups = $this->wire()->fieldgroups;
		$name = isset($data['name']) ? (string) $data['name'] : '';
		$uid = isset($data['uid']) ? (string) $data['uid'] : '';
		$pending = $this->pending($options);

		if($name === '') throw new WireException('"name" is required');
		if($this->wire()->sanitizer->templateName($name) !== $name) throw new WireException("\"$name\" is not a valid template name");

		if($template) {
			if($template->name !== $name) {
				if($this->isSystem($template)) throw new WireException('a system template cannot be renamed');
				if($templates->get($name)) throw new WireException("cannot rename to \"$name\" because that name is in use");
			}
		} else {
			if($this->isSystemUid($uid)) throw new WireException('system templates are not created by apply');
			$template = new Template();
			$this->wire($template);
			$template->name = $name;
		}

		$reason = $this->getUnsupportedReason($template);
		if($reason !== '') throw new WireException($reason);

		$new = $this->withoutDefaults($data);
		foreach($this->fileKeys as $key) unset($new[$key]);
		foreach($this->getLocalKeys($template) as $key) unset($new[$key]);

		$unresolved = [];

		if(isset($new['sortfield']) && is_string($new['sortfield']) && $new['sortfield'] !== '') {
			$reverse = strpos($new['sortfield'], '-') === 0 ? '-' : '';
			$sortName = ltrim($new['sortfield'], '-');
			if(!$this->wire()->fields->isNative($sortName)) {
				$id = $this->schemaFiles->references()->getId('field', $sortName);
				if($id) {
					$new['sortfield'] = $reverse === '' ? $id : "-$id";
				} else if(!in_array($sortName, $pending['field'], true)) {
					$unresolved[] = "sortfield: field \"$sortName\" not found";
				}
			}
		}

		if(isset($new['rolesPermissions'])) {
			$new['rolesPermissions'] = $this->rolesPermissions($new['rolesPermissions'], false, $unresolved);
		}

		if(isset($new['redirectLogin']) && is_array($new['redirectLogin'])) {
			$path = isset($new['redirectLogin']['page']) ? (string) $new['redirectLogin']['page'] : '';
			$missing = [];
			$stored = $this->schemaFiles->references()->toStored([ 'p' => $path ], [ 'p' => 'page' ], $missing);
			if(count($missing) || !is_int($stored['p'])) {
				$unresolved[] = "redirectLogin: page \"$path\" not found";
			} else {
				$new['redirectLogin'] = $stored['p'];
			}
		}

		$new = $this->schemaFiles->references()->toStored($new, $this->getReferences($template), $unresolved, $pending);
		if(count($unresolved)) throw new WireException('unresolved: ' . implode('; ', $unresolved));

		// the fieldgroup: its own unless the file names another
		$fieldgroupName = isset($data['fieldgroup']) && $data['fieldgroup'] !== '' ? (string) $data['fieldgroup'] : $name;
		$current = $template->id ? $template->fieldgroup : null;
		if($current && $fieldgroupName === $name && $current->name === $template->name) {
			$fieldgroup = $current; // follows the template when it is renamed
		} else {
			$fieldgroup = $fieldgroups->get($fieldgroupName);
		}
		$hasFields = array_key_exists('fields', $data);

		if(!$fieldgroup) {
			$pending = isset($options['pendingFieldgroups']) ? (array) $options['pendingFieldgroups'] : [];
			if($fieldgroupName !== $name && !$hasFields && !in_array($fieldgroupName, $pending, true)) {
				throw new WireException("unresolved: fieldgroup \"$fieldgroupName\" not found");
			}
			$fieldgroup = $fieldgroupName;
		} else if($current && $current->id !== $fieldgroup->id && empty($options['allowDestructive']) && $templates->getNumPages($template) > 0) {
			throw new WireException(
				"would change the fieldgroup from \"$current->name\" to \"$fieldgroup->name\" and remove the values of the fields " .
				"that are not in it (allow destructive changes to proceed)"
			);
		}

		$plan = null;
		if($hasFields) {
			$plan = $this->schemaFiles->fields()->planFieldgroup(
				$fieldgroup instanceof Fieldgroup ? $fieldgroup : null,
				$data['fields'],
				isset($data['fieldContexts']) ? $data['fieldContexts'] : [],
				$options
			);
		} else if(isset($data['fieldContexts']) && count((array) $data['fieldContexts'])) {
			throw new WireException('fieldContexts needs "fields" in the same file');
		}

		return [ $template, $new, $fieldgroup, $plan ];
	}

	/**
	 * Create a template that has only its name, uid and fieldgroup
	 *
	 * Apply does this for every new template before anything else, so that fields and other
	 * templates can refer to it, whatever the order they are applied in.
	 *
	 * @param array $data Data from a schema file
	 * @return Template
	 * @throws WireException
	 *
	 */
	public function createShell(array $data) {
		$name = isset($data['name']) ? (string) $data['name'] : '';
		$uid = isset($data['uid']) ? (string) $data['uid'] : '';
		if($name === '' || $this->wire()->sanitizer->templateName($name) !== $name) throw new WireException("\"$name\" is not a valid template name");
		if($this->isSystemUid($uid)) throw new WireException('system templates are not created by apply');
		if($this->wire()->templates->get($name)) throw new WireException("a template named \"$name\" exists");
		$template = new Template();
		$this->wire($template);
		$template->name = $name;
		$template->fieldgroup = $this->getFieldgroup(isset($data['fieldgroup']) && $data['fieldgroup'] !== '' ? (string) $data['fieldgroup'] : $name);
		$this->reset();
		$template->set('uid', $uid === '' || $this->getByUid($uid) ? $this->newUid() : $uid);
		$this->wire()->templates->save($template);
		$this->reset();
		return $template;
	}

	/**
	 * Get the fieldgroup that has the given name, creating it if there is none
	 *
	 * @param string $name
	 * @return Fieldgroup
	 *
	 */
	protected function getFieldgroup($name) {
		$fieldgroups = $this->wire()->fieldgroups;
		$fieldgroup = $fieldgroups->get($name);
		if($fieldgroup) return $fieldgroup;
		$fieldgroup = new Fieldgroup();
		$this->wire($fieldgroup);
		$fieldgroup->name = $name;
		$fieldgroups->save($fieldgroup);
		return $fieldgroup;
	}

	/**
	 * Make a template match the given schema file data, creating the template if there is none
	 *
	 * @param array $data Data from a schema file
	 * @param Template|null $template Existing template, or null to create one
	 * @param array $options See check()
	 * @return Template
	 * @throws WireException if the data cannot be applied, with the reason as the message
	 *
	 */
	public function apply(array $data, $template = null, array $options = []) {

		// everything the data refers to has to exist by now
		unset($options['pendingFields'], $options['pendingTemplates'], $options['pendingFieldgroups']);

		$this->check($data, $template, $options);
		if(!$template) $template = $this->createShell($data);

		$templates = $this->wire()->templates;
		$name = (string) $data['name'];
		$uid = isset($data['uid']) ? (string) $data['uid'] : '';

		if($template->name !== $name) $templates->rename($template, $name);

		// checked again now that the template exists under its name
		list(, $new, $fieldgroup, $plan) = $this->check($data, $template, $options);

		if(!$fieldgroup instanceof Fieldgroup) $fieldgroup = $this->getFieldgroup($fieldgroup);
		if($template->fieldgroup->id !== $fieldgroup->id) $template->fieldgroup = $fieldgroup;

		$keep = array_merge($this->getLocalKeys($template), [ 'uid' ]);
		$stored = $this->storedData($template);
		$defaults = $this->defaults();

		foreach($defaults as $key => $default) {
			if(in_array($key, $keep, true) || array_key_exists($key, $new)) continue;
			// not in the file: back to its default, if it has another value now
			if(array_key_exists($key, $stored) && $this->withoutDefaults([ $key => $stored[$key] ]) !== []) $template->set($key, $default);
		}
		foreach(array_keys($stored) as $key) {
			if(array_key_exists($key, $defaults) || array_key_exists($key, $new) || in_array($key, $keep, true)) continue;
			$template->remove($key);
		}
		foreach($new as $key => $value) {
			if(in_array($key, $keep, true)) continue;
			if(array_key_exists($key, $stored) && $stored[$key] === $value) continue;
			$template->set($key, $value);
		}

		if(!$this->isSystem($template)) {
			if(isset($data['flags'])) {
				$flags = ((int) $data['flags'] & ~$this->runtimeFlags) | ((int) $template->flags & $this->runtimeFlags);
				if($flags !== (int) $template->flags) $template->flags = $flags;
			}
			$this->reset();
			$owner = $this->getByUid($uid);
			if($uid === '' || ($owner && $owner->id !== $template->id)) $uid = $this->needsUid($template) ? $this->newUid() : $this->uid($template);
			if($template->get('uid') !== $uid) $template->set('uid', $uid);
		}

		$cacheTime = isset($data['cache_time']) ? (int) $data['cache_time'] : 0;
		if((int) $template->cache_time !== $cacheTime) $template->cache_time = $cacheTime;

		$templates->save($template);
		$this->reset();

		if($plan !== null) $this->schemaFiles->fields()->applyFieldgroup($template->fieldgroup, $plan);

		return $template;
	}
}
