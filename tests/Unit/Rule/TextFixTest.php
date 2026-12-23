<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\TextFix;
use PhpParser\Node\Stmt\Nop;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\MissingServiceException;
use PHPStan\Rules\RuleErrorBuilder;
use PHPUnit\Framework\TestCase;
use stdClass;

final class TextFixTest extends TestCase
{

	public function testAnErrorKeepsItsReportWithoutPhpstansService(): void
	{
		$container = $this->createStub(Container::class);
		$container->method('getByType')->willThrowException(new MissingServiceException());

		$this->assertSameError($container);
	}

	public function testAnErrorKeepsItsReportWhenPhpstansServiceHasNoSuchMethod(): void
	{
		$container = $this->createStub(Container::class);
		$container->method('getByType')->willReturn(new stdClass());

		$this->assertSameError($container);
	}

	private function assertSameError(Container $container): void
	{
		$error = RuleErrorBuilder::message('Message.')->identifier('tests.message')->line(1)->tip('Tip.')->build();
		$scope = $this->createStub(Scope::class);
		$scope->method('getFile')->willReturn('file.php');

		self::assertSame($error, (new TextFix($container))->of($error, new Nop(), $scope, 'old', 'new'));
	}

}
