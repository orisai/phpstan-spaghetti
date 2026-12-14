<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use PhpParser\Parser;
use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\NeonAdapter;
use PHPStan\Internal\ComposerHelper;
use PHPStan\Php\PhpVersion;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionFunction;
use SplFileInfo;
use Throwable;
use function array_key_exists;
use function array_keys;
use function array_shift;
use function class_exists;
use function dirname;
use function function_exists;
use function get_class;
use function get_defined_constants;
use function ini_get;
use function interface_exists;
use function is_array;
use function is_file;
use function is_object;
use function is_string;
use function ksort;
use function ltrim;
use function pathinfo;
use function serialize;
use function sha1;
use function sha1_file;
use function sort;
use function strpos;
use function strtolower;
use function trait_exists;
use const PATHINFO_EXTENSION;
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

	private const RunParameters = [
		'analysedPaths',
		'analysedPathsFromConfig',
		'additionalConfigFiles',
		'allConfigFiles',
		'cliAutoloadFile',
		'currentWorkingDirectory',
		'debugMode',
		'env',
		'generateBaselineFile',
		'productionMode',
		'rootDir',
		'singleReflectionFile',
		'singleReflectionInsteadOfFile',
		'tmpDir',
		'resultCachePath',
		'tempDir',
		'sysGetTempDir',
		'parametersNotInvalidatingCache',
	];

	private const ConfigurationSections = ['includes', 'parameters', 'parametersSchema'];

	private const FileParameters = ['bootstrapFiles', 'stubFiles', 'scanFiles'];

	private const ParserTags = ['phpstan.parser.richParserNodeVisitor'];

	private const ExtensionTags = [
		'phpstan.broker.dynamicMethodReturnTypeExtension',
		'phpstan.broker.dynamicStaticMethodReturnTypeExtension',
		'phpstan.broker.dynamicFunctionReturnTypeExtension',
		'phpstan.broker.dynamicFunctionThrowTypeExtension',
		'phpstan.broker.dynamicMethodThrowTypeExtension',
		'phpstan.broker.dynamicStaticMethodThrowTypeExtension',
		'phpstan.broker.operatorTypeSpecifyingExtension',
		'phpstan.broker.unaryOperatorTypeSpecifyingExtension',
		'phpstan.broker.expressionTypeResolverExtension',
		'phpstan.broker.propertiesClassReflectionExtension',
		'phpstan.broker.methodsClassReflectionExtension',
		'phpstan.broker.allowedSubTypesClassReflectionExtension',
		'phpstan.functionParameterClosureTypeExtension',
		'phpstan.methodParameterClosureTypeExtension',
		'phpstan.staticMethodParameterClosureTypeExtension',
		'phpstan.functionParameterOutTypeExtension',
		'phpstan.methodParameterOutTypeExtension',
		'phpstan.staticMethodParameterOutTypeExtension',
		'phpstan.typeSpecifier.functionTypeSpecifyingExtension',
		'phpstan.typeSpecifier.methodTypeSpecifyingExtension',
		'phpstan.typeSpecifier.staticMethodTypeSpecifyingExtension',
		'phpstan.phpDoc.typeNodeResolverExtension',
		'phpstan.stubFilesExtension',
		'phpstan.stmtHandler',
		'phpstan.exprHandler',
	];

	private Container $container;

	private FileUniverse $universe;

	private InstalledPackages $packages;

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
		InstalledPackages $packages,
		ComposerVendorDirectories $vendorDirectories,
		?array $codeRoots = null
	)
	{
		$this->codeRoots = $codeRoots ?? self::packageRoots();
		$this->vendorDirectories = $vendorDirectories;
		$this->container = $container;
		$this->universe = $universe;
		$this->packages = $packages;
	}

	public function parse(): string
	{
		return $this->parse ??= sha1(serialize([
			'phpstan' => ComposerHelper::getPhpStanVersion(),
			'phpVersion' => $this->container->getByType(PhpVersion::class)->getVersionId(),
			'code' => self::code($this->codeRoots),
			// The per-file facts select from the tracing core's variable effects.
			'effects' => self::code([FileVariables::effectsCode()]),
			'visitors' => $this->classFiles($this->services(self::ParserTags)),
			'phpParser' => $this->classFiles([Parser::class]),
			// The lexer takes `<?` for an open tag only with it.
			'shortOpenTag' => (bool) ini_get('short_open_tag'),
		]));
	}

	public function walks(): string
	{
		return sha1(serialize([$this->parse(), $this->configuration()]));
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
	public function components(): array
	{
		return ['parse' => $this->parse()] + $this->configuration();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function configuration(): array
	{
		if ($this->configuration !== null) {
			return $this->configuration;
		}

		$parameters = $this->container->getParameters();
		foreach ([...self::RunParameters, ...self::ReportingParameters] as $name) {
			unset($parameters[$name]);
		}

		$notInvalidating = $this->container->getParameter('parametersNotInvalidatingCache');
		if (is_array($notInvalidating)) {
			foreach ($notInvalidating as $path) {
				$path = is_array($path) ? $path : [$path];
				if (($path[0] ?? null) === 'parameters') {
					array_shift($path);
					$parameters = self::without($parameters, $path);
				}
			}
		}

		ksort($parameters, SORT_STRING);

		$files = [];
		foreach (self::FileParameters as $name) {
			$parameter = $this->container->getParameter($name);
			foreach (is_array($parameter) ? $parameter : [] as $file) {
				if (is_string($file)) {
					$files[$file] = is_file($file) ? sha1_file($file) : null;
				}
			}
		}

		ksort($files, SORT_STRING);

		$configFiles = [];
		$allConfigFiles = $this->container->getParameter('allConfigFiles');
		foreach (is_array($allConfigFiles) ? $allConfigFiles : [] as $file) {
			if (is_string($file)) {
				$definitions = self::definitions($file);
				if ($definitions !== null) {
					$configFiles[$file] = $definitions;
				}
			}
		}

		ksort($configFiles, SORT_STRING);

		return $this->configuration = [
			'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'paths' => $this->universe->getPaths(),
			'parameters' => $parameters,
			'files' => $files,
			'configFiles' => $configFiles,
			'extensions' => $this->classFiles($this->services(self::ExtensionTags)),
		];
	}

	/**
	 * The digest of a configuration file without its includes and parameters, which are salted from the container
	 * without those that change no summary.
	 *
	 * @return string|null '' for a missing file, null for a file holding nothing else
	 */
	private static function definitions(string $file): ?string
	{
		if (!is_file($file)) {
			return ''; // @codeCoverageIgnore IO: a config file deleted after PHPStan loaded it
		}

		try {
			$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
			if ($extension === 'neon') {
				$content = (new NeonAdapter([]))->load($file);
			} elseif ($extension === 'php') {
				$content = require $file;
			} else {
				$content = null;
			}
		} catch (Throwable $e) { // @codeCoverageIgnore a config file that throws when read again
			$content = null; // @codeCoverageIgnore a config file that throws when read again
		}

		if (!is_array($content)) {
			return (string) sha1_file($file);
		}

		foreach (self::ConfigurationSections as $section) {
			unset($content[$section]);
		}

		return $content === [] ? null : sha1(serialize($content));
	}

	/**
	 * @param array<mixed> $parameters
	 * @param array<mixed> $path
	 * @return array<mixed>
	 */
	private static function without(array $parameters, array $path): array
	{
		$key = array_shift($path);
		if (!is_string($key) || !array_key_exists($key, $parameters)) {
			return $parameters;
		}

		if ($path === []) {
			unset($parameters[$key]);
		} elseif (is_array($parameters[$key])) {
			$parameters[$key] = self::without($parameters[$key], $path);
		}

		return $parameters;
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
			if ($name === '') {
				continue;
			}

			try {
				if (function_exists($name) && (new ReflectionFunction($name))->isInternal()) {
					$symbols['function ' . strtolower($name)] = true;
				}

				if (
					(class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false))
					&& (new ReflectionClass($name))->isInternal()
				) {
					$symbols['class ' . strtolower($name)] = true;
				}
			} catch (Throwable $e) {
				continue;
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
	 * @param list<string> $tags
	 * @return list<class-string>
	 */
	private function services(array $tags): array
	{
		$classes = [];
		foreach ($tags as $tag) {
			try {
				$services = $this->container->getServicesByTag($tag);
			} catch (Throwable $e) { // @codeCoverageIgnore a tagged service whose construction throws
				continue; // @codeCoverageIgnore a tagged service whose construction throws
			}

			foreach ($services as $service) {
				if (is_object($service)) {
					$classes[get_class($service)] = true;
				}
			}
		}

		return array_keys($classes);
	}

	/**
	 * @param list<class-string> $classes
	 * @return array{files: array<string, string>, packages: array<string, string>}
	 */
	private function classFiles(array $classes): array
	{
		$files = [];
		$packages = [];
		foreach ($classes as $className) {
			$class = new ReflectionClass($className);
			do {
				$file = $class->getFileName();
				// A package's version stands for the code the class runs besides its file; PHPStan's own is its version.
				if ($file !== false && strpos($file, 'phar://') !== 0 && !isset($files[$file])) {
					$files[$file] = (string) sha1_file($file);
					$package = $this->packages->packageOf($file);
					if ($package !== null) {
						$packages[$package] = $this->packages->versionOf($package);
					}
				}

				$class = $class->getParentClass();
			} while ($class !== false);
		}

		ksort($files, SORT_STRING);
		ksort($packages, SORT_STRING);

		return ['files' => $files, 'packages' => $packages];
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
