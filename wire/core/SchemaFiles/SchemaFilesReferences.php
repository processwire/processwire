<?php namespace ProcessWire;

/**
 * Converts references in stored settings between IDs and their portable forms
 *
 * A stored setting that refers to a template, field, role or page holds an ID, which differs
 * between installations. In a schema file it is a name (template, field, role) or a path (page).
 * Settings for a language (`label1012`) are keyed by language name in a file (`label.de`).
 *
 * EXPERIMENTAL: part of the schema files feature, which may still change between versions.
 *
 * #pw-internal
 *
 * ProcessWire 3.x, Copyright 2026 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.279
 *
 */
class SchemaFilesReferences extends Wire {

	/**
	 * Names that items are about to be renamed to: `[ kind => [ new name => ID of the item ] ]`
	 *
	 * @var array
	 *
	 */
	protected static $aliases = [];

	/**
	 * Set the names that fields and templates are about to be renamed to
	 *
	 * While apply runs, a file may refer to an item by the name it gets from a rename that
	 * was not made yet. Such a name finds the item under its present name.
	 *
	 * @param array $aliases `[ 'field' => [ new name => ID ], 'template' => [ new name => ID ] ]`, or empty for none
	 *
	 */
	public function setAliases(array $aliases) {
		self::$aliases = $aliases;
	}

	/**
	 * Get the ID of the field or template that a schema file refers to by the given name
	 *
	 * @param string $kind 'field' or 'template'
	 * @param string $name
	 * @return int 0 if not found
	 *
	 */
	public function getId($kind, $name) {
		return $this->nameToId($kind, (string) $name);
	}

	/**
	 * Convert the values named in $map from IDs to portable form
	 *
	 * An ID that matches nothing is left as it is.
	 *
	 * @param array $data Stored data
	 * @param array $map Kind of reference indexed by key: 'template', 'field', 'role' or 'page'
	 * @return array
	 *
	 */
	public function toPortable(array $data, array $map) {
		$languages = $this->wire()->languages;
		if($languages) $languages->setDefault();
		foreach($map as $key => $kind) {
			if(!array_key_exists($key, $data)) continue;
			$data[$key] = $this->convert($kind, $data[$key], true);
		}
		if($languages) $languages->unsetDefault();
		return $this->languageKeys($data, true);
	}

	/**
	 * Convert the values named in $map from portable form to IDs
	 *
	 * @param array $data Data from a schema file
	 * @param array $map Kind of reference indexed by key
	 * @param array $unresolved Populated with a description of each reference that could not be found
	 * @param array $pending Names that are about to exist and so are not reported, indexed by kind of reference
	 * @return array
	 *
	 */
	public function toStored(array $data, array $map, array &$unresolved, array $pending = []) {
		$data = $this->languageKeys($data, false, $unresolved);
		foreach($map as $key => $kind) {
			if(!array_key_exists($key, $data)) continue;
			$missing = [];
			$data[$key] = $this->convert($kind, $data[$key], false, $missing);
			foreach($missing as $value) {
				if(isset($pending[$kind]) && in_array($value, $pending[$kind], true)) continue;
				$unresolved[] = "$key: $kind \"$value\" not found";
			}
		}
		return $data;
	}

	/**
	 * Convert one value, or each value of an array
	 *
	 * @param string $kind
	 * @param mixed $value
	 * @param bool $portable True to convert IDs to names/paths, false for the reverse
	 * @param array $missing Populated with portable values that could not be found
	 * @return mixed
	 *
	 */
	protected function convert($kind, $value, $portable, array &$missing = []) {
		if($portable && $kind === 'page' && is_string($value) && strpos($value, '|')) {
			$value = explode('|', $value);
		}
		if(is_array($value)) {
			foreach($value as $k => $v) $value[$k] = $this->convert($kind, $v, $portable, $missing);
			return $value;
		}
		$isId = is_int($value) || (is_string($value) && ctype_digit($value));
		if($portable) {
			if(!$isId || !(int) $value) return $value;
			$name = $this->idToName($kind, (int) $value);
			return $name === '' ? $value : $name;
		}
		if($isId || !is_string($value) || $value === '') return $value;
		$id = $this->nameToId($kind, $value);
		if($id) return $id;
		$missing[] = $value;
		return $value;
	}

	/**
	 * Get the name (or path) for the given ID
	 *
	 * @param string $kind
	 * @param int $id
	 * @return string Blank if not found
	 *
	 */
	protected function idToName($kind, $id) {
		if($kind === 'template') {
			$item = $this->wire()->templates->get($id);
			return $item ? $item->name : '';
		} else if($kind === 'field') {
			$item = $this->wire()->fields->get($id);
			return $item ? $item->name : '';
		} else if($kind === 'role') {
			$item = $this->wire()->roles->get($id);
			return $item && $item->id ? $item->name : '';
		} else if($kind === 'page') {
			$item = $this->wire()->pages->get($id);
			return $item->id ? $item->path : '';
		}
		return '';
	}

	/**
	 * Get the ID for the given name (or path)
	 *
	 * @param string $kind
	 * @param string $name
	 * @return int 0 if not found
	 *
	 */
	protected function nameToId($kind, $name) {
		if(isset(self::$aliases[$kind][$name])) return (int) self::$aliases[$kind][$name];
		if($kind === 'template') {
			$item = $this->wire()->templates->get($name);
			return $item ? (int) $item->id : 0;
		} else if($kind === 'field') {
			$item = $this->wire()->fields->get($name);
			return $item ? (int) $item->id : 0;
		} else if($kind === 'role') {
			$item = $this->wire()->roles->get($name);
			return $item && $item->id ? (int) $item->id : 0;
		} else if($kind === 'page') {
			if(strpos($name, '/') !== 0) return 0;
			$languages = $this->wire()->languages;
			if($languages) $languages->setDefault();
			// by path rather than by selector, which depends on the PagePaths index when that module is installed,
			// and the whole path only: by default the last segment alone can match a page elsewhere
			$options = [ 'useHistory' => false, 'allowPartial' => false, 'allowUrl' => false ];
			$id = (int) $this->wire()->pages->getByPath($name, $options)->id;
			if($languages) $languages->unsetDefault();
			return $id;
		}
		return 0;
	}

	/**
	 * Convert language-specific keys between `key1012` (stored) and `key.de` (portable)
	 *
	 * @param array $data
	 * @param bool $portable True to convert IDs to names, false for the reverse
	 * @param array $unresolved Populated with keys whose language could not be found
	 * @return array
	 *
	 */
	protected function languageKeys(array $data, $portable, array &$unresolved = []) {
		$languages = $this->wire()->languages;
		$names = [];
		if($languages) {
			foreach($languages as $language) {
				if(!$language->isDefault()) $names[(int) $language->id] = $language->name;
			}
		}
		$result = [];
		foreach($data as $key => $value) {
			$newKey = $key;
			if($portable) {
				if(count($names) && preg_match('/^(.*\D)(\d+)$/', (string) $key, $m) && isset($names[(int) $m[2]])) {
					$newKey = $m[1] . '.' . $names[(int) $m[2]];
				}
			} else if(is_string($key) && strpos($key, '.')) {
				list($base, $name) = explode('.', $key, 2);
				$id = array_search($name, $names, true);
				if($id === false) {
					$unresolved[] = "$key: language \"$name\" not found";
				} else {
					$newKey = $base . $id;
				}
			}
			$result[$newKey] = $value;
		}
		return $result;
	}
}
