<?php namespace ProcessWire;

/**
 * Isolated CLI fixture for WireSessionHandler.test.php: never boots a site or changes its session handler
 *
 * Outputs the session data that the handler is given to write, when a shutdown function that was
 * registered after the handler changes the session.
 *
 */
if(PHP_SAPI !== 'cli' || ($_SERVER['argv'][1] ?? '') !== '--session-handler-fixture') return;
require_once(dirname(__DIR__) . '/ProcessWire.php');
require_once(__DIR__ . '/WireSessionHandler.php');
require_once(__DIR__ . '/WireSessionHandlerAdaptor.php');

$wiretestCase = $_SERVER['argv'][2] ?? '';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
ini_set('session.gc_probability', '0');

$wiretestHandler = new class extends WireSessionHandler {
	public function addHookBefore($method, $toObject, $toMethod = null, $options = []) { return ''; } // no site to hook
	public function read($id) { return ''; }
	public function write($id, $data) { fwrite(STDOUT, "$data\n"); return true; }
	public function destroy($id) { return true; }
	public function gc($seconds) { return 0; }
};
$wiretestHandler->wired();
$wiretestHandler->attach();
session_start();
$_SESSION['early'] = 1;

register_shutdown_function(function() use($wiretestCase) {
	$_SESSION['late'] = 1;
	if($wiretestCase === 'exit') exit(0);
});

if($wiretestCase === 'close') session_write_close();
if($wiretestCase === 'fatal') wiretest_undefined_function();
