<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Spaghetti\Seam\Packages;
use OriPhpstan\Spaghetti\Seam\PackageTags;
use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\HeaderTags;
use OriPhpstan\Spaghetti\Summary\ScopeVariables;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Typing\DefinedGlobals;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Php\PhpVersion;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use function array_fill_keys;
use function preg_match;
use function sort;
use function sprintf;

/**
 * In an open project, where others may include a file and know of it what its header says: a variable the file writes
 * and the header does not name, and a tag for a clobbered variable that says nothing.
 *
 * @implements Rule<FileNode>
 */
final class SharedFileHeaderRule implements Rule
{

	private SummaryStore $store;

	private HeaderTags $tags;

	private Packages $packages;

	private SiteFile $siteFile;

	private DefinedGlobals $definedGlobals;

	private PhpVersion $phpVersion;

	public function __construct(
		SummaryStore $store,
		HeaderTags $tags,
		Packages $packages,
		SiteFile $siteFile,
		DefinedGlobals $definedGlobals,
		PhpVersion $phpVersion
	)
	{
		$this->store = $store;
		$this->tags = $tags;
		$this->packages = $packages;
		$this->siteFile = $siteFile;
		$this->definedGlobals = $definedGlobals;
		$this->phpVersion = $phpVersion;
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
		if (!$this->packages->isOpen()) {
			return [];
		}

		$nodes = $node->getNodes();
		$header = SeedVisitor::header($nodes, $this->tags);
		if ($header === null || SeedVisitor::isInternal($nodes, $this->tags)) {
			return [];
		}

		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$summary = $this->store->get($file);
		if ($summary === null) {
			return [];
		}

		[$doc, $line] = $header;
		$errors = [];
		$clobbered = [];
		foreach (PackageTags::ofText($doc) as [$tag, $value, $tagLine]) {
			if ($tag !== HeaderTags::Clobbered) {
				continue;
			}

			if (preg_match('~^\$(\w+)(?!\S)~', $value, $match) !== 1) {
				$errors[] = Findings::message(sprintf(
					'PHPDoc tag %s has invalid value (%s): it needs a variable.',
					$tag,
					$value,
				))
					->identifier('orisai.spaghetti.headerOutputInvalid')
					->line($line + $tagLine)
					->tip(
						'Declare a variable the included file uses for itself as @orisai-spaghetti-var-clobbered $name.',
					)
					->build();

				continue;
			}

			$name = $match[1];
			$clobbered[$name] = true;
			if (isset($summary->outputs[$name])) {
				$errors[] = $this->unused($name, 'the header declares as an output', $line + $tagLine);
			} elseif (
				!($this->store->clobberedBy($file)[$name]['written'] ?? true)
				&& !$this->definedGlobals->mayDefineWithin($file, $name, $scope)
			) {
				$errors[] = $this->unused($name, 'neither the file nor what it includes writes', $line + $tagLine);
			}
		}

		$written = $summary->writes;
		if ($written === null) {
			// What it writes by name is not known, what it names is.
			$own = FileVariables::of($nodes, $this->phpVersion->getVersionId())->written();
			$written = ScopeVariables::names($own->names + $own->unset);
			sort($written);
		}

		$declared = $clobbered
			+ $summary->header
			+ $summary->outputs
			+ array_fill_keys(Scope::SUPERGLOBAL_VARIABLES, true)
			+ ['this' => true];
		foreach ($written as $name) {
			if (!isset($declared[$name])) {
				$errors[] = Findings::message(sprintf(
					'File may overwrite variable $%s of its includer, which its header does not declare.',
					$name,
				))
					->identifier('orisai.spaghetti.headerWriteUndeclared')
					->line($line)
					->tip(SentText::readable(sprintf(
						'Add %s $%s to the header when the variable is only for the file itself, %s when it is for the includer, or'
							. ' @internal when only this package includes the file. An application sets projectType: closed.',
						HeaderTags::Clobbered,
						$name,
						HeaderTags::Output,
					)))
					->build();
			}
		}

		return $errors;
	}

	private function unused(string $name, string $why, int $line): IdentifierRuleError
	{
		return Findings::message(
			sprintf('PHPDoc tag %s names variable $%s, which %s.', HeaderTags::Clobbered, $name, $why),
		)
			->identifier('orisai.spaghetti.headerClobberedUnused')
			->line($line)
			->tip('Remove the tag.')
			->build();
	}

}
