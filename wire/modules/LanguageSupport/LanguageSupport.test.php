<?php namespace ProcessWire;

/**
 * Tests for ProcessWire LanguageSupport and $languages API variable
 *
 */
class WireTest_LanguageSupport extends WireTest {

	/**
	 * Original user language
	 *
	 * @var Language|null
	 *
	 */
	protected $originalLanguage = null;

	/**
	 * Temporary language created by this test
	 *
	 * @var Language|null
	 *
	 */
	protected $testLanguage = null;

	/**
	 * Name used for temporary language
	 *
	 */
	const testLanguageName = 'wiretests-language';

	/**
	 * Temporary PHP file used for LanguagePorter export discovery
	 *
	 */
	const testExportFile = 'site/templates/wiretests-language-export.php';

	/**
	 * Base field name used for language-alternate field tests
	 *
	 */
	protected $altBaseName = WireTests::fieldPrefix . 'altbase';

	/**
	 * Computed language-alternate field name (set in init())
	 *
	 */
	protected $altFieldName = '';

	/**
	 * Allow this test only when LanguageSupport is installed
	 *
	 * @return bool
	 *
	 */
	public function allow() {
		return $this->wire()->languages instanceof Languages;
	}

	/**
	 * Setup before test
	 *
	 */
	public function init() {
		$this->originalLanguage = $this->wire()->user->language;
		if(!$this->getOtherLanguage()) $this->createTestLanguage();
		$this->ensureAlternateFields();
	}

	/**
	 * Run test
	 *
	 */
	public function execute() {
		$this->testLanguagesApi();
		$this->testHiddenLanguages();
		$this->testLanguageObject();
		$this->testLanguageSwitching();
		$this->testLanguagesPageFieldValue();
		$this->testLanguageValueFieldContext();
		$this->testInputfieldLanguageValues();
		$this->testPageLanguageHooks();
		$this->testTranslator();
		$this->testTranslatorSave();
		$this->testPorter();
		$this->testPageNameHooks();
		$this->testLocaleHelpers();
		$this->testLanguageAlternateFields();
		$this->testLanguageAlternateFieldsRender();
		$this->testLanguageTitleOutput();
		$this->testLanguageFileItemOutput();
	}

	/**
	 * The source file path from a translation file is entity encoded in the language editor file list
	 *
	 */
	protected function testLanguageFileItemOutput() {
		$wire = $this->wire();
		$sanitizer = $wire->sanitizer;
		$language = $wire->languages->getDefault();
		$translator = $language->translator;
		$textdomain = $translator->filenameToTextdomain('site/templates/wiretests-language-file.php');
		$file = $language->filesManager()->path() . "$textdomain.json";
		$source = 'site/templates/Tom & Jerry <b>source</b> "file".php';
		
		try {
			$translator->unloadTextdomain($textdomain);
			// written to the files directory only, the language is not saved
			file_put_contents($file, json_encode([
				'file' => $source, 
				'textdomain' => $textdomain, 
				'translations' => [ 'wiretests' => [ 'text' => 'Translated' ] ],
			]));
			$pagefile = $this->wire(new Pagefile($language->language_files, $file));
			$this->check('fixture translation file has the source path as entered', $source, $translator->getTextdomain($textdomain)['file']);
			$translator->unloadTextdomain($textdomain);
			
			$process = $this->wire(new ProcessLanguage());
			$event = $this->wire(new HookEvent([ 'arguments' => [ $pagefile ], 'return' => '' ]));
			$process->renderInputfieldFileItem($event);
			$out = (string) $event->return;
			$this->check('language file item has the encoded source path', true, strpos($out, '/' . $sanitizer->entities($source)) !== false);
			$this->check('language file item has no source path markup', false, strpos($out, '<b>'));
			$this->check('language file item links to its textdomain', true, strpos($out, "textdomain=$textdomain'") !== false);
		} finally {
			$translator->unloadTextdomain($textdomain);
			if(is_file($file)) $wire->files->unlink($file);
		}
	}

	/**
	 * Language titles are entity encoded where they are output as part of markup
	 *
	 */
	protected function testLanguageTitleOutput() {
		$wire = $this->wire();
		$sanitizer = $wire->sanitizer;
		$language = $this->getOtherLanguage();
		if(!$language) $language = $wire->languages->getDefault();
		$of = $language->of();
		$language->of(false);
		$trackChanges = $language->trackChanges();
		$language->setTrackChanges(false);
		$originalTitle = $language->getUnformatted('title');
		if(is_object($originalTitle)) $originalTitle = clone $originalTitle;
		$title = 'Tom & Jerry <b>language</b> "title"';
		$encoded = $sanitizer->entities1($title);
		
		try {
			// set in memory only, the language is not saved
			$language->set('title', $title);
			$this->check('fixture language title is set as entered', $title, (string) $language->title);
			
			/** @var LanguageSupport $languageSupport */
			$languageSupport = $wire->modules->get('LanguageSupport');
			$out = $languageSupport->wrapInputfieldOutput('', 'wiretests_title', $language);
			$this->check('language input label has the encoded language title', true, strpos($out, $encoded) !== false);
			$this->check('language input label has no language title markup', false, strpos($out, '<b>'));

			$process = $this->wire(new ProcessLanguage());
			$method = new \ReflectionMethod($process, 'renderListFieldValue');
			$method->setAccessible(true);
			$out = $method->invoke($process, 'title', $language->getUnformatted('title'));
			$this->check('languages list has the encoded language title', $encoded, $out);
			$this->check('languages list shows placeholder for blank title', '(blank)', $method->invoke($process, 'title', ''));
		} finally {
			$language->set('title', $originalTitle);
			$language->setTrackChanges($trackChanges);
			$language->of($of);
		}
	}

	/**
	 * Restore original user language
	 *
	 */
	public function finish() {
		if($this->originalLanguage && $this->originalLanguage->id) {
			$this->wire()->user->setQuietly('language', $this->originalLanguage);
		}
		$this->deleteTestExportFile();
		$this->deleteTestLanguage();
	}

	/**
	 * Test $languages API variable
	 *
	 */
	protected function testLanguagesApi() {
		$languages = $this->wire()->languages;
		$default = $languages->getDefault();
		$current = $languages->getLanguage();

		$this->check('$languages is Languages', true, $languages instanceof Languages);
		$this->check('$languages->default is default Language', $default->id, $languages->default->id);
		$this->check('getDefault() returns Language', true, $default instanceof Language);
		$this->check('getLanguage() returns current user language', $this->wire()->user->language->id, $current->id);
		$this->check('getLanguage(name) returns named language', $default->id, $languages->getLanguage($default->name)->id);
		$this->check('getLanguage(id) returns language by ID', $default->id, $languages->getLanguage($default->id)->id);
		$this->check('getLanguage(object) returns same Language', $default->id, $languages->getLanguage($default)->id);
		$this->check('getLanguage(missing) returns null', null, $languages->getLanguage('wiretests-missing-language'));
		$this->check('$languages is iterable', true, $this->countLanguages($languages) >= 1);
		$this->check('getAll() includes default language', true, $languages->getAll()->has($default));
		$this->check('findNonDefault() count matches non-default languages', $this->countNonDefaultLanguages(), count($languages->findNonDefault()));
		$this->check('findOther(default) excludes default language', false, $languages->findOther($default)->has($default));
	}

	/**
	 * $languages->find() excludes hidden languages, as iteration does
	 * 
	 * processwire/processwire-issues#1955
	 *
	 */
	protected function testHiddenLanguages() {
		$languages = $this->wire()->languages;
		$pages = $this->wire()->pages;
		$language = $this->getOtherLanguage();
		if(!$language) {
			$this->li('Skipping hidden language tests because there is no non-default language');
			return;
		}
		$name = $language->name;
		$status = $language->status;
		try {
			$language->of(false);
			$language->addStatus(Page::statusHidden);
			$language->save();
			$languages->reloadLanguages();
			$found = array();
			foreach($languages as $l) $found[] = $l->name;
			$this->check('iteration excludes hidden language', false, in_array($name, $found));
			$this->check('find() excludes hidden language', 0, $languages->find("name=$name")->count());
			$this->check('find() includes other languages', true, $languages->find('')->has($languages->getDefault()));
			$this->check('find(include=hidden) includes hidden language', 1, $languages->find("name=$name, include=hidden")->count());
			$this->check('find(status=hidden) finds hidden language', true, $languages->find('status=hidden')->has($language));
			$this->check('find() with findAll option includes hidden language', 1, $languages->find("name=$name", array('findAll' => true))->count());
			$this->check('get() returns hidden language', $language->id, $languages->get($name)->id);
			$this->check('getAll() includes hidden language', true, $languages->getAll()->has($language));
		} finally {
			$language = $pages->get("id=$language->id, include=all");
			$language->of(false);
			$language->status = $status;
			$language->save();
			$languages->reloadLanguages();
		}
	}

	/**
	 * Test Language object
	 *
	 */
	protected function testLanguageObject() {
		$languages = $this->wire()->languages;
		$default = $languages->getDefault();

		$this->check('Default language is Language', true, $default instanceof Language);
		$this->check('Language extends Page', true, $default instanceof Page);
		$this->check('Language::isDefault() true for default', true, $default->isDefault());
		$this->check('Language isDefault property true for default', true, $default->isDefault);
		$this->check('Language::getPagesManager() returns $languages', true, $default->getPagesManager() === $languages);
		$this->check('Language translator property returns LanguageTranslator', true, $default->translator instanceof LanguageTranslator);
	}

	/**
	 * Test request-scoped language switching
	 *
	 */
	/**
	 * TODO: add coverage for set/unset pairing leaving no saved language armed.
	 *
	 * This method exercises setLanguage()/unsetLanguage() and setDefault()/unsetDefault()
	 * but only checks $user->language afterward, never whether a saved language is still
	 * held internally. That gap hid a bug where unsetDefault() restored its saved language
	 * without clearing it, so a later correctly paired setDefault()/unsetDefault() elsewhere
	 * in the same request would restore a language saved by this test (fixed 3.0.272).
	 *
	 * Worth asserting that after a full set/unset cycle a further unsetLanguage() and
	 * unsetDefault() are both no-ops and leave $user->language alone.
	 *
	 */
	protected function testLanguageSwitching() {
		$languages = $this->wire()->languages;
		$user = $this->wire()->user;
		$default = $languages->getDefault();
		$other = $this->getOtherLanguage();

		$languages->setLanguage($default);
		$this->check('setLanguage(default) makes default current', true, $default->isCurrent());
		$this->check('setLanguage(same) returns false', false, $languages->setLanguage($default));

		if($other) {
			$changed = $languages->setLanguage($other);
			$this->check('setLanguage(other) returns true when changed', true, $changed);
			$this->check('setLanguage(other) changes current user language', $other->id, $user->language->id);
			$this->check('Other language isCurrent() true after setLanguage()', true, $other->isCurrent());
			$this->check('unsetLanguage() restores previous language', true, $languages->unsetLanguage());
			$this->check('unsetLanguage() restored default language', $default->id, $user->language->id);

			$languages->setLanguage($other);
			$languages->setDefault();
			$this->check('setDefault() changes current user language to default', $default->id, $user->language->id);
			$languages->unsetDefault();
			$this->check('unsetDefault() restores language before setDefault()', $other->id, $user->language->id);
			$languages->unsetLanguage();
		}
	}

	/**
	 * Test LanguagesPageFieldValue behavior
	 *
	 */
	protected function testLanguagesPageFieldValue() {
		$languages = $this->wire()->languages;
		$user = $this->wire()->user;
		$default = $languages->getDefault();
		$other = $this->getOtherLanguage();
		$page = $this->getTestPage();
		$field = $this->wire()->fields->get('title');

		$value = new LanguagesPageFieldValue($page, $field, array(
			'default' => 'Default value',
		));

		$this->check('LanguagesPageFieldValue created', true, $value instanceof LanguagesPageFieldValue);
		$this->check('getDefaultValue() returns default value', 'Default value', $value->getDefaultValue());
		$this->check('getLanguageValue(default object) returns default value', 'Default value', $value->getLanguageValue($default));
		$this->check('getLanguageValue(default name) returns default value', 'Default value', $value->getLanguageValue($default->name));
		$this->check('getLanguageValue(default ID) returns default value', 'Default value', $value->getLanguageValue($default->id));
		$this->check('__toString() returns current language value', 'Default value', (string) $value);

		if($other) {
			$value->setLanguageValue($other, 'Other value');
			$this->check('setLanguageValue(object) sets other language value', 'Other value', $value->getLanguageValue($other));
			$value->setLanguageValues(array($other->name => 'Other value 2'));
			$this->check('setLanguageValues(name) sets other language value', 'Other value 2', $value->getLanguageValue($other));
			$user->setQuietly('language', $other);
			$this->check('__toString() resolves to current language value', 'Other value 2', (string) $value);
			$value->setLanguageValue($other, '');
			$expected = (int) $field->get('langBlankInherit') === LanguagesPageFieldValue::langBlankInheritDefault ? 'Default value' : '';
			$this->check('Blank language value follows field inheritance setting', $expected, (string) $value);
			$user->setQuietly('language', $default);
		}

		$value->setLanguageValues(array('default' => '', $default->id => 'Default by ID'), true);
		$this->check('setLanguageValues(id) sets default value', 'Default by ID', $value->getDefaultValue());
		$this->check('getNonEmptyValue() returns non-empty value', 'Default by ID', $value->getNonEmptyValue('fallback'));
	}

	/**
	 * Field inheritance overrides must apply even when a value was loaded unformatted.
	 */
	protected function testLanguageValueFieldContext() {
		$other = $this->getOtherLanguage();
		if(!$other) return;
		$user = $this->wire()->user;
		$originalLanguage = $user->language;
		$template = clone $this->getTestPage()->template;
		$fieldgroup = clone $template->fieldgroup;
		$template->fieldgroup = $fieldgroup;
		$template->noLang = 0;
		$field = clone $this->wire()->fields->get('title');
		$page = $this->wire()->pages->newPage($template);
		try {
			$user->setQuietly('language', $other);
			foreach([0 => 1, 1 => 0] as $global => $context) {
				$field->langBlankInherit = $global;
				$fieldgroup->setFieldContextArray($field->id, ['langBlankInherit' => $context]);
				$value = new LanguagesPageFieldValue($page, $field, ['default' => 'Default title']);
				$page->of(false);
				$page->title = $value;
				$this->check("Raw blank translation is unchanged with context $context", '', $page->getLanguageValue($other, 'title'));
				$page->of(true);
				$expected = $context ? '' : 'Default title';
				$this->check("Formatted title follows context $context instead of global $global", $expected, $page->title);
				$this->check("Formatted language access follows context $context", $expected, $page->getLanguageValue($other, 'title'));
				$value->setLanguageValue($other, 'Translated title');
				$this->check("Nonblank translation is preserved with context $context", 'Translated title', (string) $value);
			}
			$owner = clone $this->getTestPage();
			$ownerTemplate = clone $owner->template;
			$ownerTemplate->noLang = 0;
			$owner->template = $ownerTemplate;
			$repeater = $this->wire(new RepeaterPage($template));
			$repeater->setForPage($owner);
			$field->langBlankInherit = LanguagesPageFieldValue::langBlankInheritDefault;
			$fieldgroup->setFieldContextArray($field->id, ['langBlankInherit' => LanguagesPageFieldValue::langBlankInheritNone]);
			$value = new LanguagesPageFieldValue($repeater, $field, ['default' => 'Default title']);
			$this->check('Repeater blank translation follows its own template context', '', (string) $value);
			$ownerTemplate->noLang = 1;
			$this->check('Repeater still inherits noLang from its owner', 'Default title', (string) $value);
			$value->setLanguageValue($other, 'Translated title');
			$this->check('Repeater owner noLang still overrides nonblank translations', 'Default title', (string) $value);
			$fieldgroup->setFieldContextArray($field->id, ['langBlankInherit' => LanguagesPageFieldValue::langBlankInheritDefault]);
			$field->flags = $field->flags | Field::flagFieldgroupContext;
			$field->langBlankInherit = LanguagesPageFieldValue::langBlankInheritNone;
			$value = new LanguagesPageFieldValue($page, $field, ['default' => 'Default title']);
			$this->check('An explicitly contextual field keeps its inheritance setting', '', (string) $value);
			$admin = $this->wire()->pages->get($this->wire()->config->adminRootPageID);
			$adminValue = new LanguagesPageFieldValue($admin, $field, ['default' => 'Admin title']);
			$this->check('Admin title still inherits the default when blank', 'Admin title', (string) $adminValue);
			$user->setQuietly('language', $this->wire()->languages->getDefault());
			$this->check('Default language still uses its own value', 'Default title', (string) $value);
		} finally {
			$user->setQuietly('language', $originalLanguage);
		}
	}

	/**
	 * Test Inputfield language value hooks
	 *
	 */
	protected function testInputfieldLanguageValues() {
		$languages = $this->wire()->languages;
		$modules = $this->wire()->modules;
		$default = $languages->getDefault();
		$other = $this->getOtherLanguage();

		$inputfield = $modules->get('InputfieldText');
		$inputfield->name = WireTests::fieldPrefix . 'language';
		$inputfield->value = 'Default input';

		$this->check('Inputfield getLanguageValue(default) returns value', 'Default input', $inputfield->getLanguageValue($default));
		$inputfield->setLanguageValue($default, 'Default input 2');
		$this->check('Inputfield setLanguageValue(default) updates value', 'Default input 2', $inputfield->value);

		if($other) {
			$inputfield->setLanguageValue($other, 'Other input');
			$this->check('Inputfield setLanguageValue(other) stores value{id}', 'Other input', $inputfield->get("value$other"));
			$this->check('Inputfield getLanguageValue(other) returns other value', 'Other input', $inputfield->getLanguageValue($other));
		}
	}

	/**
	 * Test Page language value hooks without saving
	 *
	 */
	protected function testPageLanguageHooks() {
		$languages = $this->wire()->languages;
		$default = $languages->getDefault();
		$other = $this->getOtherLanguage();
		$page = $this->getTestPage();
		$field = $this->wire()->fields->get('title');
		$original = $page->getUnformatted('title');
		$value = new LanguagesPageFieldValue($page, $field, array('default' => 'Default page title'));

		$page->set('title', $value);
		$page->setLanguageValue($default, 'title', 'Default hook title');
		$this->check('Page::setLanguageValue(default, field) sets value', 'Default hook title', $page->getLanguageValue($default, 'title'));
		$this->check('Page::getLanguageValues(field) includes default', 'Default hook title', $page->getLanguageValues('title')[$default->name]);

		if($other) {
			$page->setLanguageValues('title', array($other->name => 'Other hook title'));
			$this->check('Page::setLanguageValues(name) sets other language value', 'Other hook title', $page->getLanguageValue($other, 'title'));
			$values = $page->getLanguageValues('title', array($default->name, $other->name));
			$this->check('Page::getLanguageValues(languages) includes requested other language', 'Other hook title', $values[$other->name]);
		}

		$page->set('title', $original);
	}

	/**
	 * Test LanguageTranslator basics without writing files
	 *
	 */
	protected function testTranslator() {
		$language = $this->wire()->languages->getDefault();
		$translator = $language->translator;
		$file = 'site/templates/wiretests-language.php';
		$textdomain = $translator->filenameToTextdomain($file);
		$hash = $translator->setTranslation($textdomain, 'Hello language', 'Translated language');

		$this->check('filenameToTextdomain() converts site path', 'site--templates--wiretests-language-php', $textdomain);
		$this->check('setTranslation() returns hash', true, strlen($hash) === 32);
		$this->check('getTranslation() returns in-memory translation', 'Translated language', $translator->getTranslation($textdomain, 'Hello language'));
		$this->check('getTranslationOrFalse() returns false on miss', false, $translator->getTranslationOrFalse($textdomain, 'Missing language text'));
		$this->check('getTranslations() includes set translation', true, isset($translator->getTranslations($textdomain)[$hash]));
	}

	/**
	 * setTranslation() and removeTranslation() keep the existing translations of a textdomain that is
	 * not loaded in memory, rather than saveTextdomain() replacing the file (processwire/processwire-issues#2366)
	 *
	 */
	protected function testTranslatorSave() {
		$language = $this->wire()->languages->getDefault();
		$translator = $language->translator;
		$textdomain = $translator->filenameToTextdomain('site/templates/wiretests-language-save.php');
		$file = $language->filesManager()->path() . "$textdomain.json";
		$count = function() use($file) {
			return is_file($file) ? count(json_decode(file_get_contents($file), true)['translations']) : 0;
		};
		try {
			$translator->unloadTextdomain($textdomain);
			$translator->setTranslation($textdomain, 'Contact', 'Translated contact');
			$translator->setTranslation($textdomain, 'Terms', 'Translated terms');
			$translator->saveTextdomain($textdomain);
			$translator->unloadTextdomain($textdomain);
			$translator->setTranslation($textdomain, 'Privacy', 'Translated privacy');
			$translator->saveTextdomain($textdomain);
			$this->check('setTranslation() on unloaded textdomain keeps saved translations', 3, $count());
			$translator->unloadTextdomain($textdomain);
			$translator->removeTranslation($textdomain, 'Translated contact');
			$translator->saveTextdomain($textdomain);
			$this->check('removeTranslation() on unloaded textdomain removes only that one', 2, $count());
		} finally {
			$translator->unloadTextdomain($textdomain);
			if(is_file($file)) $this->wire()->files->unlink($file);
		}
	}

	/**
	 * Test LanguagePorter availability
	 *
	 */
	protected function testPorter() {
		$language = $this->wire()->languages->getDefault();
		$this->check('Language::porter() returns LanguagePorter', true, $language->porter() instanceof LanguagePorter);
		$this->check('Language porter property returns LanguagePorter', true, $language->porter instanceof LanguagePorter);

		$this->writeTestExportFile();
		$csv = $language->porter->exportCsv(array(
			'source' => 'site/templates/',
			'scope' => 'all',
			'exportTo' => 'string',
		));

		$this->check('LanguagePorter exportCsv(scope=all) returns CSV header', true, strpos($csv, 'en,default,description,file,hash') === 0);
		$this->check('LanguagePorter exportCsv(scope=all) discovers source file', true, strpos($csv, self::testExportFile) !== false);
		$this->check('LanguagePorter exportCsv(scope=all) exports phrase text', true, strpos($csv, 'WireTests porter export') !== false);

		$other = $this->getOtherLanguage();
		$csv = $this->translateCsvString($csv, 'WireTests porter export', 'WireTests porter translated');
		$count = $other->porter->importCsvStr($csv, array('quiet' => true));
		$textdomain = $other->translator->filenameToTextdomain(self::testExportFile);

		$this->check('LanguagePorter importCsvStr() imports CSV string rows', true, $count > 0);
		$this->check('LanguagePorter importCsvStr() saves imported translation', 'WireTests porter translated', $other->translator->getTranslation($textdomain, 'WireTests porter export'));

		$csv = $this->translateCsvString($csv, 'WireTests porter export', 'WireTests porter translated again');
		$count = $other->porter->importCsv($csv, array('quiet' => true));
		$other->translator->unloadTextdomain($textdomain);

		$this->check('LanguagePorter importCsv() detects CSV string input', true, $count > 0);
		$this->check('LanguagePorter importCsv() saves detected CSV string', 'WireTests porter translated again', $other->translator->getTranslation($textdomain, 'WireTests porter export'));
	}

	/**
	 * Test LanguageSupportPageNames hooks when installed
	 *
	 */
	protected function testPageNameHooks() {
		$modules = $this->wire()->modules;
		if(!$modules->isInstalled('LanguageSupportPageNames')) {
			$this->ok('LanguageSupportPageNames not installed, skipping page name hooks');
			return;
		}

		$languages = $this->wire()->languages;
		$default = $languages->getDefault();
		$other = $this->getOtherLanguage();
		$page = $this->wire()->pages->newPage(array(
			'template' => $this->getTestPage()->template,
			'parent' => $this->getTestPage()->parent,
			'name' => 'wiretests-language-name',
			'title' => 'WireTests language name',
		));

		$page->setLanguageName($default, 'wiretests-language-name-default');
		$this->check('Page::setLanguageName(default) sets name', 'wiretests-language-name-default', $page->getLanguageName($default));
		$this->check('Page::getLanguageName() includes default', 'wiretests-language-name-default', $page->getLanguageName()[$default->name]);
		$page->setLanguageStatus($default, true);
		$this->check('Page::getLanguageStatus(default) returns true', true, $page->getLanguageStatus($default));

		if($other) {
			$page->setLanguageName($other, 'wiretests-language-name-other');
			$this->check('Page::setLanguageName(other) sets language name', 'wiretests-language-name-other', $page->getLanguageName($other));
			$page->setLanguageStatus($other, false);
			$this->check('Page::setLanguageStatus(other,false) stores inactive status', false, $page->getLanguageStatus($other));
			$page->setLanguageStatus(array($other->name => true));
			$this->check('Page::setLanguageStatus(array) stores active status', true, $page->getLanguageStatus($other));
		}
	}

	/**
	 * Test locale helpers in read-only/get mode
	 *
	 */
	protected function testLocaleHelpers() {
		$languages = $this->wire()->languages;
		$default = $languages->getDefault();
		$locale = $languages->getLocale();

		$this->check('Languages::getLocale() returns locale string or false', true, is_string($locale) || $locale === false);
		$this->check('Languages::getLocale(category, language) returns locale string or false', true, is_string($languages->getLocale(LC_ALL, $default)) || $languages->getLocale(LC_ALL, $default) === false);
		$this->check('Language::getLocale() proxies Languages::getLocale()', $languages->getLocale(LC_ALL, $default), $default->getLocale());
	}

	/**
	 * Test language-alternate field resolution
	 *
	 */
	protected function testLanguageAlternateFields() {
		$modules = $this->wire()->modules;
		if(!$modules->isInstalled('LanguageSupportFields')) {
			$this->ok('LanguageSupportFields not installed, skipping language-alternate field tests');
			return;
		}

		$other = $this->getOtherLanguage();
		if(!$other || !$this->altFieldName) {
			$this->ok('No non-default language available, skipping language-alternate field tests');
			return;
		}

		$pages = $this->wire()->pages;
		$page = $this->getTestPage();
		$baseName = $this->altBaseName;
		$altName = $this->altFieldName;
		$user = $this->wire()->user;

		// Set values with output formatting off
		$page->of(false);
		$page->set($baseName, 'Default alternate value');
		$page->set($altName, 'Other alternate value');
		$page->save();

		// Switch to other language with output formatting on
		$user->setQuietly('language', $other);
		$page = $pages->getFresh($page->id);
		$page->of(true);
		$this->check('Alternate field returns other language value with output formatting on', 'Other alternate value', $page->get($baseName));
		$this->check('Alternate field name always returns its own value', 'Other alternate value', $page->get($altName));

		// Clear alternate field and test fallback to default
		$page->of(false);
		$page->set($altName, '');
		$page->save($altName);
		$page = $pages->getFresh($page->id);
		$page->of(true);
		$this->check('Alternate field falls back to default when empty', 'Default alternate value', $page->get($baseName));

		// With output formatting off, no substitution occurs
		$page->of(false);
		$page->set($altName, 'Other alternate value');
		$page->save($altName);
		$this->check('Base field returns default value with output formatting off', 'Default alternate value', $page->getUnformatted($baseName));

		// Selector on base field should also search the alternate field
		$user->setQuietly('language', $other);
		$match = $pages->findOne("template=wire-test, include=hidden, $baseName*='Other alternate value'");
		$this->check('Selector on base field searches alternate field', $page->id, $match->id);

		// Alternate field textformatters are applied once (processwire/processwire-issues#2372)
		$altField = $this->wire()->fields->get($altName);
		$textformatters = $altField->get('textformatters');
		$altField->set('textformatters', array('TextformatterEntities'));
		try {
			$page->of(false);
			$page->set($altName, 'A & B');
			$page->save($altName);
			$page = $pages->getFresh($page->id);
			$page->of(true);
			$this->check('Alternate field formats its own value once', 'A &amp; B', $page->get($altName));
			$this->check('Base field returns alternate value formatted once', 'A &amp; B', $page->get($baseName));
		} finally {
			$altField->set('textformatters', $textformatters);
		}

		// Restore original language and clean up values
		$user->setQuietly('language', $this->originalLanguage);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$page->set($baseName, '');
		$page->set($altName, '');
		$page->save();
	}

	/**
	 * A multi-language field that also has language-alternate fields still renders all of its
	 * languages, while a non-multi-language one renders only the default language input
	 * (processwire/processwire-issues#1935)
	 *
	 */
	protected function testLanguageAlternateFieldsRender() {
		if(!$this->altFieldName || !$this->wire()->modules->isInstalled('LanguageSupportFields')) {
			$this->ok('Language-alternate fields not available, skipping render test');
			return;
		}
		$languages = $this->wire()->languages;
		$modules = $this->wire()->modules;
		$name = $this->altBaseName;
		$expected = [];
		foreach($languages as $language) {
			$expected[] = $language->isDefault() ? $name : "{$name}__$language->id";
		}
		$getRenderedNames = function(Inputfield $inputfield) use($name) {
			preg_match_all('/\bname=["\'](' . preg_quote($name, '/') . '(?:__\d+)?)["\']/', $inputfield->render(), $matches);
			return $matches[1];
		};
		
		$inputfield = $modules->get('InputfieldText');
		$inputfield->attr('name', $name);
		$inputfield->set('useLanguages', true);
		$this->check('Multi-language field with alternates renders all languages', $expected, $getRenderedNames($inputfield));
		
		$inputfield = $modules->get('InputfieldText');
		$inputfield->attr('name', $name);
		$this->check('Non-multi-language field with alternates renders default language only', [$name], $getRenderedNames($inputfield));
	}

	/**
	 * Create language-alternate test fields if needed
	 *
	 */
	protected function ensureAlternateFields() {
		$modules = $this->wire()->modules;
		if(!$modules->isInstalled('LanguageSupportFields')) return;

		$other = $this->getOtherLanguage();
		if(!$other) return;

		$fields = $this->wire()->fields;
		$page = $this->getTestPage();

		// language names with dashes/dots become underscores in alternate field names
		$langSuffix = str_replace(array('-', '.'), '_', $other->name);
		$this->altFieldName = $this->altBaseName . '_' . $langSuffix;

		$baseField = $fields->get($this->altBaseName);
		if(!$baseField) {
			$baseField = new TextField();
			$baseField->name = $this->altBaseName;
			$baseField->type = $modules->get('FieldtypeText');
			$baseField->label = 'WireTests Alternate Base';
			$baseField->save();
		}

		$altField = $fields->get($this->altFieldName);
		if(!$altField) {
			$altField = new TextField();
			$altField->name = $this->altFieldName;
			$altField->type = $modules->get('FieldtypeText');
			$altField->label = 'WireTests Alternate Language';
			$altField->save();
		}

		$fieldgroup = $page->template->fieldgroup;
		if(!$fieldgroup->hasField($baseField)) {
			$fieldgroup->add($baseField);
			$fieldgroup->save();
		}
		if(!$fieldgroup->hasField($altField)) {
			$fieldgroup->add($altField);
			$fieldgroup->save();
		}

		// Update LanguageSupportFields' in-memory alternate-field cache so the newly
		// created fields are recognized in this same request.
		$lsFields = $modules->get('LanguageSupportFields');
		$property = new \ReflectionProperty($lsFields, 'multilangAlternateFields');
		if(PHP_VERSION_ID < 80100) $property->setAccessible(true);
		$cache = $property->getValue($lsFields);
		$cache[$this->altBaseName] = array($this->altFieldName);
		$property->setValue($lsFields, $cache);
	}

	/**
	 * Get first non-default language, if present
	 *
	 * @return Language|null
	 *
	 */
	protected function getOtherLanguage() {
		if($this->testLanguage && $this->testLanguage->id) return $this->testLanguage;
		foreach($this->wire()->languages as $language) {
			if(!$language->isDefault()) return $language;
		}
		return null;
	}

	/**
	 * Create temporary non-default language if needed
	 *
	 */
	protected function createTestLanguage() {
		$languages = $this->wire()->languages;
		$language = $languages->getLanguage(self::testLanguageName);
		if($language) return;

		$language = $languages->add(self::testLanguageName);
		if(!$language || !$language->id) $this->fail('Unable to create temporary language');

		$language->title = 'WireTests Language';
		$languages->save($language);
		$languages->reloadLanguages();
		$this->testLanguage = $languages->getLanguage(self::testLanguageName);

		$this->check('Temporary test language created', true, $this->testLanguage instanceof Language);
	}

	/**
	 * Delete temporary language created by this test
	 *
	 */
	protected function deleteTestLanguage() {
		if(!$this->testLanguage || !$this->testLanguage->id) return;

		$languages = $this->wire()->languages;
		$language = $languages->get($this->testLanguage->id);
		if($language instanceof Language && $language->id) {
			$languageID = $language->id;
			$languages->delete($language);
			$this->wire()->pages->uncacheAll();
			$languages->reloadLanguages();
			$this->cleanupLanguageRuntimeReferences($languageID);
			if($this->originalLanguage && $this->originalLanguage->id) {
				$this->wire()->user->setQuietly('language', $this->originalLanguage);
			}
		}

		$this->testLanguage = null;
	}

	/**
	 * Write temporary source file used by LanguagePorter discovery test
	 *
	 */
	protected function writeTestExportFile() {
		$filename = $this->wire()->config->paths->root . self::testExportFile;
		$data = "<?php namespace ProcessWire;\n__('WireTests porter export', __FILE__); // Porter export test\n";
		file_put_contents($filename, $data);
	}

	/**
	 * Delete temporary source file used by LanguagePorter discovery test
	 *
	 */
	protected function deleteTestExportFile() {
		$filename = $this->wire()->config->paths->root . self::testExportFile;
		if(is_file($filename)) unlink($filename);
	}

	/**
	 * Replace one translation cell in a CSV string
	 *
	 * @param string $csv
	 * @param string $original
	 * @param string $translated
	 * @return string
	 *
	 */
	protected function translateCsvString($csv, $original, $translated) {
		$input = fopen('php://temp', 'r+');
		$output = fopen('php://temp', 'r+');
		fwrite($input, $csv);
		rewind($input);

		while(($row = fgetcsv($input, 8192, ',', '"', '\\')) !== false) {
			if(isset($row[0]) && $row[0] === $original) $row[1] = $translated;
			fputcsv($output, $row, ',', '"', '\\');
		}

		rewind($output);
		$csv = stream_get_contents($output);
		fclose($input);
		fclose($output);

		return $csv;
	}

	/**
	 * Remove request-local references for a deleted temporary language
	 *
	 * @param int $languageID
	 *
	 */
	protected function cleanupLanguageRuntimeReferences($languageID) {
		$languageID = (int) $languageID;
		unset(PageProperties::$languageProperties["name$languageID"]);
		unset(PageProperties::$languageProperties["status$languageID"]);

		$fields = $this->wire()->fields;
		$property = new \ReflectionProperty($fields, 'nativeNamesLocal');
		if(PHP_VERSION_ID < 80100) $property->setAccessible(true);
		$nativeNamesLocal = $property->getValue($fields);
		unset($nativeNamesLocal["name$languageID"]);
		unset($nativeNamesLocal["status$languageID"]);
		$property->setValue($fields, $nativeNamesLocal);

		foreach(array('PageFinder', 'PageFinder2') as $className) {
			$class = __NAMESPACE__ . "\\$className";
			$property = new \ReflectionProperty($class, 'pagesColumns');
			if(PHP_VERSION_ID < 80100) $property->setAccessible(true);
			$pagesColumns = $property->getValue();
			foreach($pagesColumns as $key => $columns) {
				unset($pagesColumns[$key]["name$languageID"]);
				unset($pagesColumns[$key]["status$languageID"]);
			}
			$property->setValue(null, $pagesColumns);
		}
	}

	/**
	 * Count iterable languages
	 *
	 * @param Languages $languages
	 * @return int
	 *
	 */
	protected function countLanguages(Languages $languages) {
		$n = 0;
		foreach($languages as $language) {
			if($language instanceof Language) $n++;
		}
		return $n;
	}

	/**
	 * Count non-default languages
	 *
	 * @return int
	 *
	 */
	protected function countNonDefaultLanguages() {
		$n = 0;
		foreach($this->wire()->languages as $language) {
			if(!$language->isDefault()) $n++;
		}
		return $n;
	}
}
