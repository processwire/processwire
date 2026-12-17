<?php namespace ProcessWire;

/**
 * Tests for ProcessWire PageFinder.
 *
 */
class WireTest_PageFinder extends WireTest {

	protected $childTemplateName = 'wire-test-pagefinder';
	protected $createdTemplate = false;
	protected $addedTitleField = false;
	protected $createdPageIDs = array();

	public function init() {
		$this->createdTemplate = false;
		$this->addedTitleField = false;
		$this->createdPageIDs = array();
		$this->ensureChildTemplate();
		$this->cleanupPages();
		$this->createChildPages();
	}

	public function execute() {
		$this->testBasicFindReturnModes();
		$this->testVerboseIDsAndMetadata();
		$this->testSelectorsOptionsAndQuery();
		$this->testIncludeAndAccessModes();
		$this->testCursorAndReverseOptions();
		$this->testExceptionsAndTiming();
		$this->testCountTotals();
		$this->testPageFinder2MultiValueSort();
		$this->testAdvancedSearchCommands();
		$this->testJoinFieldsWithComparisons();
		$this->testJoinMultiValueFields();
		$this->testSortTieBreaker();
		$this->testHasParent();
	}

	/**
	 * Pages with the same value for the sort are returned in the same order (by id) from find(), findIDs()
	 * and findRaw(), including with a limit (processwire/processwire-issues#2034)
	 *
	 */
	protected function testSortTieBreaker() {
		$pages = $this->wire()->pages;
		$config = $this->wire()->config;
		$database = $this->wire()->database;
		$parent = $this->getTestPage();
		$ids = $this->childIDs('id');
		sort($ids);
		$asc = implode(',', $ids);
		$desc = implode(',', array_reverse($ids));
		// give all test pages the same modified time, so that sort=modified is a tie for all of them
		$database->exec('UPDATE pages SET modified=' . $database->quote('2026-01-01 00:00:00') . ' WHERE id IN(' . implode(',', $ids) . ')');
		$pages->uncacheAll();
		$settings = $config->PageFinder;
		$selector = "parent=$parent->id, template=$this->childTemplateName, include=all";
		try {
			foreach([1, 2] as $version) {
				$config->PageFinder = ['version' => $version];
				foreach(['modified' => $asc, '-modified' => $desc] as $sort => $expected) {
					$s = "$selector, sort=$sort";
					$this->check("find() $sort ties ordered by id (v$version)", $expected, $pages->find($s)->implode(',', 'id'));
					$this->check("findIDs() $sort ties ordered by id (v$version)", $expected, implode(',', $pages->findIDs($s)));
					$this->check("findRaw() $sort ties ordered by id (v$version)", $expected, implode(',', array_keys($pages->findRaw($s, 'id'))));
					$first2 = implode(',', array_slice(explode(',', $expected), 0, 2));
					$this->check("find() $sort with limit returns first ties by id (v$version)", $first2, $pages->find("$s, limit=2")->implode(',', 'id'));
					$this->check("findIDs() $sort with limit returns first ties by id (v$version)", $first2, implode(',', $pages->findIDs("$s, limit=2")));
				}
				$this->check("find() with limit and no sort ordered by id (v$version)",
					implode(',', array_slice($ids, 0, 2)),
					implode(',', $pages->findIDs("template=$this->childTemplateName, include=all, limit=2"))
				);
			}
		} finally {
			$config->PageFinder = $settings;
			$pages->uncacheAll();
		}
	}

	/**
	 * Joining a field that has two comparison selectors, where one can match an empty value, does not
	 * join its table twice (processwire/processwire-issues#2356)
	 *
	 */
	protected function testJoinFieldsWithComparisons() {
		$pages = $this->wire()->pages;
		$fields = $this->wire()->fields;
		$config = $this->wire()->config;
		$template = $this->wire()->templates->get($this->childTemplateName);
		$fieldName = WireTests::fieldPrefix . 'pagefinder_num';
		$field = $fields->get($fieldName);
		if(!$field) {
			$field = $fields->new('FieldtypeInteger', $fieldName);
		}
		$template->fieldgroup->add($field);
		$template->fieldgroup->save();
		$settings = $config->PageFinder;
		try {
			$n = 0;
			foreach($pages->find("template=$this->childTemplateName, include=all, sort=name") as $p) {
				$p->of(false);
				$p->set($fieldName, ++$n);
				$p->save($fieldName);
			}
			$selector = "template=$this->childTemplateName, $fieldName>1, $fieldName<3, include=all";
			foreach([1, 2] as $version) {
				$config->PageFinder = ['version' => $version];
				$pages->uncacheAll();
				$found = $pages->findJoin($selector, [$fieldName]);
				$this->check("findJoin() with $fieldName>1, $fieldName<3 (PageFinder v$version)", 'pagefinder-test-b', $found->implode('|', 'name'));
			}
		} finally {
			$config->PageFinder = $settings;
			$template->fieldgroup->remove($field);
			$template->fieldgroup->save();
			$fields->delete($field);
			$pages->uncacheAll();
		}
	}

	/**
	 * Joining multi-value fields with findJoin(), autojoin or preload() loads each field’s values correctly: with a
	 * not-empty selector on the same field, with other multi-value fields joined, when a selector on the
	 * same field matches only some of its values, when a page has no value (processwire/processwire-issues#1951),
	 * and on PostgreSQL, which cannot return the NUL byte in FieldtypeMulti::multiValueSeparator
	 *
	 */
	protected function testJoinMultiValueFields() {
		$pages = $this->wire()->pages;
		$fields = $this->wire()->fields;
		$config = $this->wire()->config;
		$template = $this->wire()->templates->get($this->childTemplateName);
		$refsName = WireTests::fieldPrefix . 'pagefinder_join_refs';
		$optsName = WireTests::fieldPrefix . 'pagefinder_join_opts';
		foreach(array($refsName, $optsName) as $name) {
			$field = $fields->get($name);
			if($field) $fields->delete($field);
		}
		$refs = $fields->new('FieldtypePage', $refsName);
		$refs->derefAsPage = FieldtypePage::derefAsPageArray;
		$refs->save();
		$opts = $fields->new('FieldtypeOptions', $optsName);
		/** @var FieldtypeOptions $fieldtype */
		$fieldtype = $opts->type;
		$fieldtype->manager->setOptionsString($opts, "1=One\n2=Two\n3=Three", false);
		$template->fieldgroup->add($refs);
		$template->fieldgroup->add($opts);
		$template->fieldgroup->save();
		$parent = $this->getTestPage();
		$p = array();
		foreach(array('a', 'b', 'c') as $n) $p[$n] = $pages->get("parent=$parent, name=pagefinder-test-$n, include=all");
		$settings = $config->PageFinder;
		try {
			// a has refs b and c and options 1 and 2, b has ref a and no options, c has neither
			$p['a']->of(false);
			$p['a']->set($refsName, array($p['b']->id, $p['c']->id));
			$p['a']->set($optsName, array(1, 2));
			$p['a']->save();
			$p['b']->of(false);
			$p['b']->set($refsName, array($p['a']->id));
			$p['b']->save();
			$sel = "parent=$parent, template=$this->childTemplateName, include=all, sort=name";
			$aRefs = $p['b']->id . ',' . $p['c']->id;
			foreach(array(1, 2) as $version) {
				$config->PageFinder = array('version' => $version);
				$v = "(PageFinder v$version)";
				$pages->uncacheAll();
				try {
					$names = $pages->findJoin("$sel, $refsName!=", array($refsName))->implode('|', 'name');
				} catch(\Exception $e) {
					$names = $e->getMessage();
				}
				$this->check("findJoin() with not-empty selector on the joined field $v", 'pagefinder-test-a|pagefinder-test-b', $names);
				$pages->uncacheAll();
				$items = $pages->findJoin($sel, array($refsName, $optsName));
				$this->check("multi-value field joined with another multi-value field $v", $aRefs, $items->get('name=pagefinder-test-a')->get($refsName)->implode(',', 'id'));
				$this->check("multi-value options field joined with another multi-value field $v", '1,2', $items->get('name=pagefinder-test-a')->get($optsName)->implode(',', 'id'));
				$this->check("page without options has none when joined $v", '', $items->get('name=pagefinder-test-b')->get($optsName)->implode(',', 'id'));
				$this->check("page without refs or options has none when joined $v", '|', $items->get('name=pagefinder-test-c')->get($refsName)->implode(',', 'id') . '|' . $items->get('name=pagefinder-test-c')->get($optsName)->implode(',', 'id'));
				$pages->uncacheAll();
				$item = $pages->findJoin("$sel, $refsName=" . $p['b']->id, array($refsName))->first();
				$this->check("selector on the joined field does not limit its loaded values $v", $aRefs, $item ? $item->get($refsName)->implode(',', 'id') : '');
			}
			// the autojoin query has no NUL byte, and two multi-value fields do not multiply each other’s values
			$query = $this->wire(new DatabaseQuerySelect());
			$query->select('pages.id')->from('pages')->where('pages.id=' . (int) $p['a']->id);
			foreach(array($refs, $opts) as $field) $field->type->getLoadQueryAutojoin($field, $query);
			$this->check('autojoin query has no NUL byte', false, strpos($query->getQuery(), "\0") !== false);
			$row = $query->execute()->fetch(\PDO::FETCH_ASSOC);
			$this->check('autojoined options are not multiplied by refs', '1,2', implode(',', (array) FieldtypeMulti::splitMultiValue($row[$optsName . '__data'])));
			// preload() with useFieldtypeMulti
			$pages->uncacheAll();
			$item = $pages->get($p['a']->id);
			$item->preload(array($refsName, $optsName), array('useFieldtypeMulti' => true));
			$this->check('preload() of multi-value fields', "$aRefs|1,2", $item->get($refsName)->implode(',', 'id') . '|' . $item->get($optsName)->implode(',', 'id'));
			// permanent autojoin
			foreach(array($refs, $opts) as $field) {
				$field->addFlag(Field::flagAutojoin);
				$field->save();
			}
			$pages->uncacheAll();
			$items = $pages->getById(array($p['a']->id, $p['b']->id));
			$this->check('autojoin field flag loads all values', "$aRefs|1,2", $items->get('name=pagefinder-test-a')->get($refsName)->implode(',', 'id') . '|' . $items->get('name=pagefinder-test-a')->get($optsName)->implode(',', 'id'));
			$this->check('autojoin field flag: page without options has none', '', $items->get('name=pagefinder-test-b')->get($optsName)->implode(',', 'id'));
		} finally {
			$config->PageFinder = $settings;
			$template->fieldgroup->remove($refs);
			$template->fieldgroup->remove($opts);
			$template->fieldgroup->save();
			$fields->delete($refs);
			$fields->delete($opts);
			$pages->uncacheAll();
		}
	}

	/**
	 * Advanced search (#=) commands match the same pages with fulltext and LIKE, and the same as in-memory
	 * matching, including a value with only disallowed (-) commands (processwire/processwire-issues#2363)
	 *
	 */
	protected function testAdvancedSearchCommands() {
		$pages = $this->wire()->pages;
		$parent = $this->getTestPage();
		$selector = "parent=$parent, template=$this->childTemplateName, include=all";
		$names = array();
		foreach($pages->find($selector) as $p) $names[$p->id] = $p->name;
		$all = $pages->find("$selector, sort=name");
		$like = function($value) use($names) {
			$query = $this->wire(new DatabaseQuerySelect());
			$query->select('pages_id')->from('field_title')->where('pages_id IN(' . implode(',', array_keys($names)) . ')');
			$fulltext = new DatabaseQuerySelectFulltext($query);
			$fulltext->forceLike(true);
			$fulltext->match('field_title', 'data', '#=', $value);
			$a = array();
			foreach($query->execute()->fetchAll(\PDO::FETCH_COLUMN) as $id) $a[] = $names[(int) $id];
			sort($a);
			return implode('|', $a);
		};
		$tests = array(
			'-alpha' => 'pagefinder-test-b|pagefinder-test-c',
			'-alpha -bravo' => 'pagefinder-test-c',
			'+pagefinder -charlie' => 'pagefinder-test-a|pagefinder-test-b',
			'alpha bravo' => 'pagefinder-test-a|pagefinder-test-b',
			'+pagefinder alpha' => 'pagefinder-test-a|pagefinder-test-b|pagefinder-test-c',
			'-(test bravo)' => 'pagefinder-test-a|pagefinder-test-c',
		);
		foreach($tests as $value => $expected) {
			$s = "title#=\"$value\"";
			$this->check("$s (database)", $expected, $pages->find("$selector, $s, sort=name")->implode('|', 'name'));
			$this->check("$s (LIKE)", $expected, $like($value));
			$this->check("$s (in-memory)", $expected, $all->find($s)->implode('|', 'name'));
		}
	}

	/**
	 * PageFinder2: a sort on a multi-value field ranks each page by its highest value when descending, and its
	 * lowest when ascending, rather than by whichever of its rows the database reaches first
	 *
	 */
	protected function testPageFinder2MultiValueSort() {
		$pages = $this->wire()->pages;
		$fields = $this->wire()->fields;
		$template = $this->wire()->templates->get($this->childTemplateName);
		$name = 'wire_test_pagefinder_refs';
		$field = $fields->get($name);
		$created = false;
		if(!$field) {
			$field = new Field();
			$field->type = $this->wire()->modules->get('FieldtypePage');
			$field->name = $name;
			$field->label = 'PageFinder test refs';
			$field->derefAsPage = FieldtypePage::derefAsPageArray;
			$field->save();
			$created = true;
		}
		if(!$template->hasField($field)) {
			$template->fieldgroup->add($field);
			$template->fieldgroup->save();
		}
		$parent = $this->getTestPage();
		$p = array();
		foreach(array('a', 'b', 'c') as $n) $p[$n] = $pages->get("parent=$parent, name=pagefinder-test-$n, include=all");
		try {
			// referenced names: a has b and c, b has a, c has a and b (a page can't reference itself)
			foreach(array('a' => array('b', 'c'), 'b' => array('a'), 'c' => array('a', 'b')) as $n => $refs) {
				$page = $p[$n];
				$page->of(false);
				$page->set($name, array_map(function($r) use($p) { return $p[$r]->id; }, $refs));
				$page->save($name);
			}
			$pages->uncacheAll();
			$sel = "parent=$parent, template=$this->childTemplateName, include=all";
			$finder = function() { return PageFinder2::getInstance($this, true); };
			$ids = function($selector) use($finder) { return $finder()->findIDs(new Selectors($selector)); };
			$sql = $finder()->find(new Selectors("$sel, sort=-$name"), array('returnQuery' => true))->getQuery();
			$this->check('descending sort on a multi-value field uses each page’s highest value', true, stripos($sql, 'ORDER BY MAX(') !== false);
			$sql = $finder()->find(new Selectors("$sel, sort=$name"), array('returnQuery' => true))->getQuery();
			$this->check('ascending sort on a multi-value field uses each page’s lowest value', true, stripos($sql, 'ORDER BY MIN(') !== false);
			// highest: a has c, c has b, b has a; lowest: b has a, c has a, a has b (ties by id)
			$this->check('descending: by the highest value', array($p['a']->id, $p['c']->id, $p['b']->id), $ids("$sel, sort=-$name, sort=id"));
			$this->check('ascending: by the lowest value', array($p['b']->id, $p['c']->id, $p['a']->id), $ids("$sel, sort=$name, sort=id"));
			$this->check('a single-value field’s sort is not aggregated', false, stripos($finder()->find(new Selectors("$sel, sort=-title"), array('returnQuery' => true))->getQuery(), 'MAX(') !== false);
		} finally {
			$template->fieldgroup->remove($field);
			$template->fieldgroup->save();
			if($created) $fields->delete($field);
		}
	}
	/**
	 * A total by COUNT(*) counts each page once, also when a join gives several rows per page (PageFinder and PageFinder2)
	 *
	 */
	protected function testCountTotals() {
		$roles = $this->wire()->roles;
		$roleIDs = $roles->get('superuser')->id . '|' . $roles->getGuestRole()->id; // (IDs: an OR of names fails on PostgreSQL until #384)
		$selectors = array(
			"template=user, roles=$roleIDs, include=all", // multi-value join, grouped
			'template=user, sort=roles, include=all', // multi-value sort join
			'parent=1, num_children<3, include=all', // HAVING
			'parent=1, include=all', // not grouped
		);
		$finders = array(
			'PageFinder' => function() { return $this->wire(new PageFinder()); },
			'PageFinder2' => function() { return PageFinder2::getInstance($this, true); },
		);
		foreach($finders as $name => $finder) {
			foreach($selectors as $selector) {
				$expected = count($finder()->findIDs(new Selectors($selector)));
				foreach(array('count', 'calc') as $type) {
					$this->check("$name count() by $type: $selector", $expected, $finder()->count($selector, array('getTotalType' => $type)));
				}
				$f = $finder();
				$f->findIDs(new Selectors("$selector, limit=1"), array('getTotal' => true, 'getTotalType' => 'count'));
				$this->check("$name getTotal() by count: $selector", $expected, $f->getTotal());
			}
		}
	}

	/**
	 * has_parent matches the same pages with the recursive query and with the pages_parents table, and the
	 * recursive query reads the real tree when pages_parents is stale (processwire/processwire-requests#617)
	 *
	 */
	protected function testHasParent() {
		$pages = $this->wire()->pages;
		$database = $this->wire()->database;
		$top = $this->getTestPage();
		$a = $pages->get("parent=$top, name=pagefinder-test-a, include=all");
		$b = $pages->get("parent=$top, name=pagefinder-test-b, include=all");
		$c = $pages->get("parent=$top, name=pagefinder-test-c, include=all");
		// a > a1 > a1x > a1xy, a > a2, b > b1
		$add = function(Page $parent, $name) use($pages) {
			return $pages->new(array('template' => $this->childTemplateName, 'parent' => $parent, 'name' => $name, 'status' => 1));
		};
		$a1 = $add($a, 'pf-has-parent-a1');
		$a1x = $add($a1, 'pf-has-parent-a1x');
		$a1xy = $add($a1x, 'pf-has-parent-a1xy');
		$a2 = $add($a, 'pf-has-parent-a2');
		$b1 = $add($b, 'pf-has-parent-b1');
		$pages->uncacheAll();

		$supported = $database->dialect()->supportsRecursiveCte();
		$this->li('Recursive queries supported: ' . ($supported ? 'yes' : 'no (fallback only)'));

		$finders = array(
			'PageFinder' => function() { return $this->wire(new PageFinder()); },
			'PageFinder2' => function() { return PageFinder2::getInstance($this, true); },
			'PageFinder (pages_parents)' => function() { return $this->wire(new WireTest_PageFinderNoCte()); },
			'PageFinder2 (pages_parents)' => function() { return $this->wire(new WireTest_PageFinder2NoCte()); },
		);
		$sort = function(array $ids) { $ids = array_map('intval', $ids); sort($ids); return $ids; };
		$ids = function($finder, $selector) use($sort) { return $sort($finder()->findIDs(new Selectors("$selector, include=all"))); };
		$in = "template=$this->childTemplateName";
		$cases = array(
			"has_parent=$a" => array($a1, $a1x, $a1xy, $a2),
			"has_parent=$a1" => array($a1x, $a1xy),
			"has_parent=$a1xy" => array(),
			"has_parent=$a|$b" => array($a1, $a1x, $a1xy, $a2, $b1),
			"has_parent=$top, has_parent!=$a" => array($a, $b, $c, $b1),
			"has_parent=$top, has_parent!=$a|$b" => array($a, $b, $c),
			"has_parent=$a->path" => array($a1, $a1x, $a1xy, $a2),
			"has_parent=[name=pf-has-parent-a1x]" => array($a1xy),
		);
		foreach($finders as $name => $finder) {
			foreach($cases as $selector => $expected) {
				$expected = $sort(array_map(function($p) { return $p->id; }, $expected));
				$this->check("$name: $selector", $expected, $ids($finder, "$in, $selector"));
			}
		}

		// the recursive query reads the tree, so it still matches when pages_parents is missing rows
		if($supported) {
			$database->exec('DELETE FROM pages_parents WHERE pages_id IN(' . ((int) $a1->id) . ',' . ((int) $a1x->id) . ')');
			try {
				foreach(array('PageFinder', 'PageFinder2') as $name) {
					$this->check("$name: has_parent=$a with stale pages_parents", $sort(array($a1->id, $a1x->id, $a1xy->id, $a2->id)), $ids($finders[$name], "$in, has_parent=$a"));
				}
				$stale = $ids($finders['PageFinder (pages_parents)'], "$in, has_parent=$a");
				$this->check('pages_parents query misses pages when the table is stale', true, !in_array($a1xy->id, $stale));
			} finally {
				$pages->parents()->rebuild($a1);
				$pages->parents()->rebuild($a1x);
			}
		}

		$pages->delete($a1, true);
		$pages->delete($a2, true);
		$pages->delete($b1, true);
		$pages->uncacheAll();
	}

	public function finish() {
		$this->cleanupPages();
		$this->cleanupTemplate();
	}

	protected function finder() {
		return $this->wire(new PageFinder());
	}

	protected function ensureChildTemplate() {
		$templates = $this->wire()->templates;
		$fields = $this->wire()->fields;
		$template = $templates->get($this->childTemplateName);

		if(!$template) {
			$template = $templates->new($this->childTemplateName);
			$template->save();
			$this->createdTemplate = true;
			$this->li("Created template: $this->childTemplateName");
		} else if(!$template->fieldgroup) {
			$template->save();
		}

		$title = $fields->get('title');
		if($title && !$template->hasField($title)) {
			$template->fieldgroup->add($title);
			$template->fieldgroup->save();
			$this->addedTitleField = true;
		}
	}

	protected function createChildPages() {
		$pages = $this->wire()->pages;
		$parent = $this->getTestPage();
		$titles = array(
			'a' => 'PageFinder Test Alpha',
			'b' => 'PageFinder Test Bravo',
			'c' => 'PageFinder Test Charlie',
		);
		$sort = 0;

		foreach($titles as $suffix => $title) {
			$page = $pages->new(array(
				'template' => $this->childTemplateName,
				'parent' => $parent,
				'name' => "pagefinder-test-$suffix",
				'title' => $title,
				'sort' => $sort++,
				'status' => 1,
			));
			$this->createdPageIDs[$page->id] = $page->id;
		}

		$pages->uncacheAll();
	}

	protected function cleanupPages() {
		$pages = $this->wire()->pages;
		$items = $pages->find("template=$this->childTemplateName, name^=pagefinder-test-, include=all");
		foreach($items as $page) {
			$pages->delete($page, true);
		}
		$pages->uncacheAll();
	}

	protected function cleanupTemplate() {
		if(!$this->createdTemplate && !$this->addedTitleField) return;

		$templates = $this->wire()->templates;
		$fields = $this->wire()->fields;
		$template = $templates->get($this->childTemplateName);
		if(!$template) return;

		if($this->addedTitleField && !$this->createdTemplate) {
			$title = $fields->get('title');
			if($title && $template->hasField($title) && !$title->hasFlag(Field::flagGlobal)) {
				$template->fieldgroup->remove($title);
				$template->fieldgroup->save();
			}
		}

		if($this->createdTemplate) {
			$templates->delete($template);
		}
	}

	protected function childIDs($sort = 'sort') {
		$finder = $this->finder();
		$parent = $this->getTestPage();
		return $finder->findIDs("parent=$parent->id, template=$this->childTemplateName, sort=$sort, include=all");
	}

	protected function testBasicFindReturnModes() {
		$page = $this->getTestPage();
		$finder = $this->finder();

		$rows = $finder->find("id=$page->id, include=hidden");
		$this->check('find() returns one verbose row for test page', 1, count($rows));
		$row = reset($rows);
		$this->check('find() verbose row includes id', $page->id, (int) $row['id']);
		$this->check('find() verbose row includes parent_id', $page->parent_id, (int) $row['parent_id']);
		$this->check('find() verbose row includes templates_id', $page->templates_id, (int) $row['templates_id']);
		$this->check('find() verbose row includes score', true, array_key_exists('score', $row));

		$ids = $finder->findIDs("id=$page->id, include=hidden");
		$this->check('findIDs() returns simple ID array', array($page->id), $ids);

		$templateIDs = $finder->findTemplateIDs("id=$page->id, include=hidden");
		$this->check('findTemplateIDs() returns pageID => templateID', array($page->id => $page->templates_id), $templateIDs);

		$parentIDs = $finder->findParentIDs("id=$page->id, include=hidden");
		$this->check('findParentIDs() returns matching parent ID', array($page->parent_id), $parentIDs);

		$this->check('count() returns 1 for exact page ID', 1, $finder->count("id=$page->id, include=hidden"));
		$this->check('count() returns 0 for no match', 0, $finder->count('name=pagefinder-no-such-page'));
	}

	protected function testVerboseIDsAndMetadata() {
		$page = $this->getTestPage();
		$finder = $this->finder();
		$rows = $finder->findVerboseIDs("id=$page->id, include=hidden", array(
			'unixTimestamps' => true,
			'getNumChildren' => true,
			'joinFields' => array('title'),
		));

		$this->check('findVerboseIDs() indexes rows by page ID', true, isset($rows[$page->id]));
		$row = $rows[$page->id];
		$this->check('findVerboseIDs() includes name column', $page->name, $row['name']);
		$this->check('findVerboseIDs() includes status column', true, isset($row['status']));
		$this->check('findVerboseIDs() unixTimestamps returns integer created', true, is_int($row['created']));
		$this->check('findVerboseIDs() getNumChildren includes numChildren', true, isset($row['numChildren']) && is_numeric($row['numChildren']));

		$data = $finder->getPageArrayData();
		$this->check('getPageArrayData() returns array after verbose find', true, is_array($data));

		$pageArray = $this->wire(new PageArray());
		$finder->getPageArrayData($pageArray);
		$this->check('getPageArrayData(PageArray) accepts PageArray argument', true, $pageArray instanceof PageArray);
	}

	protected function testSelectorsOptionsAndQuery() {
		$page = $this->getTestPage();
		$finder = $this->finder();
		$selectors = $this->wire(new Selectors("parent=$page->parent_id, template=$page->templates_id, include=hidden, limit=1, start=0"));
		$ids = $finder->findIDs($selectors, array('getTotalType' => 'count'));

		$this->check('findIDs() accepts Selectors object', array($page->id), $ids);
		$this->check('getLimit() returns last limit', 1, $finder->getLimit());
		$this->check('getStart() returns last start', 0, $finder->getStart());
		$this->check('getParentID() returns selector parent', (int) $page->parent_id, (int) $finder->getParentID());
		$this->check('getTemplatesID() returns selector template ID', (int) $page->templates_id, (int) $finder->getTemplatesID());
		$this->check('includeMode property records include selector', 'hidden', $finder->includeMode);
		$this->check('checkAccess remains enabled for include=hidden', true, $finder->checkAccess);
		$this->check('getSelectors() returns final Selectors object', true, $finder->getSelectors() instanceof Selectors);
		$this->check('getOptions() records returnVerbose false from findIDs()', false, $finder->getOptions()['returnVerbose']);
		$this->check('getTotal() is at least limited result count', true, $finder->getTotal() >= count($ids));

		$query = $finder->find("id=$page->id, include=hidden", array('returnQuery' => true));
		$this->check('returnQuery returns DatabaseQuerySelect', true, $query instanceof DatabaseQuerySelect);
		$this->check('returnQuery SQL selects from pages table', 'FROM `pages`', $query->getQuery(), '*=');

		$arrayIDs = $finder->findIDs(array('id' => $page->id, 'include' => 'hidden'));
		$this->check('findIDs() accepts selector array', array($page->id), $arrayIDs);
	}

	protected function testIncludeAndAccessModes() {
		$page = $this->getTestPage();
		$finder = $this->finder();

		$withoutHidden = $finder->findIDs("id=$page->id");
		$this->check('hidden test page is excluded by default', array(), $withoutHidden);

		$withHidden = $finder->findIDs("id=$page->id, include=hidden");
		$this->check('include=hidden includes hidden test page', array($page->id), $withHidden);
		$this->check('includeMode is hidden after include=hidden', 'hidden', $finder->includeMode);
		$this->check('checkAccess remains true after include=hidden', true, $finder->checkAccess);

		$all = $finder->findIDs("id=$page->id, include=all");
		$this->check('include=all includes hidden test page', array($page->id), $all);
		$this->check('includeMode is all after include=all', 'all', $finder->includeMode);
		$this->check('include=all disables access checks by default', false, $finder->checkAccess);

		$checkAccess = $finder->findIDs("id=$page->id, include=hidden, check_access=0");
		$this->check('check_access=0 still finds requested page', array($page->id), $checkAccess);
		$this->check('check_access=0 disables access checks', false, $finder->checkAccess);

		$finder = $this->finder();
		$allowed = $finder->findIDs("id=$page->id", array('alwaysAllowIDs' => array($page->id)));
		$this->check('alwaysAllowIDs includes otherwise hidden page', array($page->id), $allowed);
	}

	protected function testCursorAndReverseOptions() {
		$ids = $this->childIDs('sort');
		$this->check('fixture created three ordered child pages', 3, count($ids));

		$finder = $this->finder();
		$parent = $this->getTestPage();
		$selector = "parent=$parent->id, template=$this->childTemplateName, sort=sort, include=all";

		$after = $finder->findIDs($selector, array('startAfterID' => $ids[0]));
		$this->check('startAfterID excludes first ID and returns following IDs', array_slice($ids, 1), $after);

		$before = $finder->findIDs($selector, array('stopBeforeID' => $ids[2]));
		$this->check('stopBeforeID excludes stop ID and later IDs', array_slice($ids, 0, 2), $before);

		$reverse = $finder->findIDs($selector, array('reverseSort' => true));
		$this->check('reverseSort reverses selector order', array_reverse($ids), $reverse);

		$one = $finder->findIDs($selector, array('findOne' => true));
		$this->check('findOne option returns one ID', 1, count($one));
		$this->check('findOne option returns first matching ID', $ids[0], reset($one));
	}

	protected function testExceptionsAndTiming() {
		$finder = $this->finder();
		try {
			$finder->findIDs('include=banana');
			$this->fail('Invalid include mode should throw PageFinderSyntaxException');
		} catch(PageFinderSyntaxException $e) {
			$this->ok('Invalid include mode throws PageFinderSyntaxException');
		}

		try {
			$finder->syntaxError('WireTest syntax error');
			$this->fail('syntaxError() should throw PageFinderSyntaxException');
		} catch(PageFinderSyntaxException $e) {
			$this->check('syntaxError() preserves message', 'WireTest syntax error', $e->getMessage());
		}

		$before = PageFinder::getTotalTime();
		$finder->findIDs('template=' . $this->childTemplateName . ', include=all, limit=1', array('testMode' => true));
		$after = PageFinder::getTotalTime();
		$this->check('testMode accumulates non-decreasing total time', true, $after >= $before);
	}
}

/**
 * PageFinder that matches has_parent with the pages_parents table, as on databases without recursive queries
 *
 */
class WireTest_PageFinderNoCte extends PageFinder {
	protected function useRecursiveHasParent() { return false; }
}

/**
 * PageFinder2 that matches has_parent with the pages_parents table, as on databases without recursive queries
 *
 */
class WireTest_PageFinder2NoCte extends PageFinder2 {
	protected function useRecursiveHasParent() { return false; }
}
