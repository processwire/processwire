<?php namespace ProcessWire;

/**
 * Reads and writes schema files
 *
 * A schema file is a PHP file that returns one array of plain values: strings, numbers,
 * booleans, null and arrays of those. It holds no expressions, so that it can be read
 * without executing it and so that a file written back by ProcessWire is the same as
 * the one that was read.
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
class SchemaFilesFile extends Wire {

	/**
	 * Keys that come first in a file, in this order
	 *
	 * A key also matches when followed by a dot, i.e. 'label.de' sorts with 'label'.
	 *
	 * @var array
	 *
	 */
	protected $firstKeys = [
		'uid', 'name', 'type', 'label', 'description', 'notes', 'flags', 'cache_time',
		'fieldgroup', 'fields', 'repeaterFields', 'fieldContexts',
	];

	/**
	 * Put the keys of a schema item in their canonical order
	 *
	 * @param array $data
	 * @return array
	 *
	 */
	public function orderKeys(array $data) {
		$groups = [];
		$rest = [];
		foreach($data as $key => $value) {
			$base = is_string($key) && strpos($key, '.') ? substr($key, 0, strpos($key, '.')) : $key;
			$n = array_search($base, $this->firstKeys, true);
			if($n === false) {
				$rest[$key] = $value;
			} else {
				$groups[$n][$key] = $value;
			}
		}
		ksort($groups);
		ksort($rest, SORT_STRING);
		$ordered = [];
		foreach($groups as $group) {
			ksort($group, SORT_STRING);
			foreach($group as $key => $value) $ordered[$key] = $value;
		}
		foreach($rest as $key => $value) $ordered[$key] = $value;
		return $ordered;
	}

	/**
	 * Render the contents of a schema file
	 *
	 * @param array $data
	 * @param string $comment Single line comment placed above the array
	 * @return string
	 *
	 */
	public function render(array $data, $comment = '') {
		$out = "<?php namespace ProcessWire;\n";
		$comment = trim(str_replace([ "\r", "\n", '?>' ], ' ', (string) $comment));
		if(strlen($comment)) $out .= "// $comment\n";
		return $out . 'return ' . $this->renderValue($this->orderKeys($data), 0) . ";\n";
	}

	/**
	 * Render one value as PHP
	 *
	 * @param mixed $value
	 * @param int $depth
	 * @return string
	 * @throws WireException if the value is not one a schema file can hold
	 *
	 */
	protected function renderValue($value, $depth) {
		if($value === null) return 'null';
		if(is_bool($value)) return $value ? 'true' : 'false';
		if(is_int($value)) return (string) $value;
		if(is_float($value)) {
			if(!is_finite($value)) throw new WireException('Schema files cannot hold INF or NAN');
			$str = json_encode($value);
			return preg_match('/[.eE]/', $str) ? $str : "$str.0";
		}
		if(is_string($value)) return "'" . str_replace([ '\\', "'" ], [ '\\\\', "\\'" ], $value) . "'";
		if(!is_array($value)) throw new WireException('Schema files cannot hold a value of type ' . gettype($value));
		if(!count($value)) return '[]';
		$isList = array_keys($value) === range(0, count($value) - 1);
		$tabs = str_repeat("\t", $depth + 1);
		$out = "[\n";
		foreach($value as $key => $item) {
			$out .= $tabs;
			if(!$isList) $out .= (is_int($key) ? $key : $this->renderValue((string) $key, 0)) . ' => ';
			$out .= $this->renderValue($item, $depth + 1) . ",\n";
		}
		return $out . str_repeat("\t", $depth) . ']';
	}

	/**
	 * Write a schema file, replacing any existing one
	 *
	 * The file is written to a temporary file first and then renamed into place.
	 *
	 * @param string $file
	 * @param array $data
	 * @param string $comment
	 * @return bool True if the file was written, false if it already had these contents
	 * @throws WireException if the file cannot be written
	 *
	 */
	public function write($file, array $data, $comment = '') {
		$contents = $this->render($data, $comment);
		if(is_file($file) && file_get_contents($file) === $contents) return false;
		$files = $this->wire()->files;
		$dir = dirname($file);
		if(!is_dir($dir) && !$files->mkdir($dir, true)) {
			throw new WireException("Unable to create schema directory: $dir");
		}
		$tmp = $file . '.' . getmypid() . '.tmp';
		if(!is_writable($dir) || file_put_contents($tmp, $contents, LOCK_EX) === false) {
			throw new WireException("Unable to write schema file: $file");
		}
		$files->chmod($tmp);
		if(!rename($tmp, $file)) {
			$files->unlink($tmp);
			throw new WireException("Unable to write schema file: $file");
		}
		return true;
	}

	/**
	 * Read a schema file
	 *
	 * The file is parsed, not executed.
	 *
	 * @param string $file
	 * @return array
	 * @throws WireException if the file cannot be read or holds anything other than an array of plain values
	 *
	 */
	public function read($file) {
		$contents = is_file($file) ? file_get_contents($file) : false;
		if($contents === false) throw new WireException("Unable to read schema file: $file");
		try {
			return $this->parse($contents);
		} catch(WireException $e) {
			throw new WireException(basename($file) . ': ' . $e->getMessage());
		}
	}

	/**
	 * Parse the contents of a schema file
	 *
	 * @param string $contents
	 * @return array
	 * @throws WireException
	 *
	 */
	public function parse($contents) {
		$tokens = [];
		foreach(token_get_all((string) $contents) as $token) {
			if(is_array($token)) {
				if(in_array($token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true)) continue;
				$tokens[] = $token;
			} else {
				$tokens[] = [ 0, $token, 0 ];
			}
		}
		$n = 0;
		if(!isset($tokens[$n]) || $tokens[$n][0] !== T_OPEN_TAG) throw new WireException('File must begin with <?php');
		$n++;
		if(isset($tokens[$n]) && $tokens[$n][0] === T_NAMESPACE) {
			$n += 2; // namespace and its name
			$this->expect($tokens, $n, ';');
		}
		if(!isset($tokens[$n]) || $tokens[$n][0] !== T_RETURN) throw new WireException('Expected "return" of one array');
		$n++;
		$value = $this->parseValue($tokens, $n);
		if(!is_array($value)) throw new WireException('File must return an array');
		$this->expect($tokens, $n, ';');
		if(isset($tokens[$n]) && $tokens[$n][0] === T_CLOSE_TAG) $n++;
		if(isset($tokens[$n])) throw new WireException('Unexpected content after the array' . $this->at($tokens[$n]));
		return $value;
	}

	/**
	 * Require the given single character token and move past it
	 *
	 * @param array $tokens
	 * @param int $n
	 * @param string $char
	 * @throws WireException
	 *
	 */
	protected function expect(array $tokens, &$n, $char) {
		if(!isset($tokens[$n]) || $tokens[$n][0] !== 0 || $tokens[$n][1] !== $char) {
			throw new WireException("Expected \"$char\"" . (isset($tokens[$n]) ? $this->at($tokens[$n]) : ' at end of file'));
		}
		$n++;
	}

	/**
	 * Describe where a token is, for error messages
	 *
	 * @param array $token
	 * @return string
	 *
	 */
	protected function at(array $token) {
		$text = strlen($token[1]) > 30 ? substr($token[1], 0, 30) . '…' : $token[1];
		return " at \"$text\"" . ($token[2] ? " on line $token[2]" : '');
	}

	/**
	 * Parse one value starting at token $n
	 *
	 * @param array $tokens
	 * @param int $n
	 * @return mixed
	 * @throws WireException
	 *
	 */
	protected function parseValue(array $tokens, &$n) {
		if(!isset($tokens[$n])) throw new WireException('Unexpected end of file');
		list($id, $text) = $tokens[$n];

		if($id === 0 && $text === '[') {
			$n++;
			$array = [];
			while(true) {
				if(!isset($tokens[$n])) throw new WireException('Array is not closed');
				if($tokens[$n][0] === 0 && $tokens[$n][1] === ']') break;
				$value = $this->parseValue($tokens, $n);
				if(isset($tokens[$n]) && $tokens[$n][0] === T_DOUBLE_ARROW) {
					if(!is_string($value) && !is_int($value)) throw new WireException('Array key must be a string or integer' . $this->at($tokens[$n]));
					$n++;
					$key = $value;
					if(array_key_exists($key, $array)) throw new WireException("Duplicate array key \"$key\"");
					$array[$key] = $this->parseValue($tokens, $n);
				} else {
					$array[] = $value;
				}
				if(isset($tokens[$n]) && $tokens[$n][0] === 0 && $tokens[$n][1] === ',') {
					$n++;
				} else if(!isset($tokens[$n]) || $tokens[$n][0] !== 0 || $tokens[$n][1] !== ']') {
					throw new WireException('Expected "," or "]"' . (isset($tokens[$n]) ? $this->at($tokens[$n]) : ' at end of file'));
				}
			}
			$n++;
			return $array;
		}

		$negative = false;
		if($id === 0 && $text === '-') {
			$negative = true;
			$n++;
			if(!isset($tokens[$n])) throw new WireException('Unexpected end of file');
			list($id, $text) = $tokens[$n];
			if($id !== T_LNUMBER && $id !== T_DNUMBER) throw new WireException('Expected a number' . $this->at($tokens[$n]));
		}

		if($id === T_LNUMBER) {
			$value = intval(str_replace('_', '', $text), 0);
			if($negative) $value = -$value;
		} else if($id === T_DNUMBER) {
			$value = (float) str_replace('_', '', $text);
			if($negative) $value = -$value;
		} else if($id === T_CONSTANT_ENCAPSED_STRING) {
			if($text[0] === "'") {
				$value = strtr(substr($text, 1, -1), [ '\\\\' => '\\', "\\'" => "'" ]);
			} else {
				$value = stripcslashes(substr($text, 1, -1));
			}
		} else if($id === T_STRING && in_array(strtolower($text), [ 'true', 'false', 'null' ], true)) {
			$text = strtolower($text);
			$value = $text === 'null' ? null : $text === 'true';
		} else {
			throw new WireException('Only plain values are allowed (strings, numbers, true, false, null and [arrays])' . $this->at($tokens[$n]));
		}

		$n++;
		return $value;
	}

	/**
	 * Get a hash that identifies the given data
	 *
	 * @param array $data
	 * @return string
	 *
	 */
	public function hash(array $data) {
		return sha1($this->render($data));
	}
}
