<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node\Expr;
use function array_merge;
use function array_unique;
use function array_values;

final class ConstantTableBuilder
{

	private SourceFacts $facts;

	public function __construct(SourceFacts $facts)
	{
		$this->facts = $facts;
	}

	/**
	 * @param list<string> $files
	 */
	public function build(array $files, IncludePathResolver $resolver, ConstantTable $table): void
	{
		/** @var array<string, list<array{Expr, string}>> $definitions */
		$definitions = [];
		foreach ($files as $file) {
			foreach ($this->facts->of($file)['constants'] as [$name, $value]) {
				$definitions[$name][] = [PathExpressions::decode($value), $file];
			}
		}

		// Constants defined through other constants resolve once those are known; a few rounds settle every chain.
		$constants = [];
		for ($round = 0; $round < 4; $round++) {
			$table->replace($constants);
			$next = [];
			foreach ($definitions as $name => $values) {
				$strings = [];
				foreach ($values as [$value, $definingFile]) {
					$folded = $resolver->fold($value, $definingFile, null);
					if ($folded === null) {
						$strings = null;

						break;
					}

					$strings = array_merge($strings, $folded);
				}

				$next[$name] = $strings === null ? null : array_values(array_unique($strings));
			}

			if ($next === $constants) {
				break;
			}

			$constants = $next;
		}

		$table->replace($constants);
	}

}
