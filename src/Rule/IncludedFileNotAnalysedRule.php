<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\OutsideFiles;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * An include of a file with PHP code outside the analysed paths or excluded from them, where what it does is not followed.
 *
 * @phpstan-import-type Foreign from SummaryStore
 *
 * @implements Rule<Include_>
 */
final class IncludedFileNotAnalysedRule implements Rule
{

	private const Tip = 'The variables it defines are not known here and those it reads are not checked. Add the file to '
		. 'the analysed paths, or declare what it reads (@var) and defines (@orisai-spaghetti-var-out) in its header.';

	private const ExcludedTip = 'The variables it defines are not known here and those it reads are not checked; its'
		. ' header is ignored. Remove the file from excludePaths to have it analysed.';

	private SummaryStore $store;

	private IncludePathResolver $pathResolver;

	private string $currentWorkingDirectory;

	private SiteFile $siteFile;

	public function __construct(
		SummaryStore $store,
		IncludePathResolver $pathResolver,
		string $currentWorkingDirectory,
		SiteFile $siteFile
	)
	{
		$this->siteFile = $siteFile;
		$this->store = $store;
		$this->pathResolver = $pathResolver;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
	}

	public function getNodeType(): string
	{
		return Include_::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$targets = $this->pathResolver->resolve($node->expr, $this->siteFile->of($scope), $scope);
		if ($targets === null || $targets === []) {
			return [];
		}

		$errors = [];
		foreach ($targets as $target) {
			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			$foreign = $this->store->foreign($target);
			$message = $foreign !== null ? $this->message($target, $foreign) : null;
			if ($foreign === null || $message === null) {
				continue;
			}

			$excluded = $foreign['notFollowed'] === OutsideFiles::Excluded;
			$errors[] = RuleErrorBuilder::message($message)
				->identifier(
					$excluded ? 'orisai.spaghetti.includedFileExcluded' : 'orisai.spaghetti.includedFileNotAnalysed',
				)
				->tip($excluded ? self::ExcludedTip : self::Tip)
				->build();
		}

		return $errors;
	}

	/**
	 * @param Foreign $foreign
	 */
	private function message(string $file, array $foreign): ?string
	{
		$name = $this->relative($file);
		switch ($foreign['notFollowed']) {
			case OutsideFiles::Nothing:
				return null;
			case OutsideFiles::Excluded:
				return sprintf('Included file %s is excluded from the analysis: what it does is not followed.', $name);
			case OutsideFiles::Header:
				return sprintf('Included file %s is outside the analysed paths: what it does is not followed.', $name);
			case OutsideFiles::Invalid:
				return sprintf(
					'Included file %s is outside the analysed paths and cannot be parsed: what it does is not followed.',
					$name,
				);
			case OutsideFiles::Large:
				return sprintf(
					'Included file %s is outside the analysed paths and too large: what it does is not followed.',
					$name,
				);
		}

		if ($foreign['through'] === null) {
			return null;
		}

		[$why, $where] = $foreign['through'];
		if ($why === null) {
			return sprintf(
				'Included file %s is outside the analysed paths: an include in %s cannot be resolved to a file, what it does'
					. ' is not followed.',
				$name,
				$this->relative($where),
			);
		}

		return sprintf(
			'Included file %s is outside the analysed paths: %s, which it includes, %s, what it does is not followed.',
			$name,
			$this->relative($where),
			$why === OutsideFiles::Excluded
				? 'is excluded from the analysis'
				: ($why === OutsideFiles::Invalid ? 'cannot be parsed' : 'is too large'),
		);
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
