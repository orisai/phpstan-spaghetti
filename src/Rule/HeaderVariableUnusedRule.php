<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\OutsideFiles;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Includes\SourceFiles;
use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\FileSummary;
use OriPhpstan\Spaghetti\Summary\HeaderTags;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\LineRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\TipRuleError;
use function count;
use function in_array;
use function sort;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * @phpstan-import-type OpaqueRead from FileSummary
 *
 * @implements Rule<FileNode>
 */
final class HeaderVariableUnusedRule implements Rule
{

	private SummaryStore $store;

	private HeaderTags $tags;

	private TextFix $textFix;

	private string $currentWorkingDirectory;

	private SiteFile $siteFile;

	private SourceFiles $sources;

	private CalledReads $calledReads;

	public function __construct(
		SummaryStore $store,
		HeaderTags $tags,
		TextFix $textFix,
		string $currentWorkingDirectory,
		SiteFile $siteFile,
		SourceFiles $sources,
		CalledReads $calledReads
	)
	{
		$this->calledReads = $calledReads;
		$this->sources = $sources;
		$this->siteFile = $siteFile;
		$this->textFix = $textFix;
		$this->tags = $tags;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
		$this->store = $store;
	}

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null) {
			return [];
		}

		$errors = [];
		$unused = [];
		$called = null;
		foreach ($summary->header as $name => [, $line, $read]) {
			if ($read) {
				continue;
			}

			$called ??= $this->calledReads->of($file, $scope);
			if (isset($called[0][$name])) {
				continue;
			}

			if (isset($summary->opaqueReads[$name])) {
				$errors[] = $this->notJudged($name, $line, $summary->opaqueReads[$name]);

				continue;
			}

			$place = CalledReads::firstOpaque($called[1], $name);
			if ($place !== null) {
				$errors[] = $this->calledNotJudged($name, $line, ...$place);

				continue;
			}

			$unused[] = [$line, $name];
		}

		// The order PHPStan applies the fixes in.
		sort($unused);
		$removable = [];
		foreach ($unused as [, $name]) {
			if (in_array($name, $summary->removableTags, true)) {
				$removable[] = $name;
			}
		}

		$removal = $removable !== [] ? $this->removal($node, $file) : null;
		foreach ($unused as [$line, $name]) {
			$error = Findings::message(sprintf(
				'Variable $%s declared by the file header is never read by the file or the files it includes.',
				$name,
			))
				->identifier('orisai.spaghetti.headerVariableUnused')
				->line($line)
				->tip(self::isUndeclaredOutput($summary, $name)
					? 'The file only writes or unsets the variable. If an including file reads what it writes, declare it with '
						. '@orisai-spaghetti-var-out instead of the tag, otherwise remove the tag.'
					: 'The tag can be removed; while it declares the variable, every include site still has to pass it.')
				->build();
			$errors[] = $removal !== null && in_array($name, $removable, true)
				? $this->fixed($error, $node, $scope, $removal, $name, $removable)
				: $error;
		}

		return $errors;
	}

	/**
	 * Whether the file writes the variable and declares outputs, but not this one (`undeclaredIncludeOutput`).
	 */
	private static function isUndeclaredOutput(FileSummary $summary, string $name): bool
	{
		return $summary->outputs !== []
			&& !isset($summary->outputs[$name])
			&& in_array($name, $summary->writes ?? [], true);
	}

	private function removal(FileNode $node, string $file): ?HeaderTagRemoval
	{
		$docs = SeedVisitor::headerDocs($node->getNodes(), $this->tags);
		$code = $this->sources->read($file);
		if ($docs === [] || $code === false) {
			return null; // @codeCoverageIgnore IO: PHPStan parsed the header from this file
		}

		return new HeaderTagRemoval($this->tags, $code, $docs[0][0], $docs[0][1], count($docs) === 1);
	}

	/**
	 * @param IdentifierRuleError&LineRuleError&TipRuleError $error
	 * @param non-empty-list<string> $removable the variables whose findings have a fix, in the order they are applied
	 */
	private function fixed(
		IdentifierRuleError $error,
		FileNode $node,
		Scope $scope,
		HeaderTagRemoval $removal,
		string $name,
		array $removable
	): IdentifierRuleError
	{
		$fixed = $removal->without([$name]);
		if ($fixed === null) {
			return $error;
		}

		// The last fix waits for the others: applied in one round they would leave a doc comment that is empty or no
		// longer the header.
		$last = count($removable) > 1
			&& $name === $removable[count($removable) - 1]
			&& $removal->endsDoc($removable);

		return $this->textFix->of(
			$error,
			$node,
			$scope,
			$removal->getCode(),
			$fixed,
			$removal->diffTo($fixed, $last),
		);
	}

	/**
	 * @param OpaqueRead $read
	 */
	private function notJudged(string $name, int $line, array $read): IdentifierRuleError
	{
		$file = $this->relative($read['file']);
		$through = $read['global'] ? ' through global' : '';
		if ($read['outside'] !== null) {
			$notFollowed = $this->store->foreign($read['outside'])['notFollowed'] ?? null;
			$excluded = $notFollowed === OutsideFiles::Excluded;
			if ($read['byName'] !== null) {
				$how = sprintf('where %s may use it by name', $read['byName']);
			} elseif ($read['valid']) {
				$how = 'includes a further file, which may read it' . $through;
			} else {
				$how = $notFollowed === OutsideFiles::Invalid ? 'cannot be parsed' : 'cannot be parsed or is too large';
				$how .= ', so it may read it' . $through;
			}

			$cause = sprintf(
				'%s includes %s, which is %s and %s',
				$file,
				$this->relative($read['outside']),
				$excluded ? 'excluded from the analysis' : 'outside the analysed paths',
				$how,
			);
			$tip = ($excluded
				? 'Remove the file from excludePaths'
				: 'Add the file to the analysed paths or declare what it reads (@var) in its header')
				. ', or remove the tag if nothing there reads the variable.';
		} elseif ($read['byName'] !== null) {
			$cause = sprintf('%s in %s may use it by name', $read['byName'], $file);
			$tip = 'Name the variable where it is used, or remove the tag if nothing uses it there.';
		} else {
			$cause = sprintf('an include in %s cannot be resolved to a file, which may read it%s', $file, $through);
			$tip = 'Resolve the include path, or remove the tag if nothing included there reads the variable.';
		}

		return $this->opaque($name, $line, $cause, $tip);
	}

	private function calledNotJudged(string $name, int $line, string $file, int $by, ?string $what): IdentifierRuleError
	{
		$file = $this->relative($file);
		$tip = 'Remove the tag if nothing called there reads the variable.';
		switch ($by) {
			case CalledReads::UnknownCall:
				$cause = sprintf('a call in %s cannot be resolved to a function', $file);
				$tip = 'Give the object called there the type of a class, the callback a literal name, or remove the tag if '
					. 'nothing called there reads the variable.';

				break;
			case CalledReads::UnknownInBody:
				$cause = sprintf('a function in %s makes a call that cannot be resolved to a function', $file);

				break;
			case CalledReads::TooDeep:
				$cause = sprintf('a function in %s calls functions too deep to follow', $file);

				break;
			case CalledReads::Converted:
				$cause = sprintf('an object in %s is converted to a string by a method', $file);

				break;
			case CalledReads::Including:
				$cause = sprintf('a function in %s includes a file', $file);
				$tip = 'Remove the tag if nothing included there reads the variable.';

				break;
			default:
				return $this->opaque(
					$name,
					$line,
					sprintf('%s in %s may use it by name', $what, $file),
					'Name the variable where it is used, or remove the tag if nothing uses it there.',
				);
		}

		return $this->opaque($name, $line, $cause . ', which may read it through global', $tip);
	}

	private function opaque(string $name, int $line, string $cause, string $tip): IdentifierRuleError
	{
		return Findings::message(sprintf(
			'Variable $%s declared by the file header is not read by the known code, but %s.',
			$name,
			$cause,
		))
			->identifier('orisai.spaghetti.headerVariableReadsOpaque')
			->line($line)
			->tip(SentText::readable('Whether the variable is used is not judged. ' . $tip))
			->build();
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
