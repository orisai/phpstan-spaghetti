<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

/**
 * @phpstan-ignore class.implementsDeprecatedInterface
 */
final class SummaryResultCacheMeta implements ResultCacheMetaExtension
{

	private SummaryStore $store;

	public function __construct(SummaryStore $store)
	{
		$this->store = $store;
	}

	public function getKey(): string
	{
		return 'orisai.spaghetti.summaries';
	}

	public function getHash(): string
	{
		$this->store->ensureBuilt();

		return 'pre-analysis build';
	}

}
