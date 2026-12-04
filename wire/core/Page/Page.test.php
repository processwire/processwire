<?php namespace ProcessWire;

/**
 * Tests for ProcessWire Page class
 *
 */
class WireTest_Page extends WireTest {

	protected $prefix = 'wiretests_page_meta_';

	public function init() {
		$this->cleanup();
	}

	public function execute() {
		$page = $this->getTestPage();

		$this->check('$page is Page', true, $page instanceof Page);
		$this->testMetaValues();
		$this->testMetaCache();
		$this->testMetaStorageBoundaries();
		$this->testMetaAfterPageGetsId();
		$this->testIsChangedReferenceCycle();
		$this->testSaveNoHooks();
	}

	public function finish() {
		$this->cleanup();
	}

	protected function testMetaValues() {
		$pages = $this->wire()->pages;
		$page = $this->getTestPage();

		$page->meta($this->key('view_count'), 42);
		$page->meta($this->key('last_synced'), '2026-06-03');
		$page->meta($this->key('colors'), array('red', 'green', 'blue'));
		$page->meta()->set($this->key('priority'), 'high');

		$this->check('meta(key, value) persists integer value', 42, $page->meta($this->key('view_count')));
		$this->check('meta(key, value) persists string value', '2026-06-03', $page->meta($this->key('last_synced')));
		$this->check('meta(key, value) persists array value', array('red', 'green', 'blue'), $page->meta($this->key('colors')));
		$this->check('meta()->set() persists value', 'high', $page->meta()->get($this->key('priority')));
		$this->check('meta() returns WireDataDB instance', true, $page->meta() instanceof WireDataDB);

		$fresh = $pages->getFresh($page->id);
		$this->check('meta values persist independently of page save', 42, $fresh->meta($this->key('view_count')));
		$this->check('meta array persists independently of page save', array('red', 'green', 'blue'), $fresh->meta($this->key('colors')));

		$all = $fresh->meta()->getArray();
		$this->check('meta()->getArray() returns associative array', true, is_array($all));
		$this->check('meta()->getArray() includes saved key', true, array_key_exists($this->key('priority'), $all));
		$this->check('count(meta()) counts stored rows', true, count($fresh->meta()) >= 4);

		$fresh->meta()->remove($this->key('colors'));
		$this->check('meta()->remove() removes single key', null, $fresh->meta($this->key('colors')));
	}

	protected function testMetaCache() {
		$page = $this->getTestPage();
		$key = $this->key('cached_value');
		$calls = 0;
		$func = function() use(&$calls) {
			$calls++;
			return 'computed-' . $calls;
		};

		$first = $page->meta()->getCache($key, 3600, $func);
		$second = $page->meta()->getCache($key, 3600, $func);

		$this->check('meta()->getCache() computes initial value', 'computed-1', $first);
		$this->check('meta()->getCache() reuses unexpired value', 'computed-1', $second);
		$this->check('meta()->getCache() did not call callback for unexpired value', 1, $calls);

		$refresh = $page->meta()->getCache($key, -1, $func);

		$this->check('meta()->getCache() refreshes expired value', 'computed-2', $refresh);
		$this->check('meta()->getCache() called callback after expiration', 2, $calls);
	}

	protected function testMetaStorageBoundaries() {
		$pages = $this->wire()->pages;
		$page = $this->getTestPage();

		$page->meta($this->key('bool_true'), true);
		$page->meta($this->key('bool_false'), false);
		$page->meta($this->key('nested'), array(
			'ids' => array(1, 2, 3),
			'flags' => array('enabled' => true),
		));

		$fresh = $pages->getFresh($page->id);
		$this->check('meta stores boolean true', true, $fresh->meta($this->key('bool_true')));
		$this->check('meta stores boolean false', false, $fresh->meta($this->key('bool_false')));
		$this->check('meta stores nested arrays', true, $fresh->meta($this->key('nested'))['flags']['enabled']);

		$fresh->meta($this->key('nullable'), 'remove me');
		$this->check('meta(key, null) gets existing value', 'remove me', $fresh->meta($this->key('nullable'), null));
		$fresh->meta()->set($this->key('nullable'), null);
		$this->check('meta()->set(key, null) removes value', null, $fresh->meta($this->key('nullable')));

		$objectKey = $this->key('object');
		$fresh->meta($objectKey, new WireData());
		$fresh->meta()->reset();
		$this->check('meta does not persist object values', null, $fresh->meta($objectKey));

		$unsaved = $pages->newPage();
		$unsaved->meta($this->key('unsaved'), 'value');
		$unsaved->meta()->reset();
		$this->check('unsaved pages do not persist meta values', null, $unsaved->meta($this->key('unsaved')));
	}

	protected function testMetaAfterPageGetsId() {
		$pages = $this->wire()->pages;
		$sourcePage = $this->getTestPage();
		$page = $this->wire(new Page());
		$beforeKey = $this->key('before_id');
		$afterKey = $this->key('after_id');

		$page->meta($beforeKey, 'before');
		$page->id = $sourcePage->id;
		$page->setIsNew(false);
		$page->meta($afterKey, 'after');

		$this->check('meta store binds to Page ID after insert', $sourcePage->id, $page->meta()->sourceID());
		$this->check('meta cache drops value set before Page got ID', null, $page->meta($beforeKey));

		$fresh = $pages->getFresh($sourcePage->id);
		$this->check('meta value set before Page got ID is not persisted', null, $fresh->meta($beforeKey));
		$this->check('meta value set after Page got ID is persisted', 'after', $fresh->meta($afterKey));
	}

	protected function testIsChangedReferenceCycle() {
		$pageA = $this->wire(new Page());
		$pageB = $this->wire(new Page());
		$pageA->setIsNew(false);
		$pageB->setIsNew(false);
		$pageA->set('cycle', $pageB);
		$pageB->set('cycle', $pageA);
		$pageA->resetTrackChanges();
		$pageB->resetTrackChanges();

		$this->check('isChanged() returns false for clean Page reference cycle', false, $pageA->isChanged());
		$this->check('isChanged(field) returns false for clean Page reference cycle', false, $pageA->isChanged('cycle'));

		$pageB->set('marker', 'changed');
		$this->check('isChanged() finds change within Page reference cycle', true, $pageA->isChanged());
	}

	protected function cleanup() {
		$page = $this->getTestPage();
		foreach($page->meta()->getArray() as $key => $value) {
			if(strpos($key, $this->prefix) === 0) $page->meta()->remove($key);
		}
	}

	protected function key($name) {
		return $this->prefix . $name;
	}

	/**
	 * The noHooks option for $page->save() prevents hooks on Pages::save() and Pages::saveField()
	 *
	 * processwire/processwire-issues#1405
	 *
	 */
	protected function testSaveNoHooks() {
		$pages = $this->wire()->pages;
		$page = $this->getTestPage();
		$page->of(false);
		$fired = [];
		$hookIDs = [];
		foreach([ 'save', 'saveField', 'saveReady', 'saved', 'saveFieldReady', 'savedField' ] as $method) {
			$hookIDs[] = $pages->addHookBefore($method, function(HookEvent $event) use(&$fired) {
				$fired[] = $event->method;
			});
		}
		try {
			$tests = [
				'$page->save()' => function($options) use($page) { return $page->save($options); },
				'$page->save(field)' => function($options) use($page) { return $page->save('title', $options); },
			];
			foreach($tests as $label => $save) {
				$fired = [];
				$page->title = uniqid('title-');
				$this->check("$label saves with noHooks", true, $save([ 'noHooks' => true ]));
				$this->check("$label with noHooks fires no save hooks", [], $fired);
				$fired = [];
				$page->title = uniqid('title-');
				$save([]);
				$method = $label === '$page->save()' ? 'save' : 'saveField';
				$this->check("$label without noHooks fires Pages::$method hook", true, in_array($method, $fired, true));
			}
			$this->check('noHooks save is stored', (string) $page->title, (string) $pages->getFresh($page->id)->title);
		} finally {
			foreach($hookIDs as $hookID) $pages->removeHook($hookID);
		}
	}
}
