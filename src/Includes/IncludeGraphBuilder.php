<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

final class IncludeGraphBuilder
{

	private SourceFacts $facts;

	private IncludePathResolver $pathResolver;

	public function __construct(SourceFacts $facts, IncludePathResolver $pathResolver)
	{
		$this->facts = $facts;
		$this->pathResolver = $pathResolver;
	}

	/**
	 * @param list<string> $files
	 */
	public function build(array $files): IncludeGraph
	{
		$sitesByFile = [];
		foreach ($files as $file) {
			$sites = [];
			foreach ($this->facts->of($file)['sites'] as [$line, $type, $inFunction, $inLoop, $path]) {
				$sites[] = new IncludeSite(
					$file,
					$line,
					$type,
					$inFunction,
					$inLoop,
					$this->pathResolver->resolve(PathExpressions::decode($path), $file),
				);
			}

			$sitesByFile[$file] = $sites;
		}

		return new IncludeGraph($sitesByFile);
	}

}
