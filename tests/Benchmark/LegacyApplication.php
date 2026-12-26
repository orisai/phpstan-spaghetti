<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Benchmark;

use function array_slice;
use function count;
use function implode;
use function intdiv;
use function ksort;

/**
 * An application of scripts that include each other: pages over a bootstrap of a deep include chain, once-included
 * libraries, templates with and without a header included by every page, dynamic includes and files outside the
 * analysed paths (`outside/`, the analysed ones are in `app/`). The same sizes always give the same files.
 */
final class LegacyApplication
{

	private const ChainDepth = 12;

	private const Shared = ['title', 'form_id', 'rows', 'filter', 'mode', 'user', 'lang', 'site_id'];

	private int $seed = 42;

	/** @var array<string, string> */
	private array $files = [];

	private int $pages;

	private int $parts;

	private int $libraries;

	private int $classes;

	private function __construct(int $pages, int $parts, int $libraries, int $classes)
	{
		$this->pages = $pages;
		$this->parts = $parts;
		$this->libraries = $libraries;
		$this->classes = $classes;
	}

	/**
	 * @return array<string, string> the contents of each file by its path
	 */
	public static function files(int $pages, int $parts, int $libraries, int $classes): array
	{
		$application = new self($pages, $parts, $libraries, $classes);
		$application->libraries();
		$application->bootstrap();
		$application->templates();
		$application->parts();
		$application->classes();
		$application->pages();
		$files = $application->files;
		ksort($files);

		return $files;
	}

	private function libraries(): void
	{
		for ($i = 0; $i < $this->libraries; $i++) {
			$required = $i > 0 ? "require_once __DIR__ . '/lib_" . intdiv($i - 1, 2) . ".php';\n" : '';
			$this->files["app/lib/lib_$i.php"] = "<?php\n{$required}"
				. "/**\n * @param array<int|string, mixed> \$values\n */\n"
				. "function lib_{$i}_join(array \$values, string \$glue = ', '): string\n{\n"
				. "\t\$parts = [];\n\tforeach (\$values as \$key => \$value) {\n"
				. "\t\t\$parts[] = \$key . '=' . (is_scalar(\$value) ? (string) \$value : gettype(\$value));\n\t}\n\n"
				. "\treturn implode(\$glue, \$parts);\n}\n\n"
				. "function lib_{$i}_find(string \$name, int \$id): ?string\n{\n"
				. "\treturn \$id > $i ? \$name . \$id : null;\n}\n";
		}
	}

	private function bootstrap(): void
	{
		$this->files['app/config/paths.php'] = "<?php\ndefine('APP_ROOT', dirname(__DIR__));\n"
			. "const TEMPLATES = 'template';\ndefine('TEMPLATE_DIR', APP_ROOT . '/' . TEMPLATES);\n";
		for ($i = 0; $i < self::ChainDepth; $i++) {
			$next = $i + 1 < self::ChainDepth ? "include __DIR__ . '/level_" . ($i + 1) . ".php';\n" : '';
			$this->files["app/config/level_$i.php"] = "<?php\n\$config_$i = ['level' => $i, 'name' => 'level $i'];\n"
				. ($i % 3 === 0 ? "\$settings['level_$i'] = \$config_{$i}['name'];\n" : '')
				. $next
				. ($next !== '' ? "\$config_{$i}['next'] = \$config_" . ($i + 1) . "['name'];\n" : '');
		}

		$this->files['app/init.php'] = "<?php\nrequire_once __DIR__ . '/config/paths.php';\n\$settings = [];\n"
			. "require __DIR__ . '/config/level_0.php';\n"
			. $this->requiredLibraries(0, 4, __FUNCTION__)
			. "\$user = ['id' => 1, 'name' => 'admin', 'roles' => ['admin', 'editor']];\n\$lang = 'en';\n\$site_id = 5;\n"
			. "if (\$settings['level_0'] === 'maintenance') {\n\tinclude TEMPLATE_DIR . '/maintenance.php';\n}\n"
			. $this->filler('init', 20, ['user', 'lang', 'site_id']);
		$this->files['app/template/maintenance.php'] = "<?php\necho 'Maintenance', \$lang;\nexit;\n";
	}

	private function templates(): void
	{
		$this->files['app/template/header.php'] = "<?php\n/**\n * @var string \$title\n * @var string \$lang\n"
			. " * @var array{id: int, name: string, roles: list<string>} \$user\n"
			. " * @orisai-spaghetti-var-optional bool \$wide\n * @orisai-spaghetti-var-out string \$header_title\n */\n"
			. "\$wide = \$wide ?? false;\n\$header_title = \$title . (\$wide ? ' wide' : '');\n"
			. "\$menu_items = [['href' => '/', 'label' => \$lang], ['href' => '/users', 'label' => \$user['name']]];\n?>\n"
			. "<!doctype html>\n<title><?= \$header_title ?></title>\n<?php\ninclude __DIR__ . '/user_status.php';\n"
			. $this->filler('header', 20, ['user', 'lang', 'title'])
			. "unset(\$menu_items);\n";
		$this->files['app/template/user_status.php'] = "<?php\n\$status_text = \$user['name'] . ' ' . \$lang;\n"
			. $this->filler('status', 12, ['user', 'lang'])
			. "foreach (\$user['roles'] as \$role) {\n\tinclude __DIR__ . '/role.php';\n}\n";
		$this->files['app/template/role.php'] = "<?php\n/** @var string \$role */\n?>\n<li><?= \$role ?></li>\n";
		$this->files['app/template/menu.php'] = "<?php\n\$active_menu = \$title;\n"
			. $this->filler('menu', 15, ['user', 'title', 'site_id']);
		$this->files['app/template/row.php'] = "<?php\n/**\n * @var array{id: int, name: string} \$row\n"
			. " * @var int \$form_id\n */\n\$row_name = \$row['name'] . \$form_id;\n?>\n<td><?= \$row_name ?></td>\n";
		$this->files['app/template/footer.php'] = "<?php\necho \$status_text ?? '';\nforeach (\$scripts ?? [] as \$script) {\n"
			. "\techo \$script;\n}\n"
			. $this->filler('footer', 15, ['user', 'lang', 'active_menu', 'mode'])
			. "include __DIR__ . '/../../outside/tracker.php';\n";
		foreach (['list', 'detail', 'edit', 'print'] as $index => $view) {
			$this->files["app/template/view_$view.php"] = "<?php\n\$view_result = lib_{$index}_join(\$rows);\n"
				. "foreach (\$rows as \$row) {\n\tinclude __DIR__ . '/row.php';\n}\n"
				. $this->filler("view_$view", 8, ['rows', 'form_id', 'filter']);
		}

		$this->files['outside/tracker.php'] = "<?php\n/**\n * @var int \$site_id\n */\necho 'tracker', \$site_id;\n";
		$this->files['outside/legacy.php'] = "<?php\n\$legacy = \$title ?? 'none';\ninclude __DIR__ . '/tracker.php';\n";
	}

	private function parts(): void
	{
		for ($p = 0; $p < $this->parts; $p++) {
			$reads = ['form_id', 'rows', 'filter', 'user'];
			if ($p > 0) {
				$reads[] = 'part_' . ($p - 1) . '_result';
			}

			$this->files["app/content/part_$p.php"] = "<?php\n"
				. ($p % 2 === 0 ? $this->requiredLibraries($p, 2, __FUNCTION__) : '')
				. "\$part_{$p}_result = ['part' => $p, 'rows' => \$rows ?? []];\n"
				. ($p % 4 === 3 ? "include __DIR__ . '/sub.php';\n" : '')
				. ($p % 5 === 2 ? "foreach (\$rows as \$row) {\n\tinclude __DIR__ . '/../template/row.php';\n}\n" : '')
				. ($p % 7 === 6 ? "include __DIR__ . '/../../outside/legacy.php';\n" : '')
				. $this->filler("part$p", $this->number(10, 30), $reads);
		}

		$this->files['app/content/sub.php'] = "<?php\n\$sub = \$form_id ?? 0;\n"
			. $this->filler('sub', 12, ['form_id', 'rows']);
	}

	private function classes(): void
	{
		for ($i = 0; $i < $this->classes; $i++) {
			$part = $i % $this->parts;
			$this->files["app/model/Model$i.php"] = "<?php\n\nnamespace Legacy\\Model;\n\nfinal class Model$i\n{\n\n"
				. "\tpublic const Name = 'model $i';\n\n\tprivate int \$id;\n\n"
				. "\tpublic function __construct(int \$id)\n\t{\n\t\t\$this->id = \$id;\n\t}\n\n"
				. "\tpublic function getId(): int\n\t{\n\t\treturn \$this->id;\n\t}\n\n"
				. ($i % 4 === 0
					? "\tpublic function render(): string\n\t{\n\t\t\$form_id = \$this->id;\n"
						. "\t\t\$rows = [['id' => \$form_id, 'name' => self::Name]];\n\t\t\$user = null;\n\t\tob_start();\n"
						. "\t\tinclude __DIR__ . '/../content/part_$part.php';\n\n\t\treturn (string) ob_get_clean();\n\t}\n"
					: "\tpublic function describe(?Model$i \$other): string\n\t{\n"
						. "\t\treturn self::Name . (\$other !== null ? \$other->getId() : \$this->id);\n\t}\n")
				. "\n}\n";
		}
	}

	private function pages(): void
	{
		for ($n = 0; $n < $this->pages; $n++) {
			$page = "<?php\nrequire_once __DIR__ . '/init.php';\n"
				. $this->requiredLibraries($n, 1 + $n % 5, __FUNCTION__)
				. "\$title = 'Page $n';\n\$form_id = $n;\n"
				. ($n % 4 === 0 ? "\$form_id = (string) \$form_id;\n" : '')
				. "\$rows = [['id' => $n, 'name' => 'row $n']];\n"
				. ($n % 3 === 0 ? "\$scripts = ['page$n.js'];\n" : '')
				. ($n % 2 === 0 ? "\$filter = ['q' => 'x'];\n" : '')
				. ($n % 6 === 0 ? "\$wide = true;\n" : '')
				. ($n % 5 === 0 ? '$model = new \\Legacy\\Model\\Model' . $n % $this->classes . "($n);\n" : '')
				. $this->filler("p$n", $this->number(10, 30), array_slice(self::Shared, 0, 5))
				. "include TEMPLATE_DIR . '/header.php';\ninclude TEMPLATE_DIR . '/menu.php';\n";
			$start = $this->number(0, $this->parts - 1);
			for ($c = 0, $count = $this->number(1, 3); $c < $count; $c++) {
				$part = ($start + $c) % $this->parts;
				$page .= "include __DIR__ . '/content/part_$part.php';\n"
					. $this->filler("p{$n}c$c", $this->number(3, 10), [...self::Shared, "part_{$part}_result"]);
			}

			if ($n % 3 === 1) {
				$page .= "switch (\$_GET['view'] ?? '') {\n\tcase 'detail':\n\t\t\$view = 'detail';\n\t\tbreak;\n"
					. "\tcase 'edit':\n\t\t\$view = 'edit';\n\t\tbreak;\n\tdefault:\n\t\t\$view = 'list';\n}\n"
					. "include __DIR__ . '/template/view_' . \$view . '.php';\necho \$view_result;\n";
			} elseif ($n % 12 === 2) {
				$page .= "include __DIR__ . '/template/' . basename((string) \$_GET['view']);\n";
			}

			$this->files["app/page_$n.php"] = $page . "echo \$header_title;\ninclude TEMPLATE_DIR . '/footer.php';\n";
		}
	}

	private function requiredLibraries(int $first, int $count, string $from): string
	{
		$directory = $from === 'parts' ? "__DIR__ . '/../lib" : "__DIR__ . '/lib";
		$required = '';
		for ($i = 0; $i < $count; $i++) {
			$required .= "require_once $directory/lib_" . ($first * 3 + $i) % $this->libraries . ".php';\n";
		}

		return $required;
	}

	/**
	 * @param list<string> $reads
	 */
	private function filler(string $prefix, int $lines, array $reads): string
	{
		$out = [];
		for ($i = 0, $index = 0; $i < $lines; $index++) {
			$name = "\${$prefix}_$index";
			$read = '$' . $reads[$this->number(0, count($reads) - 1)];
			switch ($this->number(0, 5)) {
				case 0:
					$out[] = "$name = " . $this->number(1, 1_000) . ';';
					$i++;

					break;
				case 1:
					$out[] = "$name = ['id' => " . $this->number(1, 9) . ", 'name' => 'n$i', 'tags' => ['a', 'b']];";
					$i++;

					break;
				case 2:
					$out[] = "if (isset($read) && rand(0, 1) === 1) {\n\t$name = 'yes';\n} else {\n\t$name = 'no';\n}";
					$i += 5;

					break;
				case 3:
					$out[] = "$name = [];\nforeach ([1, 2, 3] as \$i_$i) {\n\t{$name}[] = \$i_$i * 2;\n}";
					$i += 4;

					break;
				case 4:
					$out[] = "$name = lib_0_find('v$i', " . $this->number(1, 9) . ');';
					$i++;

					break;
				default:
					$out[] = "$name = $read ?? null;";
					$i++;
			}
		}

		return implode("\n", $out) . "\n";
	}

	private function number(int $from, int $to): int
	{
		$this->seed = ($this->seed * 1_103_515_245 + 12_345) % 2_147_483_648;

		return $from + intdiv($this->seed, 65_536) % ($to - $from + 1);
	}

}
