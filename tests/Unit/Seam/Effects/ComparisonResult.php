<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

final class ComparisonResult
{

	public int $files = 0;

	public int $unparsed = 0;

	public int $bodies = 0;

	public int $statements = 0;

	public int $decisions = 0;

	/** @var list<string> */
	public array $differences = [];

	public int $before = 0;

	public int $after = 0;

	public int $nodes = 0;

}
