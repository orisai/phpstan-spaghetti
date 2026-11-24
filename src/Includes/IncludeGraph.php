<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use function array_keys;
use function array_values;
use function count;
use function ksort;

final class IncludeGraph
{

	/** @var array<string, list<IncludeSite>> */
	private array $sitesByFile;

	/** @var array<string, list<IncludeSite>> */
	private array $sitesByTarget = [];

	/**
	 * @param array<string, list<IncludeSite>> $sitesByFile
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

	/**
	 * @return list<string>
	 */
	public function getFiles(): array
	{
		return array_keys($this->sitesByFile);
	}

	/**
	 * @return list<IncludeSite>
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
	 * Includers come before the files they include; files on a cycle are left out.
	 *
	 * @return list<string>
	 */
	public function getOrder(): array
	{
		$pending = [];
		foreach ($this->sitesByFile as $file => $sites) {
			$includers = [];
			foreach ($this->getSitesOf($file) as $site) {
				if ($site->file !== $file) {
					$includers[$site->file] = true;
				}
			}

			$pending[$file] = count($includers);
		}

		$order = [];
		$ready = [];
		foreach ($pending as $file => $count) {
			if ($count === 0) {
				$ready[] = $file;
			}
		}

		while ($ready !== []) {
			$file = $ready[0];
			unset($ready[0]);
			$ready = array_values($ready);
			$order[] = $file;
			$targets = [];
			foreach ($this->getSitesIn($file) as $site) {
				foreach ($site->targets ?? [] as $target) {
					if ($target !== $file && isset($pending[$target])) {
						$targets[$target] = true;
					}
				}
			}

			foreach (array_keys($targets) as $target) {
				$pending[$target]--;
				if ($pending[$target] === 0) {
					$ready[] = $target;
				}
			}
		}

		return $order;
	}

}
