<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use function array_merge;
use function count;
use function file_put_contents;
use function mkdir;
use function mt_rand;
use function mt_srand;

final class SyntheticTree
{

	private const Common = ['title', 'form_id', 'rows', 'filter', 'scripts', 'mode'];

	/**
	 * Pages including an init file, a header, a menu, a footer and content parts, the reference application's shape.
	 */
	public static function generate(string $directory, int $pages, int $parts): void
	{
		mt_srand(42);
		foreach (['template', 'content', 'lib'] as $subdirectory) {
			@mkdir($directory . '/' . $subdirectory, 0777, true);
		}

		$init = "<?php\n";
		for ($i = 0; $i < 10; $i++) {
			$init .= "\$cfg_$i = " . (mt_rand(0, 1) === 1 ? "'c$i'" : "['k' => $i, 'on' => true]") . ";\n";
		}

		$init .= "\$user = ['id' => 1, 'name' => 'u', 'roles' => ['admin']];\n\$lang = 'cs';\n\$project_id = 5;\n"
			. "if (\$cfg_0 === 'maintenance') {\n\tinclude __DIR__ . '/maintenance.php';\n}\n"
			. "require_once __DIR__ . '/../lib/functions.php';\n"
			. self::filler('init', 30, ['user', 'lang', 'project_id']);
		file_put_contents($directory . '/template/init.php', $init);
		file_put_contents($directory . '/template/maintenance.php', "<?php\necho 'Maintenance', \$lang;\nexit;\n");
		file_put_contents(
			$directory . '/lib/functions.php',
			"<?php\nfunction lib_format(string \$a, int \$b): string\n{\n\treturn \$a . \$b;\n}\n",
		);
		file_put_contents(
			$directory . '/template/header.php',
			"<?php\n\$header_title = \$title ?? 'Default';\n\$menu_items = [['href' => '/', 'label' => \$lang]];\n"
			. "include __DIR__ . '/user_status.php';\n"
			. self::filler('header', 40, ['user', 'lang', 'title', 'cfg_1', 'project_id'])
			. "if (isset(\$mode) && \$mode === 'ajax') {\n\treturn;\n}\n",
		);
		file_put_contents(
			$directory . '/template/user_status.php',
			"<?php\n\$status_text = \$user['name'] . ' ' . \$lang;\n" . self::filler('status', 15, ['user', 'lang']),
		);
		file_put_contents(
			$directory . '/template/menu.php',
			"<?php\n\$active_menu = \$menu_items[0]['href'];\n"
			. self::filler('menu', 30, ['menu_items', 'user', 'header_title']),
		);
		file_put_contents(
			$directory . '/template/footer.php',
			"<?php\necho \$status_text ?? '';\nforeach (\$scripts ?? [] as \$script) {\n\techo \$script;\n}\n"
			. self::filler('footer', 25, ['user', 'lang', 'active_menu', 'scripts']),
		);

		for ($p = 0; $p < $parts; $p++) {
			$reads = array_merge(['form_id', 'rows', 'filter', 'user'], $p > 0 ? ['part_' . ($p - 1) . '_result'] : []);
			$body = "<?php\n\$part_{$p}_result = ['part' => $p, 'rows' => \$rows ?? []];\n";
			if ($p % 4 === 3) {
				$body .= "include __DIR__ . '/sub.php';\n";
			}

			file_put_contents(
				$directory . "/content/part_$p.php",
				$body . self::filler("part$p", mt_rand(15, 50), $reads),
			);
		}

		file_put_contents(
			$directory . '/content/sub.php',
			"<?php\n\$sub = \$form_id ?? 0;\n" . self::filler('sub', 15, ['form_id', 'rows']),
		);

		for ($n = 0; $n < $pages; $n++) {
			$page = "<?php\nrequire_once __DIR__ . '/template/init.php';\n"
				. "\$title = 'Page $n';\n\$form_id = $n;\n\$rows = [['id' => $n]];\n"
				. ($n % 3 === 0 ? "\$scripts = ['page$n.js'];\n" : '')
				. ($n % 2 === 0 ? "\$filter = ['q' => 'x'];\n" : '')
				. self::filler("p$n", mt_rand(10, 40), self::Common)
				. "include __DIR__ . '/template/header.php';\ninclude __DIR__ . '/template/menu.php';\n";
			$start = mt_rand(0, $parts - 1);
			for ($c = 0, $count = mt_rand(1, 3); $c < $count; $c++) {
				$part = ($start + $c) % $parts;
				$page .= "include __DIR__ . '/content/part_$part.php';\n"
					. self::filler("p{$n}c$c", mt_rand(3, 10), array_merge(self::Common, ["part_{$part}_result"]));
			}

			file_put_contents($directory . "/page_$n.php", $page . "include __DIR__ . '/template/footer.php';\n");
		}
	}

	/**
	 * @param list<string> $reads
	 */
	private static function filler(string $prefix, int $lines, array $reads): string
	{
		$out = '';
		$variables = [];
		for ($i = 0; $i < $lines;) {
			$name = $prefix . '_' . count($variables);
			$read = $reads[mt_rand(0, count($reads) - 1)];
			switch (mt_rand(0, 5)) {
				case 0:
					$out .= "\$$name = " . mt_rand(1, 1_000) . ";\n";
					$i++;

					break;
				case 1:
					$out .= "\$$name = ['id' => " . mt_rand(1, 9) . ", 'name' => 'n$i', 'tags' => ['a', 'b']];\n";
					$i++;

					break;
				case 2:
					$out .= "if (isset(\$$read) && rand(0, 1) === 1) {\n\t\$$name = 'yes';\n} else {\n\t\$$name = 'no';\n}\n";
					$i += 5;

					break;
				case 3:
					$out .= "\$$name = [];\nforeach ([1, 2, 3] as \$i_$i) {\n\t\${$name}[] = \$i_$i * 2;\n}\n";
					$i += 4;

					break;
				case 4:
					$out .= "\$$name = lib_format('v$i', " . mt_rand(1, 9) . ");\n";
					$i++;

					break;
				default:
					$out .= "\$$name = \$$read ?? null;\n";
					$i++;
			}

			$variables[] = $name;
		}

		return $out;
	}

}
