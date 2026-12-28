<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Typing\OnceFlags;
use function array_fill_keys;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_reverse;
use function array_splice;
use function count;
use function ksort;
use function min;
use function sort;

final class IncludeGraph
{

	/** @var array<string, array<int, IncludeSite>> by the index of the site in the facts of the file */
	private array $sitesByFile;

	/** @var array<string, list<IncludeSite>> */
	private array $sitesByTarget = [];

	/** @var list<string>|null */
	private ?array $order = null;

	/** @var array<string, true> */
	private array $cycleFiles = [];

	/** @var array<string, list<string>> */
	private array $cycleSites = [];

	/** @var array<string, true> */
	private array $noOpSites = [];

	/** @var array<string, true> */
	private array $unfollowedSites = [];

	/**
	 * @param array<string, array<int, IncludeSite>> $sitesByFile
	 */
	public function __construct(array $sitesByFile)
	{
		ksort($sitesByFile);
		$this->sitesByFile = $sitesByFile;
		foreach ($sitesByFile as $sites) {
			foreach ($sites as $site) {
				foreach ($site->targets ?? [] as $target) {
					$this->sitesByTarget[$target][] = $site;
				}
			}
		}
	}

	public static function siteKey(string $file, int $line, string $target): string
	{
		return $file . ':' . $line . ':' . $target;
	}

	/**
	 * @return list<string>
	 */
	public function getFiles(): array
	{
		return array_keys($this->sitesByFile);
	}

	/**
	 * @return array<int, IncludeSite>
	 */
	public function getSitesIn(string $file): array
	{
		return $this->sitesByFile[$file] ?? [];
	}

	/**
	 * @return list<IncludeSite>
	 */
	public function getSitesOf(string $target): array
	{
		return $this->sitesByTarget[$target] ?? [];
	}

	public function isIncludeOnly(string $file): bool
	{
		return isset($this->sitesByTarget[$file]);
	}

	/**
	 * @return list<string>
	 */
	public function getOrder(): array
	{
		if ($this->order === null) {
			$this->order = $this->analyse();
		}

		return $this->order;
	}

	/**
	 * @return array<string, list<string>>
	 */
	public function getCycleSites(): array
	{
		$this->getOrder();

		return $this->cycleSites;
	}

	/**
	 * @return array<string, true>
	 */
	public function getNoOpSites(): array
	{
		$this->getOrder();

		return $this->noOpSites;
	}

	/**
	 * The plain includes that close a cycle with an include_once or require_once: not followed.
	 *
	 * @return array<string, true>
	 */
	public function getUnfollowedSites(): array
	{
		$this->getOrder();

		return $this->unfollowedSites;
	}

	/**
	 * The sites above by their order in the file, not by their lines: a file whose lines only moved keeps them.
	 *
	 * @return array<string, array<int, array<string, array{bool, bool, list<string>|null}>>> by file, site and target:
	 *     whether it includes nothing, whether it is not followed and the cycle it closes
	 */
	public function getSpecialSites(): array
	{
		$this->getOrder();
		$special = [];
		foreach ($this->sitesByFile as $file => $sites) {
			foreach ($sites as $index => $site) {
				foreach ($site->targets ?? [] as $target) {
					$key = self::siteKey($file, $site->line, $target);
					$kinds = [
						isset($this->noOpSites[$key]),
						isset($this->unfollowedSites[$key]),
						$this->cycleSites[$key] ?? null,
					];
					if ($kinds !== [false, false, null]) {
						$special[$file][$index][$target] = $kinds;
					}
				}
			}
		}

		return $special;
	}

	/**
	 * @return list<string>
	 */
	public function getOnceTargets(): array
	{
		$targets = [];
		foreach ($this->sitesByTarget as $target => $sites) {
			if (count($sites) < 2) {
				continue;
			}

			foreach ($sites as $site) {
				if ($site->isOnce()) {
					$targets[] = $target;

					break;
				}
			}
		}

		sort($targets);
		foreach ($this->sitesByFile as $sites) {
			foreach ($sites as $site) {
				if ($site->targets === null || $site->targets === []) {
					// Whether an include the package cannot follow ran on the path, a flag like a _once target's.
					$targets[] = OnceFlags::Unresolved;

					break 2;
				}
			}
		}

		return $targets;
	}

	/**
	 * The files of the targets that each file, or what it includes at any depth and in any scope, may include.
	 *
	 * @param list<string> $targets
	 * @return array<string, array<string, true>|null> null: any, there is an include the package cannot follow
	 */
	public function reachOf(array $targets): array
	{
		$wanted = array_fill_keys($targets, true);
		$includees = array_reverse($this->getOrder());
		$includees = array_keys(array_fill_keys($includees, true) + $this->sitesByFile);
		$reach = [];
		foreach ($includees as $file) {
			$reach[$file] = [];
			foreach ($this->sitesByFile[$file] as $site) {
				if ($site->targets === null) {
					$reach[$file] = null;

					break;
				}

				$reach[$file] += array_intersect_key(array_fill_keys($site->targets, true), $wanted);
			}
		}

		do {
			$changed = false;
			foreach ($includees as $file) {
				$own = $reach[$file];
				if ($own === null) {
					continue;
				}

				$merged = $own;
				foreach ($this->sitesByFile[$file] as $site) {
					foreach ($site->targets ?? [] as $target) {
						if (array_key_exists($target, $reach) && $reach[$target] === null) {
							$merged = null;

							break 2;
						}

						$merged += $reach[$target] ?? [];
					}
				}

				if ($merged === null || count($merged) !== count($own)) {
					$reach[$file] = $merged;
					$changed = true;
				}
			}
		} while ($changed);

		return $reach;
	}

	/**
	 * @return list<string>
	 */
	private function analyse(): array
	{
		$this->findPlainCycles();

		$files = [];
		$edges = [];
		foreach ($this->sitesByFile as $file => $sites) {
			if (isset($this->cycleFiles[$file])) {
				continue;
			}

			$files[] = $file;
			foreach ($sites as $site) {
				foreach ($site->targets ?? [] as $target) {
					if ($target === $file && $site->isOnce()) {
						$this->noOpSites[self::siteKey($file, $site->line, $target)] = true;
					}

					if ($target !== $file && isset($this->sitesByFile[$target]) && !isset($this->cycleFiles[$target])) {
						$edges[] = [$site, $target];
					}
				}
			}
		}

		[$order, $left] = $this->sort($files, $edges, []);
		if ($left === []) {
			return $order;
		}

		[$rest] = $this->sort($left, $edges, $this->backEdges($edges, $order, $left));

		return array_merge($order, $rest);
	}

	private function findPlainCycles(): void
	{
		$successors = [];
		foreach ($this->sitesByFile as $file => $sites) {
			foreach ($sites as $site) {
				if ($site->isOnce()) {
					continue;
				}

				foreach ($site->targets ?? [] as $target) {
					if (isset($this->sitesByFile[$target])) {
						$successors[$file][$target] = true;
					}
				}
			}
		}

		$state = ['index' => 0, 'indexes' => [], 'lowLinks' => [], 'stack' => [], 'onStack' => [], 'components' => []];
		foreach (array_keys($this->sitesByFile) as $file) {
			if (!isset($state['indexes'][$file])) {
				$this->connect($file, $successors, $state);
			}
		}

		foreach ($state['components'] as $component) {
			if (count($component) === 1 && !isset($successors[$component[0]][$component[0]])) {
				continue;
			}

			sort($component);
			$members = [];
			foreach ($component as $file) {
				$members[$file] = true;
				$this->cycleFiles[$file] = true;
			}

			foreach ($component as $file) {
				foreach ($this->getSitesIn($file) as $site) {
					if ($site->isOnce()) {
						continue;
					}

					foreach ($site->targets ?? [] as $target) {
						if (isset($members[$target])) {
							$this->cycleSites[self::siteKey($file, $site->line, $target)] = $component;
						}
					}
				}
			}
		}
	}

	/**
	 * @param array<string, array<string, true>> $successors
	 * @param array{index: int, indexes: array<string, int>, lowLinks: array<string, int>, stack: list<string>, onStack: array<string, true>, components: list<list<string>>} $state
	 */
	private function connect(string $file, array $successors, array &$state): void
	{
		$state['indexes'][$file] = $state['index'];
		$state['lowLinks'][$file] = $state['index'];
		$state['index']++;
		$position = count($state['stack']);
		$state['stack'][] = $file;
		$state['onStack'][$file] = true;
		foreach (array_keys($successors[$file] ?? []) as $target) {
			if (!isset($state['indexes'][$target])) {
				$this->connect($target, $successors, $state);
				$state['lowLinks'][$file] = min($state['lowLinks'][$file], $state['lowLinks'][$target]);
			} elseif (isset($state['onStack'][$target])) {
				$state['lowLinks'][$file] = min($state['lowLinks'][$file], $state['indexes'][$target]);
			}
		}

		if ($state['lowLinks'][$file] !== $state['indexes'][$file]) {
			return;
		}

		$component = array_reverse(array_splice($state['stack'], $position));
		foreach ($component as $member) {
			unset($state['onStack'][$member]);
		}

		$state['components'][] = $component;
	}

	/**
	 * @param list<string> $files
	 * @param list<array{IncludeSite, string}> $edges
	 * @param array<int, true> $dropped
	 * @return array{list<string>, list<string>}
	 */
	private function sort(array $files, array $edges, array $dropped): array
	{
		$positions = array_flip($files);
		$includers = array_fill_keys($files, []);
		$included = [];
		foreach ($edges as $i => [$site, $target]) {
			if (!isset($dropped[$i]) && isset($includers[$target]) && isset($includers[$site->file])) {
				$includers[$target][$site->file] = true;
				$included[$site->file][$target] = true;
			}
		}

		$ready = [];
		foreach ($includers as $file => $pending) {
			if ($pending === []) {
				$ready[$positions[$file]] = $file;
			}
		}

		// The files whose includers are all in the order, then those that become so, each time in the order of $files.
		$order = [];
		while ($ready !== []) {
			$next = [];
			foreach ($ready as $file) {
				$order[] = $file;
				unset($includers[$file]);
				foreach ($included[$file] ?? [] as $target => $_) {
					unset($includers[$target][$file]);
					if ($includers[$target] === []) {
						$next[$positions[$target]] = $target;
					}
				}
			}

			ksort($next);
			$ready = $next;
		}

		return [$order, array_keys($includers)];
	}

	/**
	 * @param list<array{IncludeSite, string}> $edges
	 * @param list<string> $done
	 * @param list<string> $left
	 * @return array<int, true>
	 */
	private function backEdges(array $edges, array $done, array $left): array
	{
		$inLeft = [];
		foreach ($left as $file) {
			$inLeft[$file] = true;
		}

		$isDone = [];
		foreach ($done as $file) {
			$isDone[$file] = true;
		}

		$outgoing = [];
		$entered = [];
		foreach ($edges as $i => [$site, $target]) {
			if (isset($inLeft[$site->file], $inLeft[$target])) {
				$outgoing[$site->file][] = [$i, $site, $target];
			} elseif (isset($isDone[$site->file], $inLeft[$target])) {
				$entered[$target] = true;
			}
		}

		$walk = ['visited' => [], 'onPath' => [], 'dropped' => []];
		foreach (array_merge(array_keys($entered), $left) as $root) {
			if (!isset($walk['visited'][$root])) {
				$this->walk($root, $outgoing, $walk);
			}
		}

		return $walk['dropped'];
	}

	/**
	 * @param array<string, list<array{int, IncludeSite, string}>> $outgoing
	 * @param array{visited: array<string, true>, onPath: array<string, true>, dropped: array<int, true>} $walk
	 */
	private function walk(string $file, array $outgoing, array &$walk): void
	{
		$walk['visited'][$file] = true;
		$walk['onPath'][$file] = true;
		foreach ($outgoing[$file] ?? [] as [$i, $site, $target]) {
			if (isset($walk['onPath'][$target])) {
				$walk['dropped'][$i] = true;
				if ($site->isOnce()) {
					$this->noOpSites[self::siteKey($site->file, $site->line, $target)] = true;
				} else {
					$this->unfollowedSites[self::siteKey($site->file, $site->line, $target)] = true;
				}
			} elseif (!isset($walk['visited'][$target])) {
				$this->walk($target, $outgoing, $walk);
			}
		}

		unset($walk['onPath'][$file]);
	}

}
