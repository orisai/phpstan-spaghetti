<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam;

use OriPhpstan\Spaghetti\Seam\Effects\FileFlow;
use OriPhpstan\Spaghetti\Seam\Effects\OutputFlows;
use OriPhpstan\Trace\Facts\Tier;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Echo_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_map;
use function implode;
use function is_string;
use function sprintf;

/**
 * At an echo statement of a file's top level, for each variable passed to a call: how the scope tier passes it, whether
 * PHPStan wrote it back, whether the package counts the write as promised and the lines of its writes reaching the echo.
 *
 * @implements Rule<Echo_>
 */
final class WriteBackProbeRule implements Rule
{

	private OutputFlows $flows;

	public function __construct(OutputFlows $flows)
	{
		$this->flows = $flows;
	}

	public function getNodeType(): string
	{
		return Echo_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$flow = $this->flows->of($scope->getFile());
		if ($flow === null) {
			return [];
		}

		$facts = $flow->effects()->scope();
		$errors = [];
		foreach ($flow->effects()->calls() as $call) {
			$known = $facts->callAt($call->getNode());
			foreach ($call->getArguments() as $index => $arg) {
				$argument = $known !== null ? $known->getArgument($index) : null;
				if ($argument === null || !$arg->value instanceof Variable || !is_string($arg->value->name)) {
					continue;
				}

				$errors[] = RuleErrorBuilder::message(sprintf(
					'%s($%s): %s, write %s, %s, %s; reaching %s',
					$call->getName() ?? '?',
					$arg->value->name,
					$argument->getPassing() ?? 'disagreement',
					self::tier($argument->getWrite()),
					$argument->isWrittenBack() ? 'written back' : 'not written back',
					FileFlow::promises($argument) ? 'promised' : 'not promised',
					implode(', ', array_map(
						static fn (array $write): int => $write[1],
						$flow->reaching($node, $arg->value->name, $this->flows->treatsPhpDocTypesAsCertain()) ?? [],
					)),
				))->identifier('probe.writeBack')->line($call->getNode()->getStartLine())->build();
			}
		}

		return $errors;
	}

	private static function tier(int $tier): string
	{
		if ($tier === Tier::CERTAIN) {
			return 'certain';
		}

		return $tier === Tier::POSSIBLE ? 'possible' : 'never';
	}

}
