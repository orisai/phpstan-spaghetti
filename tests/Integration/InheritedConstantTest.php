<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

/**
 * An include path of a class constant an ancestor declares.
 */
final class InheritedConstantTest extends AnalysedDirectoryCase
{

	private const Input = "/** @var int \$x */\necho \$x;\n";

	private const Type = ' expects int, string given.';

	public function testAnInheritedConstantNamesTheFile(): void
	{
		$found = static fn (string $directory, int $line): string => 'page.php:' . $line . ':Variable $x of included file src/'
			. $directory . '/a.php' . self::Type;
		$unknown = static fn (int $line): string => 'page.php:' . $line
			. ':Path of the included file cannot be resolved to specific files.';
		$files = static fn (string $declares, string $header, string $includes): array => [
			'a' => self::Input,
			'declares' => $declares,
			'page' => $header . "\n{\n\n\tpublic function run(): void\n\t{\n\t\t\$x = 'text';\n" . $includes . "\t}\n\n}\n",
		];
		$parent = static fn (string $name): string => 'class ' . $name . "\n{\n\n\tpublic const Path = __DIR__ . '/a.php';\n\n}\n";
		$include = static fn (string $of): string => "\t\tinclude " . $of . "::Path;\n";
		$this->assertCases([
			'self' => [
				$files($parent('SelfParent'), 'class SelfChild extends SelfParent', $include('self')),
				[$found('self', 8)],
			],
			'parent' => [
				$files($parent('ParentParent'), 'class ParentChild extends ParentParent', $include('parent')),
				[$found('parent', 8)],
			],
			'static' => [
				$files($parent('StaticParent'), 'class StaticChild extends StaticParent', $include('static')),
				[$found('static', 8)],
			],
			'named' => [
				$files(
					$parent('NamedParent') . "class NamedMiddle extends NamedParent\n{\n}\n"
					. "class NamedChild extends NamedMiddle\n{\n}\n",
					'class NamedIncluder',
					$include('NamedChild'),
				),
				[$found('named', 8)],
			],
			'interface' => [
				$files(
					"interface InterfaceBase\n{\n\n\tpublic const Path = __DIR__ . '/a.php';\n\n}\n"
					. "interface InterfaceChild extends InterfaceBase\n{\n}\n",
					'class InterfaceUser implements InterfaceChild',
					$include('self'),
				),
				[$found('interface', 8)],
			],
			'overridden' => [
				$files($parent('OverriddenParent'), 'class OverriddenChild extends OverriddenParent', $include('self') . $include('parent')),
				[$found('overridden', 8), $found('overridden', 9)],
			],
			'missing' => [
				$files("class MissingParent\n{\n}\n", 'class MissingChild extends MissingParent', $include('self') . $include('parent')),
				[$unknown(8), $unknown(9)],
			],
			'noParent' => [
				$files('', 'class NoParent', $include('parent')),
				[$unknown(8)],
			],
		]);
	}

	public function testAnOwnConstantReplacesTheParents(): void
	{
		$this->write('src/a.php', self::Input);
		$this->write('src/b.php', "echo 1;\n");
		$this->write('src/Base.php', "class Base\n{\n\n\tpublic const Path = __DIR__ . '/a.php';\n\n}\n");
		$this->write('src/Child.php', "class Child extends Base\n{\n}\n");
		$this->write('src/page.php', "\$x = 'text';\ninclude Child::Path;\n");
		$finding = 'page.php:3:Variable $x of included file src/a.php' . self::Type;
		$this->assertFindings([$finding]);

		$this->write(
			'src/Child.php',
			"class Child extends Base\n{\n\n\tpublic const Path = __DIR__ . '/b.php';\n\n}\n",
		);
		self::assertSame([], $this->findings([]));

		$this->write('src/Child.php', "class Child extends Base\n{\n}\n");
		self::assertSame([$finding], $this->findings([]));

		$this->write('src/Base.php', "class Base\n{\n\n\tpublic const Path = __DIR__ . '/b.php';\n\n}\n");
		self::assertSame([], $this->findings([]));
	}

}
