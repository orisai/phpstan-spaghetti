<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Seam\FilePaths;
use OriPhpstan\Spaghetti\Seam\SentText;
use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;
use function serialize;
use function sha1;
use function strlen;
use function strpos;
use function strrpos;
use function substr;

final class SummaryValueExtension implements ResultCacheValueExtension
{

	private const EntryPrefix = 'entry:';

	private const ExitPrefix = 'exit:';

	private const HeaderPrefix = 'header:';

	private const IncludersPrefix = 'includers:';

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
		return SentText::encode(self::EntryPrefix . $file);
	}

	/**
	 * Of whether the file runs on its own and which files include it at their top level.
	 */
	public static function includersKey(string $file): string
	{
		return SentText::encode(self::IncludersPrefix . $file);
	}

	public static function exitKey(string $file, string $context): string
	{
		return SentText::encode(self::ExitPrefix . $file . '@' . $context);
	}

	public static function headerKey(string $file): string
	{
		return SentText::encode(self::HeaderPrefix . $file);
	}

	public function getValue(string $key): string
	{
		if ($key === self::GraphKey) {
			return $this->store->graphDigest();
		}

		$key = SentText::decode($key);
		$prefix = self::prefixOf($key);
		$file = substr($key, strlen($prefix));
		$context = '';
		if ($prefix === self::ExitPrefix) {
			$at = (int) strrpos($file, '@');
			$context = substr($file, $at + 1);
			$file = substr($file, 0, $at);
		}

		if ($prefix === self::IncludersPrefix) {
			return sha1(serialize($this->store->getIncludeReach()->includersOf($file)));
		}

		$summary = $this->store->get($file);
		$signature = $prefix !== self::EntryPrefix ? $this->store->signatureOf($file) : null;
		$declared = $signature !== null ? sha1(serialize($signature)) : '';
		if ($summary === null) {
			$foreign = $this->store->foreign($file);

			// A file outside the analysed paths that is not followed: its header and why.
			return $foreign !== null ? 'foreign:' . sha1(serialize($foreign)) . $declared : 'none';
		}

		if ($prefix === self::EntryPrefix) {
			return $summary->entryDigest();
		}

		return $declared . ($prefix === self::HeaderPrefix
			? $summary->headerDigest() . sha1(serialize([
				$this->store->getIncludeReach()->undeclaredFirstReads($file),
				$this->store->foreign($file),
				$this->store->clobberedBy($file),
				$this->store->isInternal($file),
			]))
			: $summary->contextDigest($context));
	}

	public function keyToResultCache(string $key): string
	{
		if ($key === self::GraphKey) {
			return $key;
		}

		$key = SentText::decode($key);
		$prefix = self::prefixOf($key);
		$file = substr($key, strlen($prefix));
		$relative = FilePaths::relative($this->currentWorkingDirectory, $file);
		if (!FilePaths::isAbsolute($relative)) {
			$key = $prefix . $relative;
		}

		return SentText::encode($key);
	}

	public function keyFromResultCache(string $storedKey): string
	{
		if ($storedKey === self::GraphKey) {
			return $storedKey;
		}

		$storedKey = SentText::decode($storedKey);
		$prefix = self::prefixOf($storedKey);
		$file = substr($storedKey, strlen($prefix));
		if ($file !== '' && !FilePaths::isAbsolute($file)) {
			$storedKey = $prefix . FilePaths::absolute($this->currentWorkingDirectory, $file);
		}

		return SentText::encode($storedKey);
	}

	private static function prefixOf(string $key): string
	{
		foreach ([self::EntryPrefix, self::HeaderPrefix, self::IncludersPrefix] as $prefix) {
			if (strpos($key, $prefix) === 0) {
				return $prefix;
			}
		}

		return self::ExitPrefix;
	}

}
