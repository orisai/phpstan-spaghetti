<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam;

use OriPhpstan\Spaghetti\Seam\Effects\OutputFlows;
use PhpParser\Node;
use PhpParser\Node\Stmt\Echo_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_map;
use function implode;
use function sprintf;

/**
 * At an echo statement of a file's top level, the lines of the writes of each name that reach it.
 *
 * @implements Rule<Echo_>
 */
final class ReachingProbeRule implements Rule
{

	private OutputFlows $flows;

	/** @var list<string> */
	private array $names;

	/**
	 * @param list<string> $names
	 */
	public function __construct(OutputFlows $flows, array $names)
	{
		$this->flows = $flows;
		$this->names = $names;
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

		$errors = [];
		foreach ($this->names as $name) {
			$reaching = $flow->reaching($node, $name, $this->flows->treatsPhpDocTypesAsCertain()) ?? [];
			$errors[] = RuleErrorBuilder::message(sprintf(
				'$%s: %s',
				$name,
				implode(', ', array_map(static fn (array $write): int => $write[1], $reaching)),
			))->identifier('probe.reaching')->build();
		}

		return $errors;
	}

}
