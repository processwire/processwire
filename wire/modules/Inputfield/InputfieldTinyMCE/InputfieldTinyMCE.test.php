<?php namespace ProcessWire;

/**
 * Tests for ProcessWire InputfieldTinyMCE module.
 *
 */
class WireTest_InputfieldTinyMCE extends WireTest {

	public function execute() {
		$this->testBasicProperties();
		$this->testSettingNames();
		$this->testInvalidStylesParser();
		$this->testRenderAndProcess();
		$this->testPurifyInput();
		$this->testContentCssUrls();
		$this->testDisabledProcessWirePlugins();
		$this->testRenderReadyHook();
		$this->testConfigInputfields();
	}

	protected function newInputfield($name = 'body') {
		$f = $this->wire()->modules->get('InputfieldTinyMCE');
		$f->attr('name', $name);
		$f->attr('id', "Inputfield_$name");
		return $f;
	}

	protected function processInput(InputfieldTinyMCE $f, $value) {
		$name = $f->attr('name');
		$data = array($name => $value);
		$input = new WireInputData($data);
		return $f->processInput($input);
	}

	protected function testBasicProperties() {
		$f = $this->newInputfield();

		$this->check('module returns InputfieldTinyMCE', true, $f instanceof InputfieldTinyMCE);
		$this->check('extends InputfieldTextarea', true, $f instanceof InputfieldTextarea);
		$this->check('TinyMCE version constant', '6.8.2', InputfieldTinyMCE::mceVersion);
		$this->check('initialized property true after module init', true, $f->initialized);
		$this->check('default inlineMode', 0, $f->inlineMode);
		$this->check('default lazyMode', 1, $f->lazyMode);
		$this->check('extPluginOpts is string', true, is_string($f->extPluginOpts));
		$this->check('default headlines are h1-h6 once each', array('h1','h2','h3','h4','h5','h6'), $f->headlines);
		$this->check('settings helper available', true, $f->settings instanceof InputfieldTinyMCESettings);
		$this->check('configs helper available', true, $f->configs instanceof InputfieldTinyMCEConfigs);
		$this->check('tools helper available', true, $f->tools instanceof InputfieldTinyMCETools);
		$this->check('formats helper available', true, $f->formats instanceof InputfieldTinyMCEFormats);
		$this->check('useFeature detects default purifier feature', true, $f->useFeature('purifier'));
		$this->check('useFeature inline false by default', false, $f->useFeature('inline'));

		$f->inlineMode = 1;
		$this->check('useFeature inline true when inlineMode enabled', true, $f->useFeature('inline'));

		$f->setConfigName('custom_body');
		$this->check('setConfigName/getConfigName round trip', 'custom_body', $f->getConfigName());
		$this->check('configurable defaults true', true, $f->configurable());
		$f->configurable(false);
		$this->check('configurable false after set', false, $f->configurable());
		$this->check('mcePath returns TinyMCE directory', 'tinymce-' . InputfieldTinyMCE::mceVersion . '/', $f->mcePath(), '$=');
		$this->check('mcePath path exists', true, is_dir($f->mcePath()));
		$this->check('getDirectionality returns ltr or rtl', true, in_array($f->getDirectionality(), array('ltr', 'rtl')));
	}

	protected function testSettingNames() {
		$f = $this->newInputfield();

		$tinymce = $f->getSettingNames('tinymce');
		$this->check('tinymce setting names include toolbar', true, in_array('toolbar', $tinymce));
		$this->check('tinymce setting names include external_plugins once', 1, count(array_keys($tinymce, 'external_plugins')));

		$module = $f->getSettingNames('module');
		$this->check('module setting names include extPluginOpts', true, in_array('extPluginOpts', $module));
		$this->check('module setting names omit typo extPluginOptions', false, in_array('extPluginOptions', $module));

		$combined = $f->getSettingNames('tinymce field');
		$this->check('combined setting names include field setting', true, in_array('inlineMode', $combined));

		$threw = false;
		try {
			$f->getSettingNames('not_a_group');
		} catch(WireException $e) {
			$threw = true;
		}
		$this->check('getSettingNames throws for unknown group', true, $threw);
	}

	protected function testInvalidStylesParser() {
		$f = $this->newInputfield();
		$formats = $f->formats;

		$parsed = $formats->invalidStylesStrToArray('a=background|background-color line-height color');
		$this->check('tag-specific invalid styles parsed', 'background background-color', $parsed['a']);
		$this->check('global invalid styles do not inherit tag-specific values', 'line-height color', $parsed['*']);

		$parsed = $formats->invalidStylesStrToArray('table|td=height td=width color');
		$this->check('multi-element invalid style applies to first element', 'height', $parsed['table']);
		$this->check('same element styles merge rather than overwrite', 'height width', $parsed['td']);
		$this->check('bare style parsed globally', 'color', $parsed['*']);

		$parsed = $formats->invalidStylesStrToArray('color', array('*' => array('font-size')));
		$this->check('merge argument preserves existing global styles', 'font-size color', $parsed['*']);
	}

	protected function testRenderAndProcess() {
		$f = $this->newInputfield('tinymce_body');
		$f->val('<p>Hello</p>');
		$html = $f->render();

		$this->check('render outputs textarea editor', '<textarea ', $html, '*=');
		$this->check('render adds TinyMCE editor class', 'InputfieldTinyMCEEditor', $html, '*=');
		$this->check('render includes init script in normal lazy mode', 'InputfieldTinyMCE.init', $html, '*=');

		$this->processInput($f, '<p>Updated</p>');
		$this->check('processInput updates value', '<p>Updated</p>', $f->val());

		$f = $this->newInputfield('inline_body');
		$f->inlineMode = 2;
		$f->height = 220;
		$f->val('<p>Inline</p>');
		$html = $f->render();
		$this->check('inline render outputs content body div', 'InputfieldTinyMCEInline', $html, '*=');
		$this->check('fixed inline mode includes height style', 'height:220px', $html, '*=');

		$f = $this->newInputfield('readonly_body');
		$f->val('<p>Read</p><script>alert(1)</script>');
		$html = $f->renderValue();
		$this->check('renderValue wraps sanitized content', 'mce-content-body', $html, '*=');
		$this->check('renderValue removes script tag', false, strpos($html, '<script') !== false);
	}

	protected function testPurifyInput() {
		$f = $this->newInputfield('purify_body');
		$previous = '<p>Original</p>';
		$f->val($previous);
		$submitted = $previous . '<script>alert(1)</script>';

		$this->check('purifier removes disallowed HTML', $previous, $f->tools->purifyValue($submitted));
		$this->processInput($f, $submitted);
		$this->check('processInput retains purified value when unchanged', $previous, $f->val());

		$f = $this->newInputfield('purify_styles');
		$f->toggles = array(InputfieldTinyMCE::toggleRemoveStyles);
		$tools = $f->tools;
		$this->check('remove styles toggle removes style attributes', '<p class="c">a</p><p>b</p>',
			$tools->purifyValueToggles('<p class="c" style="color:red">a</p><p style="color:red">b</p>'));
		$this->check('remove styles toggle leaves text alone', '<p>Use style="x" here</p>',
			$tools->purifyValueToggles('<p>Use style="x" here</p>'));
		$value = '<p title="a style=\'">b\' " onmouseover="x" z</p>';
		$this->check('remove styles toggle does not match across attribute values', $value, $tools->purifyValueToggles($value));
	}


	/**
	 * content_css URLs: cache busting, arrays and external URLs
	 * 
	 * processwire/processwire-issues#1981
	 * 
	 */
	protected function testContentCssUrls() {
		$config = $this->wire()->config;
		$f = $this->newInputfield('css_body');
		$settings = $f->settings;
		$wireUrl = $config->urls($f) . 'content_css/wire.css';
		$wireFile = $config->paths($f) . 'content_css/wire.css';
		$wireVersion = base_convert((int) filemtime($wireFile), 10, 36);

		$this->check('local content CSS has filemtime version', "$wireUrl?$wireVersion", $settings->getContentCssUrl('wire'));
		$this->check('versioned content CSS URL is unchanged on second pass', "$wireUrl?$wireVersion", $settings->getContentCssUrl($settings->getContentCssUrl('wire')));
		$this->check('content CSS with query string is left alone', $config->urls->root . 'site/templates/x.css?v=2', $settings->getContentCssUrl('/site/templates/x.css?v=2'));
		$this->check('external content CSS is left alone', 'https://example.com/a.css', $settings->getContentCssUrl('https://example.com/a.css'));
		$this->check('protocol-relative content CSS is left alone', '//example.com/css?family=x', $settings->getContentCssUrl('//example.com/css?family=x'));

		$urls = $settings->getContentCssUrl(array('wire', 'https://example.com/a.css'));
		$this->check('content CSS array returns array', array("$wireUrl?$wireVersion", 'https://example.com/a.css'), $urls);
		$prepared = $settings->prepareSettingsForOutput(array('content_css' => array('wire', 'https://example.com/a.css')));
		$this->check('prepareSettingsForOutput accepts content CSS array', $urls, $prepared['content_css']);

		$f = $this->newInputfield('css_custom_body');
		$f->content_css = 'custom';
		$f->content_css_url = 'https://example.com/custom.css';
		$this->check('external custom content CSS URL is left alone', 'https://example.com/custom.css', $f->settings->getContentCssUrl());
	}

	/**
	 * Settings changed by a renderReadyHook hook are applied
	 * 
	 * processwire/processwire-issues#1981
	 * 
	 */
	protected function testDisabledProcessWirePlugins() {
		$readSettings = function(InputfieldTinyMCE $f) {
			$f->renderReady();
			$js = $this->wire()->config->js('InputfieldTinyMCE');
			$name = $f->getConfigName();
			$named = isset($js['settings'][$name]) ? $js['settings'][$name] : [];
			$data = json_decode($f->wrapAttr('data-settings'), true);
			return array_merge($f->settings->getDefaults(), $named, $data);
		};
		foreach(['default', 'disabled_plugins_named'] as $configName) {
			foreach([[], ['pwlink'], ['pwimage'], ['pwlink', 'pwimage']] as $enabled) {
				$f = $this->newInputfield('disabled_plugins');
				$f->hasPage = $this->wire()->pages->get(1);
				$f->setConfigName($configName . ($configName === 'default' ? '' : count($enabled) . implode('', $enabled)));
				$f->plugins = implode(' ', array_merge(['anchor', 'code', 'link', 'lists', 'table'], $enabled));
				$settings = $readSettings($f);
				foreach(['pwlink', 'pwimage'] as $plugin) {
					$this->check("$configName external $plugin follows enabled plugins: $f->plugins", in_array($plugin, $enabled), isset($settings['external_plugins'][$plugin]));
				}
				$this->check('Disabling PW plugins does not enable the core image plugin', false, in_array('image', explode(' ', $settings['plugins'])));
			}
		}
		$f = $this->newInputfield('custom_external_plugin');
		$f->hasPage = $this->wire()->pages->get(1);
		$f->plugins = 'code image link';
		$f->extPlugins = ['/test-processwire/site/custom_editor_plugin.js'];
		$f->menu = ['insert' => ['title' => 'Insert', 'items' => 'pwimage pwlink image link']];
		$settings = $readSettings($f);
		$this->check('Disabling PW plugins preserves unrelated external plugins', ['custom_editor_plugin'], array_keys($settings['external_plugins']));
		$this->check('Explicit core image and link plugins are preserved', 'code image link', $settings['plugins']);
		$this->check('Custom menu items are not replaced with other commands', 'pwimage pwlink image link', $settings['menu']['insert']['items']);
	}

	protected function testRenderReadyHook() {
		$hookId = $this->wire()->addHookBefore('InputfieldTinyMCE::renderReadyHook', function(HookEvent $event) {
			$f = $event->object;
			if($f->attr('name') !== 'hook_css_body') return;
			$f->content_css = 'custom';
			$f->content_css_url = 'https://example.com/hooked.css';
		});
		try {
			$f = $this->newInputfield('hook_css_body');
			$f->renderReady();
			$settings = json_decode($f->wrapAttr('data-settings'), true);
		} finally {
			$this->wire()->removeHook($hookId);
		}
		$this->check('renderReadyHook can change content CSS', 'https://example.com/hooked.css', isset($settings['content_css']) ? $settings['content_css'] : null);
	}


	protected function testConfigInputfields() {
		$f = $this->newInputfield();
		$config = $f->getConfigInputfields();

		$this->check('getConfigInputfields returns wrapper', true, $config instanceof InputfieldWrapper);
		$this->check('config contains inlineMode input', true, $config->getChildByName('inlineMode') instanceof InputfieldRadios);
		$this->check('config contains features input', true, $config->getChildByName('features') instanceof InputfieldCheckboxes);
	}
}
