<?php namespace ProcessWire;

/**
 * Tests for FieldtypeImage
 *
 */
class WireTest_FieldtypeImage extends WireTest {

	protected $fieldName = WireTests::fieldPrefix . 'image';
	protected $fieldNameSingle = WireTests::fieldPrefix . 'image_single';

	public function init() {
		$this->ensureFields();
	}

	public function execute() {
		$pages = $this->wire()->pages;
		$page = $this->getTestPage();
		$name = $this->fieldName;
		$template = WireTests::templateName;
		$nameSingle = $this->fieldNameSingle;
		$dir = __DIR__ . '/tests/images/';
		$imgJpg = $dir . 'test1.jpg';
		$imgPng = $dir . 'test2.png';
		$imgGif = $dir . 'GIF-google.gif';
		$imgInvalid = $dir . 'invalid-image.jpg';
		$imgJpgName = basename($imgJpg);

		foreach(array($imgJpg, $imgPng, $imgGif, $imgInvalid) as $file) {
			if(!is_file($file)) $this->fail("Test image not found: $file");
		}

		$page->of(false);
		$page->get($name)->deleteAll();
		$page->save($name);
		$this->cleanupFixtureImages($page);

		$page->get($name)->add($imgJpg);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$images = $page->get($name);
		if(!($images instanceof Pageimages)) $this->fail('Expected Pageimages, got: ' . get_class($images));
		if($images->count() !== 1) $this->fail('Expected 1 image, got: ' . $images->count());
		$this->li('Add JPG verified, count=1');

		$img = $images->first();
		if($img->ext !== 'jpg') $this->fail("Expected ext 'jpg', got: " . var_export($img->ext, true));
		if($img->width < 1 || $img->height < 1) {
			$this->fail("Expected width/height > 0, got: $img->width" . 'x' . $img->height);
		}
		$expectedRatio = round($img->width / $img->height, 2);
		if(round($img->ratio, 2) !== $expectedRatio) {
			$this->fail("Expected ratio ~$expectedRatio, got: $img->ratio");
		}
		$this->li("Pageimage properties verified: $img->width" . 'x' . "$img->height, ratio=$img->ratio, ext=$img->ext");

		$page->of(false);
		$page->get($name)->first()->description = 'foo bar baz';
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->first()->description !== 'foo bar baz') {
			$this->fail('Description mismatch: ' . var_export($page->get($name)->first()->description, true));
		}
		$this->li('Image description verified');

		$page->of(false);
		$page->get($name)->add($imgPng);
		$page->get($name)->add($imgGif);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->count() !== 3) {
			$this->fail('Expected 3 images (jpg+png+gif), got: ' . $page->get($name)->count());
		}
		$this->li('JPG + PNG + GIF added, count=3');

		$page->of(false);
		$img1 = $page->get($name)->get(basename($imgJpg));
		if(!$img1) $this->fail("Expected to find image by name '" . basename($imgJpg) . "'");
		$this->li("Get image by name verified: $img1->name");

		$variation = $img1->size(100, 100);
		if(!$variation || !is_file($variation->filename)) $this->fail('Expected size() to create a variation file');
		if($variation->width !== 100 || $variation->height !== 100) {
			$this->fail("Expected 100x100 variation, got: $variation->width" . 'x' . $variation->height);
		}
		$this->li("size(100,100) variation created: $variation->name ($variation->width" . 'x' . "$variation->height)");

		$wide = $img1->width(50);
		if(!$wide || $wide->width !== 50) {
			$this->fail('Expected width(50) variation, got: ' . ($wide ? $wide->width : 'null'));
		}
		$this->li("width(50) proportional resize verified: $wide->width" . 'x' . $wide->height);

		$page->of(false);
		$countBefore = $page->get($name)->count();
		try {
			$page->get($name)->add($imgInvalid);
			$page->save($name);
			$page = $pages->getFresh($page->id);
			$page->of(false);
			$countAfter = $page->get($name)->count();
			if($countAfter > $countBefore) {
				$this->fail("Expected invalid image to be rejected, but count went from $countBefore to $countAfter");
			}
			$this->li("Invalid image rejected (count unchanged at $countAfter)");
		} catch(WireException $e) {
			$this->li('Invalid image threw WireException (also acceptable): ' . $e->getMessage());
		}

		$page->of(false);
		$page->get($name)->deleteAll();
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		if($page->get($name)->count() !== 0) {
			$this->fail('Expected 0 images after deleteAll, got: ' . $page->get($name)->count());
		}
		$this->li('deleteAll() verified, count=0');

		$page->of(false);
		$page->get($nameSingle)->deleteAll();
		$page->save($nameSingle);

		$page->of(true);
		$val = $page->get($nameSingle);
		if($val !== null) {
			$this->fail('Expected null for empty single-image field (OF on), got: ' . var_export($val, true));
		}
		$this->li('Empty single-image field returns null (OF on) verified');

		$page->of(false);
		$page->get($nameSingle)->add($imgJpg);
		$page->save($nameSingle);
		$page = $pages->getFresh($page->id);
		$page->of(true);
		$val = $page->get($nameSingle);
		if(!($val instanceof Pageimage)) {
			$this->fail('Expected Pageimage for single-image field (OF on), got: ' . gettype($val));
		}
		$this->li("Single-image field returns Pageimage (OF on) verified: $val->name");

		$page->of(false);
		$page->get($nameSingle)->deleteAll();
		$page->save($nameSingle);

		$page->of(false);
		$page->get($name)->add($imgJpg);
		$page->save($name);
		$page = $pages->getFresh($page->id);
		$page->of(false);
		$page->get($name)->first()->description = 'foo bar baz';
		$page->save($name);
		$img = $page->get($name)->first();
		$wLess = $img->width - 1;
		$hLess = $img->height - 1;
		$selectors = array(
			"template=$template, $name=$imgJpgName",
			"template=$template, $name%=" . basename($imgJpgName, '.jpg'),
			"template=$template, $name.description%=bar",
			"template=$template, $name.width>$wLess",
			"template=$template, $name.height>$hLess",
			"template=$template, $name.ratio<1",
			"template=$template, $name.filesize>0",
			"template=$template, $name.count>0",
			"template=$template, $name!=\"\"",
		);
		foreach($selectors as $selector) {
			$p = $pages->get($selector);
			if($p->id !== $page->id) $this->fail("Selector failed: $selector");
			$this->li("Selector passed: $selector");
		}

		$page->get($name)->deleteAll();
		$page->save($name);
		$p = $pages->get("template=$template, $name=\"\"");
		if($p->id !== $page->id) $this->fail("Selector failed: $name=\"\"");
		$this->li("Selector passed: $name=\"\"");
		$this->testCrossFieldCopy($imgJpg);
		$this->testOriginalNamedLikeVariation($imgJpg);
	}

	/**
	 * An original named like a variation of another image is not treated as its variation
	 *
	 * processwire/processwire-issues#2385
	 *
	 */
	protected function testOriginalNamedLikeVariation($filename) {
		$pages = $this->wire()->pages;
		$parent = $this->getTestPage();
		foreach([ $this->fieldName, $this->fieldNameSingle ] as $otherFieldName) {
			$page = $pages->new(['parent' => $parent, 'template' => $parent->template, 'name' => 'wire-test-image-variation-' . uniqid()]);
			try {
				$page->of(false);
				$images = $page->get($this->fieldName);
				$images->add($filename);
				$page->save($this->fieldName);
				$image = $images->first();
				$other = $page->get($otherFieldName);
				$other->add($filename);
				$page->save($otherFieldName);
				$otherImage = $other->last();
				$variationName = $image->basename(false) . '.25x15.' . $image->ext();
				$otherImage->rename($variationName);
				$page->save();
				$page = $pages->getFresh($page->id);
				$page->of(false);
				$image = $page->get($this->fieldName)->first();
				$otherImage = $page->get($otherFieldName)->get("name=$variationName");
				$label = $otherFieldName === $this->fieldName ? 'in same field' : 'in another field';
				$this->check("Renamed original exists $label", true, $otherImage instanceof Pageimage && is_file($otherImage->filename));
				if(!$otherImage instanceof Pageimage) continue;
				$hash = md5_file($otherImage->filename);
				$this->check("Original $label is not listed as a variation", 0, $image->getVariations()->count());
				$image->rebuildVariations(2);
				$this->check("Original $label is not overwritten by rebuildVariations()", $hash, md5_file($otherImage->filename));
				$image->removeVariations();
				$this->check("Original $label is not deleted by removeVariations()", true, is_file($otherImage->filename));
			} finally {
				$pages->delete($page, true);
			}
		}
	}

	/**
	 * Same-page image field copies must survive deletion of either original or copy (#1863).
	 */
	protected function testCrossFieldCopy($filename) {
		$pages = $this->wire()->pages;
		$parent = $this->getTestPage();
		foreach(['source', 'destination'] as $deleteFrom) {
			$page = $pages->new(['parent' => $parent, 'template' => $parent->template, 'name' => 'wire-test-image-copy-' . uniqid()]);
			try {
				$page->of(false);
				$source = $page->get($this->fieldName);
				$destination = $page->get($this->fieldNameSingle);
				$source->add($filename);
				$page->save($this->fieldName);
				$image = $source->first();
				$destination->add($image);
				$copy = $destination->first();
				$this->check('Cross-field image remains a Pageimage', true, $copy instanceof Pageimage);
				$this->check('Cross-field image is a separate object', false, $copy === $image);
				$this->check('Cross-field image has a unique filename', false, $copy->filename === $image->filename);
				$this->check('Cross-field image belongs to destination field', $this->fieldNameSingle, $copy->field->name);
				$this->check('Cross-field image retains its dimensions', [$image->width, $image->height], [$copy->width, $copy->height]);
				$page->save();
				$page = $pages->getFresh($page->id);
				$page->of(false);
				$source = $page->get($this->fieldName);
				$destination = $page->get($this->fieldNameSingle);
				$remove = $deleteFrom === 'source' ? $source : $destination;
				$keep = $deleteFrom === 'source' ? $destination : $source;
				$keepFilename = $keep->first()->filename;
				$remove->delete($remove->first());
				$page->save($remove->field->name);
				$this->check("Deleting $deleteFrom image preserves the other field's image", true, is_file($keepFilename));
			} finally {
				$pages->delete($page, true);
			}
		}
	}

	protected function ensureFields() {
		$fields = $this->wire()->fields;
		$modules = $this->wire()->modules;
		$page = $this->getTestPage();
		$fieldtype = $modules->get('FieldtypeImage');
		$field = $fields->get($this->fieldName);
		$fieldSingle = $fields->get($this->fieldNameSingle);

		if(!$field) {
			$field = new ImageField();
			$field->name = $this->fieldName;
			$field->type = $fieldtype;
			$field->label = 'Test Image';
			$field->extensions = 'jpg jpeg png gif';
			$field->maxFiles = 0;
			$field->outputFormat = FieldtypeFile::outputFormatArray;
			$field->save();
			$this->li("Created field: $field->name");
		}

		if(!$fieldSingle) {
			$fieldSingle = new ImageField();
			$fieldSingle->name = $this->fieldNameSingle;
			$fieldSingle->type = $fieldtype;
			$fieldSingle->label = 'Test Image Single';
			$fieldSingle->extensions = 'jpg jpeg png gif';
			$fieldSingle->maxFiles = 1;
			$fieldSingle->outputFormat = FieldtypeFile::outputFormatSingle;
			$fieldSingle->save();
			$this->li("Created field: $fieldSingle->name");
		}

		$fieldgroup = $page->template->fieldgroup;
		foreach(array($field, $fieldSingle) as $f) {
			if(!$fieldgroup->hasField($f)) {
				$fieldgroup->add($f);
				$fieldgroup->save();
				$this->li("Added field to fieldgroup: $f->name");
			}
		}
	}

	protected function cleanupFixtureImages(Page $page) {
		$path = $page->filesPath();
		if(!is_dir($path)) return;
		foreach(array('test1*.jpg', 'test2*.png', 'GIF-google*.gif', 'invalid-image*.jpg') as $pattern) {
			foreach(glob($path . $pattern) as $filename) {
				$this->wire()->files->unlink($filename);
			}
		}
	}
}
