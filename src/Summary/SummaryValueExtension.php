<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;
use function strlen;
use function strpos;
use function substr;

final class SummaryValueExtension implements ResultCacheValueExtension
{

	private const EntryPrefix = 'entry:';

	private const ExitPrefix = 'exit:';

	public const GraphKey = 'graph';

	private SummaryStore $store;

	private string $currentWorkingDirectory;

	public function __construct(SummaryStore $store, string $currentWorkingDirectory)
	{
		$this->store = $store;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
	}

	public static function entryKey(string $file): string
	{
		return self::EntryPrefix . $file;
	}

	public static function exitKey(string $file): string
	{
		return self::ExitPrefix . $file;
	}

	public function getValue(string $key): string
	{
		if ($key === self::GraphKey) {
			return $this->store->graphDigest();
		}

		$isEntry = strpos($key, self::EntryPrefix) === 0;
		$file = substr($key, strlen($isEntry ? self::EntryPrefix : self::ExitPrefix));
		$summary = $this->store->get($file);
		if ($summary === null) {
			return 'none';
		}

		return $isEntry ? $summary->entryDigest() : $summary->exitDigest();
	}

	public function keyToResultCache(string $key): string
	{
		if ($key === self::GraphKey) {
			return $key;
		}

		$isEntry = strpos($key, self::EntryPrefix) === 0;
		$prefix = $isEntry ? self::EntryPrefix : self::ExitPrefix;
		$file = substr($key, strlen($prefix));
		$base = $this->currentWorkingDirectory . '/';
		if (strpos($file, $base) === 0) {
			return $prefix . substr($file, strlen($base));
		}

		return $key;
	}

	public function keyFromResultCache(string $storedKey): string
	{
		if ($storedKey === self::GraphKey) {
			return $storedKey;
		}

		$isEntry = strpos($storedKey, self::EntryPrefix) === 0;
		$prefix = $isEntry ? self::EntryPrefix : self::ExitPrefix;
		$file = substr($storedKey, strlen($prefix));
		if ($file !== '' && $file[0] !== '/') {
			return $prefix . $this->currentWorkingDirectory . '/' . $file;
		}

		return $storedKey;
	}

}
