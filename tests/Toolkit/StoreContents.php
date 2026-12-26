<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Toolkit;

use LogicException;
use OriPhpstan\Spaghetti\Includes\StoreFile;

/**
 * The persisted summaries without what differs between equal builds.
 */
final class StoreContents
{

	/**
	 * @return array<string, mixed> the head and the rows by section and file
	 */
	public static function of(string $path): array
	{
		$store = StoreFile::ofPath($path);
		if ($store === null) {
			throw new LogicException('No store in ' . $path);
		}

		$contents = $store->getHead();
		unset($contents['identity']);
		foreach (['summaries', 'includeSites', 'includeFiles'] as $section) {
			$rows = [];
			foreach ($store->getKeys($section) as $file) {
				$rows[$file] = $store->get($section, $file);
			}

			$contents[$section] = $rows;
		}

		return $contents;
	}

}
