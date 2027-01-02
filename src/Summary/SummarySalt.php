<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Seam\Configuration;
use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Spaghetti\Seam\WalkDependencies;
use PhpParser\Parser;
use PHPStan\DependencyInjection\Container;
use PHPStan\Internal\ComposerHelper;
use PHPStan\Php\PhpVersion;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionFunction;
use SplFileInfo;
use function array_keys;
use function class_exists;
use function dirname;
use function function_exists;
use function get_defined_constants;
use function ini_get;
use function interface_exists;
use function is_file;
use function ltrim;
use function serialize;
use function sha1;
use function sha1_file;
use function sort;
use function strtolower;
use function trait_exists;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const SORT_STRING;

final class SummarySalt
{

	/**
	 * Parameters PHPStan reads only in rules, the stub validation and the output, never in the inference of the walks,
	 * besides its own parametersNotInvalidatingCache.
	 */
	public const ReportingParameters = [
		'checkAdvancedIsset',
		'checkArgumentsPassedByReference',
		'checkBenevolentUnionTypes',
		'checkClassCaseSensitivity',
		'checkDynamicProperties',
		'checkExplicitMixed',
		'checkExplicitMixedMissingReturn',
		'checkExtraArguments',
		'checkFunctionArgumentTypes',
		'checkFunctionNameCase',
		'checkImplicitMixed',
		'checkInternalClassCaseSensitivity',
		'checkMissingCallableSignature',
		'checkMissingOverrideConstantAttribute',
		'checkMissingOverrideMethodAttribute',
		'checkMissingOverridePropertyAttribute',
		'checkMissingTypehints',
		'checkMissingVarTagTypehint',
		'checkNullables',
		'checkPhpDocMethodSignatures',
		'checkPhpDocMissingReturn',
		'checkStrictPrintfPlaceholderTypes',
		'checkThisOnly',
		'checkTooWideParameterOutInProtectedAndPublicMethods',
		'checkTooWideReturnTypesInProtectedAndPublicMethods',
		'checkTooWideThrowTypesInProtectedAndPublicMethods',
		'checkUninitializedProperties',
		'checkUnionTypes',
		'customRulesetUsed',
		'deprecationRulesInstalled',
		'propertyAlwaysReadTags',
		'propertyAlwaysWrittenTags',
		'reportAlwaysTrueInLastCondition',
		'reportAnyTypeWideningInVarTag',
		'reportIgnoresWithoutComments',
		'reportMagicMethods',
		'reportMagicProperties',
		'reportMaybes',
		'reportMaybesInMethodSignatures',
		'reportMaybesInPropertyPhpDocTypes',
		'reportNonIntStringArrayKey',
		'reportPossiblyNonexistentConstantArrayOffset',
		'reportPossiblyNonexistentGeneralArrayOffset',
		'reportStaticMethodSignatures',
		'reportWrongPhpDocTypeInVarTag',
		'resultCacheChecksProjectExtensionFilesDependencies',
		'resultCacheSkipIfOlderThanDays',
		'strictRulesInstalled',
		'tips',
	];

	private const ParserTags = ['phpstan.parser.richParserNodeVisitor'];

	private Container $container;

	private FileUniverse $universe;

	private Configuration $inputs;

	private ?string $parse = null;

	/** @var array<string, mixed>|null */
	private ?array $configuration = null;

	/** @var array<string, list<string>> */
	private array $internal = [];

	private ComposerVendorDirectories $vendorDirectories;

	/** @var list<string> */
	private array $codeRoots;

	/**
	 * @param list<string>|null $codeRoots the files and directories of this package's code; null: src/ and extension.neon
	 */
	public function __construct(
		Container $container,
		FileUniverse $universe,
		Configuration $inputs,
		ComposerVendorDirectories $vendorDirectories,
		?array $codeRoots = null
	)
	{
		$this->codeRoots = $codeRoots ?? self::packageRoots();
		$this->vendorDirectories = $vendorDirectories;
		$this->container = $container;
		$this->universe = $universe;
		$this->inputs = $inputs;
	}

	public function parse(): string
	{
		return $this->parse ??= sha1(serialize([
			'phpstan' => ComposerHelper::getPhpStanVersion(),
			'phpVersion' => $this->container->getByType(PhpVersion::class)->getVersionId(),
			'code' => self::code($this->codeRoots),
			// In an open project another tag makes a doc comment a header.
			'projectType' => $this->container->getParameter('projectType'),
			// The per-file facts select from the tracing core's variable effects.
			'effects' => self::code([FileVariables::effectsCode()]),
			'visitors' => $this->inputs->codeOfServices(self::ParserTags),
			'phpParser' => $this->inputs->codeOf(Parser::class),
			// The lexer takes `<?` for an open tag only with it.
			'shortOpenTag' => (bool) ini_get('short_open_tag'),
		]));
	}

	public function walks(): string
	{
		return sha1(serialize([
			$this->parse(),
			$this->configuration(),
			// What a file declares is compared by the digests kept with a walk.
			self::code([WalkDependencies::digestsCode()]),
		]));
	}

	/**
	 * @param list<string> $names the names the files of the universe use
	 */
	public function summaries(array $names): string
	{
		// Which included file is Composer's autoloader, never reported.
		return sha1(serialize([$this->walks(), $this->internalSymbols($names), $this->vendorDirectories->get()]));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function configuration(): array
	{
		return $this->configuration ??= [
			'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'paths' => $this->universe->getPaths(),
		] + $this->inputs->ofInference(self::ReportingParameters);
	}

	/**
	 * @param list<string> $names
	 * @return list<string>
	 */
	public function internalSymbols(array $names): array
	{
		$key = sha1(serialize($names));
		if (isset($this->internal[$key])) {
			return $this->internal[$key];
		}

		// PHPStan reflects a symbol its stubs do not know from the running PHP (spx_profiler_stop() is *ERROR* without
		// the spx extension and mixed with it), so only those a script names matter of the loaded extensions.
		$constants = get_defined_constants(true);
		unset($constants['user']);
		$internalConstants = [];
		foreach ($constants as $group) {
			foreach (array_keys($group) as $constant) {
				$internalConstants[$constant] = true;
			}
		}

		$symbols = [];
		foreach ($names as $name) {
			$name = ltrim($name, '\\');
			if (function_exists($name) && (new ReflectionFunction($name))->isInternal()) {
				$symbols['function ' . strtolower($name)] = true;
			}

			if (
				(class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false))
				&& (new ReflectionClass($name))->isInternal()
			) {
				$symbols['class ' . strtolower($name)] = true;
			}

			if (isset($internalConstants[$name])) {
				$symbols['constant ' . $name] = true;
			}
		}

		$symbols = array_keys($symbols);
		sort($symbols, SORT_STRING);

		return $this->internal[$key] = $symbols;
	}

	/**
	 * @return list<string>
	 */
	private static function packageRoots(): array
	{
		return [dirname(__DIR__), dirname(__DIR__, 2) . '/extension.neon'];
	}

	/**
	 * @param list<string> $roots
	 * @return list<string>
	 */
	private static function code(array $roots): array
	{
		$code = [];
		foreach ($roots as $root) {
			if (is_file($root)) {
				$code[] = $root . ':' . sha1_file($root);

				continue;
			}

			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
			);
			foreach ($iterator as $codeFile) {
				if ($codeFile instanceof SplFileInfo) {
					$code[] = $codeFile->getPathname() . ':' . sha1_file($codeFile->getPathname());
				}
			}
		}

		sort($code, SORT_STRING);

		return $code;
	}

}
