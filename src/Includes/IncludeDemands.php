<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function array_key_exists;
use function count;

/**
 * The variables a file's includers need after including it, null for any.
 */
final class IncludeDemands
{

	/**
	 * @param list<string> $order
	 * @param array<string, array<string, true>|null> $mentioned
	 * @param array<string, array<string, true>|null> $reads
	 * @return array<string, array<string, true>|null>
	 */
	public static function of(IncludeGraph $graph, array $order, array $mentioned, array $reads): array
	{
		// After including a file, what the includer needs: what it mentions, what the other files it includes may read,
		// and what its own includers need from it. A file's exit keeps what any of its includers needs.
		$demands = [];
		$needs = [];
		foreach ($order as $file) {
			$demands[$file] = [];
		}

		$cyclic = false;
		$first = true;
		do {
			$changed = false;
			foreach ($order as $includer) {
				$demand = [];
				foreach ($graph->getSitesOf($includer) as $site) {
					if (!isset($needs[$site->file])) {
						$cyclic = $cyclic || isset($demands[$site->file]);

						continue;
					}

					$need = $needs[$site->file][$includer];
					if ($need === null) {
						$demand = null;

						break;
					}

					$demand += $need;
				}

				if ($demand === null ? $demands[$includer] !== null : count($demand) !== count(
					$demands[$includer] ?? [],
				)) {
					$demands[$includer] = $demand;
					$changed = true;
				}

				$targets = [];
				$all = $mentioned[$includer] === null || ($graph->isIncludeOnly(
					$includer,
				) && $demands[$includer] === null);
				foreach ($graph->getSitesIn($includer) as $site) {
					if ($site->targets === null && !$site->inFunction) {
						$all = true;
					}

					foreach ($site->targets ?? [] as $target) {
						$targets[$target][] = $site;
					}
				}

				foreach ($targets as $target => $sites) {
					$need = $all ? null : ($mentioned[$includer] ?? []) + ($graph->isIncludeOnly(
						$includer,
					) ? $demands[$includer] ?? [] : []);
					foreach ($targets as $other => $otherSites) {
						if ($need === null) {
							break;
						}

						if ($other === $target && count($sites) < 2 && !$sites[0]->inLoop) {
							continue;
						}

						$otherReads = array_key_exists($other, $reads) ? $reads[$other] : [];
						$need = $otherReads === null ? null : $need + $otherReads;
					}

					foreach ($sites as $site) {
						if ($site->inFunction) {
							$need = null;
						}
					}

					$needs[$includer][$target] = $need;
				}
			}

			// In a cycle the first pass finds needs that no demand it computed holds yet.
			$repeat = $cyclic && ($changed || $first);
			$first = false;
		} while ($repeat);

		return $demands;
	}

}
