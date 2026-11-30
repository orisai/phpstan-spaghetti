<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

// The per-file read and write sets as selections over the tracing core's variable effects answer as the visitors they
// replaced, over every PHP file of the fixtures, the sources and the installed vendor directory.
final class SelectionDifferentialTest extends PHPStanTestCase
{

	public function testTheSelectionsAnswerAsTheVisitorsTheyReplaced(): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		$result = SelectionComparison::compare(SelectionComparison::corpus(), $parser);

		self::assertSame([], $result->differences);
		self::assertGreaterThan(1_000, $result->files);
		self::assertGreaterThan($result->files, $result->decisions);
	}

	/**
	 * @return array<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
