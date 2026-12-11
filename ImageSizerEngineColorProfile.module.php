<?php namespace ProcessWire;

/**
 * COPYRIGHT NOTICE
 * Copyright (c) 2026 Neue Rituale GbR
 * @author NR <code@neuerituale.com>
 * @license MIT
 *
 * ImageSizer engine that takes care of embedded ICC color profiles.
 *
 * The core engine ImageSizerEngineIMagick removes all profiles from image variations without converting the colors
 * first. Images in Adobe RGB, Display P3 or CMYK therefore change their colors. This engine
 *
 * - converts CMYK images to sRGB (WebP does not support CMYK)
 * - keeps the profile of RGB and grayscale images, or converts RGB images to sRGB as well (see $rgbMode)
 * - does not write a gamma into PNG variations whose source has none (it makes the dark areas darker in browsers)
 *
 * The conversion needs ImageMagick with LCMS. Without LCMS all profiles are kept, and no WebP files are created for
 * CMYK images, because their colors would be wrong.
 *
 * The resizing itself is left to the core engine. Its processResize() calls two methods which are used as entry points:
 * validSourceImageFormats() right after the image was read and getResizeMethod() after the profiles were removed.
 *
 * @property string $rgbMode What to do with RGB images with a profile: 'keep' or 'convert'
 * @property string $renderingIntent How to convert colors to sRGB: 'perceptual' or 'relative'
 * @property bool|int $removePngGamma Do not write a gamma into PNG variations whose source has none
 *
 */
class ImageSizerEngineColorProfile extends ImageSizerEngineIMagick {

	const rgbModeKeep = 'keep';
	const rgbModeConvert = 'convert';

	const intentPerceptual = 'perceptual';
	const intentRelative = 'relative';

	const logName = 'image-sizer-color-profile';

	/**
	 * Does the installed ImageMagick convert between color profiles? Null = not checked yet
	 *
	 * @var bool|null
	 *
	 */
	static protected $canConvert = null;

	/**
	 * Is a resize running?
	 *
	 * @var bool
	 *
	 */
	protected $isResizing = false;

	/**
	 * Was prepareColors() called for the current resize?
	 *
	 * @var bool
	 *
	 */
	protected $isPrepared = false;

	/**
	 * Profile to add back to the resized image, blank if there is none
	 *
	 * @var string
	 *
	 */
	protected $keepProfile = '';

	/**
	 * Skip the WebP file for the current image?
	 *
	 * @var bool
	 *
	 */
	protected $skipWebp = false;

	/**
	 * Source file of the current resize
	 *
	 * @var string
	 *
	 */
	protected $srcFilename = '';

	public static function getModuleInfo() {
		return [
			'title' => 'IMagick Image Sizer with Color Profiles',
			'version' => 104,
			'summary' => 'Keeps the embedded color profiles of images and converts CMYK images to sRGB.',
			'author' => 'Neue Rituale',
			'href' => 'https://github.com/neuerituale/ImageSizerEngineColorProfile',
			'icon' => 'picture-o',
			'autoload' => false,
			'singular' => false,
			'requires' => ['PHP>=7.4', 'ProcessWire>=3.0.148', 'ImageSizerEngineIMagick'],
		];
	}

	public function __construct() {
		$this->set('rgbMode', self::rgbModeKeep);
		$this->set('renderingIntent', self::intentRelative);
		$this->set('removePngGamma', 1);
		parent::__construct();
		// The parent sets a quality of 80
		$this->setQuality(90);
		$this->setSharpening('soft');
	}

	/**
	 * Path to the sRGB profile used as target of the conversion
	 *
	 * @return string
	 *
	 */
	protected function getSrgbProfileFile() {
		return __DIR__ . '/icc/sRGB.icc';
	}

	/**
	 * Does the installed ImageMagick convert between color profiles?
	 *
	 * Without LCMS Imagick::profileImage() returns true but does not change any colors. So convert a red pixel to a
	 * profile with swapped red and green primaries and check if the color has changed.
	 *
	 * @return bool
	 *
	 */
	public function canConvertProfiles() {

		if(self::$canConvert !== null) return self::$canConvert;
		self::$canConvert = false;

		try {
			$srgb = (string) file_get_contents($this->getSrgbProfileFile());
			$swapped = strtr($srgb, ['rXYZ' => 'gXYZ', 'gXYZ' => 'rXYZ']);

			$im = new \Imagick();
			$im->newImage(1, 1, new \ImagickPixel('rgb(255,0,0)'), 'png');
			$im->profileImage('icc', $srgb);
			$im->profileImage('icc', $swapped);
			$color = $im->getImagePixelColor(0, 0)->getColor();
			$im->clear();

			self::$canConvert = $color['g'] > $color['r'];

		} catch(\Exception $e) {
			$this->wire()->log->save(self::logName, 'LCMS check failed: ' . $e->getMessage());
		}

		return self::$canConvert;
	}

	/**
	 * Process the image resize, see ImageSizerEngineIMagick::processResize()
	 *
	 * @param string $srcFilename
	 * @param string $dstFilename
	 * @param int $fullWidth
	 * @param int $fullHeight
	 * @param int $finalWidth
	 * @param int $finalHeight
	 * @return bool
	 * @throws WireException
	 *
	 */
	protected function processResize($srcFilename, $dstFilename, $fullWidth, $fullHeight, $finalWidth, $finalHeight) {

		$this->isResizing = true;
		$this->isPrepared = false;
		$this->keepProfile = '';
		$this->skipWebp = false;
		$this->srcFilename = (string) $srcFilename;

		try {
			$result = parent::processResize($srcFilename, $dstFilename, $fullWidth, $fullHeight, $finalWidth, $finalHeight);

			// Both should never happen, unless a core update has changed the order of the calls in the parent method
			if($result && (!$this->isPrepared || $this->keepProfile !== '')) {
				$this->wire()->log->save(self::logName, 'Color profile not processed: ' . basename($srcFilename));
			}

			return $result;

		} finally {
			$this->isResizing = false;
			$this->keepProfile = '';
			$this->skipWebp = false;
			$this->srcFilename = '';
		}
	}

	/**
	 * Entry point 1: the image was read, its profiles are still there
	 *
	 * @return array
	 *
	 */
	protected function validSourceImageFormats() {
		if($this->isResizing && !$this->isPrepared) {
			$this->isPrepared = true;
			$this->prepareColors();
			$this->preparePngGamma();
		}
		return parent::validSourceImageFormats();
	}

	/**
	 * Entry point 2: the profiles were removed, the image is about to be resized
	 *
	 * @param mixed $gdWidth
	 * @param mixed $gdHeight
	 * @param mixed $targetWidth
	 * @param mixed $targetHeight
	 * @param mixed $x1
	 * @param mixed $y1
	 * @return int
	 *
	 */
	protected function getResizeMethod(&$gdWidth, &$gdHeight, &$targetWidth, &$targetHeight, &$x1, &$y1) {
		if($this->isResizing && $this->keepProfile !== '') {
			// setImageProfile() only adds the profile, profileImage() could convert the colors
			$this->im->setImageProfile('icc', $this->keepProfile);
			$this->keepProfile = '';
		}
		return parent::getResizeMethod($gdWidth, $gdHeight, $targetWidth, $targetHeight, $x1, $y1);
	}

	/**
	 * Is the given action or format supported?
	 *
	 * @param string $action
	 * @return bool
	 *
	 */
	public function supported($action = 'imageformat') {
		if($action === 'webp' && $this->skipWebp) return false;
		return parent::supported($action);
	}

	/**
	 * Convert the colors of the current image to sRGB or remember its profile
	 *
	 */
	protected function prepareColors() {

		$profiles = $this->im->getImageProfiles('icc', true);
		$profile = isset($profiles['icc']) ? (string) $profiles['icc'] : '';

		// Images without a profile have no defined colors, so there is nothing to keep or to convert
		if($profile === '') return;

		$isCmyk = $this->im->getImageColorspace() === \Imagick::COLORSPACE_CMYK;
		$profileSpace = trim(substr($profile, 16, 4)); // color space of the profile: RGB, CMYK or GRAY

		if($isCmyk) {
			if($profileSpace === 'CMYK' && $this->convertToSrgb()) return;
			$this->skipWebp = true;

		} else if($this->rgbMode === self::rgbModeConvert && $profileSpace === 'RGB') {
			if($this->convertToSrgb()) return;
		}

		$this->keepProfile = $profile;
	}

	/**
	 * Do not write the gamma of PNG variations unless the source has a gamma of its own
	 *
	 * ImageMagick writes a gAMA chunk of 1/2.2 and a cHRM chunk into every PNG, even if the source has an sRGB chunk or
	 * no color information at all. Browsers then use a pure 2.2 gamma instead of the sRGB curve, which makes the dark
	 * areas noticeably darker than in the source. Without these chunks browsers treat the PNG as sRGB like the source.
	 *
	 */
	protected function preparePngGamma() {
		if(!$this->removePngGamma) return;
		if(strtoupper($this->im->getImageFormat()) !== 'PNG') return;
		$chunks = $this->getPngColorChunks($this->srcFilename);
		// A gamma without sRGB chunk or profile is used by browsers, so keep it to look like the source
		if(isset($chunks['gAMA']) && !isset($chunks['sRGB']) && !isset($chunks['iCCP'])) return;
		$this->im->setOption('png:exclude-chunk', 'gAMA,cHRM');
	}

	/**
	 * Get the color related chunks of a PNG file
	 *
	 * @param string $filename
	 * @return array Chunk names as keys: gAMA, cHRM, sRGB, iCCP
	 *
	 */
	protected function getPngColorChunks($filename) {
		$chunks = [];
		$fp = $filename !== '' ? @fopen($filename, 'rb') : false;
		if(!$fp) return $chunks;
		if(fread($fp, 8) === "\x89PNG\r\n\x1a\n") {
			// Color chunks must come before the image data
			while(strlen($head = (string) fread($fp, 8)) === 8) {
				$length = unpack('N', substr($head, 0, 4))[1];
				$type = substr($head, 4, 4);
				if($type === 'IDAT' || $type === 'IEND') break;
				if(in_array($type, ['gAMA', 'cHRM', 'sRGB', 'iCCP'], true)) $chunks[$type] = true;
				if(fseek($fp, $length + 4, SEEK_CUR) !== 0) break; // data and CRC
			}
		}
		fclose($fp);
		return $chunks;
	}

	/**
	 * Convert the current image from its embedded profile to sRGB
	 *
	 * The sRGB profile itself is not kept: browsers treat images without a profile as sRGB.
	 *
	 * @return bool
	 *
	 */
	protected function convertToSrgb() {

		if(!$this->canConvertProfiles()) return false;

		$converted = clone $this->im; // keep the original if something goes wrong
		$intent = $this->renderingIntent === self::intentRelative
			? \Imagick::RENDERINGINTENT_RELATIVE
			: \Imagick::RENDERINGINTENT_PERCEPTUAL;

		try {
			$converted->setImageRenderingIntent($intent);
			$success = $converted->profileImage('icc', (string) file_get_contents($this->getSrgbProfileFile()));
			$success = $success && $converted->getImageColorspace() !== \Imagick::COLORSPACE_CMYK;
		} catch(\Exception $e) {
			$success = false;
			$this->wire()->log->save(self::logName, basename($this->filename) . ': ' . $e->getMessage());
		}

		if($success) {
			$this->im->clear();
			$this->im = $converted;
		} else {
			$converted->clear();
		}

		return $success;
	}

	/**
	 * Module configuration
	 *
	 * @param InputfieldWrapper $inputfields
	 *
	 */
	public function getModuleConfigInputfields(InputfieldWrapper $inputfields) {

		$modules = $this->wire()->modules;

		/** @var InputfieldMarkup $f */
		$f = $modules->get('InputfieldMarkup');
		$f->label = $this->_('Color conversion');
		$f->icon = 'info-circle';
		$f->value = '<p>' . ($this->canConvertProfiles()
			? $this->_('Available: ImageMagick supports color profiles (LCMS). CMYK images are converted to sRGB.')
			: $this->_('Not available: ImageMagick was built without LCMS. Color profiles are kept and no WebP files are created for CMYK images.')
		) . '</p>';
		$inputfields->add($f);

		/** @var InputfieldRadios $f */
		$f = $modules->get('InputfieldRadios');
		$f->attr('name', 'rgbMode');
		$f->label = $this->_('RGB images with a color profile');
		$f->description = $this->_('For example Adobe RGB or Display P3. The setting only affects new image variations.');
		$f->addOption(self::rgbModeKeep, $this->_('Keep the profile'));
		$f->addOption(self::rgbModeConvert, $this->_('Convert to sRGB and remove the profile (requires LCMS)'));
		$f->attr('value', $this->rgbMode);
		$f->icon = 'paint-brush';
		$inputfields->add($f);

		/** @var InputfieldRadios $f */
		$f = $modules->get('InputfieldRadios');
		$f->attr('name', 'renderingIntent');
		$f->label = $this->_('Conversion to sRGB (rendering intent)');
		$f->description = $this->_('Mainly affects the dark areas of CMYK images. The setting only affects new image variations and requires LCMS.');
		$f->addOption(self::intentPerceptual, $this->_('Perceptual: deep black, more contrast'));
		$f->addOption(self::intentRelative, $this->_('Relative colorimetric: closer to the original in the browser, black stays a dark gray'));
		$f->attr('value', $this->renderingIntent);
		$f->icon = 'adjust';
		$inputfields->add($f);

		/** @var InputfieldCheckbox $f */
		$f = $modules->get('InputfieldCheckbox');
		$f->attr('name', 'removePngGamma');
		$f->label = $this->_('PNG gamma');
		$f->label2 = $this->_('Do not write a gamma into PNG variations');
		$f->description = $this->_('ImageMagick writes a gamma of 1/2.2 into every PNG, even if the source is marked as sRGB or has no color information. Browsers then show the dark areas darker than in the source. A gamma of the source itself is kept. The setting only affects new image variations.');
		$f->attr('checked', $this->removePngGamma ? 'checked' : '');
		$f->icon = 'sun-o';
		$inputfields->add($f);

		parent::getModuleConfigInputfields($inputfields);
	}
}
