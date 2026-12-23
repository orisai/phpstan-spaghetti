<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\FixedErrorDiff;
use PHPStan\Analyser\RuleErrorTransformer;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\LineRuleError;
use PHPStan\Rules\RuleErrors\TransformedRuleError;
use PHPStan\Rules\TipRuleError;
use Throwable;
use function get_class;

/**
 * Gives an error a fix made in the text of its file, which PHPStan's fixes of nodes cannot make.
 */
final class TextFix
{

	private Container $container;

	public function __construct(Container $container)
	{
		$this->container = $container;
	}

	/**
	 * @param IdentifierRuleError&LineRuleError&TipRuleError $error an error of the scope's file
	 * @param string|null $diff the unified diff of the fix, null for the smallest one
	 * @return IdentifierRuleError the error without a fix where PHPStan's internals do not take it
	 */
	public function of(
		IdentifierRuleError $error,
		Node $node,
		Scope $scope,
		string $code,
		string $fixed,
		?string $diff = null
	): IdentifierRuleError
	{
		$file = $scope->getFile();
		try {
			$fix = $this->container->getByType(RuleErrorTransformer::class)->createFixedErrorDiff($file, $code, $fixed);
			if ($diff !== null) {
				$fix = new FixedErrorDiff($file, $fix->originalHash, $diff);
			}

			return new TransformedRuleError(new Error(
				$error->getMessage(),
				$scope->getFileDescription(),
				$error->getLine(),
				true,
				$file,
				null,
				$error->getTip(),
				$node->getStartLine(),
				get_class($node),
				$error->getIdentifier(),
				[],
				[$fix],
			));
		} catch (Throwable $e) {
			return $error;
		}
	}

}
