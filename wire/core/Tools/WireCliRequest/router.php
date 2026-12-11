<?php namespace ProcessWire;

/**
 * Router for WireCliRequest
 *
 * This file is the router script for the temporary PHP built-in web server that
 * the `php index.php request` command starts on the loopback interface. It does what
 * the .htaccess file does for a page request: hands the request to ProcessWire’s
 * index.php with the requested path in `$_GET['it']`. It does nothing unless running
 * under the built-in web server, started by WireCliRequest, and given its token.
 *
 * When WireCliRequest asks for a login (its `user` option), a request preceding the
 * real one boots ProcessWire here and forces a login for that user instead.
 *
 * ProcessWire 3.x, Copyright 2026 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.279
 *
 */

if(php_sapi_name() !== 'cli-server') return;

$wireCliRequest = (function() {

	$fail = function($code, $message) {
		http_response_code($code);
		header('Content-Type: text/plain; charset=utf-8');
		echo "WireCliRequest: $message";
		return null;
	};

	// settings for the server (from environment) and for this request (from header)
	$cfg = json_decode((string) getenv('PW_CLI_REQUEST'), true);
	$req = $_SERVER['HTTP_X_PW_CLI_REQUEST'] ?? '';
	$req = json_decode((string) base64_decode($req), true);
	unset($_SERVER['HTTP_X_PW_CLI_REQUEST']);

	if(!is_array($cfg) || empty($cfg['token']) || empty($cfg['rootPath'])) return $fail(500, 'Not configured');
	if(!is_array($req) || !hash_equals($cfg['token'], (string) ($req['token'] ?? ''))) return $fail(403, 'Forbidden');

	$rootPath = rtrim($cfg['rootPath'], '/');
	$rootUrl = $cfg['rootUrl'];
	$uri = $_SERVER['REQUEST_URI'];
	$queryString = '';
	$path = $uri;

	if(strpos($uri, '?') !== false) list($path, $queryString) = explode('?', $uri, 2);
	if(strpos($path, $rootUrl) !== 0) return $fail(404, "Request URL is outside of the site root URL ($rootUrl)");

	// same as: RewriteRule ^(.*)$ index.php?it=$1 [L,QSA]
	$it = rawurldecode(substr($path, strlen($rootUrl)));
	$_GET = array_merge([ 'it' => $it ], $_GET);
	$_REQUEST = array_merge([ 'it' => $it ], $_REQUEST);
	$_SERVER['QUERY_STRING'] = "it=$it" . (strlen($queryString) ? "&$queryString" : '');

	$host = $_SERVER['HTTP_HOST'] ?? '';
	$port = empty($req['https']) ? 80 : 443;
	if(strpos($host, ':')) list($host, $port) = explode(':', $host, 2);

	$_SERVER['SERVER_NAME'] = $host;
	$_SERVER['SERVER_PORT'] = (string) $port;
	$_SERVER['REQUEST_SCHEME'] = empty($req['https']) ? 'http' : 'https';
	$_SERVER['SCRIPT_NAME'] = $rootUrl . 'index.php';
	$_SERVER['PHP_SELF'] = $rootUrl . 'index.php';
	$_SERVER['SCRIPT_FILENAME'] = "$rootPath/index.php";

	if(!empty($req['https'])) {
		$_SERVER['HTTPS'] = 'on';
	} else {
		unset($_SERVER['HTTPS']);
	}

	if(!empty($req['ip'])) $_SERVER['REMOTE_ADDR'] = $req['ip'];

	if(strlen($rootUrl) > 1 && substr("$rootPath/", -1 * strlen($rootUrl)) === $rootUrl) {
		// installed in subdirectory: document root is above the installation root
		$_SERVER['DOCUMENT_ROOT'] = substr("$rootPath/", 0, -1 * strlen($rootUrl));
	}

	// record PHP errors without changing how they are handled
	$errors = [];
	set_error_handler(function($errno, $errstr, $errfile, $errline) use(&$errors) {
		if(count($errors) < 100 && (error_reporting() & $errno)) {
			$errors[] = [ 'type' => $errno, 'message' => $errstr, 'file' => $errfile, 'line' => $errline ];
		}
		return false;
	});

	// write details about the request for WireCliRequest to report
	$metaFile = $cfg['metaFile'] ?? '';
	if($metaFile) register_shutdown_function(function() use(&$errors, $metaFile) {
		$meta = [ 'errors' => $errors ];
		$fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
		$e = error_get_last();
		if($e && ($e['type'] & $fatalTypes)) $meta['fatal'] = $e;
		try {
			$wire = class_exists(__NAMESPACE__ . '\\ProcessWire', false) ? ProcessWire::getCurrentInstance() : null;
			$page = $wire ? $wire->wire('page') : null;
			$user = $wire ? $wire->wire('user') : null;
			$notices = $wire ? $wire->wire('notices') : null;
			$process = $wire ? $wire->wire('process') : null;
			if($page instanceof Page && $page->id) {
				$meta['page'] = [
					'id' => $page->id,
					'path' => $page->path,
					'template' => $page->template ? $page->template->name : ''
				];
			}
			if($user instanceof Page) $meta['user'] = $user->name;
			if($process instanceof ProcessPageView) $meta['responseType'] = $process->getResponseType();
			if($notices) {
				foreach($notices as $notice) {
					/** @var Notice $notice */
					$meta['notices'][] = [ 'type' => $notice->className(), 'text' => (string) $notice->text ];
				}
			}
		} catch(\Throwable $e) {
			$meta['metaError'] = $e->getMessage();
		}
		@file_put_contents($metaFile, json_encode($meta, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
	});

	return [ $rootPath, (string) ($req['login'] ?? '') ];
})();

if($wireCliRequest === null) return;

chdir($wireCliRequest[0]);

if($wireCliRequest[1] === '') {
	// regular request
	require("$wireCliRequest[0]/index.php");
	return;
}

// request to log in the given user name: boot without rendering a page, then force login
// so that the session cookie this sends can be used by the request(s) that follow
(function($rootPath, $userName) {
	try {
		if(is_file("$rootPath/vendor/autoload.php")) require_once("$rootPath/vendor/autoload.php");
		if(!class_exists(__NAMESPACE__ . '\\ProcessWire', false)) require_once("$rootPath/wire/core/ProcessWire.php");
		$wire = new ProcessWire(ProcessWire::buildConfig($rootPath));
		$user = $wire->session->forceLogin($userName);
		$result = [ 'user' => $user && $user->id ? $user->name : '' ];
	} catch(\Throwable $e) {
		$result = [ 'user' => '', 'error' => $e->getMessage() ];
	}
	if(!headers_sent()) header('Content-Type: application/json');
	echo json_encode($result);
})($wireCliRequest[0], $wireCliRequest[1]);
