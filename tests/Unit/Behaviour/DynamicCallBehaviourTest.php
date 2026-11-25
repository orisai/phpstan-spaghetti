<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Behaviour;

use PHPUnit\Framework\TestCase;
use function fclose;
use function fwrite;
use function is_resource;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use const PHP_BINARY;
use const PHP_VERSION_ID;

final class DynamicCallBehaviourTest extends TestCase
{

	private const Scope = 'scope';

	private const Refused = 'refused';

	/**
	 * @return iterable<string, array{string, string, string}>
	 */
	public static function provideCalls(): iterable
	{
		$php7 = PHP_VERSION_ID < 80_000 ? self::Scope : self::Refused;

		yield 'extract of a variable name' => ['', "\$f = 'extract';\n\$f(['v' => 1]);", self::Refused];
		yield 'compact of a variable name' => ['', "\$f = 'compact';\n\$r = \$f('x');", self::Refused];
		yield 'get_defined_vars of a variable name' => ['', "\$f = 'get_defined_vars';\n\$r = \$f();", self::Refused];
		yield 'parse_str of a variable name' => ['', "\$f = 'parse_str';\n\$f('v=1');", self::Refused];
		yield 'mb_parse_str of a variable name' => ['', "\$f = 'mb_parse_str';\n\$f('v=1');", self::Refused];
		yield 'assert of a variable name' => ['', "\$f = 'assert';\n\$f('\$v = 1;');", self::Refused];
		yield 'extract through array_map' => ['', "array_map('extract', [['v' => 1]]);", self::Refused];
		yield 'compact through array_map' => ['', "\$r = array_map('compact', ['x'])[0];", self::Refused];
		yield 'call_user_func of a variable name' => ['', "\$f = 'extract';\ncall_user_func(\$f, ['v' => 1]);", self::Refused];
		yield 'call_user_func of extract' => ['', "call_user_func('extract', ['v' => 1]);", self::Scope];
		yield 'call_user_func of compact' => ['', "\$r = call_user_func('compact', 'x');", self::Scope];
		yield 'call_user_func of get_defined_vars' => ['', "\$r = call_user_func('get_defined_vars');", self::Scope];
		yield 'call_user_func_array of extract' => ['', "call_user_func_array('extract', [['v' => 1]]);", self::Scope];
		yield 'call_user_func of parse_str' => ['', "call_user_func('parse_str', 'v=1');", $php7];
		yield 'call_user_func of mb_parse_str' => ['', "call_user_func('mb_parse_str', 'v=1');", $php7];
		yield 'call_user_func of assert' => ['', "call_user_func('assert', '\$v = 1;');", $php7];
		yield 'call_user_func of \extract' => ['', "call_user_func('\\\\extract', ['v' => 1]);", self::Refused];
		yield 'call_user_func in a namespace' => ['N', "call_user_func('extract', ['v' => 1]);", self::Refused];
		yield '\call_user_func in a namespace' => ['N', "\\call_user_func('extract', ['v' => 1]);", self::Scope];
		yield 'assert of a string' => ['', "assert('\$v = 1;');", $php7];
		yield 'mb_parse_str of one argument' => ['', "mb_parse_str('v=1');", $php7];
	}

	/**
	 * @dataProvider provideCalls
	 */
	public function testWhetherTheCallSeesTheScope(string $namespace, string $code, string $expected): void
	{
		self::assertSame($expected, self::runScript($namespace, $code));
	}

	private static function runScript(string $namespace, string $code): string
	{
		$process = proc_open(
			[PHP_BINARY, '-d', 'error_reporting=0', '-d', 'display_errors=0', '-d', 'zend.assertions=1'],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		fwrite(
			$pipes[0],
			"<?php\n" . ($namespace !== '' ? "namespace $namespace;\n" : '')
			. "\$x = 'X';\n\$r = null;\ntry {\n$code\n} catch (\\Throwable \$e) {\n}\n"
			. "echo isset(\$v) || (is_array(\$r) && isset(\$r['x'])) ? 'scope' : 'refused';\n",
		);
		fclose($pipes[0]);
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		proc_close($process);

		return $output;
	}

}
