<?php namespace ProcessWire;

/**
 * Tests for ProcessWire WireCliRequest
 *
 */
class WireTest_WireCliRequest extends WireTest {

	public function allow() {
		return php_sapi_name() === 'cli' && function_exists('proc_open');
	}

	public function execute() {
		$config = $this->wire()->config;
		$request = $this->wire(new WireCliRequest()); /** @var WireCliRequest $request */
		$rootUrl = $config->urls->root;
		$adminUrl = $this->wire()->pages->get($config->adminRootPageID)->url;

		$response = $request->request($rootUrl);
		$this->check('homepage request returns status 200', 200, $response['status']);
		$this->check('homepage request reports the homepage as $page', 1, $response['page']['id'] ?? 0);
		$this->check('homepage request runs as guest', 'guest', $response['user']);
		$this->check('homepage request returns a body', true, strlen($response['body']) > 0);
		$this->check('response has a content-type header', true, $this->getHeader($response, 'content-type') !== null);
		$this->check('response reports no PHP errors', [], $response['errors']);
		
		$sessionName = $config->sessionName;
		$this->check('response cookies include the session cookie', true, isset($response['cookies'][$sessionName]));
		$this->check('cookie string has the session cookie', true, strpos($response['cookie'], "$sessionName=") !== false);

		$response = $request->request($rootUrl . 'wire-cli-request-test-not-a-page/');
		$this->check('request for unknown URL returns status 404', 404, $response['status']);

		$url = rtrim($adminUrl, '/');
		$response = $request->request($url);
		$this->check('request without trailing slash returns a redirect', 301, $response['status']);
		$this->check('redirect location is reported', $adminUrl, $response['location']);
		$this->check('redirect is not followed by default', [], $response['redirects']);

		$response = $request->request($url, [ 'follow' => 3 ]);
		$this->check('follow option follows the redirect', 1, count($response['redirects']));
		$this->check('followed redirect ends at the admin login', 200, $response['status']);
		$this->check('followed redirect reports the admin template', 'admin', $response['page']['template'] ?? '');

		$response = $request->request($rootUrl, [ 'https' => true, 'ajax' => true, 'cookies' => 'a=b; c=d' ]);
		$this->check('https option is reflected in response URL', 0, strpos($response['url'], 'https://'));
		$this->check('request cookies are carried in response cookies', 'd', $response['cookies']['c'] ?? '');

		$response = $request->request('./');
		$this->check('relative URL "./" requests the homepage', 1, $response['page']['id'] ?? 0);
		
		$response = $request->request('wire-cli-request-test-not-a-page/');
		$this->check('relative URL is relative to root URL', true, strpos($response['url'], $rootUrl . 'wire-cli-request-test-not-a-page/') !== false);
		$this->check('relative URL for unknown path returns status 404', 404, $response['status']);
		
		$response = $request->request('id=1?a=b');
		$this->check('id=1 requests the homepage', 1, $response['page']['id'] ?? 0);
		$this->check('id=1?a=b keeps the query string', true, substr($response['url'], -4) === '?a=b');
		
		$adminId = $config->adminRootPageID;
		$response = $request->request("id=$adminId");
		$this->check('id of admin page as guest lands on admin template', 'admin', $response['page']['template'] ?? '');
		
		$this->check('id of nonexistent page throws', true, $this->throws($request, 'id=999999999'));
		
		$superuser = $this->wire()->users->get("roles=superuser, sort=id");
		if($superuser->id) {
			$response = $request->request("id=$adminId", [ 'user' => $superuser->name, 'follow' => 3 ]);
			$this->check('user option runs the request as that user', $superuser->name, $response['user']);
			$this->check('user option gives access to the admin', 200, $response['status']);
			$this->check('user option does not land on the login page', true, ($response['page']['id'] ?? 0) != $config->loginPageID);
			
			$response = $request->request($rootUrl, [ 'cookies' => $response['cookies'] ]);
			$this->check('cookies from a user request continue the login', $superuser->name, $response['user']);
		}
		
		$this->check('user option with unknown user throws', true, $this->throws($request, $rootUrl, [ 'user' => 'wire-cli-request-no-user' ]));
		$this->check('language option without id= URL throws', true, $this->throws($request, $rootUrl, [ 'language' => 'default' ]));
		
		$languages = $this->wire()->languages;
		if($languages && $this->wire()->modules->isInstalled('LanguageSupportPageNames')) {
			foreach($languages as $language) {
				$localUrl = $this->wire()->pages->get(1)->localUrl($language);
				$response = $request->request('id=1', [ 'language' => $language->name ]);
				$this->check("language=$language->name requests the homepage URL in that language", true, substr($response['url'], -1 * strlen($localUrl)) === $localUrl);
			}
		} else {
			$this->check('language option without LanguageSupportPageNames throws', true, $this->throws($request, 'id=1', [ 'language' => 'default' ]));
		}
		$this->check('URL outside of root URL throws', $rootUrl !== '/', $this->throws($request, '/wire-cli-request-test-outside/'));
		$this->check('URL of existing file throws', true, $this->throws($request, $rootUrl . 'index.php'));
		$this->check('URL of existing directory throws', true, $this->throws($request, $rootUrl . 'wire/'));
	}

	/**
	 * Get value of first response header with given name or null if not present
	 *
	 * @param array $response
	 * @param string $name Lowercase header name
	 * @return string|null
	 *
	 */
	protected function getHeader(array $response, $name) {
		foreach($response['headers'] as $header) {
			if(strtolower($header[0]) === $name) return $header[1];
		}
		return null;
	}

	/**
	 * Does a request for given URL throw a WireException?
	 *
	 * @param WireCliRequest $request
	 * @param string $url
	 * @param array $options
	 * @return bool
	 *
	 */
	protected function throws(WireCliRequest $request, $url, array $options = []) {
		try {
			$request->request($url, $options);
		} catch(WireException $e) {
			return true;
		}
		return false;
	}
}
