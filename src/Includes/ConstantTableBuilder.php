<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node\Expr;
use function array_key_first;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function ksort;

final class ConstantTableBuilder
{

	private SourceFacts $facts;

	public function __construct(SourceFacts $facts)
	{
		$this->facts = $facts;
	}

	/**
	 * @param list<string> $files
	 * @param list<string> $outside the files outside the analysed paths they include: what those define counts for a
	 *     constant no other file defines
	 */
	public function build(array $files, array $outside, IncludePathResolver $resolver, ConstantTable $table): void
	{
		// Only the constants an include path names, directly or through other constants: the table is part of every
		// walk's key, so a constant nothing includes through changes no walk.
		$own = new ConstantDefinitions();
		$all = new ConstantDefinitions();
		$wanted = [];
		foreach ([...$files, ...$outside] as $index => $file) {
			$facts = $this->facts->of($file);
			$all->add($file, $facts['constants'], $facts['classes']);
			if ($index < count($files)) {
				$own->add($file, $facts['constants'], $facts['classes']);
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
			if (isset($definitions[$name])) {
				continue;
			}

			$found = $own->of($name);
			foreach ($found !== [] ? $found : $all->of($name) as [$value, $file]) {
				$definitions[$name][] = [PathExpressions::decode($value), $file];
				$wanted += PathExpressions::constantNames($value);
			}
		}

		ksort($definitions);

		// Constants defined through other constants resolve once those are known, each round at least one more.
		$constants = [];
		for ($round = 0; $round <= count($definitions); $round++) {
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
