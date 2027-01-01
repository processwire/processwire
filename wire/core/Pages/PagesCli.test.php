<?php namespace ProcessWire;

/**
 * Read-only tests for the $pages CLI
 *
 */
class WireTest_PagesCli extends WireTest {

	public function execute() {
		$pages = $this->wire()->pages;
		$this->check('PagesCli is a CliModule', true, $this->wire(new PagesCli()) instanceof CliModule);
		$this->check('$pages is not a CliModule', false, $pages instanceof CliModule);
		$home = $pages->get('/');
		$info = $this->command([ 'info', '/' ]);
		$this->check('Lookup by path', $home->id, $info['id']);
		$this->check('Lookup by ID', $info, $this->command([ 'info', (string) $home->id ]));
		$this->check('Lookup by selector', $info, $this->command([ 'info', "id=$home->id" ]));
		$this->check('Template name', $home->template->name, $info['template']);
		$this->check('Status names', array_values($home->status(true)), $info['statusNames']);
		$names = [];
		foreach($home->template->fieldgroup as $field) $names[] = $field->name;
		$this->check('Assigned fields', $names, $info['fields']);

		$this->testValues($home);
		$this->testWrite($home);

		$list = $this->command([ 'list' ]);
		$this->check('Default limit', 50, $list['limit']);
		$this->check('Default count uses list visibility', $list['total'], $this->command([ 'count' ])['count']);
		$selector = 'include=all, sort=id';
		$all = $this->command([ 'list', "$selector, limit=2" ]);
		$next = $this->command([ 'list', "$selector, start=1, limit=1" ]);
		$this->check('Total before pagination', $pages->count('include=all'), $next['total']);
		$this->check('Explicit limit', 1, $next['limit']);
		$this->check('Offset', 1, $next['start']);
		$this->check('Second row in ID order', [ $all['pages'][1] ], $next['pages']);
		$this->check('Count by selector', 1, $this->command([ 'count', "id=$home->id, include=all" ])['count']);
		$this->check('Empty result is valid', [], $this->command([ 'list', 'id=0' ])['pages']);

		$children = $this->command([ 'children', '/', 'include=all, limit=5' ]);
		$ids = [];
		foreach($home->children('include=all, limit=5') as $child) $ids[] = $child->id;
		$this->check('Direct children in page order', $ids, array_column($children['pages'], 'id'));
		$this->check('Parent excluded', [], $this->command([ 'children', '/', "id=$home->id" ])['pages']);
		$text = $this->command([ 'list', "$selector, limit=2" ], 0, false);
		$this->check('Space-aligned output', false, strpos($text, "\t"));
		$this->check('Text includes result range', true, strpos($text, "Showing 1-2 of $all[total]") !== false);
		$this->check('Text count', '0', $this->command([ 'count', 'id=0' ], 0, false));

		foreach([
			[ 'unknown' ],
			[ 'get', '0' ],
			[ 'get', '/', '--fields=' ],
			[ 'get', '/', '--fields=id,,title' ],
			[ 'get', '/', '--fields=id', '--fields=name' ],
			[ 'get', '/', '--fields=missing_field_9906' ],
			[ 'get', '/', '--fields=missing_field_9906', '--formatted' ],
			[ 'list', '--fields=id' ],
			[ 'info', '/', '--formatted' ],
			[ 'info' ],
			[ 'info', '0' ],
			[ 'list', '--unknown' ],
			[ 'find', 'id=1', 'extra' ],
			[ 'count', 'invalid selector' ],
			[ 'children', '0' ],
		] as $args) {
			$error = $this->command($args, 1);
			$this->check('Error for ' . implode(' ', $args), 'error', $error['status']);
		}
	}

	protected function testValues(Page $home) {
		$pages = $this->wire()->pages;
		$of = $home->of();
		$raw = $this->command([ 'get', '/' ]);
		$this->check('All raw fields by default', $pages->getRaw($home->id, '', [ 'nulls' => true ]), $raw);
		$selector = "id=$home->id, include=all";
		$this->check('Find defaults to all fields', [ $raw ], $this->command([ 'find', $selector ])['pages']);
		$this->check('Single field retains its key', [ 'id' => $home->id ], $this->command([ 'get', '/', '--fields=id' ]));
		$fields = '--fields=id,title,url';
		$selected = $this->command([ 'get', (string) $home->id, $fields ]);
		$this->check('Only requested fields', [ 'id', 'title', 'url' ], array_keys($selected));
		$this->check('URL', $home->url, $selected['url']);
		$this->check('Find matches get', [ $selected ], $this->command([ 'find', $fields, $selector ])['pages']);
		$this->check('No matches', [], $this->command([ 'find', 'id=0', $fields ])['pages']);
		$sort = 'include=all, sort=-id, start=1, limit=2';
		$result = $this->command([ 'find', $sort, '--fields=id' ]);
		$this->check('Raw selector order', $pages->findIDs($sort), array_column($result['pages'], 'id'));
		$this->check('Raw offset', 1, $result['start']);
		$this->check('Raw total', $pages->count('include=all'), $result['total']);

		$titleType = $this->wire()->fields->get('title')->type;
		// multi-language text fieldtypes have a formatValue() method that cannot be hooked
		$hookable = !method_exists($titleType, 'formatValue');
		$hook = !$hookable ? null : $titleType->addHookAfter('formatValue', function(HookEvent $event) {
			$event->return = 'Formatted title';
		});
		try {
			if($hookable) {
				$formatted = $this->command([ 'get', '/', '--formatted', $fields ]);
				$this->check('Get applies field formatter', 'Formatted title', $formatted['title']);
				$this->check('Find applies field formatter', [ $formatted ], $this->command([ 'find', $selector, $fields, '--formatted' ])['pages']);
				$this->check('Raw title bypasses formatter', $selected, $this->command([ 'get', '/', $fields ]));
			} else {
				$formatted = $this->command([ 'get', '/', '--formatted', $fields ]);
				$this->check('Get returns formatted title', $home->getFormatted('title'), $formatted['title']);
			}
		} finally {
			if($hook) $titleType->removeHook($hook);
		}
		$this->check('Original output formatting restored', $of, $home->of());
	}

	protected function command(array $args, $expected = 0, $json = true) {
		if($json) $args[] = '--json';
		ob_start();
		try {
			$status = $this->wire(new PagesCli())->executeCli($args);
		} finally {
			$output = ob_get_clean();
		}
		if($expected !== null) $this->check('Exit status for pages ' . implode(' ', $args), $expected, $status);
		if(!$json) return $output;
		$data = json_decode($output, true);
		$this->check('Valid JSON', JSON_ERROR_NONE, json_last_error());
		return $data;
	}

	/**
	 * Test the new and update commands
	 *
	 * @param Page $home
	 *
	 */
	protected function testWrite(Page $home) {
		$pages = $this->wire()->pages;
		$log = $this->wire()->log;
		$user = $this->wire()->user;
		$template = $this->getTestTemplate();
		$parent = $this->page;
		$name = 'wire-test-pages-cli';
		$numLog = $log->getTotalEntries(PagesCli::logName);

		foreach($pages->find("name^=$name, include=all") as $old) $pages->delete($old, true);
		$numPages = $pages->count('include=all');

		$new = "template=$template->name, parent=$parent->id, name=$name, title=CLI page, status=hidden";

		// the test template may have family settings that refuse a new page
		$forced = [];
		$result = $this->command([ 'new', $new, '--dry-run' ], null);
		if(($result['status'] ?? '') === 'error') {
			$this->check('Family settings refuse new page without --force', true, strpos($result['error'], '--force') !== false);
			$forced = [ '--force' ];
			$result = $this->command(array_merge([ 'new', $new, '--dry-run' ], $forced));
		}

		$this->check('Dry run new reports itself', true, $result['dryRun']);
		$this->check('Dry run new reports changes', [ 'template', 'parent', 'name', 'title', 'status' ], $result['changes']);
		$this->check('Dry run new saves nothing', $numPages, $pages->count('include=all'));
		$this->check('Dry run new logs nothing', $numLog, $log->getTotalEntries(PagesCli::logName));

		$result = $this->command(array_merge([ 'new', $new ], $forced));
		$id = $result['page']['id'];
		$page = $pages->getFresh($id);
		$this->check('New creates a page', true, $page->id > 0);
		$this->check('New sets name', $name, $page->name);
		$this->check('New sets parent', $parent->id, $page->parent_id);
		$this->check('New sets template', $template->id, $page->template->id);
		$this->check('New sets title', 'CLI page', (string) $page->getUnformatted('title'));
		$this->check('New sets status', true, $page->isHidden() && !$page->isUnpublished());
		$this->check('New reports saved dates', true, $result['page']['created'] > 0);
		$this->check('New is logged', $numLog + 1, $log->getTotalEntries(PagesCli::logName));
		$this->check('New is saved as current user by default', $user->id, $page->created_users_id);

		$result = $this->command([ 'update', (string) $id, 'title=Changed', '--dry-run' ]);
		$this->check('Dry run update reports changes', [ 'title' ], $result['changes']);
		$this->check('Dry run update reports old and new value', [ 'old' => 'CLI page', 'new' => 'Changed' ], $this->titleValues($result));
		$this->check('Dry run update saves nothing', 'CLI page', (string) $pages->getFresh($id)->getUnformatted('title'));

		$data = json_encode([ 'title' => 'Hello, world | ok', 'status' => [ 'unpublished', 'locked' ] ]);
		$result = $this->command([ 'update', (string) $id, "--data=$data" ]);
		$page = $pages->getFresh($id);
		$this->check('Update reports changes', [ 'title', 'status' ], $result['changes']);
		$this->check('Update --data sets value with commas and pipes', 'Hello, world | ok', (string) $page->getUnformatted('title'));
		$this->check('Update sets named statuses and removes the others', true, $page->isUnpublished() && $page->isLocked() && !$page->isHidden());
		$this->check('Update is logged', $numLog + 2, $log->getTotalEntries(PagesCli::logName));

		$result = $this->command([ 'update', (string) $id, "--data=$data" ]);
		$this->check('Update with same values reports no changes', [], $result['changes']);
		$this->check('Update with no changes is not logged', $numLog + 2, $log->getTotalEntries(PagesCli::logName));

		$result = $this->command([ 'update', $page->path, 'status=published, title=By path', "--data=" . json_encode([ 'title' => 'Data wins' ]) ]);
		$page = $pages->getFresh($id);
		$this->check('Update finds page by path', $id, $result['page']['id']);
		$this->check('Update status=published removes statuses', false, $page->isHidden() || $page->isUnpublished() || $page->isLocked());
		$this->check('Update --data replaces the same name in the string', 'Data wins', (string) $page->getUnformatted('title'));

		$languages = $this->wire()->languages;
		$titleField = $this->wire()->fields->get('title');
		if($languages && count($languages) > 1 && $titleField->type instanceof FieldtypeLanguageInterface) {
			$other = $languages->findOther()->first();
			$data = json_encode([ 'title' => [ 'default' => 'Data wins', $other->name => 'Other title' ] ]);
			$result = $this->command([ 'update', (string) $id, "--data=$data" ]);
			$value = $pages->getFresh($id)->getUnformatted('title');
			$this->check('Update sets a value per language', 'Other title', $value->getLanguageValue($other));
			$this->check('Update per language keeps the default value', 'Data wins', $value->getLanguageValue($languages->getDefault()));
			$this->check('Update per language is logged', $numLog + 4, $log->getTotalEntries(PagesCli::logName));
			$numLog++;
			$this->command([ 'update', (string) $id, '--data=' . json_encode([ 'title' => [ 'wire-test-no-language' => 'x' ] ]) ], 1);
		}

		$this->command([ 'update', (string) $id, 'status=hidden' ]);
		$result = $this->command([ 'update', (string) $id, 'status+=locked' ]);
		$this->check('status+= adds and keeps what it had', [ 'hidden', 'locked' ], $result['values']['status']['new']);
		$this->command([ 'update', (string) $id, 'status=published' ]);
		$result = $this->command([ 'update', (string) $id, 'title=a+=b' ]);
		$this->check('A += within a value is left alone', 'a+=b', $this->titleValues($result)['new']);
		$this->command([ 'update', (string) $id, 'title=Data wins' ]);
		$this->command([ 'update', (string) $id, '--data=' . json_encode([ 'title' => [ 'a', 'b' ] ]) ], 1);
		$this->check('A list for a single value field leaves it alone', 'Data wins', (string) $pages->getFresh($id)->getUnformatted('title'));
		$output = $this->command([ 'update', (string) $id, 'title=Data wins' ], 0, false);
		$this->check('Values without changes is a JSON object', true, strpos($output, '"values": {}') !== false);
		$result = $this->command(array_merge([ 'new', $new ], $forced), 1);
		$this->check('New with a name the parent has is an error', true, strpos($result['error'], "already has a page named '$name'") !== false);
		$this->command(array_merge([ 'new', $new, '--dry-run' ], $forced), 1);
		$this->check('New with a name the parent has creates nothing', 1, $pages->count("name^=$name, include=all"));
		$this->command([ 'update', (string) $id, 'title+=More' ], 1);
		$this->command([ 'update', (string) $id, 'name+=more' ], 1);
		$this->command([ 'update', (string) $id, 'wire_test_no_such_field+=1' ], 1);
		$numLog += 5;

		$numLog += $this->testWriteFieldTypes($pages->getFresh($id));
		$numLog += $this->testWriteList($pages->getFresh($id), $template, $parent, $forced);

		$superuser = $this->wire()->users->get('roles=superuser, sort=id');
		if($superuser->id && $superuser->id !== $user->id) {
			$this->command([ 'update', (string) $id, 'title=As user', "--user=$superuser->name" ]);
			$this->check('Update --user saves as that user', $superuser->id, $pages->getFresh($id)->modified_users_id);
			$this->check('Update --user restores the current user', $user->id, $this->wire()->user->id);
		}

		$id = (string) $id;
		$this->command([ 'update', $id ], 1);
		$this->command([ 'update', $id, 'wire_test_no_such_field=1' ], 1);
		$this->command([ 'update', $id, 'title>1' ], 1);
		$this->command([ 'update', $id, 'status=trash' ], 1);
		$this->command([ 'update', $id, 'status=8192' ], 1);
		$this->command([ 'update', $id, 'parent=/wire-test-no-such-parent/' ], 1);
		$this->command([ 'update', $id, 'path=/elsewhere/' ], 1);
		$this->command([ 'update', $id, '--data=[1,2]' ], 1);
		$this->command([ 'update', $id, '--data=not-json' ], 1);
		$this->command([ 'update', $id, 'title=x', '--user=wire-test-no-such-user' ], 1);
		$this->command([ 'update', $id, 'title=x', '--nope' ], 1);
		$this->command([ 'update', '999999999', 'title=x' ], 1);
		$this->command([ 'new', 'title=No template or parent' ], 1);
		$this->command([ 'new', "template=$template->name, parent=999999999, title=x" ], 1);

		$guest = $this->wire()->users->getGuestUser();
		$this->command([ 'update', (string) $guest->id, 'name=wire-test-not-allowed' ], 1);
		$this->command([ 'new', "template=user, parent=$guest->parent_id, name=wire-test-not-allowed" ], 1);
		$this->check('System template pages are not changed', 'guest', $pages->getFresh($guest->id)->name);

		foreach($template->fieldgroup as $field) {
			if(!wireInstanceOf($field->type, [ 'FieldtypeFile', 'FieldtypeRepeater' ])) continue;
			$this->command([ 'update', $id, "$field->name=1" ], 1);
			break;
		}

		$this->check('Failed commands are not logged', $numLog + ($superuser->id && $superuser->id !== $user->id ? 4 : 3), $log->getTotalEntries(PagesCli::logName));
		$this->check('Failed commands leave the page alone', true, in_array((string) $pages->getFresh((int) $id)->getUnformatted('title'), [ 'As user', 'Data wins' ], true));

		$this->testMove($pages->getFresh((int) $id), $template);
		$this->testWriteFiles($pages->getFresh((int) $id), $template, $parent, $forced);
		$this->testTrash($pages->getFresh((int) $id), $template, $forced);

		$pages->delete($pages->getFresh((int) $id), true);
	}

	/**
	 * Test setting file fields with the new and update commands
	 *
	 * @param Page $page
	 * @param Template $template
	 * @param Page $parent
	 * @param array $forced The --force option when family settings need it
	 *
	 */
	protected function testWriteFiles(Page $page, Template $template, Page $parent, array $forced) {
		$pages = $this->wire()->pages;
		$id = (string) $page->id;

		// a field for more than one file, that is not for images
		$field = null;
		foreach($template->fieldgroup as $f) {
			if(wireClassName($f->type) !== 'FieldtypeFile' || (int) $f->get('maxFiles') === 1) continue;
			$field = $f;
			break;
		}
		if(!$field) return;

		$name = $field->name;
		$extensions = preg_split('/\s+/', trim((string) $field->get('extensions')), -1, PREG_SPLIT_NO_EMPTY);
		$ext = $extensions[0];
		$dir = rtrim(sys_get_temp_dir(), '/') . '/wire-test-pages-cli-' . getmypid() . '/';
		if(!is_dir($dir)) mkdir($dir);
		$one = $dir . "One File.$ext";
		$two = $dir . "two.$ext";
		$bad = $dir . 'bad.wiretestext';
		foreach([ $one, $two, $bad ] as $file) file_put_contents($file, "test $file");
		$names = function(array $result) use($name) { return array_column($result['values'][$name]['new'], 'file'); };
		$saved = function() use($pages, $page, $name) { return array_values($pages->getFresh($page->id)->getUnformatted($name)->explode('basename')); };

		$result = $this->command([ 'update', $id, "$name=$one", '--dry-run' ]);
		$this->check('Dry run file reports the file name it would have', [ "one_file.$ext" ], $names($result));
		$this->check('Dry run file adds nothing', [], $saved());

		$result = $this->command([ 'update', $id, "$name=$one" ]);
		$this->check('File is added', [ "one_file.$ext" ], $saved());
		$this->check('File added is a copy', true, is_file($one) && is_file($pages->getFresh($page->id)->getUnformatted($name)->first()->filename));
		$this->check('File has no warnings', false, isset($result['warnings']));

		$data = json_encode([ "$name+" => [ 'file' => $two, 'description' => 'Second file' ] ]);
		$result = $this->command([ 'update', $id, "--data=$data" ]);
		$this->check('File += keeps what the field had', [ "one_file.$ext", "two.$ext" ], $saved());
		$this->check('File description is set', 'Second file', (string) $pages->getFresh($page->id)->getUnformatted($name)->last()->description);
		$this->check('File values report descriptions', [ '', 'Second file' ], array_column($result['values'][$name]['new'], 'description'));

		$data = json_encode([ $name => [ [ 'file' => "two.$ext", 'description' => 'Changed' ] ] ]);
		$result = $this->command([ 'update', $id, "--data=$data" ]);
		$this->check('File named is kept and the others removed', [ "two.$ext" ], $saved());
		$this->check('File description of a kept file is changed', 'Changed', (string) $pages->getFresh($page->id)->getUnformatted($name)->first()->description);

		$result = $this->command([ 'update', $id, "--data=$data" ]);
		$this->check('File value that is the same changes nothing', [], $result['changes']);

		$this->command([ 'update', $id, "$name=$bad" ], 1);
		$this->command([ 'update', $id, "$name={$dir}wire-test-no-such-file.$ext" ], 1);
		$this->command([ 'update', $id, "$name=https://example.com/file.$ext" ], 1);
		$this->command([ 'update', $id, '--data=' . json_encode([ $name => [ 'file' => "two.$ext", 'nope' => 1 ] ]) ], 1);
		$this->command([ 'update', $id, '--data=' . json_encode([ $name => [ 'description' => 'No file' ] ]) ], 1);
		$this->check('Refused files leave the field alone', [ "two.$ext" ], $saved());

		$result = $this->command([ 'update', $id, "$name=" ]);
		$this->check('Empty value removes the files', [], $saved());

		$new = "template=$template->name, parent=$parent->id, name=$page->name-files, title=Files";
		$data = json_encode([ $name => [ $one, $two ] ]);
		$this->command(array_merge([ 'new', $new, "--data=$data", '--dry-run' ], $forced));
		$result = $this->command(array_merge([ 'new', $new, "--data=$data" ], $forced));
		$created = $pages->getFresh($result['page']['id']);
		$this->check('New page gets its files', [ "one_file.$ext", "two.$ext" ], array_values($created->getUnformatted($name)->explode('basename')));
		$this->check('New page reports its files', [ "one_file.$ext", "two.$ext" ], $names($result));
		$pages->delete($created, true);

		foreach([ $one, $two, $bad ] as $file) unlink($file);
		rmdir($dir);
	}

	/**
	 * Test moving a page with the update command, which applies the rules that saving a page does
	 *
	 * @param Page $page
	 * @param Template $template
	 *
	 */
	protected function testMove(Page $page, Template $template) {
		$pages = $this->wire()->pages;
		$id = (string) $page->id;
		$parentPath = $page->parent->path;
		$home = $pages->get('/');
		if($page->parent_id === $home->id) return;

		$noMove = $template->noMove;
		$noChildren = $home->template->noChildren;

		try {
			$template->noMove = 0;
			$home->template->noChildren = 0;
			$result = $this->command([ 'update', $id, 'parent=/', '--dry-run' ], null);
			if(($result['status'] ?? '') === 'error') return; // other family settings of this site do not allow it

			$this->check('Dry run move reports the parent', [ 'old' => $parentPath, 'new' => '/' ], $result['values']['parent']);

			$template->noMove = 1;
			$this->command([ 'update', $id, 'parent=/', '--dry-run' ], 1);
			$result = $this->command([ 'update', $id, 'parent=/', '--force' ], 1);
			$this->check('Move that the template does not allow is refused, with or without --force', $parentPath, $pages->getFresh($page->id)->parent->path);
			$this->check('Move refusal does not offer --force', false, strpos($result['error'], '--force'));
			$template->noMove = 0;

			$home->template->noChildren = 1;
			$this->command([ 'update', $id, 'parent=/', '--dry-run' ], 1);
			$home->template->noChildren = 0;

			$this->command([ 'update', $id, 'parent=/' ]);
			$this->check('Move changes the parent', $home->id, $pages->getFresh($page->id)->parent_id);
			$this->command([ 'update', $id, "parent=$parentPath" ]);
			$this->check('Move back restores the parent', $parentPath, $pages->getFresh($page->id)->parent->path);

		} finally {
			$template->noMove = $noMove;
			$home->template->noChildren = $noChildren;
			$template->resetTrackChanges();
			$home->template->resetTrackChanges();
		}
	}

	/**
	 * Test the trash command
	 *
	 * @param Page $page Page to trash
	 * @param Template $template
	 * @param array $forced The --force option when family settings need it
	 *
	 */
	protected function testTrash(Page $page, Template $template, array $forced) {
		$pages = $this->wire()->pages;
		$log = $this->wire()->log;
		$config = $this->wire()->config;
		$id = (string) $page->id;
		$path = $page->path;
		$numLog = $log->getTotalEntries(PagesCli::logName);

		$result = $this->command([ 'trash', $id, '--dry-run' ]);
		$this->check('Dry run trash reports itself', [ 'trash', true, $path, 0 ], [ $result['action'], $result['dryRun'], $result['path'], $result['descendants'] ]);
		$this->check('Dry run trash leaves the page where it is', false, $pages->getFresh($page->id)->isTrash());

		$child = $this->command(array_merge([ 'new', "template=$template->name, parent=$id, name=child, title=Child" ], $forced), null);
		if(isset($child['page']['id'])) {
			$numLog++;
			$result = $this->command([ 'trash', $id ], 1);
			$this->check('Trash refuses a page with children without --children', true, strpos($result['error'], '--children') !== false);
			$result = $this->command([ 'trash', $id, '--children', '--dry-run' ]);
			$this->check('Trash --children reports pages below', 1, $result['descendants']);
			$pages->delete($pages->getFresh($child['page']['id']), true);
		}

		$this->command([ 'update', $id, 'status=locked' ]);
		$this->command([ 'trash', $id ], 1);
		$this->command([ 'update', $id, 'status=published' ]);
		$numLog += 2;

		$this->command([ 'trash', '/' ], 1);
		$this->command([ 'trash', (string) $config->trashPageID ], 1);
		$this->command([ 'trash', (string) $config->http404PageID ], 1);
		$this->command([ 'trash', (string) $this->wire()->users->getGuestUser()->id ], 1);
		$this->command([ 'trash', '999999999' ], 1);
		$this->command([ 'trash' ], 1);
		$this->command([ 'trash', $id, '--force' ], 1);
		$this->command([ 'trash', $id, '--data={"title":"x"}' ], 1);
		$this->check('Refused trash commands leave the page where it is', false, $pages->getFresh($page->id)->isTrash());

		$result = $this->command([ 'trash', $path ]);
		$trashed = $pages->getFresh($page->id);
		$this->check('Trash moves the page to the trash', true, $trashed->isTrash());
		$this->check('Trash reports the path the page had', $path, $result['path']);
		$this->check('Trash reports the page as it is now', $trashed->path, $result['page']['path']);
		$this->check('Trash is logged', $numLog + 1, $log->getTotalEntries(PagesCli::logName));
		$this->command([ 'trash', $id ], 1);

		$pages->restore($trashed);
		$this->check('Trashed page can be restored', $path, $pages->getFresh($page->id)->path);
	}

	/**
	 * Get the old and new title from the result of an update, as strings in the default language
	 *
	 * @param array $result
	 * @return array
	 *
	 */
	protected function titleValues(array $result) {
		$values = $result['values']['title'] ?? [ 'old' => null, 'new' => null ];
		foreach($values as $key => $value) {
			if(is_array($value)) $values[$key] = $value['default'] ?? reset($value);
		}
		return $values;
	}

	/**
	 * Test that options and page reference values replace rather than add, and that bad values are errors
	 *
	 * @param Page $page
	 * @return int Number of log entries added
	 *
	 */
	protected function testWriteFieldTypes(Page $page) {
		$pages = $this->wire()->pages;
		$id = (string) $page->id;
		$numLog = 0;

		foreach($page->template->fieldgroup as $field) {
			$name = $field->name;

			if(wireInstanceOf($field->type, 'FieldtypeOptions')) {
				$options = $field->type->getOptions($field);
				if(count($options) < 2) continue;
				$first = $options->first();
				$last = $options->last();
				$label = function($option) { return strlen((string) $option->title) ? (string) $option->title : (string) $option->value; };
				$result = $this->command([ 'update', $id, '--data=' . json_encode([ $name => $first->id ]) ]);
				$this->check("Options $name set by ID", [ $label($first) ], $result['values'][$name]['new']);
				$result = $this->command([ 'update', $id, '--data=' . json_encode([ $name => $label($last) ]) ]);
				$this->check("Options $name replaced rather than added to", [ $label($last) ], $result['values'][$name]['new']);
				$this->check("Options $name saved", [ $last->id ], array_values($pages->getFresh($page->id)->getUnformatted($name)->explode('id')));
				$result = $this->command([ 'update', $id, "$name=wire-test-no-such-option" ], 1);
				$this->check("Options $name error lists the options", true, strpos($result['error'], $label($first)) !== false);
				$this->check("Options $name unchanged after error", [ $last->id ], array_values($pages->getFresh($page->id)->getUnformatted($name)->explode('id')));
				$numLog += 2;
				if(in_array($field->get('inputfieldClass'), [ 'InputfieldSelect', 'InputfieldRadios' ], true)) {
					$this->command([ 'update', $id, "$name+=$first->id" ], 1);
				} else {
					$result = $this->command([ 'update', $id, "$name+=$first->id" ]);
					$this->check("Options $name+= adds and keeps what it had", [ $label($last), $label($first) ], $result['values'][$name]['new']);
					$saved = array_values($pages->getFresh($page->id)->getUnformatted($name)->explode('id'));
					sort($saved);
					$expect = [ (int) $first->id, (int) $last->id ];
					sort($expect);
					$this->check("Options $name+= saved", $expect, array_map('intval', $saved));
					$this->command([ 'update', $id, "$name+=wire-test-no-such-option" ], 1);
					$numLog++;
				}

			} else if($field->type instanceof FieldtypePage) {
				// use fields that accept any page
				if($field->get('parent_id') || $field->get('template_id') || $field->get('template_ids')) continue;
				if($field->get('findPagesSelector') || $field->get('findPagesSelect') || $field->get('findPagesCode')) continue;
				$blank = $field->type->getBlankValue($page, $field);
				$a = $pages->get('/');
				$b = $this->page;
				if(!$blank instanceof PageArray) {
					// field that holds one page
					$result = $this->command([ 'update', $id, "$name=$a->id" ]);
					$this->check("Single page field $name set by ID", $a->path, $result['values'][$name]['new']);
					$result = $this->command([ 'update', $id, "$name=$b->path" ]);
					$this->check("Single page field $name replaced", $b->path, $result['values'][$name]['new']);
					$saved = $pages->getFresh($page->id)->getUnformatted($name);
					$this->check("Single page field $name saved", $b->id, $saved instanceof PageArray ? $saved->first()->id : $saved->id);
					$this->command([ 'update', $id, '--data=' . json_encode([ $name => [ $a->id, $b->id ] ]) ], 1);
					$this->command([ 'update', $id, "$name=999999999" ], 1);
					$this->command([ 'update', $id, "$name+=$a->id" ], 1);
					$numLog += 2;
					continue;
				}
				$result = $this->command([ 'update', $id, "$name=$a->id" ]);
				$this->check("Page field $name set by ID", [ $a->path ], $result['values'][$name]['new']);
				$result = $this->command([ 'update', $id, '--data=' . json_encode([ $name => $b->path ]) ]);
				$this->check("Page field $name replaced rather than added to", [ $b->path ], $result['values'][$name]['new']);
				$this->check("Page field $name reports old value", [ $a->path ], $result['values'][$name]['old']);
				$this->check("Page field $name saved", [ $b->id ], array_values($pages->getFresh($page->id)->getUnformatted($name)->explode('id')));
				$result = $this->command([ 'update', $id, '--data=' . json_encode([ $name => [ $a->id, $b->id ] ]) ]);
				$this->check("Page field $name set to two pages", [ $a->path, $b->path ], $result['values'][$name]['new']);
				$this->command([ 'update', $id, "$name=999999999" ], 1);
				$result = $this->command([ 'update', $id, "$name=$a->id" ]);
				$result = $this->command([ 'update', $id, "$name+=$b->id" ]);
				$this->check("Page field $name+= adds and keeps what it had", [ $a->path, $b->path ], $result['values'][$name]['new']);
				$this->check("Page field $name+= saved", [ $a->id, $b->id ], array_values($pages->getFresh($page->id)->getUnformatted($name)->explode('id')));
				$result = $this->command([ 'update', $id, '--data=' . json_encode([ "$name+" => [ $b->path ] ]) ]);
				$this->check("Page field $name+= of a page it has changes nothing", [], $result['changes']);
				$this->command([ 'update', $id, "$name+=999999999" ], 1);
				$result = $this->command([ 'update', $id, '--data=' . json_encode([ $name => [ $b->id, $b->path, $a->id ] ]) ]);
				$this->check("Page field $name skips a page given twice", [ $b->path, $a->path ], $result['values'][$name]['new']);
				$this->command([ 'update', $id, "$name=$a->id" ]);
				$this->command([ 'update', $id, "$name+=$b->id" ]);
				$numLog += 3;
				$this->command([ 'update', $id, "$name=$a->id, $name+=$b->id" ], 1);
				$numLog += 2;
				$result = $this->command([ 'update', $id, "$name=" ]);
				$this->check("Page field $name cleared by empty value", [], $result['values'][$name]['new']);
				$numLog += 4;
			}
		}

		return $numLog;
	}

	/**
	 * Test new and update with a list of pages in --data
	 *
	 * @param Page $page Existing page to update
	 * @param Template $template
	 * @param Page $parent
	 * @param array $forced The --force option when family settings need it
	 * @return int Number of log entries added
	 *
	 */
	protected function testWriteList(Page $page, Template $template, Page $parent, array $forced) {
		$pages = $this->wire()->pages;
		$log = $this->wire()->log;
		$numLog = $log->getTotalEntries(PagesCli::logName);
		$name = $page->name;
		$common = "template=$template->name, parent=$parent->id";

		$data = json_encode([ [ 'name' => "$name-a", 'title' => 'List A' ], [ 'name' => "$name-b", 'title' => 'List B' ] ]);
		$result = $this->command(array_merge([ 'new', $common, "--data=$data", '--dry-run' ], $forced));
		$this->check('List dry run reports each page', 2, $result['count']);
		$this->check('List dry run saves nothing', 0, $pages->count("name^=$name-, include=all"));

		$result = $this->command(array_merge([ 'new', $common, "--data=$data" ], $forced));
		$a = $pages->get("name=$name-a, include=all");
		$b = $pages->get("name=$name-b, include=all");
		$this->check('List new creates each page', true, $a->id && $b->id);
		$this->check('List new applies the values in the string to each', $parent->id, $b->parent_id);
		$this->check('List new returns a result for each', [ $a->id, $b->id ], array_column(array_column($result['results'], 'page'), 'id'));

		$data = json_encode([ [ 'id' => $a->id, 'title' => 'List A2' ], [ 'path' => $b->path, 'title' => 'List B2' ] ]);
		$result = $this->command([ 'update', 'status=hidden', "--data=$data" ]);
		$a = $pages->getFresh($a->id);
		$b = $pages->getFresh($b->id);
		$this->check('List update finds pages by id and path', [ 'List A2', 'List B2' ], [ (string) $a->getUnformatted('title'), (string) $b->getUnformatted('title') ]);
		$this->check('List update applies the values in the string to each', true, $a->isHidden() && $b->isHidden());
		$this->check('List update returns a result for each', 2, $result['count']);

		// items that are all by path, where the first pass must not leave its changes for the second to find
		$data = json_encode([ [ 'path' => $a->path, 'title' => 'List A4' ], [ 'path' => $b->path, 'title' => 'List B4' ] ]);
		$result = $this->command([ 'update', "--data=$data" ]);
		$this->check('List update by path reports changes', [ [ 'title' ], [ 'title' ] ], array_column($result['results'], 'changes'));
		$this->check('List update by path saves each page', [ 'List A4', 'List B4' ], [
			(string) $pages->getFresh($a->id)->getUnformatted('title'),
			(string) $pages->getFresh($b->id)->getUnformatted('title'),
		]);
		$this->command([ 'update', "--data=$data", '--dry-run' ]);
		$result = $this->command([ 'update', $a->path, 'title=List A2' ]);
		$this->check('Update after a dry run by path reports changes', [ 'title' ], $result['changes']);
		$this->command([ 'update', $b->path, 'title=List B2' ]);

		$result = $this->command([ 'update', '--data=' . json_encode([ [ 'id' => $a->id, 'title' => 'x' ], [ 'path' => $a->path, 'title' => 'y' ] ]) ], 1);
		$this->check('List with a page by id and again by path is an error', true, strpos($result['error'], 'also for') !== false);

		$data = json_encode([ [ 'name' => "$name-c", 'title' => 'C' ], [ 'name' => "$name-c", 'title' => 'C again' ] ]);
		$result = $this->command(array_merge([ 'new', $common, "--data=$data", '--dry-run' ], $forced), 1);
		$this->check('List new with the same name twice is an error in a dry run', true, strpos($result['error'], 'Item 2') === 0);
		$this->command(array_merge([ 'new', $common, "--data=$data" ], $forced), 1);
		$this->check('List new with the same name twice creates nothing', 0, $pages->count("name=$name-c, include=all"));

		// an error in any item means that none are saved
		$data = json_encode([ [ 'id' => $a->id, 'title' => 'List A3' ], [ 'id' => $b->id, 'wire_test_no_such_field' => 1 ] ]);
		$result = $this->command([ 'update', "--data=$data" ], 1);
		$this->check('List error names the item', true, strpos($result['error'], 'Item 2') === 0);
		$this->check('List error saves nothing', 'List A2', (string) $pages->getFresh($a->id)->getUnformatted('title'));

		$result = $this->command([ 'update', '--data=' . json_encode([ [ 'id' => $a->id, 'path' => $b->path, 'title' => 'x' ] ]) ], 1);
		$this->check('List item with id and path for different pages is an error', true, strpos($result['error'], 'different pages') !== false);
		$result = $this->command([ 'update', '--data=' . json_encode([ [ 'id' => $a->id, 'path' => rtrim($a->path, '/'), 'title' => 'List A2' ] ]) ]);
		$this->check('List item with id and path for the same page is accepted', 1, $result['count']);
		$this->command([ 'update', '--data=' . json_encode([ [ 'title' => 'No id or path' ] ]) ], 1);
		$this->command([ 'update', '--data=' . json_encode([ [ 'id' => $a->id, 'title' => 'x' ], [ 'id' => $a->id, 'title' => 'y' ] ]) ], 1);
		$this->command([ 'update', (string) $a->id, 'title=x', '--data=' . json_encode([ [ 'id' => $a->id, 'title' => 'x' ] ]) ], 1);
		$this->command([ 'update', '--data=' . json_encode([ 'not an object' ]) ], 1);

		$added = $log->getTotalEntries(PagesCli::logName) - $numLog;
		$this->check('List commands log each saved page', 8, $added);

		$pages->delete($a, true);
		$pages->delete($b, true);

		return $added;
	}
}
