<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SyntheticNodeIgnoreExtension;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\FunctionReturnTypeCheck;
use PHPStan\Rules\Functions\ReturnTypeRule;
use PHPStan\Rules\Rule;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\NeverType;
use PHPStan\Type\VerbosityLevel;
use function sprintf;

/**
 * The `@return` of an included file's header against its top level, as PHPStan judges the `@return` of a function: with
 * its check, its identifiers and on the levels of its rules.
 *
 * @implements Rule<Stmt>
 */
final class HeaderReturnRule implements Rule
{

	private SummaryStore $store;

	private SiteFile $siteFile;

	private TypeDescriptions $descriptions;

	private FunctionReturnTypeCheck $check;

	private bool $values;

	public function __construct(
		SummaryStore $store,
		SiteFile $siteFile,
		TypeDescriptions $descriptions,
		FunctionReturnTypeCheck $check,
		Container $container
	)
	{
		$this->store = $store;
		$this->siteFile = $siteFile;
		$this->descriptions = $descriptions;
		$this->check = $check;
		$this->values = $container->findServiceNamesByType(ReturnTypeRule::class) !== [];
	}

	public function getNodeType(): string
	{
		return Stmt::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$atEnd = $node instanceof SeedStatement && $node->seed === Seed::End;
		if (
			(!$atEnd && !($node instanceof Stmt\Return_ && $this->values))
			|| $scope->getFunction() !== null
			|| $scope->isInAnonymousFunction()
		) {
			return [];
		}

		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::entryKey($file));
		$summary = $this->store->get($file);
		$declared = $this->store->signatureOf($file)['returns'] ?? null;
		if ($summary === null || !$summary->included || $declared === null) {
			return [];
		}

		$type = $this->descriptions->resolve($declared[0]);
		if ($node instanceof Stmt\Return_) {
			return $this->check->checkReturnType(
				$scope,
				$type,
				$node->expr,
				$node,
				'File should return %s by its header but empty return statement found.',
				'File with @return void in its header returns %s but should not return anything.',
				'File should return %s by its header but returns %s.',
				'File with @return never in its header should never return but return statement found.',
				false,
			);
		}

		if ($type instanceof NeverType) {
			return [
				Findings::message(
					'File with @return never in its header should always throw an exception or terminate script execution but'
					. ' doesn\'t do that.',
				)
					->identifier('return.never')
					->line($declared[1])
					->metadata([SyntheticNodeIgnoreExtension::KeptMetadata => true])
					->build(),
			];
		}

		if (!$type->isVoid()->no() || $type->isSuperTypeOf(new ConstantIntegerType(1))->yes()) {
			return [];
		}

		return [
			Findings::message(sprintf(
				'File should return %s by its header but return statement is missing.',
				$type->describe(VerbosityLevel::typeOnly()),
			))
				->identifier('return.missing')
				->line($declared[1])
				->metadata([SyntheticNodeIgnoreExtension::KeptMetadata => true])
				->tip('An include of a file that ends without a return statement gives 1.')
				->build(),
		];
	}

}
