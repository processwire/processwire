# WireCliRequest

Runs a URL through ProcessWire as a web request from the command line and reports the
response: status, headers, body, cookies, the resulting `$page` and `$user`, notices and
PHP errors. Use it to see what a visitor gets for a URL without a web server.

```
php index.php request /about/
php index.php request '/search/?q=hello' --json
php index.php request id=1234
php index.php request https://www.domain.com/contact/ --data='name=Bob&email=bob@domain.com'
```

The request runs in a separate, temporary PHP process (PHP’s built-in web server on the
loopback interface) rather than in the command line process. ProcessWire therefore boots
as it does on the web: host, scheme, `$_GET`, `$_POST`, `$_COOKIE`, `$_SERVER`, `$input`
and `$session` are in place before modules, `init.php` and `ready.php` run, `$config->cli`
is false, and response headers, redirects and `exit` calls work and are reported. The
request goes through ProcessPageView, so URL segments, pagination, path hooks, 404s and
prepend/append template files all apply.

---

## Command line usage

The URL may be given in any of these forms:

| Form | Example | Meaning |
|---|---|---|
| Leading slash | `/about/` or `/subdir/about/` | As a browser would request it, including any subdirectory ProcessWire runs from (as `$page->url` does) |
| Scheme and host | `https://domain.com/about/` | Same, also setting `--https` and `--host` |
| No leading slash | `about/` | Relative to the installation root, wherever it is. Use `./` for the homepage. |
| Page ID | `id=1234` | The URL of that page. May be followed by URL segments and/or a query string: `'id=1234/segment/?a=b'` |

| Option | Purpose |
|---|---|
| `--host=<name>` | Host name. Default is the site’s primary host. A host not in `$config->httpHosts` is sent but `$config->httpHost` falls back to the first allowed host, as on the web. |
| `--https` | Request as HTTPS (same as using an `https://` URL). Default is HTTP. |
| `--data=<str>` | Request body such as `'a=b&c=d'`, `@file` to read a file, or `@-` for stdin. Repeatable (joined with `&`). Makes the request a POST. |
| `--type=<type>` | Content-type of `--data`, e.g. `application/json`. Default is a urlencoded form. |
| `--method=<method>` | Request method. Default is GET, or POST with `--data`. |
| `--header='Name: value'` | Add a request header. Repeatable. |
| `--cookie='a=b; c=d'` | Send cookies. Repeatable. |
| `--ajax` | Send `X-Requested-With: XMLHttpRequest` so that `$config->ajax` is true. |
| `--ip=<address>` | Value for `$_SERVER['REMOTE_ADDR']` rather than 127.0.0.1. |
| `--user=<name>` | Log in as this user before the request. Default is guest. See “Requesting as a user”. |
| `--language=<name>` | With an `id=` URL, request the page’s URL in this language. Requires LanguageSupportPageNames. With any other URL form it is an error, since the URL already determines the language. |
| `--follow` | Follow up to 5 redirects (`--follow=<n>` for another limit). Only redirects to this site’s hosts are followed. |
| `--timeout=<seconds>` | Max time to wait for a response. Default 30. |
| `--only=<part>` | Output only `status`, `headers` or `body`. |
| `--json` | Output one JSON object with everything. |

Without `--json`, standard output has the status line, response headers, a blank line and
the body (preceded by the same for each redirect followed). Details go to error output so
that standard output can be piped: the URL and time, page and user, any redirect not
followed, the cookies to send with a next request, notices and PHP errors.

### Sessions across requests

Each response reports the cookies to carry forward, which makes multi-step forms testable:

```
php index.php request /order/ --json            # note the "cookie" value, i.e. "wire=abc123"
php index.php request /order/ --cookie='wire=abc123' --data='step=1&name=Bob' --follow
```

A form protected by `$session->CSRF` needs the token from the rendered form included in
the `--data` of the request that submits it, along with the session cookie.

### Requesting as a user

```
php index.php request /processwire/page/ --user=ryan
php index.php request id=1234 --user=editor --follow
```

`--user` logs the user in with a request that precedes the real one, so the real request
boots with that user’s session from the start, as it would in a browser. The reported
cookie is a logged-in session: pass it with `--cookie` to continue as that user in later
requests, without `--user`.

It is a real login, without the password or two-factor authentication: hooks to
`Session::login` and `Session::loginSuccess` run, the session remains in session storage
until it expires, and anything the request changes is attributed to that user.

---

## API usage

```php
$request = $wire->wire(new WireCliRequest());
$response = $request->request('/about/', [ 'follow' => 3 ]);
if($response['status'] !== 200) { /* ... */ }
```

`request($url, array $options = [])` requires that the script is running under the PHP
command line binary. Options: `host`, `https`, `method`, `data` (string, or array of post
variables), `type`, `headers`, `cookies` (array or string), `ajax`, `ip`, `user`, `language`,
`follow` (int), `timeout`. It throws `WireException` when the request cannot be made.

The returned array (also the `--json` output):

| Key | Value |
|---|---|
| `url` | URL that produced the response, with scheme and host |
| `status`, `statusText` | HTTP status code (int) and text |
| `headers` | Response headers in order sent: `[ [ name, value ], ... ]` from the API, `[ 'Name: value', ... ]` in JSON output |
| `location` | Redirect URL when the response is a redirect that was not followed, otherwise blank |
| `redirects` | Redirects that were followed, each with `url`, `status`, `statusText`, `location` |
| `cookies`, `cookie` | Request cookies plus any the response(s) set, as array and as a string for the next request |
| `page` | `id`, `path` and `template` of `$page` at the end of the request (the 404 page for a 404) |
| `user` | Name of `$user` at the end of the request (`guest` when not logged in) |
| `notices` | `$notices` present at the end of the request, each with `type` and `text` |
| `errors` | PHP warnings, notices, deprecations and fatal errors, each with `type`, `message`, `file`, `line` |
| `log` | Lines the PHP process wrote to its error output |
| `seconds` | Time the request took |
| `body` | Response body |

---

## Things to know

- **Requests are real.** A POST saves data, sends email and calls outside services exactly
  as it would from a browser, whatever the `--host`. Code that skips such things based on
  the host name sees the host you gave it.
- **Not everything matches the web server.** PHP uses the command line php.ini and runs as
  the operating system user running the command, so files the request creates (cache,
  logs, sessions, uploads) are owned by that user. `$_SERVER['SERVER_SOFTWARE']` names the
  PHP built-in web server. Rules in .htaccess (or nginx/Caddy config) other than the
  rewrite to index.php do not apply.
- **Static files are refused.** A URL that maps to an existing file or directory is one the
  web server delivers or blocks on its own, so the command reports that rather than guess.
- **Uncaught exceptions and fatal errors** produce a 500 response with ProcessWire’s usual
  error output in the body (detailed when `$config->debug` is on) and in the errors log.
- **Requirements:** the PHP command line binary and `proc_open()`. The temporary server
  listens on 127.0.0.1 only, for the duration of the command, and answers only requests
  carrying a token known to the command.
