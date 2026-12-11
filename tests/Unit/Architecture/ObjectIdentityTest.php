<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function count;
use function file_get_contents;
use function is_array;
use function ksort;
use function ltrim;
use function preg_match;
use function str_replace;
use function strlen;
use function substr;
use function token_get_all;
use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_FUNCTION;
use const T_USE;
use const T_WHITESPACE;

// An object's id is another object's once the object is freed: every spl_object_id() call of the extension is listed with
// what keeps the object alive while its id is used, as docs/internals/object-identity.md classifies it. A new call, or
// one removed, fails until it is classified there and here.
final class ObjectIdentityTest extends TestCase
{

	private const Message = 'Classify every spl_object_id() call in docs/internals/object-identity.md and list it here:'
		. ' a - the entry keeps the object and compares it on read, b - the map\'s owner holds the objects for the'
		. ' map\'s lifetime, c - the map lives within a call holding the object. An object\'s id must never leave the'
		. ' process, key a persisted cache or order output. spl_object_hash() is the same identity, reused the same way after'
		. ' the object is freed, as a longer string: use spl_object_id() only.';

	public function testEveryObjectIdOfTheExtensionIsClassified(): void
	{
		$found = self::calls(__DIR__ . '/../../../src', 'spl_object_id');
		$listed = [];
		foreach (self::classified() as $path => $methods) {
			foreach ($methods as $method => $classes) {
				self::assertSame(1, preg_match('~^[abc]+$~', $classes), self::Message);
				$listed[$path . '::' . $method] = strlen($classes);
			}
		}

		ksort($listed);
		self::assertSame($listed, $found, self::Message);
	}

	public function testObjectIdIsTheOnlyFormOfIdentity(): void
	{
		self::assertSame([], self::calls(__DIR__ . '/../../../src', 'spl_object_hash'), self::Message);
	}

	/**
	 * @return array<string, int> file::method => calls of the function in it
	 */
	private static function calls(string $root, string $function): array
	{
		$found = [];
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($files as $file) {
			if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
				continue;
			}

			$path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
			$tokens = token_get_all((string) file_get_contents($file->getPathname()));
			$method = '';
			$previous = null;
			for ($index = 0, $count = count($tokens); $index < $count; $index++) {
				$token = $tokens[$index];
				if (
					is_array($token)
					&& (
						$token[0] === T_WHITESPACE
						|| $token[0] === T_COMMENT
						|| $token[0] === T_DOC_COMMENT
					)
				) {
					continue;
				}

				$next = $index + 1;
				while ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
					$next++;
				}

				$after = $tokens[$next] ?? null;
				if (
					is_array($token)
					&& $token[0] === T_FUNCTION
					&& is_array($after)
					&& preg_match('~^\w+$~', $after[1]) === 1
					&& !(is_array($previous) && $previous[0] === T_USE)
				) {
					$method = $after[1];
				}

				if (
					is_array($token)
					&& ltrim($token[1], '\\') === $function
					&& $after === '('
					&& !(is_array($previous) && $previous[0] === T_FUNCTION)
				) {
					$found[$path . '::' . $method] = ($found[$path . '::' . $method] ?? 0) + 1;
				}

				$previous = $token;
			}
		}

		ksort($found);

		return $found;
	}

	/**
	 * @return array<string, array<string, string>> file => method => the class of each call in it, in order
	 */
	private static function classified(): array
	{
		return [
			'Rule/IncludeDefinedVariableRule.php' => ['enterNode' => 'b', 'written' => 'b'],
			'Seam/Effects/FileFlow.php' => ['assumptions' => 'b', 'positions' => 'b'],
			'Seam/Effects/FileVariables.php' => ['of' => 'bbcc', 'writtenIn' => 'b'],
			'Seam/Effects/Selection.php' => [
				'assignedAsHeaderPlacement' => 'c',
				'globalReads' => 'c',
				'mentions' => 'c',
				'readOps' => 'c',
			],
		];
	}

}
