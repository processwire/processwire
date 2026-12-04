<?php namespace ProcessWire;

/**
 * Tests for MarkupQA link abstraction (sleepLinks and wakeupLinks)
 *
 * Values are slept and woken in the same order FieldtypeTextarea does it,
 * so the tests also cover installations in a subdirectory.
 *
 */
class WireTest_MarkupQA extends WireTest {

	/**
	 * @var Page[]
	 *
	 */
	protected $items = [];

	public function execute() {
		$this->testLinkRoundTrip();
		$this->testTrashedLinkPathTakenOver();
		$this->testDeletedLinkPathTakenOver();
		$this->testTrashedLinkDoesNotBlockOtherLinks();
		$this->testEditorFormattedPwid();
	}

	public function finish() {
		$pages = $this->wire()->pages;
		foreach($this->items as $item) {
			$item = $pages->get($item->id);
			if($item->id) $pages->delete($item, true);
		}
		$this->items = [];
	}

	/**
	 * @param string $name
	 * @return Page
	 *
	 */
	protected function newPage($name) {
		$page = $this->wire()->pages->new([
			'template' => $this->getTestTemplate(),
			'parent' => $this->getTestPage(),
			'name' => $name,
			'title' => $name,
		]);
		$this->items[] = $page;
		return $page;
	}

	/**
	 * @return MarkupQA
	 *
	 */
	protected function markupQA() {
		$page = $this->newPage(uniqid('markupqa-linker-'));
		$field = $this->wire()->fields->get('title');
		return $this->wire(new MarkupQA($page, $field));
	}

	/**
	 * Sleep value as FieldtypeTextarea does with link abstraction enabled
	 *
	 * @param MarkupQA $qa
	 * @param string $value
	 * @return string
	 *
	 */
	protected function sleepValue(MarkupQA $qa, $value) {
		$qa->sleepUrls($value);
		$qa->sleepLinks($value);
		return $value;
	}

	/**
	 * Wakeup value as FieldtypeTextarea does with link abstraction enabled
	 *
	 * @param MarkupQA $qa
	 * @param string $value
	 * @return string
	 *
	 */
	protected function wakeupValue(MarkupQA $qa, $value) {
		$qa->wakeupLinks($value);
		$qa->wakeupUrls($value);
		return $value;
	}

	/**
	 * @param string $value
	 * @return array Page IDs from data-pwid attributes
	 *
	 */
	protected function pwids($value) {
		preg_match_all('/data-pwid=["\']?(\d+)/', $value, $matches);
		return array_map('intval', $matches[1]);
	}

	protected function testLinkRoundTrip() {
		$qa = $this->markupQA();
		$target = $this->newPage(uniqid('markupqa-target-'));
		$value = "<p><a href=\"$target->url\">target</a></p>";
		$asleep = $this->sleepValue($qa, $value);
		$this->check('sleep adds data-pwid', [$target->id], $this->pwids($asleep));
		$this->check('wakeup restores the original markup', $value, $this->wakeupValue($qa, $asleep));
	}

	/**
	 * Link to a page that was trashed and replaced by a new page with the same path
	 *
	 * processwire/processwire-issues#1463
	 *
	 */
	protected function testTrashedLinkPathTakenOver() {
		$pages = $this->wire()->pages;
		$qa = $this->markupQA();
		$name = uniqid('markupqa-replaced-');
		$old = $this->newPage($name);
		$url = $old->url;
		$value = "<p><a href=\"$url\">target</a></p>";
		$asleep = $this->sleepValue($qa, $value);
		$pages->trash($old);
		$new = $this->newPage($name);
		$this->check('replacement page has the same URL', $url, $new->url);
		$awake = $this->wakeupValue($qa, $asleep);
		$this->check('wakeup drops data-pwid of trashed page when its path is taken over', $value, $awake);
		$asleep = $this->sleepValue($qa, $awake);
		$this->check('sleep links to the page that took over the path', [$new->id], $this->pwids($asleep));
		$this->check('which wakes to the same URL', $value, $this->wakeupValue($qa, $asleep));
	}

	/**
	 * Link to a page that was deleted and replaced by a new page with the same path
	 *
	 * processwire/processwire-issues#1463
	 *
	 */
	protected function testDeletedLinkPathTakenOver() {
		$pages = $this->wire()->pages;
		$qa = $this->markupQA();
		$name = uniqid('markupqa-deleted-');
		$old = $this->newPage($name);
		$url = $old->url;
		$value = "<p><a href=\"$url\">target</a></p>";
		$asleep = $this->sleepValue($qa, $value);
		$pages->delete($old, true);
		$new = $this->newPage($name);
		$awake = $this->wakeupValue($qa, $asleep);
		$this->check('wakeup of link to deleted page keeps its URL', $value, $awake);
		$asleep = $this->sleepValue($qa, $awake);
		$this->check('sleep links to the page that took over the path', [$new->id], $this->pwids($asleep));
	}

	/**
	 * A link to a trashed page stays asleep, and does not prevent other links from being slept
	 *
	 * processwire/processwire-issues#1463
	 *
	 */
	protected function testTrashedLinkDoesNotBlockOtherLinks() {
		$pages = $this->wire()->pages;
		$qa = $this->markupQA();
		$trashed = $this->newPage(uniqid('markupqa-trashed-'));
		$other = $this->newPage(uniqid('markupqa-other-'));
		$asleep = $this->sleepValue($qa, "<p><a href=\"$trashed->url\">trashed</a></p>");
		$pages->trash($trashed);
		$awake = $this->wakeupValue($qa, $asleep);
		$this->check('link to trashed page keeps its data-pwid', [$trashed->id], $this->pwids($awake));
		$awake .= "<p><a href=\"$other->url\">other</a></p>";
		$asleep = $this->sleepValue($qa, $awake);
		$this->check('other link is slept alongside a link to a trashed page', [$trashed->id, $other->id], $this->pwids($asleep));
	}

	/**
	 * A data-pwid attribute in another format (i.e. as an editor outputs it) is replaced rather than duplicated
	 *
	 */
	protected function testEditorFormattedPwid() {
		$qa = $this->markupQA();
		$target = $this->newPage(uniqid('markupqa-editor-'));
		$asleep = $this->sleepValue($qa, "<p><a data-pwid=\"123\" href=\"$target->url\">target</a></p>");
		$this->check('existing data-pwid attribute is replaced', [$target->id], $this->pwids($asleep));
		$this->check('which wakes without a data-pwid attribute', "<p><a href=\"$target->url\">target</a></p>", $this->wakeupValue($qa, $asleep));
	}
}
