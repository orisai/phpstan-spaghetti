<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function file_get_contents;
use function is_array;
use function preg_match;
use function token_get_all;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_ENCAPSED_AND_WHITESPACE;

final class MessagesTest extends TestCase
{

	public function testNoTextHoldsALineNumber(): void
	{
		$found = [];
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../src'));
		foreach ($files as $file) {
			if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
				continue;
			}

			foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
				if (
					is_array($token)
					&& ($token[0] === T_CONSTANT_ENCAPSED_STRING || $token[0] === T_ENCAPSED_AND_WHITESPACE)
					&& preg_match('~\blines? (?:%|[\'"]?$)|%s:%d~', $token[1]) === 1
				) {
					$found[] = $file->getFilename() . ': ' . $token[1];
				}
			}
		}

		self::assertSame([], $found);
	}

}
