<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function sprintf;

/**
 * `@internal` of a file: its package knows every includer.
 */
final class InternalFileTest extends AnalysedDirectoryCase
{

	protected string $identifiers = 'orisai\.spaghetti\.headerWriteUndeclared';

	public function testWhereTheTagMarksTheFile(): void
	{
		$this->openProject();
		$write = 'a.php:%d:File may overwrite variable $i of its includer, which its header does not declare.';
		$header = "/** @var int \$a */\n\$i = \$a;\n";
		$this->assertCases([
			'own_doc' => [['a' => "/** @internal */\n\n" . $header], []],
			'before_declare' => [['a' => "/** @internal */\ndeclare(strict_types = 1);\n\n" . $header], []],
			'in_a_namespace' => [['a' => "namespace Acme;\n\n/** @internal */\n\n" . $header], []],
			'after_an_import' => [['a' => "use ArrayObject;\n\n/** @internal */\n\n" . $header], []],
			'block_comment' => [['a' => "/* @internal */\n\n" . $header], [sprintf($write, 4)]],
			'psalm' => [['a' => "/** @psalm-internal Acme */\n\n" . $header], [sprintf($write, 4)]],
			'later' => [['a' => $header . "\n/** @internal */\necho 1;\n"], [sprintf($write, 2)]],
		]);
	}

}
