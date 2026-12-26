<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Benchmark;

use function intdiv;

/**
 * A generated script of thousands of lines at the top level, whose includes define hundreds of variables it reads; the
 * same sizes always give the same files (docs/internals/performance.md).
 */
final class LongScript
{

	private const Functions = 20;

	private const Locals = 60;

	private const Values = ['[]', "'x'", '1', "['id' => 1]"];

	private int $seed = 9;

	private int $lines;

	private int $parts;

	private int $definitions;

	private function __construct(int $lines, int $parts, int $definitions)
	{
		$this->lines = $lines;
		$this->parts = $parts;
		$this->definitions = $definitions;
	}

	/**
	 * @return array<string, string> the contents of each file by its path
	 */
	public static function files(int $lines, int $parts, int $definitions): array
	{
		$script = new self($lines, $parts, $definitions);

		return ['app/functions.php' => $script->functions(), 'app/long.php' => $script->script()] + $script->parts();
	}

	private function functions(): string
	{
		$functions = "<?php\n";
		for ($i = 0; $i < self::Functions; $i++) {
			$functions .= "function fn_$i(\$value, " . ($i % 5 === 0 ? '&' : '') . "\$other = null)\n{\n"
				. ($i % 4 === 0 ? "\tglobal \$local_$i;\n\t\$local_$i = \$value;\n" : '')
				. "\t\$other = \$value;\n\n\treturn " . ($i > 0 ? 'fn_' . intdiv(
					$i,
					2,
				) . '($value)' : '$value') . ";\n}\n";
		}

		return $functions;
	}

	/**
	 * @return array<string, string>
	 */
	private function parts(): array
	{
		$parts = [];
		for ($part = 0; $part < $this->parts; $part++) {
			$contents = "<?php\n";
			for ($i = 0; $i < $this->definitions; $i++) {
				$assignment = "\$part_{$part}_$i = " . self::Values[$i % 4] . ';';
				$contents .= $i % 5 === 4 ? "if (isset(\$local_$i)) {\n\t$assignment\n}\n" : "$assignment\n";
			}

			$parts["app/part/part_$part.php"] = $contents;
		}

		return $parts;
	}

	private function script(): string
	{
		$script = "<?php\nrequire_once __DIR__ . '/functions.php';\n";
		$included = 0;
		$every = intdiv($this->lines, $this->parts + 1);
		for ($line = 0; $line < $this->lines;) {
			if ($line >= $included * $every && $included < $this->parts) {
				$include = "include __DIR__ . '/part/part_$included.php';";
				if ($included % 3 === 0) {
					$script .= "if (isset(\$_GET['part_$included'])) {\n\t$include\n}\n";
				} elseif ($included % 3 === 1) {
					$script .= "foreach (['a', 'b'] as \$turn) {\n\t$include\n}\n";
				} else {
					$script .= "$include\n";
				}

				$included++;
				$line += 3;
			}

			$value = '$part_' . $this->number(0, $included - 1) . '_' . $this->number(0, $this->definitions - 1);
			$local = '$local_' . $this->number(0, self::Locals);
			switch ($this->number(0, 4)) {
				case 0:
					$script .= "$local = fn_" . $this->number(0, self::Functions - 1) . "($value, $local);\n";
					$line++;

					break;
				case 1:
					$script .= "if ($local) {\n\t$local = $value;\n} else {\n\techo 'none';\n}\n";
					$line += 5;

					break;
				case 2:
					$script .= "foreach ([$value] as \$key) {\n\t$local .= trim(\$key);\n}\n";
					$line += 3;

					break;
				default:
					$script .= "echo $value ?? '', $local;\n";
					$line++;
			}
		}

		return $script;
	}

	private function number(int $from, int $to): int
	{
		$this->seed = ($this->seed * 1_103_515_245 + 12_345) % 2_147_483_648;

		return $from + intdiv($this->seed, 65_536) % ($to - $from + 1);
	}

}
