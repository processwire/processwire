<?php namespace ProcessWire;

/**
 * WireCliRequest
 *
 * #pw-summary Run a URL through ProcessWire as a web request, from the command line.
 *
 * #pw-body =
 * The request runs in a separate PHP process (PHP’s built-in web server, bound to the
 * loopback interface on a temporary port, for the duration of the command) so that
 * ProcessWire boots from the start as it would for a web request: the host, scheme,
 * `$_GET`, `$_POST`, `$_COOKIE`, `$_SERVER`, `$input` and `$session` are in place before
 * any module, init.php or ready.php sees them, `$config->cli` is false, and response
 * headers, redirects and `exit` calls behave and are reported as they are on the web.
 * The request goes through ProcessPageView like any other, so URL segments, pagination,
 * path hooks, 404s and prepend/append files all apply.
 *
 * ~~~~~
 * php index.php request /about/
 * php index.php request '/search/?q=hello' --host=www.domain.com --https
 * php index.php request https://www.domain.com/contact/ --data='name=Bob&email=bob@domain.com'
 * php index.php request /step2/ --cookie='wire=abc123' --follow --json
 * php index.php request about/contact/
 * php index.php request 'id=1234?a=b' --language=de
 * php index.php request /processwire/page/ --user=ryan
 * ~~~~~
 * ~~~~~
 * // from the API (when the PHP CLI binary is running the script)
 * $response = $wire->wire(new WireCliRequest())->request('/about/', [ 'follow' => 3 ]);
 * echo $response['status']; // i.e. 200
 * echo $response['body'];
 * ~~~~~
 *
 * Things to know:
 *
 * - A request is real: a POST saves data, sends email and calls outside services just
 *   as it would from a browser. Selecting another `host` does not change that.
 * - The `user` option performs a real login for that user, without password or two-factor
 *   authentication. Login hooks run, the session remains afterwards, and whatever the
 *   request does is done as that user.
 * - PHP runs with the command line php.ini and as the operating system user running
 *   the command, so any files the request writes are owned by that user.
 * - `$_SERVER['SERVER_SOFTWARE']` identifies the PHP built-in web server.
 * - Files that exist on the file system (images, css, etc.) are not served, because
 *   the web server delivers or blocks those without ProcessWire.
 *
 * #pw-body
 *
 * ProcessWire 3.x, Copyright 2026 by Ryan Cramer
 * https://processwire.com
 *
 * @since 3.0.279
 *
 */
class WireCliRequest extends Wire implements CliModule {

	/**
	 * Default options for request() method
	 *
	 * @var array
	 *
	 */
	protected $defaults = [
		'host' => '', // host name, default is $config->httpHost
		'https' => null, // bool, or null to use scheme from URL (or http when URL has no scheme)
		'method' => '', // request method, default is GET, or POST when there is data
		'data' => '', // request body: string, or array to send as a urlencoded form
		'type' => '', // content-type of request body, default is application/x-www-form-urlencoded
		'headers' => [], // request headers, [ 'Name: value' ] or [ 'Name' => 'value' ]
		'cookies' => [], // request cookies, [ 'name' => 'value' ] or string 'name=value; name2=value2'
		'ajax' => false, // send X-Requested-With: XMLHttpRequest header?
		'ip' => '', // REMOTE_ADDR to use rather than 127.0.0.1
		'user' => '', // name of user to log in for the request, default is guest
		'language' => '', // name of language to use when URL is given as id=123
		'follow' => 0, // max number of redirects to follow (to this site’s hosts only)
		'timeout' => 30, // max seconds to wait for each response
	];

	/**
	 * Server process info, populated while server is running
	 *
	 * @var array
	 *
	 */
	protected $server = [];

	/**
	 * Send a request and return the response
	 *
	 * @param string $url URL to request, any of the following:
	 *  - URL beginning with a slash, as a browser would request it, including any subdirectory
	 *    that ProcessWire is installed in, i.e. `/about/` or `/subdir/about/`
	 *  - URL with scheme and host, i.e. `https://domain.com/about/`
	 *  - URL without leading slash, relative to the installation root, i.e. `about/` or `./` for home
	 *  - Page ID in the format `id=123`, optionally followed by URL segments and/or query string,
	 *    i.e. `id=123/segment/?a=b`
	 * @param array $options
	 *  - `host` (string): Host name for request (default=`$config->httpHost`)
	 *  - `https` (bool|null): Request as HTTPS? (default=null, meaning use scheme from URL, or HTTP if none)
	 *  - `method` (string): Request method (default='GET' or 'POST' when there is data)
	 *  - `data` (string|array): Request body, or array of post variables (default='')
	 *  - `type` (string): Content-type header for data (default='application/x-www-form-urlencoded')
	 *  - `headers` (array): Request headers as `[ 'Name: value' ]` or `[ 'Name' => 'value' ]` (default=[])
	 *  - `cookies` (array|string): Request cookies as `[ 'name' => 'value' ]` or `'name=value; name2=value2'` (default=[])
	 *  - `ajax` (bool): Send as an ajax request? (default=false)
	 *  - `ip` (string): IP address to use for REMOTE_ADDR (default='' for 127.0.0.1)
	 *  - `user` (string): Name of user to log in before the request. This is a real login without password
	 *     or two-factor: login hooks run and the session remains afterwards (default='' for guest)
	 *  - `language` (string): Name of language to get the URL in when it is given as `id=123`.
	 *     Requires LanguageSupportPageNames (default='' for default language)
	 *  - `follow` (int): Max redirects to follow, limited to this site’s hosts (default=0)
	 *  - `timeout` (int): Max seconds to wait for each response (default=30)
	 * @return array Response with these keys:
	 *  - `url` (string): URL that produced the response, including scheme and host
	 *  - `status` (int): HTTP status code
	 *  - `statusText` (string): HTTP status text
	 *  - `headers` (array): Response headers as `[ [ name, value ], ... ]` in the order sent
	 *  - `location` (string): Redirect URL when response is a redirect that was not followed, otherwise blank
	 *  - `cookies` (array): Request cookies plus any set by the response(s), `[ 'name' => 'value' ]`
	 *  - `cookie` (string): The same cookies as a string for the `cookies` option of the next request
	 *  - `redirects` (array): Redirects followed, each an array with `url`, `status`, `statusText`, `location`, `headers`
	 *  - `page` (array): The `id`, `path` and `template` of the `$page` at the end of the request, if any
	 *  - `user` (string): Name of the `$user` at the end of the request
	 *  - `notices` (array): Any `$notices` present at the end of the request, each with `type` and `text`
	 *  - `errors` (array): PHP errors, warnings and notices, each with `type`, `message`, `file`, `line`
	 *  - `log` (array): Lines the PHP process wrote to its error output during the request
	 *  - `seconds` (float): Time the request took
	 *  - `body` (string): Response body
	 * @throws WireException if request cannot be made
	 *
	 */
	public function request($url, array $options = []) {

		$config = $this->wire()->config;
		$options = array_merge($this->defaults, $options);
		$rootUrl = $config->urls->root;
		$rootPath = rtrim($config->paths->root, '/');
		$host = strtolower((string) $options['host']);
		$https = $options['https'];
		$language = (string) $options['language'];
		$userName = (string) $options['user'];
		$url = trim((string) $url);
		
		if(strlen($userName)) {
			$user = $this->wire()->users->get('name=' . $this->wire()->sanitizer->selectorValue($userName));
			if(!$user->id) throw new WireException("User not found: $userName");
			$userName = $user->name;
		}

		if(preg_match('!^(https?)://([^/?#]+)(.*)$!i', $url, $matches)) {
			if($https === null) $https = strtolower($matches[1]) === 'https';
			if(!strlen($host)) $host = strtolower($matches[2]);
			$url = strlen($matches[3]) ? $matches[3] : '/';
		}

		if(strpos($url, '#') !== false) list($url,) = explode('#', $url, 2);
		
		if(preg_match('!^id=(\d+)([/?].*)?$!', $url, $matches)) {
			// page ID, optionally followed by URL segments and/or query string
			$page = $this->wire()->pages->get((int) $matches[1]);
			if(!$page->id) throw new WireException("Page not found: id=$matches[1]");
			$url = strlen($language) ? $this->localUrl($page, $language) : $page->url;
			$suffix = $matches[2] ?? '';
			if(strpos($suffix, '/') === 0) $url = rtrim($url, '/');
			$url .= $suffix;
		} else if(strlen($language)) {
			throw new WireException("The language option applies only to a URL given as id=123 (otherwise the URL determines it)");
		} else if(strpos($url, '/') !== 0) {
			// relative to installation root
			if(strpos($url, './') === 0) $url = substr($url, 2);
			if($url === '.') $url = '';
			$url = $rootUrl . $url;
		}
		if(!strlen($host)) $host = $config->httpHost;
		if(!strlen($host)) $host = 'localhost';

		$this->checkUrl($url, $rootPath, $rootUrl);

		$method = strtoupper((string) $options['method']);
		$data = $options['data'];
		$type = (string) $options['type'];
		if(is_array($data)) $data = http_build_query($data);
		$data = (string) $data;
		if($method === '') $method = strlen($data) ? 'POST' : 'GET';
		if(strlen($data) && $type === '') $type = 'application/x-www-form-urlencoded';

		$headers = [];
		foreach($options['headers'] as $name => $value) {
			if(is_int($name)) {
				if(!strpos($value, ':')) continue;
				list($name, $value) = explode(':', $value, 2);
			}
			$headers[strtolower(trim($name))] = [ trim($name), trim(str_replace([ "\r", "\n" ], ' ', $value)) ];
		}
		if(!isset($headers['user-agent'])) $headers['user-agent'] = [ 'User-Agent', 'ProcessWire CLI request' ];
		if(!isset($headers['accept'])) $headers['accept'] = [ 'Accept', '*/*' ];
		if($options['ajax']) $headers['x-requested-with'] = [ 'X-Requested-With', 'XMLHttpRequest' ];
		unset($headers['host'], $headers['connection'], $headers['content-length'], $headers['x-pw-cli-request']);

		$cookies = $options['cookies'];
		if(!is_array($cookies)) $cookies = $this->parseCookies((string) $cookies);
		if(isset($headers['cookie'])) {
			$cookies = array_merge($this->parseCookies($headers['cookie'][1]), $cookies);
			unset($headers['cookie']);
		}

		$follow = (int) $options['follow'];
		$redirects = [];
		$response = [];

		$this->startServer($rootPath, $rootUrl);
		
		try {
			if(strlen($userName)) {
				// log in the user with a request to router.php that precedes the real one
				$loginOptions = array_merge($options, [ 'login' => $userName ]);
				$login = $this->send('GET', $rootUrl, $host, (bool) $https, $headers, $cookies, '', $loginOptions);
				$result = json_decode($login['body'], true);
				if($login['status'] !== 200 || !is_array($result) || empty($result['user'])) {
					$error = is_array($result) && !empty($result['error']) ? $result['error'] : substr(strip_tags($login['body']), 0, 500);
					throw new WireException(trim("Unable to log in user '$userName'. $error"));
				}
				foreach($login['headers'] as $header) {
					if(strtolower($header[0]) === 'set-cookie') $this->applySetCookie($header[1], $cookies);
				}
			}
			
			do {
				$requestHeaders = $headers;
				if(strlen($data)) {
					$requestHeaders['content-type'] = [ 'Content-Type', $type ];
				} else {
					unset($requestHeaders['content-type']);
				}

				$response = $this->send($method, $url, $host, (bool) $https, $requestHeaders, $cookies, $data, $options);

				foreach($response['headers'] as $header) {
					if(strtolower($header[0]) === 'set-cookie') $this->applySetCookie($header[1], $cookies);
				}

				$location = $response['location'];
				if(!strlen($location) || count($redirects) >= $follow) break;

				$next = $this->resolveLocation($location, $url, $host, (bool) $https);
				if($next === null) break; // redirect leaves this site

				$redirects[] = [
					'url' => $response['url'],
					'status' => $response['status'],
					'location' => $location,
					'headers' => $response['headers'],
				];

				list($https, $host, $url) = $next;

				$status = $response['status'];
				if($status === 303 || (($status === 301 || $status === 302) && $method !== 'GET' && $method !== 'HEAD')) {
					// as browsers do: redirected POST becomes GET
					if($method !== 'HEAD') $method = 'GET';
					$data = '';
				}

				try {
					$this->checkUrl($url, $rootPath, $rootUrl);
				} catch(WireException $e) {
					array_pop($redirects);
					break;
				}

			} while(true);

		} finally {
			$this->stopServer();
		}

		$response['redirects'] = $redirects;
		$response['cookies'] = $cookies;
		$response['cookie'] = $this->cookieString($cookies);

		// place body last
		$body = $response['body'];
		unset($response['body']);
		$response['body'] = $body;

		return $response;
	}

	/**
	 * Get URL of page in given language
	 *
	 * @param Page $page
	 * @param string $languageName
	 * @return string
	 * @throws WireException
	 *
	 */
	protected function localUrl(Page $page, $languageName) {
		$languages = $this->wire()->languages;
		if(!$languages || !$this->wire()->modules->isInstalled('LanguageSupportPageNames')) {
			throw new WireException('The language option requires the LanguageSupportPageNames module');
		}
		$language = $languages->get($this->wire()->sanitizer->pageNameUTF8($languageName));
		if(!$language || !$language->id) throw new WireException("Language not found: $languageName");
		return $page->localUrl($language);
	}
	
	/**
	 * Throw exception if given URL is not one that the web server would send to ProcessWire
	 *
	 * @param string $url
	 * @param string $rootPath
	 * @param string $rootUrl
	 * @throws WireException
	 *
	 */
	protected function checkUrl($url, $rootPath, $rootUrl) {
		$path = $url;
		if(strpos($path, '?') !== false) list($path,) = explode('?', $path, 2);
		if(strpos($path, $rootUrl) !== 0) {
			throw new WireException("URL '$path' is outside of the site root URL '$rootUrl' (URLs must begin with it)");
		}
		$path = rawurldecode(substr($path, strlen($rootUrl)));
		if(!strlen(trim($path, '/')) || strpos($path, '..') !== false || strpos($path, "\0") !== false) return;
		$file = "$rootPath/$path";
		if(is_file($file) || is_dir($file)) {
			$type = is_dir($file) ? 'directory' : 'file';
			throw new WireException("URL '$url' is an existing $type, which the web server handles without ProcessWire");
		}
	}

	/**
	 * Send one request to the running server
	 *
	 * @param string $method
	 * @param string $url
	 * @param string $host
	 * @param bool $https
	 * @param array $headers
	 * @param array $cookies
	 * @param string $data
	 * @param array $options
	 * @return array
	 * @throws WireException
	 *
	 */
	protected function send($method, $url, $host, $https, array $headers, array $cookies, $data, array $options) {

		$server = $this->server;
		$timeout = max(1, (int) $options['timeout']);
		$timer = microtime(true);

		$private = [ 'token' => $server['token'], 'https' => $https, 'ip' => (string) $options['ip'] ];
		if(!empty($options['login'])) $private['login'] = (string) $options['login'];

		$out = "$method $url HTTP/1.1\r\n";
		$out .= "Host: $host\r\n";
		$out .= "Connection: close\r\n";
		$out .= "X-PW-CLI-Request: " . base64_encode(json_encode($private)) . "\r\n";
		foreach($headers as $header) $out .= "$header[0]: $header[1]\r\n";
		if(count($cookies)) $out .= "Cookie: " . $this->cookieString($cookies) . "\r\n";
		if(strlen($data) || $method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
			$out .= "Content-Length: " . strlen($data) . "\r\n";
		}
		$out .= "\r\n$data";

		@unlink($server['metaFile']);
		$logSize = (int) @filesize($server['logFile']);

		$fp = @stream_socket_client("tcp://127.0.0.1:$server[port]", $errno, $errstr, 5);
		if(!$fp) throw new WireException("Unable to connect to request server: $errstr");

		stream_set_timeout($fp, $timeout);
		fwrite($fp, $out);
		$in = stream_get_contents($fp);
		$info = stream_get_meta_data($fp);
		fclose($fp);

		if(!empty($info['timed_out'])) throw new WireException("Request timed out after $timeout seconds: $url");

		$head = (string) $in;
		$body = '';
		if(strpos($head, "\r\n\r\n") !== false) list($head, $body) = explode("\r\n\r\n", $head, 2);

		$lines = explode("\r\n", $head);
		$statusLine = array_shift($lines);
		if(!preg_match('!^HTTP/[\d.]+\s+(\d{3})\s*(.*)$!', $statusLine, $matches)) {
			throw new WireException("Invalid response from request server: " . substr($statusLine, 0, 100));
		}

		$response = [
			'url' => ($https ? 'https' : 'http') . "://$host$url",
			'status' => (int) $matches[1],
			'statusText' => trim($matches[2]),
			'headers' => [],
			'location' => '',
		];

		$chunked = false;

		foreach($lines as $line) {
			if(!strpos($line, ':')) continue;
			list($name, $value) = explode(':', $line, 2);
			$name = trim($name);
			$value = trim($value);
			$lowerName = strtolower($name);
			if($lowerName === 'transfer-encoding' && stripos($value, 'chunked') !== false) {
				$chunked = true;
				continue;
			}
			if($lowerName === 'connection' || $lowerName === 'host') continue; // specific to temporary server
			if($lowerName === 'location' && $response['status'] >= 300 && $response['status'] < 400) {
				$response['location'] = $value;
			}
			$response['headers'][] = [ $name, $value ];
		}

		if($chunked) $body = $this->unchunk($body);

		// wait briefly for shutdown function in router.php to write the meta file
		$meta = null;
		for($n = 0; $n < 100 && $meta === null; $n++) {
			if($n) usleep(10000);
			clearstatcache(true, $server['metaFile']);
			if(!is_file($server['metaFile'])) continue;
			$meta = json_decode((string) file_get_contents($server['metaFile']), true);
			if(!is_array($meta)) $meta = null;
		}
		if($meta === null) $meta = [];

		$errors = $meta['errors'] ?? [];
		if(isset($meta['fatal'])) $errors[] = $meta['fatal'];
		foreach($errors as $key => $error) {
			$errors[$key]['type'] = $this->errorTypeName($error['type']);
		}

		$response['page'] = $meta['page'] ?? [];
		$response['user'] = $meta['user'] ?? '';
		$response['notices'] = $meta['notices'] ?? [];
		$response['errors'] = $errors;
		$response['log'] = $this->readLog($logSize);
		$response['seconds'] = round(microtime(true) - $timer, 4);
		$response['body'] = $body;

		return $response;
	}

	/**
	 * Start the server that handles requests
	 *
	 * @param string $rootPath
	 * @param string $rootUrl
	 * @throws WireException
	 *
	 */
	protected function startServer($rootPath, $rootUrl) {

		if(!empty($this->server)) return;

		$php = PHP_BINARY;

		if(!function_exists('proc_open')) throw new WireException('The request command requires the PHP proc_open() function');
		if(php_sapi_name() !== 'cli' || !$php) throw new WireException('The request command requires the PHP command line binary');

		// find an available port
		$socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		if(!$socket) throw new WireException("Unable to bind to a loopback port: $errstr");
		$name = stream_socket_get_name($socket, false);
		fclose($socket);
		$port = (int) substr($name, strrpos($name, ':') + 1);

		$tmpDir = rtrim(sys_get_temp_dir(), '/\\');
		$token = bin2hex(random_bytes(20));
		$id = substr($token, 0, 12);

		$server = [
			'port' => $port,
			'token' => $token,
			'logFile' => "$tmpDir/pw-request-$id.log",
			'metaFile' => "$tmpDir/pw-request-$id.json",
		];

		$env = getenv();
		$env['PW_CLI_REQUEST'] = json_encode([
			'token' => $token,
			'rootPath' => $rootPath,
			'rootUrl' => $rootUrl,
			'metaFile' => $server['metaFile'],
		]);
		unset($env['PHP_CLI_SERVER_WORKERS']);

		$cmd =
			escapeshellarg($php) . " -S 127.0.0.1:$port " .
			"-t " . escapeshellarg($rootPath) . ' ' .
			escapeshellarg(__DIR__ . '/router.php');

		// exec so that the process we track is PHP rather than a shell
		if(DIRECTORY_SEPARATOR === '/') $cmd = "exec $cmd";

		touch($server['logFile']);
		chmod($server['logFile'], 0600);

		$descriptors = [
			0 => [ 'pipe', 'r' ],
			1 => [ 'file', $server['logFile'], 'a' ],
			2 => [ 'file', $server['logFile'], 'a' ],
		];

		$process = proc_open($cmd, $descriptors, $pipes, $rootPath, $env);
		if(!is_resource($process)) throw new WireException('Unable to start PHP process for request');
		fclose($pipes[0]);

		$server['process'] = $process;
		$this->server = $server;

		// wait for server to accept connections
		$timer = microtime(true);
		do {
			$fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.25);
			if($fp) {
				fclose($fp);
				return;
			}
			$status = proc_get_status($process);
			if(!$status['running']) break;
			usleep(20000);
		} while(microtime(true) - $timer < 10);

		$log = trim((string) @file_get_contents($server['logFile']));
		$this->stopServer();

		throw new WireException("Unable to start PHP built-in web server for request" . ($log ? ": $log" : ''));
	}

	/**
	 * Stop the server
	 *
	 */
	protected function stopServer() {
		if(empty($this->server)) return;
		$server = $this->server;
		$this->server = [];
		if(is_resource($server['process'])) {
			proc_terminate($server['process']);
			proc_close($server['process']);
		}
		foreach([ 'logFile', 'metaFile' ] as $key) {
			if(is_file($server[$key])) @unlink($server[$key]);
		}
	}

	/**
	 * Read lines written to the server log since given size, excluding the server’s own access log lines
	 *
	 * @param int $offset
	 * @return array
	 *
	 */
	protected function readLog($offset) {
		clearstatcache(true, $this->server['logFile']);
		$log = (string) @file_get_contents($this->server['logFile'], false, null, $offset);
		$lines = [];
		foreach(explode("\n", $log) as $line) {
			$line = rtrim($line);
			if(!strlen($line)) continue;
			// [Fri Dec 11 10:00:00 2026] 127.0.0.1:50000 Accepted|Closing|[200]: GET /
			if(preg_match('!^\[[^\]]+\] (127\.0\.0\.1:\d+ (Accepted|Closing|Closed|\[\d+\]:)|PHP [\d.]+ Development Server)!', $line)) continue;
			$lines[] = $line;
		}
		return $lines;
	}

	/**
	 * Decode a chunked response body
	 *
	 * @param string $body
	 * @return string
	 *
	 */
	protected function unchunk($body) {
		$out = '';
		$pos = 0;
		$len = strlen($body);
		while($pos < $len) {
			$eol = strpos($body, "\r\n", $pos);
			if($eol === false) break;
			$size = hexdec(trim(explode(';', substr($body, $pos, $eol - $pos))[0]));
			if($size < 1) break;
			$out .= substr($body, $eol + 2, $size);
			$pos = $eol + 2 + $size + 2;
		}
		return $out;
	}

	/**
	 * Resolve redirect location to [ https, host, url ] or null if it is not to one of this site’s hosts
	 *
	 * @param string $location
	 * @param string $url Current URL (path and query string)
	 * @param string $host Current host
	 * @param bool $https Current scheme is https?
	 * @return array|null
	 *
	 */
	protected function resolveLocation($location, $url, $host, $https) {

		if(strpos($location, '#') !== false) list($location,) = explode('#', $location, 2);
		if(strpos($location, '//') === 0) $location = ($https ? 'https:' : 'http:') . $location;

		if(preg_match('!^(https?)://([^/?#]+)(.*)$!i', $location, $matches)) {
			$toHost = strtolower($matches[2]);
			$hosts = $this->wire()->config->httpHosts;
			if($toHost !== $host && !in_array($toHost, is_array($hosts) ? $hosts : [], true)) return null;
			$toUrl = strlen($matches[3]) ? $matches[3] : '/';
			if(strpos($toUrl, '/') !== 0) $toUrl = "/$toUrl";
			return [ strtolower($matches[1]) === 'https', $toHost, $toUrl ];
		}

		if(preg_match('!^[a-z][-+.a-z0-9]*:!i', $location)) return null; // some other scheme

		$path = $url;
		if(strpos($path, '?') !== false) list($path,) = explode('?', $path, 2);

		if(strpos($location, '/') === 0) {
			// absolute path
		} else if(strpos($location, '?') === 0) {
			$location = $path . $location;
		} else {
			// relative to current directory
			$location = substr($path, 0, strrpos($path, '/') + 1) . $location;
		}

		// remove dot segments from path
		$query = '';
		if(strpos($location, '?') !== false) list($location, $query) = explode('?', $location, 2);
		$segments = [];
		foreach(explode('/', $location) as $segment) {
			if($segment === '.') continue;
			if($segment === '..') {
				if(count($segments) > 1) array_pop($segments);
				continue;
			}
			$segments[] = $segment;
		}
		$location = implode('/', $segments);
		if(substr($location, -1) !== '/' && preg_match('!/\.\.?$!', "/$path")) $location .= '/';
		if(strlen($query)) $location .= "?$query";
		
		return [ $https, $host, $location ];
	}

	/**
	 * Parse a 'name=value; name2=value2' cookie string to array
	 *
	 * @param string $str
	 * @return array
	 *
	 */
	protected function parseCookies($str) {
		$cookies = [];
		foreach(explode(';', $str) as $cookie) {
			if(!strpos($cookie, '=')) continue;
			list($name, $value) = explode('=', $cookie, 2);
			$cookies[trim($name)] = trim($value);
		}
		return $cookies;
	}

	/**
	 * Apply a Set-Cookie response header to given cookies
	 *
	 * @param string $header Header value
	 * @param array $cookies
	 *
	 */
	protected function applySetCookie($header, array &$cookies) {
		$parts = explode(';', $header);
		$cookie = array_shift($parts);
		if(!strpos($cookie, '=')) return;
		list($name, $value) = explode('=', $cookie, 2);
		$name = trim($name);
		$value = trim($value);
		$remove = $value === '' || $value === 'deleted';
		foreach($parts as $part) {
			if(preg_match('/^\s*max-age\s*=\s*(-?\d+)/i', $part, $matches) && ((int) $matches[1]) <= 0) $remove = true;
		}
		if($remove) {
			unset($cookies[$name]);
		} else {
			$cookies[$name] = $value;
		}
	}

	/**
	 * Convert cookies array to string
	 *
	 * @param array $cookies
	 * @return string
	 *
	 */
	protected function cookieString(array $cookies) {
		$a = [];
		foreach($cookies as $name => $value) $a[] = "$name=$value";
		return implode('; ', $a);
	}

	/**
	 * Get name for PHP error type
	 *
	 * @param int $type
	 * @return string
	 *
	 */
	protected function errorTypeName($type) {
		$types = [
			E_ERROR => 'Fatal error',
			E_PARSE => 'Parse error',
			E_CORE_ERROR => 'Fatal error',
			E_COMPILE_ERROR => 'Fatal error',
			E_USER_ERROR => 'Fatal error',
			E_RECOVERABLE_ERROR => 'Fatal error',
			E_WARNING => 'Warning',
			E_CORE_WARNING => 'Warning',
			E_COMPILE_WARNING => 'Warning',
			E_USER_WARNING => 'Warning',
			E_NOTICE => 'Notice',
			E_USER_NOTICE => 'Notice',
			E_DEPRECATED => 'Deprecated',
			E_USER_DEPRECATED => 'Deprecated',
		];
		return $types[$type] ?? "Error $type";
	}

	/**
	 * Execute given command
	 *
	 * #pw-internal
	 *
	 * @param array $args Command line arguments passed, excluding module/cli name
	 *
	 */
	public function executeCli(array $args) {

		$url = '';
		$options = [ 'headers' => [], 'cookies' => [] ];
		$data = [];
		$json = false;
		$only = '';

		foreach($args as $arg) {
			if(strpos($arg, '--') !== 0) {
				if($url !== '') throw new WireException("Unrecognized argument: $arg");
				$url = $arg;
				continue;
			}
			$name = substr($arg, 2);
			$value = true;
			if(strpos($name, '=') !== false) list($name, $value) = explode('=', $name, 2);
			switch($name) {
				case 'host':
				case 'method':
				case 'type':
				case 'ip':
				case 'user':
				case 'language':
					$options[$name] = $value === true ? '' : (string) $value;
					break;
				case 'timeout':
					$options[$name] = (int) $value;
					break;
				case 'https':
				case 'ajax':
					$options[$name] = true;
					break;
				case 'http':
					$options['https'] = false;
					break;
				case 'follow':
					$options['follow'] = $value === true ? 5 : (int) $value;
					break;
				case 'header':
					$options['headers'][] = (string) $value;
					break;
				case 'cookie':
					$options['cookies'] = array_merge($options['cookies'], $this->parseCookies((string) $value));
					break;
				case 'data':
					$value = (string) $value;
					if($value === '@-') {
						$value = (string) stream_get_contents(STDIN);
					} else if(strpos($value, '@') === 0) {
						$file = substr($value, 1);
						if(!is_file($file)) throw new WireException("File not found: $file");
						$value = (string) file_get_contents($file);
					}
					$data[] = $value;
					break;
				case 'json':
					$json = true;
					break;
				case 'only':
					$only = (string) $value;
					if(!in_array($only, [ 'status', 'headers', 'body' ], true)) {
						throw new WireException("Use --only=status, --only=headers or --only=body");
					}
					break;
				default:
					throw new WireException("Unrecognized option: --$name");
			}
		}

		if($url === '') throw new WireException('Please specify a URL to request');
		if(count($data)) $options['data'] = implode('&', $data);

		$response = $this->request($url, $options);

		if($json) {
			$headers = [];
			foreach($response['headers'] as $header) $headers[] = "$header[0]: $header[1]";
			$response['headers'] = $headers;
			foreach($response['redirects'] as $key => $redirect) unset($response['redirects'][$key]['headers']);
			if($only === 'status' || $only === 'headers') unset($response['body']);
			$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
			echo json_encode($response, $flags);
			return;
		}

		if($only === 'status') {
			echo $response['status'];
			return;
		}

		if($only !== 'body') {
			$responses = $response['redirects'];
			$responses[] = $response;
			foreach($responses as $r) {
				echo "HTTP $r[status] $r[statusText]\n";
				foreach($r['headers'] as $header) echo "$header[0]: $header[1]\n";
				echo "\n";
			}
		}

		if($only !== 'headers') echo $response['body'];

		// details go to error output so that standard output has only the response
		$notes = [];
		$notes[] = "$response[url] ($response[seconds]s)";
		if(!empty($response['page'])) {
			$page = $response['page'];
			$notes[] = "page: $page[path] (id=$page[id], template=$page[template]), user: $response[user]";
		}
		if($response['location'] !== '') $notes[] = "redirect not followed: $response[location]";
		if($response['cookie'] !== '') $notes[] = "cookie: $response[cookie]";
		foreach($response['notices'] as $notice) $notes[] = "$notice[type]: $notice[text]";
		foreach($response['errors'] as $error) $notes[] = "PHP $error[type]: $error[message] in $error[file]:$error[line]";
		foreach($response['log'] as $line) $notes[] = "log: $line";

		fwrite(STDERR, "\n# " . implode("\n# ", $notes) . "\n");
	}

	/**
	 * Get array of allowed commands
	 *
	 * #pw-internal
	 *
	 * @return string[]|string
	 *
	 */
	public function getCliCommands() {
		return [
			'<url>' => 'Request URL, i.e. /about/ or https://host/about/?a=b',
			'about/' => 'URL without leading slash is relative to installation root (./ is home)',
			'id=123' => "Request page by ID, optionally with segments/query: 'id=123/seg/?a=b'",
			'<url> --host=<name>' => 'Host name to use (default is first in $config->httpHosts)',
			'<url> --https' => 'Request as HTTPS (or use an https:// URL)',
			'<url> --data=<str>' => "POST data, i.e. 'a=b&c=d' or @file or @- for stdin (repeatable)",
			'<url> --type=<type>' => 'Content-type for --data (default is urlencoded form)',
			'<url> --method=<method>' => 'Request method (default is GET or POST when --data present)',
			"<url> --header='Name: value'" => 'Add request header (repeatable)',
			"<url> --cookie='a=b; c=d'" => 'Send cookies (repeatable)',
			'<url> --ajax' => 'Send as ajax request',
			'<url> --ip=<address>' => 'Remote IP address to use rather than 127.0.0.1',
			'<url> --user=<name>' => 'Log in as user first (real login: no password or 2FA, hooks run)',
			'id=123 --language=<name>' => 'Request the page URL in given language (id= form only)',
			'<url> --follow' => 'Follow up to 5 redirects within the site, or --follow=<n>',
			'<url> --timeout=<seconds>' => 'Max time to wait for response (default is 30)',
			'<url> --only=<part>' => 'Output only: status, headers or body',
			'<url> --json' => 'Output everything as JSON',
			':description' => [
				'Run a URL through ProcessWire as a web request and output the response.',
			],
			':note' => [
				'A URL with a leading slash is as a browser would request it, including any subdirectory',
				'that ProcessWire runs from.',
				'Standard output has the response status, headers and body. Error output has details about',
				'the request: page, user, cookies to send with the next request, notices and PHP errors.',
				'With --json all of it is in one JSON object on standard output.',
				'',
				'The request is real: a POST saves data, sends email and calls outside services as it',
				'would from a browser, whatever the --host. It runs in a temporary PHP process with the',
				'command line php.ini and as the current system user, with $config->cli false.',
			],
		];
	}
}
