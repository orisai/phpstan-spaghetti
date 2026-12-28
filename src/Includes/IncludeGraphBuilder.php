<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function array_fill_keys;
use function array_pop;
use function array_reverse;

final class IncludeGraphBuilder
{

	private SourceFacts $facts;

	private IncludePathResolver $pathResolver;

	private OutsideFiles $outsideFiles;

	public function __construct(SourceFacts $facts, IncludePathResolver $pathResolver, OutsideFiles $outsideFiles)
	{
		$this->outsideFiles = $outsideFiles;
		$this->facts = $facts;
		$this->pathResolver = $pathResolver;
	}

	/**
	 * The files and those outside the analysed paths they reach and that are followed, these without what their functions
	 * include.
	 *
	 * @param list<string> $files
	 * @param array<string, array<int, list<string>>> $scopeTargets
	 */
	public function build(array $files, array $scopeTargets = []): IncludeGraph
	{
		$sitesByFile = [];
		$left = array_reverse($files);
		$isOutside = array_fill_keys($files, false);
		while ($left !== []) {
			$file = array_pop($left);
			$sites = [];
			foreach ($this->facts->of(
				$file,
			)['sites'] as $index => [$line, $type, $inFunction, $inLoop, $path, $position]) {
				if ($isOutside[$file] && $inFunction) {
					continue;
				}

				$site = new IncludeSite(
					$file,
					$line,
					$type,
					$inFunction,
					$inLoop,
					$this->pathResolver->resolve(
						PathExpressions::decode($path),
						$file,
					) ?? $scopeTargets[$file][$line] ?? null,
					$position,
				);
				$sites[$index] = $site;
				foreach ($site->targets ?? [] as $target) {
					if (!isset($isOutside[$target])) {
						$isOutside[$target] = true;
						if ($this->outsideFiles->notFollowed($target) === null) {
							$left[] = $target;
						}
					}
				}
			}

			$sitesByFile[$file] = $sites;
		}

		return new IncludeGraph($sitesByFile);
	}

}
