<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Architecture;

use OriPhpstan\Spaghetti\Rule\Findings;
use OriPhpstan\Spaghetti\Seam\SentText;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\RuleErrorBuilder;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_map;
use function count;
use function file_get_contents;
use function in_array;
use function sprintf;
use function strlen;
use function substr;

/**
 * What leaves a worker of PHPStan is valid UTF-8 already, or it loses the other bytes on the way.
 */
final class SentTextTest extends TestCase
{

	private const Source = __DIR__ . '/../../../src/';

	public function testEveryCollectorEncodesItsData(): void
	{
		$collectors = 0;
		$plain = [];
		foreach (self::files() as $file => $nodes) {
			foreach ((new NodeFinder())->findInstanceOf($nodes, Class_::class) as $class) {
				$implemented = array_map(static fn (Name $name): string => $name->toString(), $class->implements);
				if (!in_array(Collector::class, $implemented, true)) {
					continue;
				}

				$collectors++;
				$method = $class->getMethod('processNode');
				self::assertNotNull($method, $file);
				foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Return_::class) as $return) {
					if ($return->expr === null || !self::isEncoded($return->expr)) {
						$plain[] = self::placeOf($file, $return);
					}
				}
			}

			foreach (self::calls($nodes, 'emitCollectedData') as $call) {
				if (!self::isEncoded($call->getArgs()[1]->value)) {
					$plain[] = self::placeOf($file, $call);
				}
			}
		}

		self::assertGreaterThan(3, $collectors);
		self::assertSame([], $plain, 'Return the data through SentText::encode().');
	}

	public function testCollectedDataAreReadDecoded(): void
	{
		$reads = 0;
		$plain = [];
		foreach (self::files() as $file => $nodes) {
			$decoded = [];
			foreach ((new NodeFinder())->findInstanceOf($nodes, StaticCall::class) as $call) {
				if (self::isCallOf($call, SentText::class, 'decode')) {
					$decoded[] = $call->getArgs()[0]->value;
				}
			}

			foreach ([...self::calls($nodes, 'get'), ...self::calls($nodes, 'iterate')] as $call) {
				$type = count($call->getArgs()) === 1 ? $call->getArgs()[0]->value : null;
				if (
					!$type instanceof Expr\ClassConstFetch
					|| !$type->class instanceof Name
					|| substr($type->class->toString(), -strlen('Collector')) !== 'Collector'
				) {
					continue;
				}

				$reads++;
				if (!in_array($call, $decoded, true)) {
					$plain[] = self::placeOf($file, $call);
				}
			}
		}

		self::assertGreaterThan(3, $reads);
		self::assertSame([], $plain, 'Read the data through SentText::decode().');
	}

	public function testTheKeysOfValueDependenciesAreEncoded(): void
	{
		$keys = 0;
		$plain = [];
		foreach (self::files() as $file => $nodes) {
			foreach (self::calls($nodes, 'trackValueDependency') as $call) {
				$keys++;
				$key = $call->getArgs()[1]->value;
				if ($key instanceof StaticCall && self::isCallOf($key, SentText::class, 'encode')) {
					continue;
				}

				if (
					!($key instanceof StaticCall || $key instanceof Expr\ClassConstFetch)
					|| !$key->class instanceof Name
					|| $key->class->toString() !== SummaryValueExtension::class
				) {
					$plain[] = self::placeOf($file, $call);
				}
			}
		}

		self::assertGreaterThan(20, $keys);
		self::assertSame(
			[],
			$plain,
			'Name the value by a method of SummaryValueExtension, which encodes it, or encode it there.',
		);
		foreach ([
			SummaryValueExtension::entryKey("/a\xE8.php"),
			SummaryValueExtension::exitKey("/a\xE8.php", 'context'),
			SummaryValueExtension::headerKey("/a\xE8.php"),
		] as $key) {
			self::assertSame($key, SentText::encode(SentText::decode($key)));
			self::assertNotSame($key, SentText::decode($key));
		}
	}

	public function testEveryTextOfAFindingIsReadable(): void
	{
		$plain = [];
		$messages = 0;
		foreach (self::files() as $file => $nodes) {
			foreach ((new NodeFinder())->findInstanceOf($nodes, StaticCall::class) as $call) {
				$messages += self::isCallOf($call, Findings::class, 'message') ? 1 : 0;
				if (
					self::isCallOf($call, RuleErrorBuilder::class, 'message')
					&& !self::isPrintable($call->getArgs()[0]->value)
				) {
					$plain[] = self::placeOf($file, $call);
				}
			}

			foreach ([...self::calls($nodes, 'tip'), ...self::calls($nodes, 'addTip')] as $call) {
				if (!self::isPrintable($call->getArgs()[0]->value)) {
					$plain[] = self::placeOf($file, $call);
				}
			}
		}

		self::assertGreaterThan(10, $messages);
		self::assertSame([], $plain, 'Give the message to Findings::message(), a tip to SentText::readable().');
	}

	/**
	 * Whether the value is encoded data or none.
	 */
	private static function isEncoded(Expr $value): bool
	{
		if ($value instanceof Expr\Ternary) {
			return $value->if !== null && self::isEncoded($value->if) && self::isEncoded($value->else);
		}

		return ($value instanceof Expr\ConstFetch && $value->name->toLowerString() === 'null')
			|| self::isCallOf($value, SentText::class, 'encode');
	}

	/**
	 * Whether the text holds nothing of the analysed code, or is made readable.
	 */
	private static function isPrintable(Expr $text): bool
	{
		if (self::isCallOf($text, SentText::class, 'readable')) {
			return true;
		}

		foreach ([Expr\Variable::class, MethodCall::class, StaticCall::class] as $unknown) {
			if (self::text($text, $unknown)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the text, not a condition choosing it, holds the node.
	 *
	 * @param class-string<Node> $type
	 */
	private static function text(Expr $text, string $type): bool
	{
		if ($text instanceof Expr\Ternary) {
			return ($text->if !== null && self::text($text->if, $type)) || self::text($text->else, $type);
		}

		if ($text instanceof Expr\BinaryOp\Concat) {
			return self::text($text->left, $type) || self::text($text->right, $type);
		}

		return (new NodeFinder())->findFirstInstanceOf([$text], $type) !== null;
	}

	/**
	 * @param class-string $class
	 */
	private static function isCallOf(Node $call, string $class, string $method): bool
	{
		return $call instanceof StaticCall
			&& $call->class instanceof Name
			&& $call->class->toString() === $class
			&& $call->name instanceof Identifier
			&& $call->name->toString() === $method;
	}

	/**
	 * @param array<Node> $nodes
	 * @return list<MethodCall>
	 */
	private static function calls(array $nodes, string $method): array
	{
		$calls = [];
		foreach ((new NodeFinder())->findInstanceOf($nodes, MethodCall::class) as $call) {
			if ($call->name instanceof Identifier && $call->name->toString() === $method) {
				$calls[] = $call;
			}
		}

		return $calls;
	}

	private static function placeOf(string $file, Node $node): string
	{
		return sprintf('%s:%d', $file, $node->getStartLine());
	}

	/**
	 * @return array<string, array<Node>> the statements of every file of the package, by its path
	 */
	private static function files(): array
	{
		$parser = (new ParserFactory())->createForNewestSupportedVersion();
		$files = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator(self::Source, RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo) {
				$files[substr($file->getPathname(), strlen(self::Source))] = (new NodeTraverser(
					new NameResolver(),
				))->traverse(
					$parser->parse((string) file_get_contents($file->getPathname())) ?? [],
				);
			}
		}

		return $files;
	}

}
