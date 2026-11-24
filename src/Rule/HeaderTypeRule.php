<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\MixedType;
use PHPStan\Type\VerbosityLevel;
use function is_string;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * @implements Rule<FileNode>
 */
final class HeaderTypeRule implements Rule
{

	private SummaryStore $store;

	private TypeDescriptions $descriptions;

	private FileTypeMapper $fileTypeMapper;

	private string $currentWorkingDirectory;

	public function __construct(
		SummaryStore $store,
		TypeDescriptions $descriptions,
		FileTypeMapper $fileTypeMapper,
		string $currentWorkingDirectory
	)
	{
		$this->store = $store;
		$this->descriptions = $descriptions;
		$this->fileTypeMapper = $fileTypeMapper;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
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
		$file = $scope->getFile();
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		if ($summary === null || $summary->sites === []) {
			return [];
		}

		$header = $this->header($node->getNodes());
		if ($header === null) {
			return [];
		}

		[$doc, $line, $assigned] = $header;
		$varTags = $this->fileTypeMapper->getResolvedPhpDoc($file, null, null, null, $doc)->getVarTags();
		$errors = [];
		foreach ($varTags as $name => $varTag) {
			if (!is_string($name) || isset($assigned[$name])) {
				continue;
			}

			$declared = $varTag->getType();
			foreach ($summary->sites as [$siteFile, $siteLine, $variables]) {
				if (!isset($variables[$name])) {
					$errors[] = $this->undefinedError($name, false, $siteFile, $siteLine, $line);

					continue;
				}

				$siteType = $this->descriptions->resolve($variables[$name][0]);
				if (!$variables[$name][1]) {
					$errors[] = $this->undefinedError($name, true, $siteFile, $siteLine, $line);
				}

				if (
					$declared->isSuperTypeOf($siteType)->yes()
					// A possibly undefined variable at the top level is mixed, whatever it holds where it is defined.
					|| (!$variables[$name][1] && $siteType->isSuperTypeOf(new MixedType())->yes())
				) {
					continue;
				}

				$errors[] = $this->error(
					$name,
					$declared->describe(VerbosityLevel::value()),
					$siteType->describe(VerbosityLevel::value()),
					$siteFile,
					$siteLine,
					$line,
				);
			}
		}

		return $errors;
	}

	/**
	 * @param array<Node> $nodes
	 * @return array{string, int, array<string, true>}|null
	 */
	private function header(array $nodes): ?array
	{
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				return $this->header($node->stmts);
			}

			if ($node->getAttribute(SeedVisitor::SyntheticAttribute) === true) {
				continue;
			}

			$doc = null;
			foreach ($node->getComments() as $comment) {
				if ($comment instanceof Doc) {
					$doc = $comment;
				}
			}

			if ($doc !== null) {
				return [$doc->getText(), $doc->getStartLine(), $node instanceof Stmt ? SeedVisitor::assignedNames(
					$node,
				) ?? [] : []];
			}

			if (!$node instanceof Stmt\Declare_ && !$node instanceof Stmt\InlineHTML) {
				return null;
			}
		}

		return null;
	}

	private function error(
		string $name,
		string $declared,
		string $site,
		string $siteFile,
		int $siteLine,
		int $line
	): IdentifierRuleError
	{
		return RuleErrorBuilder::message(sprintf(
			'Variable $%s is declared as %s by the file header, but %s includes the file with %s.',
			$name,
			$declared,
			$this->relative($siteFile),
			$site,
		))
			->identifier('orisai.spaghetti.headerTypeTooNarrow')
			->line($line)
			->tip(sprintf(
				'The header may declare a type only as precise as every include site provides. The include on line %d gives %s.',
				$siteLine,
				$site,
			))
			->build();
	}

	private function undefinedError(
		string $name,
		bool $possibly,
		string $siteFile,
		int $siteLine,
		int $line
	): IdentifierRuleError
	{
		return RuleErrorBuilder::message(sprintf(
			'Variable $%s is declared by the file header, but it %s where %s includes the file.',
			$name,
			$possibly ? 'might not be defined' : 'is not defined',
			$this->relative($siteFile),
		))
			->identifier(
				$possibly ? 'orisai.spaghetti.headerVariablePossiblyUndefined' : 'orisai.spaghetti.headerVariableUndefined',
			)
			->line($line)
			->tip(sprintf('The include is on line %d.', $siteLine))
			->build();
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
