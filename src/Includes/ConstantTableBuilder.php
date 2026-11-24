<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node\Expr;
use function array_key_first;
use function array_merge;
use function array_unique;
use function array_values;
use function ksort;
use function ltrim;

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
		// Only the constants an include path names, directly or through other constants: the table is part of every
		// walk's key, so a constant nothing includes through changes no walk.
		$encodedDefinitions = [];
		$wanted = [];
		foreach ($files as $file) {
			$facts = $this->facts->of($file);
			foreach ($facts['constants'] as [$name, $value]) {
				$encodedDefinitions[ltrim($name, '\\')][] = [$value, $file];
			}

			foreach ($facts['sites'] as $site) {
				$wanted += PathExpressions::constantNames($site[4]);
			}
		}

		/** @var array<string, list<array{Expr, string}>> $definitions */
		$definitions = [];
		while ($wanted !== []) {
			$name = array_key_first($wanted);
			unset($wanted[$name]);
			if (isset($definitions[$name]) || !isset($encodedDefinitions[$name])) {
				continue;
			}

			$definitions[$name] = [];
			foreach ($encodedDefinitions[$name] as [$value, $file]) {
				$definitions[$name][] = [PathExpressions::decode($value), $file];
				$wanted += PathExpressions::constantNames($value);
			}
		}

		ksort($definitions);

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
