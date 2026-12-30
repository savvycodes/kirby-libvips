# Kirby libvips

SavvyCodes' MIT-licensed fork of [bitbetterde/kirby-libvips](https://github.com/bitbetterde/kirby-libvips), originally by Moritz Stueckler and Florian Karsten.

This fork generates Kirby thumbnails using the **libvips CLI only**, with bounded conversion concurrency/runtime, atomic publication and image upload safeguards. It includes fixes for Kirby 4 crop coordinates, EXIF orientation/dimensions and `vipsthumbnail`'s `--export-profile` option. The PHP namespace remains `Bitbetter\Libvips` for compatibility.

## Requirements

- Kirby 4 with PHP >= 8.1, Kirby 5 with PHP >= 8.2, or Kirby 6 with PHP >= 8.3. Use a PHP version supported by your Kirby release.
- libvips >= 8.15, including `vips` and `vipsthumbnail` with the codecs you need.
- GNU `timeout` on `PATH` and PHP's `exec()` enabled. FFI/php-vips is not used.

On Debian: `apt install libvips-tools coreutils`. On macOS: `brew install vips coreutils` and add Homebrew coreutils' `libexec/gnubin` directory to `PATH` so `timeout` is available.

## Installation

Remove the upstream `bitbetter/kirby-libvips` package before installing this fork; both install to `site/plugins/kirby-libvips` and must not coexist.

```sh
composer config repositories.savvycodes-libvips vcs https://github.com/savvycodes/kirby-libvips
composer require savvycodes/kirby-libvips
```

Alternatively, copy this repository to `site/plugins/kirby-libvips` (no Composer autoloader required).

Enable the driver in `site/config/config.php`:

```php
return [
    'thumbs' => [
        'driver' => 'vips',
        'quality' => 80,
        'threads' => 1,
    ],
];
```

`vipsthumbnail` remains a legacy driver alias. The plugin ID is `savvycodes/kirby-libvips`. A separate application-local wrapper is not needed.

## Thumbnail behavior

Supports resizing, center/positional/focal cropping, optional attention/entropy smartcrop, EXIF autorotation, grayscale, blur and sharpen. Output support depends on installed libvips codecs; JPG, PNG, WebP and AVIF are validated on Debian libvips 8.16.1.

Additional `thumbs` options:

| Option | Default | Meaning |
| --- | --- | --- |
| `autoOrient` | `true` | Apply EXIF orientation before calculating display dimensions/crops |
| `bin` | `vipsthumbnail` | Thumbnail binary |
| `vipsBin` | `vips` | Binary used for crops/effects |
| `threads` | `1` | libvips processing threads per command |
| `avifEffort` | `2` | AVIF encoder effort, integer `0`–`9`; higher values spend more CPU on compression |
| `profile` | `srgb` | Export profile; use `false` to disable |
| `interlace` | `false` | Progressive JPEG/PNG output |
| `smartcrop` | `false` | `attention` or `entropy` for plain center crops |
| `strip` | `true` | Remove thumbnail metadata |

The Kirby thumbnail component serializes generation using a filesystem lock in the PHP temporary directory (one job per container when that directory is private). Cached thumbnails bypass the lock. Waiting requests also check for newly published output, so duplicate requests can return without waiting for unrelated conversions. Lock wait is limited to **60 seconds**, measured with a monotonic clock, to accommodate bursts of uncached AVIF thumbnails. Each conversion still has a separate **60-second total command budget**, with a **5-second kill grace**. Sustained overload can still exceed the bounded wait; failed requests raise an error and can be retried. Web-server/request timeouts are not changed.

AVIF output explicitly uses encoder effort **2** instead of libvips' default **4** to reduce on-demand encoding time. The requested `quality`, bit depth and other formats are unchanged. Lower effort changes the encoder's compression tradeoff; benchmark representative images if file size or visual quality is critical. Set `thumbs.avifEffort` to `4` to restore the previous effort. Existing cached thumbnails are not regenerated.

Failed commands include their exit status, elapsed command time and remaining command budget in the localized exception; the exception code also carries the exit status. GNU `timeout` normally returns **124** when its deadline expires; **137** indicates a SIGKILL exit (including a possible kill after the grace period), not proof of an OOM kill. Other nonzero statuses and captured command output remain visible. These diagnostics do not suppress errors or add a fallback.

Each command disables the operation cache and sets cache-memory/file hints. These are **not a hard RSS limit**: codecs and native operations may allocate additional memory. No PHP, Apache, container or host memory settings are changed.

Uncached requests copy the source into a private PHP temporary file **before waiting for the conversion lock**. This keeps queued conversions independent of content-directory moves and media cleanup when a page is published or reordered. Cached thumbnails skip this copy. The snapshot is closed and removed after success, a cache hit while waiting, or any failure (including a lock timeout). Queued requests temporarily need disk space for their source copies; conversion concurrency is unchanged.

Thumbnails are generated from that snapshot in hidden staging files next to the destination and published by atomic rename only after success. Failures clean up snapshots and staging/intermediate files rather than publishing an unprocessed original. Existing thumbnail URLs/cache and source originals are preserved; there is no cache reset or original migration. The plugin overrides Kirby's `thumb` component; do not combine it with another plugin that overrides the same component.

## Animated images

Animated GIFs and WebPs retain their animation, frame delays and loop count when saved as GIF or WebP. Resizing, effects and crops that trim only the left or right edges preserve animation. Animated thumbnails use center cropping instead of `smartcrop`. Crops that trim the top or bottom and other output formats use only the first frame.

## Image upload policy

Installing this plugin also enables global `file.create:before` and `file.replace:before` hooks:

- All images (including SVGs): maximum **10 MiB** (10,485,760 bytes), with **no resolution limit**.
- Non-images: unaffected.

Server validation checks MIME and file size without decoding a bitmap or reading its dimensions. Oversized uploads are rejected with localized error messages, not resized; rejected replacements preserve the existing file. Existing originals are not changed.

The Kirby 4, 5 and 6 Panels show a **10 MiB per image** notice in upload and replacement dialogs and flag oversized images immediately on selection/drop. They reject images over 10 MiB **before network transfer**, covering picker, drag/drop and replacement uploads. The plugin checks file size only, without browser image decoding or format-support checks. Kirby's own file validation still applies. Server hooks remain authoritative for API uploads and other clients.

Upload limits and bounded conversion concurrency reduce image-processing risk, but do not guarantee the application cannot exhaust host memory. Apache/PHP request concurrency is a separate operational concern.

## Translations

All plugin messages use Kirby's translation system, with **English** as the default/fallback and **Dutch** (`nl`) included. Panel notices and pre-transfer errors follow the Panel language; server-side upload and conversion errors use Kirby's active locale. No site language or user language is forced by the plugin.

Translations are registered from `translations/en.php` and `translations/nl.php`. Additional locales or site-specific wording can use Kirby's normal translation overrides with the `savvycodes.libvips.*` keys. Upload limits and conversion behavior are identical in every language.

## License

MIT; see [LICENSE](LICENSE). Original author attribution is retained in `composer.json` and the license.
