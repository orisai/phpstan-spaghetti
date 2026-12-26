<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Benchmark;

use LogicException;
use PHPStan\Command\Output;
use PHPStan\Command\OutputStyle;

/**
 * The console of an analysis that prints nothing.
 */
final class QuietOutput implements Output
{

	public function writeFormatted(string $message): void
	{
		// Nothing is printed
	}

	public function writeLineFormatted(string $message): void
	{
		// Nothing is printed
	}

	public function writeRaw(string $message): void
	{
		// Nothing is printed
	}

	public function getStyle(): OutputStyle
	{
		throw new LogicException('Only the command shows the progress.');
	}

	public function isVerbose(): bool
	{
		return false;
	}

	public function isVeryVerbose(): bool
	{
		return false;
	}

	public function isDebug(): bool
	{
		return false;
	}

	public function isDecorated(): bool
	{
		return false;
	}

}
