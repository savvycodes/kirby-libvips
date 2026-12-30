<?php

namespace Bitbetter\Libvips;

use Exception;
use InvalidArgumentException;
use Kirby\Filesystem\F;
use Kirby\Image\Darkroom;
use Kirby\Image\Focus;
use Kirby\Image\Image;
use Kirby\Image\Dimensions;
use Kirby\Toolkit\I18n;
use RuntimeException;

/**
 * libvips Darkroom driver
 *
 * Generates thumbnails by shelling out to the `vipsthumbnail`
 * (and, for focus crops and effects, the `vips`) CLI that ships with libvips.
 * Requires libvips >= 8.15.
 */
class Vips extends Darkroom
{
	private float $deadline;

	public function preprocess(string $file, array $options = []): array
	{
		$options = $this->options($options);
		$image = new Image($file);
		$width = $image->width();
		$height = $image->height();
		$orientation = (int)($image->exif()->data()['Orientation'] ?? 1);
		if ($options['autoOrient'] && in_array($orientation, [5, 6, 7, 8], true)) {
			[$width, $height] = [$height, $width];
		}
		$dimensions = (new Dimensions($width, $height))->thumb($options);
		return array_replace($options, [
			'sourceWidth' => $width,
			'sourceHeight' => $height,
			'width' => $dimensions->width(),
			'height' => $dimensions->height(),
			'scaleWidth' => Focus::ratio($dimensions->width(), $width),
			'scaleHeight' => Focus::ratio($dimensions->height(), $height),
		]);
	}

	public static function withLock(callable $generate, string|null $target = null): mixed
	{
		$cached = static function () use ($target): bool {
			if ($target === null) {
				return false;
			}
			// Another PHP worker may have atomically published the thumbnail.
			clearstatcache(true, $target);
			return is_file($target);
		};
		if ($cached()) {
			return $target;
		}
		$lock = fopen(sys_get_temp_dir() . '/kirby-libvips-conversion.lock', 'c');
		if ($lock === false) {
			throw new RuntimeException(I18n::translate('savvycodes.libvips.error.lock'));
		}
		// Cold pages request several different AVIFs at once. Allow a bounded
		// queue without increasing conversion concurrency or command runtime.
		$deadline = hrtime(true) + 60_000_000_000;
		try {
			do {
				if ($cached()) {
					return $target;
				}
				if (flock($lock, LOCK_EX | LOCK_NB)) {
					try {
						if ($cached()) {
							return $target;
						}
						return $generate();
					} finally {
						flock($lock, LOCK_UN);
					}
				}
				usleep(50000);
			} while (hrtime(true) < $deadline);
			throw new RuntimeException(I18n::translate('savvycodes.libvips.error.busy'));
		} finally {
			fclose($lock);
		}
	}

	/**
	 * Output formats that keep all frames of an animated image
	 */
	protected static array $animatableTypes = ['gif', 'webp'];

	/**
	 * Returns the default thumb settings,
	 * on top of Kirby's darkroom defaults
	 */
	protected function defaults(): array
	{
		return parent::defaults() + [
			// auto-rotate based on EXIF orientation (vips default)
			'autoOrient' => true,
			// path to the vipsthumbnail binary
			'bin'        => 'vipsthumbnail',
			// generate interlaced (progressive) JPEGs/PNGs
			'interlace'  => false,
			// ICC output profile ('srgb' recommended, false to disable)
			'profile'    => 'srgb',
			// content-aware cropping strategy for plain center crops:
			// false (deterministic center crop), 'attention' or 'entropy'
			'smartcrop'  => false,
			// strip all metadata from the thumbnail
			'strip'      => true,
			// Older Kirby 4 releases do not define a sharpen default.
			'sharpen'    => false,
			// number of threads vips may use
			'threads'    => 1,
			// bound AVIF encoder work without lowering the requested quality
			'avifEffort' => 2,
			// path to the vips binary (used for exact focus crops)
			'vipsBin'    => 'vips',
		];
	}

	/**
	 * Creates and runs the vips command(s) to process the image
	 *
	 * @throws \Exception
	 */
	public function process(string $file, array $options = []): array
	{
		$this->deadline = microtime(true) + 60;
		$options = $this->preprocess($file, $options);

		// generate into a temp file next to the target so a failed
		// run never leaves broken output at the final path
		$tmp   = $this->tmpRoot($file);
		$temps = [$tmp];

		try {
			$crop  = $options['crop'];
			// Kirby 4 accepts numeric focal points, not positional names.
			$positions = [
				'center' => '50% 50%', 'top' => '50% 0%', 'bottom' => '50% 100%',
				'left' => '0% 50%', 'right' => '100% 50%',
				'top left' => '0% 0%', 'top right' => '100% 0%',
				'bottom left' => '0% 100%', 'bottom right' => '100% 100%',
			];
			$point = $crop === true ? '50% 50%' : ($positions[$crop] ?? $crop);
			$focus = $crop !== false ? Focus::coords(
				$point,
				$options['sourceWidth'],
				$options['sourceHeight'],
				$options['width'],
				$options['height']
			) : null;

			$strategy = $focus !== null ? $this->smartcrop($crop, $options) : null;
			$animated = $this->isAnimated($file, $options);

			if ($animated === true && $this->cliCanAnimate($focus, $options) === true) {
				$this->processCliAnimated($file, $tmp, $focus, $options, $temps);
			} else {
				$this->processCli($file, $tmp, $focus, $strategy, $options, $temps);
			}

			// move the finished thumb over the target file
			if (F::move($tmp, $file, true) !== true) {
				throw new RuntimeException(I18n::translate('savvycodes.libvips.error.write'));
			}
		} finally {
			foreach ($temps as $temp) {
				F::remove($temp);
			}
		}

		return $options;
	}

	/**
	 * Generates the thumb via the vipsthumbnail/vips CLI binaries
	 *
	 * @throws \Exception
	 */
	protected function processCli(
		string $file,
		string $tmp,
		array|null $focus,
		string|null $strategy,
		array $options,
		array &$temps
	): void {
		$input = $file;

		if ($focus !== null && $strategy === null) {
			// exact crop rectangle (focal point or non-center position):
			// auto-rotate and crop first, then shrink the cropped region
			$input = $this->cropExact($file, $focus, $options, $temps);
		}

		$chain = $this->effects($options);

		if ($chain === []) {
			$this->exec($this->thumbnailCommand($input, $tmp, $options, $strategy));
			return;
		}

		// shrink into an uncompressed intermediate, run the
		// effects chain on it and encode in the very last step
		$temps[] = $work = $this->tmpRoot($file, 'v');
		$this->exec($this->thumbnailCommand($input, $work, $options, $strategy));
		$this->runChain($chain, $work, $tmp, $file, $options, $temps);
	}

	/**
	 * Generates an animated thumb via the CLI binaries by
	 * processing all frames as one tall strip
	 *
	 * @throws \Exception
	 */
	protected function processCliAnimated(
		string $file,
		string $tmp,
		array|null $focus,
		array $options,
		array &$temps
	): void {
		$input = $file . '[n=-1]';
		$chain = $this->effects($options);
		$trim  = $focus !== null && $focus['width'] < $options['sourceWidth'];

		if ($trim === false && $chain === []) {
			$this->exec($this->thumbnailCommand($input, $tmp, $options));
			return;
		}

		$temps[] = $work = $this->tmpRoot($file, 'v');

		if ($trim === false) {
			$this->exec($this->thumbnailCommand($input, $work, $options));
		} else {
			// shrink every frame to the thumb height, then trim the
			// left/right edges of the whole strip in a single crop
			$this->exec($this->thumbnailCommand($input, $work, ['width' => ''] + $options));

			[$stripWidth, $stripHeight] = $this->vipsSize($work);

			$scale = $options['height'] / $options['sourceHeight'];
			$left  = (int)round($focus['x1'] * $scale);
			$left  = max(0, min($stripWidth - $options['width'], $left));

			array_unshift($chain, ['crop', [
				(string)$left,
				'0',
				(string)min($options['width'], $stripWidth),
				(string)$stripHeight,
			]]);
		}

		$this->runChain($chain, $work, $tmp, $file, $options, $temps);
	}

	/**
	 * Checks if the CLI backend can keep the animation for this job:
	 * the vips CLI cannot crop each frame of a strip vertically, so
	 * crops that trim the top/bottom only get the first frame
	 */
	protected function cliCanAnimate(array|null $focus, array $options): bool
	{
		return $focus === null || $focus['height'] >= $options['sourceHeight'];
	}

	/**
	 * Reads width and height from the header of
	 * an uncompressed vips intermediate (.v) file
	 *
	 * @throws \Exception
	 */
	protected function vipsSize(string $file): array
	{
		$header = (string)file_get_contents($file, false, null, 0, 12);
		$format = match (substr($header, 0, 4)) {
			"\xb6\xa6\xf2\x08" => 'V2',
			"\x08\xf2\xa6\xb6" => 'N2',
			default            => throw new Exception('Invalid vips intermediate file: ' . $file)
		};

		return array_values(unpack($format, $header, 4));
	}

	/**
	 * Runs a chain of vips operations on the intermediate
	 * file and encodes the result in the very last step
	 *
	 * @throws \Exception
	 */
	protected function runChain(
		array $chain,
		string $work,
		string $tmp,
		string $file,
		array $options,
		array &$temps
	): void {
		$lastIndex = array_key_last($chain);

		foreach ($chain as $index => [$op, $args]) {
			if ($index === $lastIndex) {
				$save = $this->saveOptions(F::extension($tmp), $options);
				$dst  = $save === '' ? $tmp : $tmp . '[' . $save . ']';
			} else {
				$temps[] = $dst = $this->tmpRoot($file, 'v');
			}

			$this->exec($this->vipsCommand($op, $work, $dst, $args, $options));
			$work = $dst;
		}
	}

	/**
	 * Auto-rotates (if needed) and crops the source to the exact
	 * focus rectangle; returns the root of the cropped temp file
	 */
	protected function cropExact(
		string $file,
		array $focus,
		array $options,
		array &$temps
	): string {
		$input = $file;

		// EXIF orientation is applied by vipsthumbnail after cropping,
		// but the focus coordinates refer to the rotated image;
		// bake the rotation in first so the crop happens in display space
		if (
			$options['autoOrient'] === true &&
			$this->needsAutoRotation($file) === true
		) {
			$temps[] = $rotated = $this->tmpRoot($file, 'v');
			$this->exec($this->vipsCommand('autorot', $file, $rotated, [], $options));
			$input = $rotated;
		}

		$temps[] = $cropped = $this->tmpRoot($file, 'v');
		$this->exec($this->vipsCommand('crop', $input, $cropped, [
			(string)$focus['x1'],
			(string)$focus['y1'],
			(string)$focus['width'],
			(string)$focus['height'],
		], $options));

		return $cropped;
	}

	/**
	 * Builds a command for a single vips operation
	 */
	protected function vipsCommand(
		string $operation,
		string $src,
		string $dst,
		array $args,
		array $options
	): string {
		$command = sprintf(
			'%s %s %s %s',
			escapeshellarg($options['vipsBin']),
			escapeshellarg($operation),
			escapeshellarg($src),
			escapeshellarg($dst)
		);

		foreach ($args as $arg) {
			$command .= ' ' . escapeshellarg($arg);
		}

		return $command . ' --vips-concurrency=' . escapeshellarg($options['threads']);
	}

	/**
	 * Returns the chain of vips operations for the
	 * requested blur/grayscale/sharpen effects
	 */
	protected function effects(array $options): array
	{
		$chain = [];

		if ($options['grayscale'] === true) {
			$chain[] = ['colourspace', ['b-w']];
		}

		if ($options['blur'] !== false) {
			// same sigma the ImageMagick driver uses (-blur 0xN)
			$chain[] = ['gaussblur', [(string)(int)$options['blur']]];
		}

		if (is_int($options['sharpen']) === true) {
			// match the ImageMagick driver: -sharpen 0x(amount/100)
			$amount  = max(1, min(100, $options['sharpen'])) / 100;
			$chain[] = ['sharpen', ['--sigma', (string)$amount]];
		}

		return $chain;
	}

	/**
	 * Runs a command and throws with the
	 * captured output if it failed
	 *
	 * @throws \Exception
	 */
	protected function exec(string $command): void
	{
		$remaining = $this->deadline - microtime(true);
		if ($remaining <= 0) {
			throw new RuntimeException(I18n::translate('savvycodes.libvips.error.deadline'));
		}
		// Operation-cache settings are not a hard RSS cap; codecs allocate more.
		$command = 'timeout --kill-after=5s ' . escapeshellarg(sprintf('%.3fs', $remaining)) .
			' ' . $command . ' --vips-cache-max=0 --vips-cache-max-memory=33554432 --vips-cache-max-files=16';
		$started = hrtime(true);
		exec($command . ' 2>&1', $output, $return);
		$elapsed = (hrtime(true) - $started) / 1_000_000_000;

		if ($return !== 0) {
			throw new Exception(
				I18n::template('savvycodes.libvips.error.command', [
					'command' => $command,
					'output' => trim(implode("\n", $output)),
					'exitCode' => $return,
					'elapsed' => sprintf('%.3f', $elapsed),
					'budget' => sprintf('%.3f', $remaining),
				]),
				$return
			);
		}
	}

	/**
	 * Checks if the output format can keep
	 * all frames of an animated image
	 */
	protected function isAnimatable(string $file, array $options): bool
	{
		$format = $options['format'] ?? F::extension($file);
		return in_array(strtolower($format), static::$animatableTypes, true);
	}

	/**
	 * Checks if the job is an animation: an animated GIF/WebP
	 * source that is written to a format which keeps the frames
	 */
	protected function isAnimated(string $file, array $options): bool
	{
		if ($this->isAnimatable($file, $options) === false) {
			return false;
		}

		$handle = @fopen($file, 'rb');

		if ($handle === false) {
			return false;
		}

		try {
			$header = (string)fread($handle, 21);

			// animated WebPs set a flag in their `VP8X` header
			if (substr($header, 0, 4) === 'RIFF' && substr($header, 8, 8) === 'WEBPVP8X') {
				return (ord($header[20] ?? "\0") & 0x02) !== 0;
			}

			if (substr($header, 0, 3) !== 'GIF') {
				return false;
			}

			// animated GIFs have more than one
			// graphic control extension + image block
			$frames = 0;
			$buffer = $header;

			while ($frames < 2 && feof($handle) === false) {
				$buffer .= fread($handle, 1024 * 128);
				$frames += preg_match_all(
					'/\x00\x21\xF9\x04.{4}\x00[\x2C\x21]/s',
					$buffer
				);
				// keep the tail in case a match spans two chunks
				// (one byte less than a full match to avoid double counts)
				$buffer = substr($buffer, -9);
			}

			return $frames > 1;
		} finally {
			fclose($handle);
		}
	}

	/**
	 * Checks if the source image carries an EXIF
	 * orientation that vips would auto-rotate
	 */
	protected function needsAutoRotation(string $file): bool
	{
		try {
			$orientation = (new Image($file))->exif()->data()['Orientation'] ?? 1;
			return (int)$orientation > 1;
		} catch (Exception) {
			return false;
		}
	}

	/**
	 * Builds the save option string for the output file
	 * depending on the target format
	 */
	protected function saveOptions(string $extension, array $options): string
	{
		$extension = strtolower($extension);
		$save      = [];

		// uncompressed intermediates don't take save options
		if ($extension === 'v') {
			return '';
		}

		// quality for formats with lossy (or quantized) encoders
		if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'avif', 'heic', 'tif', 'tiff'], true) === true) {
			$save[] = 'Q=' . $options['quality'];
		}

		if ($extension === 'avif') {
			$effort = $options['avifEffort'];
			if (is_int($effort) === false || $effort < 0 || $effort > 9) {
				throw new InvalidArgumentException(I18n::translate('savvycodes.libvips.error.avifEffort'));
			}
			$save[] = 'effort=' . $effort;
		}

		if ($options['strip'] === true) {
			$save[] = 'keep=none';
		}

		if (
			$options['interlace'] === true &&
			in_array($extension, ['jpg', 'jpeg', 'png'], true) === true
		) {
			$save[] = 'interlace';
		}

		return implode(',', $save);
	}

	/**
	 * Returns the smartcrop strategy for a single-pass
	 * crop or null if an exact crop is required
	 */
	protected function smartcrop(mixed $crop, array $options): string|null
	{
		// explicit focal points ('42% 31%') always win over smartcrop
		if (is_string($crop) === true && Focus::isFocalPoint($crop) === true) {
			return null;
		}

		// content-aware cropping for plain center crops if configured
		if ($crop === 'center' || $crop === true) {
			return match ($options['smartcrop']) {
				'attention' => 'attention',
				'entropy'   => 'entropy',
				default     => 'centre'
			};
		}

		// positional crops (top, bottom right, …) need an exact crop
		return null;
	}

	/**
	 * Builds the vipsthumbnail command
	 */
	protected function thumbnailCommand(
		string $src,
		string $dst,
		array $options,
		string|null $smartcrop = null
	): string {
		$command = sprintf(
			'%s %s --size %sx%s --vips-concurrency=%s',
			escapeshellarg($options['bin']),
			escapeshellarg($src),
			$options['width'],
			$options['height'],
			escapeshellarg($options['threads'])
		);

		if ($smartcrop !== null) {
			$command .= ' --smartcrop ' . escapeshellarg($smartcrop);
		}

		if ($options['autoOrient'] === false) {
			$command .= ' --no-rotate';
		}

		if (is_string($options['profile']) === true) {
			// `export-profile` is the name libvips < 8.17 knows; 8.17+ renamed it
			// to `output-profile` but still accepts the old one (CLI and C API)
			$command .= ' --export-profile ' . escapeshellarg($options['profile']);
		}

		$save = $this->saveOptions(F::extension($dst), $options);

		return $command . ' -o ' . escapeshellarg($save === '' ? $dst : $dst . '[' . $save . ']');
	}

	/**
	 * Returns a unique temp file root next to the given file
	 */
	protected function tmpRoot(string $file, string|null $extension = null): string
	{
		return F::dirname($file) . '/' .
			F::name($file) . '.vips-' . uniqid() . '.' .
			($extension ?? F::extension($file));
	}
}
