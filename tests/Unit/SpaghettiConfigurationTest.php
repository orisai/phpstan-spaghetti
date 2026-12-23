<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit;

use InvalidArgumentException;
use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\SpaghettiConfiguration;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function file_put_contents;
use function getcwd;
use function mkdir;

final class SpaghettiConfigurationTest extends TestCase
{

	public function testTheOptionsAreRead(): void
	{
		$configuration = new SpaghettiConfiguration(['workingDirectory' => '/www', 'includePath' => null]);

		self::assertSame('/www', $configuration->get('workingDirectory'));
		self::assertNull($configuration->get('includePath'));
	}

	public function testAnUnknownOptionIsRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage(self::unexpected('workers'));

		new SpaghettiConfiguration(['workingDirectory' => null, 'workers' => 2]);
	}

	public function testAnUnknownOptionOfAConfigurationFileIsRejected(): void
	{
		$directory = TempDirectory::path('configuration');
		@mkdir($directory, 0777, true);
		$file = $directory . '/phpstan.neon';
		file_put_contents($file, "parameters:\n\torisai:\n\t\tspaghetti:\n\t\t\tworkers: 2\n");
		$container = (new ContainerFactory((string) getcwd()))->create($directory, Extension::configs($file), []);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage(self::unexpected('workers'));

		$container->getByType(IncludePathResolver::class);
	}

	private static function unexpected(string $option): string
	{
		return "Unexpected item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}spaghetti\u{a0}›\u{a0}" . $option . "'.";
	}

}
