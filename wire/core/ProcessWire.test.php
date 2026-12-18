<?php namespace ProcessWire;

/**
 * Tests for ProcessWire runtime class
 *
 */
class WireTest_ProcessWire extends WireTest {

	protected $path = '';
	protected $sourceFile = '';
	protected $templateCompile = false;

	public function init() {
		$config = $this->wire()->config;
		$this->path = $config->paths->cache . 'WireTests/ProcessWire/';
		$this->sourceFile = $this->path . 'compiled-cwd.php';
		$this->templateCompile = $config->templateCompile;
		$this->cleanupFiles();
		if(!is_dir($this->path)) $this->wire()->files->mkdir($this->path, true);
	}

	public function execute() {
		$config = $this->wire()->config;
		$files = $this->wire()->files;
		$cwd = getcwd();
		$output = '';
		$included = false;
		$obLevel = ob_get_level();

		$files->filePutContents($this->sourceFile, '<?php $probe = new WireData(); echo getcwd();');
		$config->templateCompile = true;
		$compiledFile = $files->compile($this->sourceFile, array('skipIfNamespace' => true));
		$this->check('includeFile() test fixture is compiled', false, $compiledFile === $this->sourceFile);

		$method = new \ReflectionMethod($this->wire(), 'includeFile');
		if(PHP_VERSION_ID < 80100) $method->setAccessible(true);
		try {
			ob_start();
			$included = $method->invoke($this->wire(), $this->sourceFile);
			$output = ob_get_clean();
		} finally {
			while(ob_get_level() > $obLevel) ob_end_clean();
			$config->templateCompile = $this->templateCompile;
		}

		$this->check('includeFile() includes compiled source file', true, $included);
		$this->check('compiled source executes from original file directory', rtrim($this->path, '/'), $output);
		$this->check('includeFile() restores cwd after compiled source', $cwd, getcwd());

		$this->testApiVarCalls();
	}

	/**
	 * API variables called as methods of $wire behave as they do on other Wire objects
	 *
	 * processwire/processwire-issues#2395
	 *
	 */
	protected function testApiVarCalls() {
		$wire = $this->wire();
		$config = $wire->config;

		// no arguments
		foreach([ 'config', 'fields', 'modules', 'page', 'pages', 'sanitizer', 'session', 'templates', 'user', 'users' ] as $name) {
			$this->check("\$wire->$name() returns the API variable", true, $wire->$name() === $wire->fuel($name));
		}

		// getting and setting
		$key = uniqid('wireTest');
		$this->check('$wire->config(key) gets a value', $config->dbName, $wire->config('dbName'));
		$this->check('$wire->config(key) is null when not set', null, $wire->config($key));
		$this->check('$wire->config(key, value) returns $config', true, $wire->config($key, 'test') === $config);
		$this->check('$wire->config(key, value) sets a value', 'test', $config->get($key));
		$config->remove($key);

		// API variables that have no __invoke() method
		$this->check('$wire->sanitizer(name, value) sanitizes', 'test', $wire->sanitizer('text', '<b>test</b>'));
		$this->check('$wire->input(get) returns $input->get', true, $wire->input('get') === $wire->input->get());
		$this->check('$wire->users(name) gets a user', $wire->config->guestUserPageID, $wire->users('guest')->id);
		$this->check('$wire->session(key) is null when not set', null, $wire->session($key));
		$this->check('$wire->cache(name) is null when not set', null, $wire->cache($key));

		// API variable that is a function
		$wire->fuel()->set($key, function($value = 'none') { return "called: $value"; });
		$this->check('closure API variable is called without arguments', 'called: none', $wire->$key());
		$this->check('closure API variable is called with arguments', 'called: 1', $wire->$key(1));
		$wire->fuel()->remove($key);
	}

	public function finish() {
		$this->wire()->config->templateCompile = $this->templateCompile;
		$this->cleanupFiles();
	}

	protected function cleanupFiles() {
		if(!$this->path) return;
		$compiler = $this->wire(new FileCompiler($this->path, array('skipIfNamespace' => true)));
		$this->wire()->cache->deleteFor($compiler, md5($this->sourceFile));
		$compiler->clearCache();
		if(is_dir($this->path)) $this->wire()->files->rmdir($this->path, true);
	}
}
