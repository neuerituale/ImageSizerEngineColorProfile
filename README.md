# ImageSizerEngineColorProfile

Image sizer engine for ProcessWire that takes care of embedded ICC color profiles.

By default the core engine `ImageSizerEngineIMagick` removes color profiles from image variations without converting
the colors first. Photos in Adobe RGB or Display P3 look dull, CMYK images get visibly wrong colors, e.g. pink lips and
greenish shadows. With WebP this gets worse, because WebP does not support CMYK at all. Since ProcessWire 3.0.268 the
core engine has an optional conversion to sRGB, see [Core option `sRGB`](#core-option-srgb) for the differences.

## What it does

| Original                          | With LCMS                                      | Without LCMS                     |
|-----------------------------------|------------------------------------------------|----------------------------------|
| CMYK with profile                 | converted to sRGB, JPEG and WebP               | JPEG keeps the profile, no WebP  |
| RGB with profile                  | profile is kept, or converted to sRGB (option) | profile is kept                  |
| Grayscale with profile            | profile is kept                                | profile is kept                  |
| No profile                        | same as the core engine                        | same as the core engine          |

PNG variations get no gamma (`gAMA` and `cHRM` chunks), unless the source has a gamma without an sRGB chunk or a profile.
ImageMagick writes a gamma of 1/2.2 into every PNG, even if the source is marked as sRGB or has no color information at
all. Browsers then show the dark areas noticeably darker than in the source. This needs no LCMS and can be disabled.

Converted images are saved without a profile, because browsers treat them as sRGB. This also makes variations of CMYK
images much smaller: CMYK profiles are often between 0.5 and 2 MB, and they are part of every single variation.

The original images are never changed.

## WebP originals

The core engines do not accept WebP images as source: `$image->size()` fails with "not a supported image type", also
for the thumbnails in the admin. This engine resizes them if ImageMagick supports WebP
(`Imagick::queryFormats('WEBP')`). Allow `webp` in the settings of the image field to upload them.

- The variations are WebP files as well (`image.800x450.webp`). They have the same name as their WebP extra, so
  `$image->webp->url` returns the variation itself and no second file is created.
- The quality is `$config->webpOptions['quality']` (the quality of WebP extras), or the WebP quality of the image
  sizer options if it is not set. The quality setting of the engine is meant for JPEG files.
- Color profiles are handled like those of RGB images. Transparency is kept.
- The variations of animated WebP images are still images (one frame).

## Requirements

- ProcessWire 3.0.148+ (tested with 3.0.261)
- PHP 7.4+ (tested with 8.2 and 8.4)
- PHP extension `imagick`, core module `ImageSizerEngineIMagick` installed
- WebP originals: ImageMagick with WebP support
- Recommended: ImageMagick with LCMS. Tested with ImageMagick 6.9 and 7.1

The module settings show whether your ImageMagick can convert colors. `Imagick::profileImage()` returns `true` even if
LCMS is missing, so the module converts a test pixel to find out.

## Installation

```bash
composer require nr/imagesizerenginecolorprofile
```

Or copy the module to `site/modules/ImageSizerEngineColorProfile/`. Then in admin: Modules > Refresh, install
*IMagick Image Sizer with Color Profiles*.

## Configuration

`Modules` > `Configure` > `ImageSizerEngineColorProfile`

- **RGB images with a color profile**: keep the profile (default) or convert to sRGB. Keeping it preserves the larger
  color range of Display P3 on modern displays, converting makes the colors independent of the profile.
- **Conversion to sRGB (rendering intent)**: mainly affects the dark areas of CMYK images. *Perceptual* (default) maps
  the black of the print profile to the black of the screen, which gives deep blacks and more contrast. *Relative
  colorimetric* stays closer to how browsers show the original, black remains a dark gray.
- **PNG gamma** (enabled by default): do not write a gamma into PNG variations, see above. Disable it to keep the
  behavior of the core engine, e.g. if existing PNG variations should not get lighter when they are created again.
- **Engine priority**: must be lower than the priority of `ImageSizerEngineIMagick`, otherwise this engine is not used.
- **Sharpening** (default: soft) and **Quality** (default: 90): the settings of `ImageSizerEngineIMagick` are not
  adopted. Options passed to `$image->size()` and `$config->imageSizerOptions` take precedence over both, so the
  quality setting is only used if an image is resized without a quality option.

## Translations

A German translation is included in `languages/de.csv`. Install it in the module info (Modules > Site >
*IMagick Image Sizer with Color Profiles* > Install translations), or import the file in the language settings.

## Existing image variations

The module only affects new variations. Delete existing ones to create them again, e.g. for one image:

```php
$image->removeVariations();
```

## WebP without LCMS

No WebP file is created for CMYK images with a profile. `$image->webp->url` then returns the URL of the JPEG, as long as
`$config->webpOptions['useSrcUrlOnFail']` is enabled (default). ProcessWire tries to create the missing file again
whenever the page is rendered, so use a page cache or install ImageMagick with LCMS if you have many CMYK images.

## Core option `sRGB`

Since ProcessWire 3.0.268 the core engine converts images with a color profile to sRGB if
`$config->imageSizerOptions['sRGB'] = true` is set. Converted CMYK JPEGs are saved correctly as sRGB since the fix for
[processwire-issues#2391](https://github.com/processwire/processwire-issues/issues/2391) (currently on the dev branch).
Compared to this module:

|                                     | Core option `sRGB`                                     | This module                                 |
|-------------------------------------|--------------------------------------------------------|---------------------------------------------|
| Enabled                             | only if configured                                     | as soon as the module is installed          |
| CMYK with profile                   | converted to sRGB                                      | converted to sRGB                           |
| RGB with profile (e.g. Display P3)  | always converted to sRGB                               | profile is kept, or converted (option)      |
| Rendering intent                    | perceptual                                             | perceptual or relative colorimetric         |
| ImageMagick without LCMS            | not detected, the profile is removed, wrong colors     | detected, the profile is kept, no CMYK WebP |
| PNG gamma (`gAMA`, `cHRM`)          | is written                                             | is not written (option)                     |

The module disables the core option during its own resizes, so the colors are not converted twice and the profiles of
RGB images are kept as configured. The option has no effect while this engine is used.

## How it works

The resizing is left to the core engine, no core code is copied. The module uses two methods that the core engine calls
during a resize: one right after the image was read, one after the profiles were removed. If a future core version no
longer calls them in this order, a message is written to the log `image-sizer-color-profile`.

## sRGB profile

The target of the conversion is `icc/sRGB.icc`. This is the unmodified file `sRGB-v2-magic.icc` from
[Compact ICC Profiles](https://github.com/saucecontrol/Compact-ICC-Profiles), only the file name was changed.

- ICC version 2, 736 bytes, tone curve with 182 points: the most precise version 2 variant of sRGB in that collection
- Released to the public domain under [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/)
- Only used for the conversion, it is not embedded in the image variations

## License

MIT, except for `icc/sRGB.icc` (CC0 1.0, see above).
