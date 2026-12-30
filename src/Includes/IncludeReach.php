<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function array_diff_key;
use function array_fill_keys;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_pop;
use function array_reverse;
use function count;
use function in_array;
use function ltrim;
use function sort;

/**
 * What each include site may reach of the including scope: the files it may run and the locals they, and what they
 * include at their top level, may read or write (`this` for $this; null: any), with the files that decided it.
 *
 * @phpstan-type Sites array<int, array{list<string>|null, list<string>}>
 * @phpstan-type File array{list<string>|null, list<string>, list<string>, bool, list<string>}
 * @phpstan-type ReachShape array{sites: array<string, string>, files: array<string, string>}
 */
final class IncludeReach
{

	public const This = 'this';

	private const Sites = 'includeSites';

	private const Files = 'includeFiles';

	/** @var PackedRows<Sites> */
	private PackedRows $sites;

	/**
	 * @var PackedRows<File> the variables, the files it includes at its top level, the reads of undeclared inputs,
	 *     whether it may run on its own, the files including it at their top level
	 */
	private PackedRows $files;

	/**
	 * @param PackedRows<Sites> $sites
	 * @param PackedRows<File> $files
	 */
	private function __construct(PackedRows $sites, PackedRows $files)
	{
		$this->sites = $sites;
		$this->files = $files;
	}

	/**
	 * @param array<string, true> $scripts the files that may run on their own
	 * @param array<string, array{array<string, mixed>, array<string, mixed>}> $foreign the inputs and the outputs the
	 *        header of each included file outside the analysed paths declares
	 * @param array<string, array<string, mixed>> $inputs the inputs, optional ones too, the header of each file declares
	 */
	public static function build(
		IncludeGraph $graph,
		SourceFacts $facts,
		array $scripts,
		array $foreign = [],
		array $inputs = []
	): self
	{
		$definitions = [];
		$variables = [];
		$included = [];
		$readFirst = [];
		$assignedBefore = [];
		// Nothing such a file does is followed but what its header declares: it reads its inputs and writes its outputs.
		foreach ($foreign as $file => [$foreignInputs, $outputs]) {
			$variables[$file] = array_fill_keys(array_keys($foreignInputs + $outputs), true);
			$included[$file] = [];
			$readFirst[$file] = [];
		}

		foreach ($graph->getFiles() as $file) {
			$fileFacts = $facts->of($file);
			foreach ($fileFacts['constants'] as [$name]) {
				$definitions[ltrim($name, '\\')][$file] = true;
			}

			$own = $fileFacts['mentions'] === null || $fileFacts['reachesAny'] || $fileFacts['writes'] === null
				? null
				: $fileFacts['values'] + $fileFacts['writes'] + array_fill_keys(
					array_keys($fileFacts['outputs']),
					true,
				);
			if ($own !== null && $fileFacts['this']) {
				$own[self::This] = true;
			}

			$variables[$file] = $own;
			$included[$file] = [];
			foreach ($graph->getSitesIn($file) as $site) {
				if (!$site->inFunction) {
					$included[$file] += array_fill_keys($site->targets ?? [], true);
				}
			}

			$readFirst[$file] = array_diff_key($fileFacts['readFirst'], $inputs[$file] ?? []);
			$assignedBefore[$file] = $fileFacts['assignedBefore'];
		}

		$includees = array_keys(array_fill_keys(array_reverse($graph->getOrder()), true) + $variables);
		do {
			$changed = false;
			foreach ($includees as $file) {
				foreach ($graph->getSitesIn($file) as $site) {
					if ($site->inFunction) {
						continue;
					}

					if ($site->targets === null) {
						if ($variables[$file] !== null) {
							$variables[$file] = null;
							$changed = true;
						}

						continue;
					}

					foreach ($site->targets as $target) {
						$first = $readFirst[$file] + array_diff_key(
							$readFirst[$target] ?? [],
							$assignedBefore[$file][$site->position] ?? [],
							$inputs[$file] ?? [],
						);
						if (count($first) !== count($readFirst[$file])) {
							$readFirst[$file] = $first;
							$changed = true;
						}

						if ($variables[$file] === null || !array_key_exists($target, $variables)) {
							continue;
						}

						if ($variables[$target] === null) {
							$variables[$file] = null;
							$changed = true;

							continue;
						}

						$merged = $variables[$file] + $variables[$target];
						if (count($merged) !== count($variables[$file])) {
							$variables[$file] = $merged;
							$changed = true;
						}
					}
				}
			}
		} while ($changed);

		$includers = [];
		foreach ($included as $file => $targets) {
			foreach ($targets as $target => $_) {
				$includers[$target][$file] = true;
			}
		}

		$files = [];
		foreach ([...$graph->getFiles(), ...array_keys($foreign)] as $file) {
			$files[$file] = [
				self::sorted($variables[$file]),
				array_keys($included[$file]),
				self::sorted($readFirst[$file]) ?? [],
				isset($scripts[$file]),
				self::sorted($includers[$file] ?? []) ?? [],
			];
		}

		$sites = [];
		foreach ($graph->getFiles() as $file) {
			$sitesFacts = $facts->of($file)['sites'];
			foreach ($graph->getSitesIn($file) as $index => $site) {
				$constantFiles = [];
				$wanted = PathExpressions::constantNames($sitesFacts[$index][4] ?? null);
				$seen = [];
				while ($wanted !== []) {
					$name = array_key_first($wanted);
					unset($wanted[$name]);
					if (isset($seen[$name])) {
						continue;
					}

					$seen[$name] = true;
					foreach (array_keys($definitions[$name] ?? []) as $definingFile) {
						$constantFiles[$definingFile] = true;
						foreach ($facts->of($definingFile)['constants'] as [$defined, $value]) {
							if (ltrim($defined, '\\') === $name) {
								$wanted += PathExpressions::constantNames($value);
							}
						}
					}
				}

				$sites[$file][$site->position] = [$site->targets, self::sorted($constantFiles) ?? []];
			}
		}

		return new self(new PackedRows($sites), new PackedRows($files));
	}

	public static function ofStore(StoreFile $store): self
	{
		/** @var PackedRows<Sites> $sites */
		$sites = new PackedRows([], $store, self::Sites);
		/** @var PackedRows<File> $files */
		$files = new PackedRows([], $store, self::Files);

		return new self($sites, $files);
	}

	/**
	 * @return array<string, array<string, string>> the sections of the store
	 */
	public function pack(): array
	{
		return [self::Sites => $this->sites->pack(), self::Files => $this->files->pack()];
	}

	/**
	 * Whether the file, or what it includes at its top level, may read the variable before writing it with no header
	 * on the way declaring it as an input.
	 */
	public function readsFirstUndeclared(string $file, string $name): bool
	{
		return in_array($name, $this->undeclaredFirstReads($file), true);
	}

	/**
	 * @return list<string>
	 */
	public function undeclaredFirstReads(string $file): array
	{
		return $this->files->get($file)[2] ?? [];
	}

	/**
	 * @return list<string>|null
	 */
	public function targetsAt(string $file, int $position): ?array
	{
		return $this->sites->get($file)[$position][0] ?? null;
	}

	/**
	 * @return list<int> the byte offsets of the includes of the file
	 */
	public function positionsIn(string $file): array
	{
		return array_keys($this->sites->get($file) ?? []);
	}

	/**
	 * @return list<int> the byte offsets of the includes of the file that may run the other one
	 */
	public function sitesOf(string $file, string $target): array
	{
		$positions = [];
		foreach ($this->sites->get($file) ?? [] as $position => [$targets]) {
			if (in_array($target, $targets ?? [], true)) {
				$positions[] = $position;
			}
		}

		return $positions;
	}

	/**
	 * @return array{bool, list<string>} whether the file may run on its own, the files including it at their top level
	 */
	public function includersOf(string $file): array
	{
		$row = $this->files->get($file);

		return $row !== null ? [$row[3], $row[4]] : [false, []];
	}

	/**
	 * The include at the byte offset of the file.
	 *
	 * @return array{list<string>, list<string>|null, list<string>}|null its targets, the locals they may reach (null:
	 *     any) and the files the answer depends on; null for a site not known or not resolved
	 */
	public function at(string $file, int $position): ?array
	{
		$site = $this->sites->get($file)[$position] ?? null;
		if ($site === null || $site[0] === null) {
			return null;
		}

		[$targets, $dependencies] = $site;
		$variables = [];
		$files = [$file => true];
		foreach ($dependencies as $dependency) {
			$files[$dependency] = true;
		}

		foreach ($targets as $target) {
			$reach = $this->files->get($target)[0] ?? null;
			if ($reach === null) {
				$variables = null;
			} elseif ($variables !== null) {
				foreach ($reach as $name) {
					$variables[$name] = true;
				}
			}
		}

		$files += $this->withIncluded($targets);

		return [$targets, self::sorted($variables), self::sorted($files) ?? []];
	}

	/**
	 * The files the include at the byte offset of the file may run at their top level, its targets and what they include.
	 *
	 * @return list<string>
	 */
	public function runAt(string $file, int $position): array
	{
		return self::sorted($this->withIncluded($this->targetsAt($file, $position) ?? [])) ?? [];
	}

	/**
	 * @param list<string> $files
	 * @return array<string, true>
	 */
	private function withIncluded(array $files): array
	{
		$all = array_fill_keys($files, true);
		while ($files !== []) {
			foreach ($this->files->get(array_pop($files))[1] ?? [] as $included) {
				if (!isset($all[$included])) {
					$all[$included] = true;
					$files[] = $included;
				}
			}
		}

		return $all;
	}

	/**
	 * @param array<string, true>|null $set
	 * @return list<string>|null
	 */
	private static function sorted(?array $set): ?array
	{
		if ($set === null) {
			return null;
		}

		$names = array_keys($set);
		sort($names);

		return $names;
	}

}
