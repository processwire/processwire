<?php namespace ProcessWire;

/**
 * Tests for ProcessWire ImageSizerEngineGD
 *
 */
class WireTest_ImageSizerEngineGD extends WireTest {

	protected $testDir = '';

	public function allow() {
		if(!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
			$this->li('GD JPEG support is not available');
			return false;
		}
		if(!function_exists('exif_read_data')) {
			$this->li('EXIF PHP extension is not installed');
			return false;
		}
		return true;
	}

	public function init() {
		$this->testDir = $this->wire()->config->paths->cache . 'WireTests/ImageSizerEngineGD/';
		if(!$this->wire()->files->mkdir($this->testDir, true)) {
			$this->fail("Unable to create test directory: $this->testDir");
		}
	}

	public function execute() {
		$this->testFocusZoomWithExifOrientation();
	}

	public function finish() {
		if(!$this->testDir || !is_dir($this->testDir)) return;
		$files = $this->wire()->files;
		foreach(glob($this->testDir . '*') as $file) {
			if(is_file($file)) $files->unlink($file);
		}
	}

	/**
	 * Focus zoom crop of a portrait image stored landscape with EXIF orientation
	 *
	 * processwire/processwire-issues#1626
	 *
	 */
	protected function testFocusZoomWithExifOrientation() {
		$srcFile = $this->createOrientedPortraitJpeg($this->testDir . 'portrait-orientation-6.jpg');
		$exif = exif_read_data($srcFile);
		$this->check('fixture has EXIF orientation 6', 6, isset($exif['Orientation']) ? (int) $exif['Orientation'] : 0);
		foreach([0, 70] as $zoom) {
			$dstFile = $this->testDir . "portrait-zoom$zoom.jpg";
			if(!copy($srcFile, $dstFile)) $this->fail("Unable to copy test image to: $dstFile");
			$engine = $this->wire(new ImageSizerEngineGD());
			$engine->prepare($dstFile, [
				'quality' => 95,
				'sharpening' => 'none',
				'upscaling' => false,
				'cropping' => $zoom ? ['90%', '90%', $zoom] : ['90%', '90%'],
			]);
			$this->check("resize with focus zoom=$zoom succeeds", true, (bool) $engine->resize(100, 100));
			clearstatcache();
			$this->check("focus zoom=$zoom crop is in the focused (red) area", 'red', $this->centerColor($dstFile));
		}
	}

	/**
	 * Create a JPEG that displays as a 200x400 portrait with a red bottom-right quadrant (rest blue),
	 * stored as 400x200 pixels with EXIF orientation 6
	 *
	 * @param string $filename
	 * @return string
	 *
	 */
	protected function createOrientedPortraitJpeg($filename) {
		$width = 200;
		$height = 400;
		$im = imagecreatetruecolor($width, $height);
		imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 255));
		imagefilledrectangle($im, $width / 2, $height / 2, $width - 1, $height - 1, imagecolorallocate($im, 255, 0, 0));
		$stored = imagerotate($im, 90, 0); // counter-clockwise, which EXIF orientation 6 reverses for display
		if(!imagejpeg($stored, $filename, 95)) $this->fail("Unable to create test JPEG: $filename");
		// add an EXIF APP1 segment after the SOI marker: big-endian TIFF header with one IFD entry, Orientation=6
		$tiff = "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00" . "\x00\x00\x00\x00";
		$app1 = "Exif\x00\x00" . $tiff;
		$data = file_get_contents($filename);
		$data = substr($data, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($data, 2);
		file_put_contents($filename, $data);
		return $filename;
	}

	/**
	 * Get the dominant color at the center of the given image: 'red', 'blue' or 'other'
	 *
	 * @param string $filename
	 * @return string
	 *
	 */
	protected function centerColor($filename) {
		$im = @imagecreatefromjpeg($filename);
		if(!$im || imagesx($im) < 3 || imagesy($im) < 3) return 'other';
		$rgb = imagecolorat($im, (int) (imagesx($im) / 2), (int) (imagesy($im) / 2));
		$r = ($rgb >> 16) & 0xFF;
		$b = $rgb & 0xFF;
		if($r > 128 && $b < 128) return 'red';
		if($b > 128 && $r < 128) return 'blue';
		return 'other';
	}
}
