<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use Composer\InstalledVersions;
use PHPStan\DependencyInjection\Container;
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
use function get_defined_constants;
use function interface_exists;
use function is_array;
use function is_file;
use function is_object;
use function is_string;
use function ksort;
use function ltrim;
use function realpath;
use function serialize;
use function sha1;
use function sha1_file;
use function sort;
use function strpos;
use function strtolower;
use function trait_exists;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const SORT_STRING;

/**
 * What the summaries depend on besides the files of the universe. The parse salt keys what the rich parse of a file
 * gives (SourceFacts); the summaries' salt adds what PHPStan's inference in the walks depends on.
 */
final class SummarySalt
{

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
	];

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

	private ?string $parse = null;

	/** @var array<string, mixed>|null */
	private ?array $configuration = null;

	public function __construct(Container $container, FileUniverse $universe)
	{
		$this->container = $container;
		$this->universe = $universe;
	}

	public function parse(): string
	{
		return $this->parse ??= sha1(serialize([
			'phpstan' => ComposerHelper::getPhpStanVersion(),
			'phpVersion' => $this->container->getByType(PhpVersion::class)->getVersionId(),
			'code' => self::code(),
			'visitors' => $this->serviceFiles(self::ParserTags),
		]));
	}

	/**
	 * @param list<string> $names the names the files of the universe use
	 */
	public function summaries(array $names): string
	{
		return sha1(serialize([$this->parse(), $this->configuration(), self::internalSymbols($names)]));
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
		foreach (self::RunParameters as $name) {
			unset($parameters[$name]);
		}

		$notInvalidating = $parameters['parametersNotInvalidatingCache'] ?? [];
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
		// The configuration files of the extensions; the project's own ones give the parameters and the services above.
		$projectConfigFiles = [];
		$additionalConfigFiles = $this->container->getParameter('additionalConfigFiles');
		foreach (is_array($additionalConfigFiles) ? $additionalConfigFiles : [] as $file) {
			if (is_string($file)) {
				$projectConfigFiles[(string) realpath($file)] = true;
			}
		}

		$allConfigFiles = $this->container->getParameter('allConfigFiles');
		foreach (is_array($allConfigFiles) ? $allConfigFiles : [] as $file) {
			if (is_string($file) && !isset($projectConfigFiles[(string) realpath($file)])) {
				$configFiles[$file] = is_file($file) ? sha1_file($file) : null;
			}
		}

		ksort($configFiles, SORT_STRING);

		return $this->configuration = [
			'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'paths' => $this->universe->getPaths(),
			'parameters' => $parameters,
			'files' => $files,
			'configFiles' => $configFiles,
			'extensionFiles' => $this->serviceFiles(self::ExtensionTags),
			'installed' => self::installed(),
		];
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
	 * The internal functions, classes and constants the running PHP defines among those the scripts name: PHPStan
	 * reflects one its stubs do not know from the running PHP (spx_profiler_stop() is *ERROR* without the spx extension
	 * and mixed with it), so the other loaded extensions change nothing.
	 *
	 * @param list<string> $names
	 * @return list<string>
	 */
	private static function internalSymbols(array $names): array
	{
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

		return $symbols;
	}

	/**
	 * @param list<string> $tags
	 * @return array<string, string|false>
	 */
	private function serviceFiles(array $tags): array
	{
		$files = [];
		foreach ($tags as $tag) {
			try {
				$services = $this->container->getServicesByTag($tag);
			} catch (Throwable $e) {
				continue;
			}

			foreach ($services as $service) {
				if (!is_object($service)) {
					continue;
				}

				$class = new ReflectionClass($service);
				do {
					$file = $class->getFileName();
					if ($file !== false && strpos($file, 'phar://') !== 0) {
						$files[$file] ??= sha1_file($file);
					}

					$class = $class->getParentClass();
				} while ($class !== false);
			}
		}

		ksort($files, SORT_STRING);

		return $files;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function installed(): array
	{
		$installs = [];
		foreach (InstalledVersions::getAllRawData() as $install) {
			$versions = $install['versions'];
			unset($versions[$install['root']['name']]);
			ksort($versions, SORT_STRING);
			$installs[] = $versions;
		}

		return $installs;
	}

	/**
	 * @return list<string>
	 */
	private static function code(): array
	{
		$code = [];
		foreach ([dirname(__DIR__), dirname(__DIR__, 2) . '/extension.neon'] as $root) {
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
