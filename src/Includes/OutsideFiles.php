<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Summary\ComposerVendorDirectories;
use OriPhpstan\Spaghetti\Summary\FileUniverse;
use function filesize;

/**
 * Which files outside the analysed paths are followed as the analysed ones are, and why another one is not.
 *
 * @phpstan-type NotFollowed self::Excluded|self::Large|self::Invalid|self::Header|self::Nothing
 */
final class OutsideFiles
{

	/** Excluded from the analysis: possibly broken, never parsed. */
	public const Excluded = 'excluded';

	public const Large = 'large';

	public const Invalid = 'invalid';

	/** Described by its header instead. */
	public const Header = 'header';

	/** Nothing of it runs, or it is Composer's autoloader. */
	public const Nothing = 'nothing';

	/** Bytes; a larger file is data or a compiled library, whose walk costs more than it tells. */
	public const MaxSize = ExcludedCode::MaxSize;

	private SourceFacts $facts;

	private SourceFiles $sources;

	private ExcludedCode $excludedCode;

	private FileUniverse $universe;

	private ComposerVendorDirectories $vendorDirectories;

	public function __construct(
		SourceFacts $facts,
		SourceFiles $sources,
		ExcludedCode $excludedCode,
		FileUniverse $universe,
		ComposerVendorDirectories $vendorDirectories
	)
	{
		$this->vendorDirectories = $vendorDirectories;
		$this->universe = $universe;
		$this->excludedCode = $excludedCode;
		$this->sources = $sources;
		$this->facts = $facts;
	}

	/**
	 * @return NotFollowed|null null where the file is followed
	 */
	public function notFollowed(string $file): ?string
	{
		if ($this->vendorDirectories->isAutoloadFile($file)) {
			return self::Nothing;
		}

		if ($this->universe->isExcluded($file)) {
			return $this->excludedCode->hasCode($file) ? self::Excluded : self::Nothing;
		}

		$size = @filesize($this->sources->toAnalysed($file));
		if ($size !== false && $size > self::MaxSize) {
			return $this->excludedCode->hasCode($file) ? self::Large : self::Nothing;
		}

		$facts = $this->facts->ofOutside($file);
		if (!$facts['valid']) {
			return self::Invalid;
		}

		if (!$facts['php']) {
			return self::Nothing;
		}

		return $facts['header'] !== null ? self::Header : null;
	}

}
