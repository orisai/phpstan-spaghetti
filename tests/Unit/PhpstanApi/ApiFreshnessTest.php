<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\PhpstanApi;

use OriPhpstan\Spaghetti\Rule\TextFix;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SeedStatementHandler;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\FixedErrorDiff;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use PHPStan\Analyser\RuleErrorTransformer;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Analyser\TypeSpecifier;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Dependency\Dependencies;
use PHPStan\Dependency\DependencyResolver;
use PHPStan\Dependency\ResolvedDependencies;
use PHPStan\DependencyInjection\NeonAdapter;
use PHPStan\File\FileFinder;
use PHPStan\File\FileFinderResult;
use PHPStan\Fixable\Patcher;
use PHPStan\Internal\ComposerHelper;
use PHPStan\Node\FileNode;
use PHPStan\Node\IssetExpr;
use PHPStan\Node\VariableAssignNode;
use PHPStan\Parser\Parser;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Rules\DeadCode\UnreachableStatementRule;
use PHPStan\Rules\Exceptions\MissingCheckedExceptionInThrowsCheck;
use PHPStan\Rules\Exceptions\ThrowsVoidFunctionWithExplicitThrowPointRule;
use PHPStan\Rules\Exceptions\TooWideFunctionThrowTypeRule;
use PHPStan\Rules\Exceptions\TooWideThrowTypeCheck;
use PHPStan\Rules\FunctionReturnTypeCheck;
use PHPStan\Rules\Functions\ReturnTypeRule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Integration\SyntheticTree;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function class_exists;
use function count;
use function implode;
use function interface_exists;
use function sprintf;
use const ARRAY_FILTER_USE_BOTH;

/**
 * Each internal PHPStan symbol the package relies on (docs/internals/phpstan-internals.md), checked as it is used.
 */
final class ApiFreshnessTest extends PHPStanTestCase
{

	public function testStmtHandlerInterface(): void
	{
		self::assertSignature(
			StmtHandler::class,
			'processStmt',
			[
				NodeScopeResolver::class,
				Stmt::class,
				MutatingScope::class,
				ExpressionResultStorage::class,
				'callable',
				StatementContext::class,
			],
			InternalStatementResult::class,
		);
		self::assertSignature(StmtHandler::class, 'supports', [Stmt::class], 'bool');
	}

	public function testMarkersReachTheHandler(): void
	{
		$marker = new SeedStatement(Seed::Enter);
		$first = null;
		foreach (self::getContainer()->getServicesByTag('phpstan.stmtHandler') as $handler) {
			if ($handler instanceof StmtHandler && $handler->supports($marker)) {
				$first = $handler;

				break;
			}
		}

		self::assertInstanceOf(
			SeedStatementHandler::class,
			$first,
			self::message('the first phpstan.stmtHandler supporting a marker is not the package\'s handler'),
		);
	}

	public function testInternalStatementResultConstructor(): void
	{
		$method = new ReflectionMethod(InternalStatementResult::class, '__construct');
		$parameters = array_map(
			static fn ($parameter): string => $parameter->getName(),
			$method->getParameters(),
		);
		self::assertGreaterThanOrEqual(
			6,
			$method->getNumberOfParameters(),
			self::message('InternalStatementResult::__construct() takes ' . implode(', ', $parameters)),
		);
		self::assertLessThanOrEqual(
			6,
			$method->getNumberOfRequiredParameters(),
			self::message('InternalStatementResult::__construct() takes ' . implode(', ', $parameters)),
		);
		self::assertSame(
			['scope', 'hasYield', 'isAlwaysTerminating', 'exitPoints', 'throwPoints', 'impurePoints'],
			array_slice($parameters, 0, 6),
			self::message('InternalStatementResult::__construct() parameters changed'),
		);

		$scope = $this->scope();
		$result = new InternalStatementResult($scope, false, false, [], [], []);
		self::assertSame($scope, $result->getScope(), self::message('InternalStatementResult::getScope()'));
	}

	public function testAssignVariableSeparatesThePhpDocType(): void
	{
		self::assertSignature(
			MutatingScope::class,
			'assignVariable',
			['string', Type::class, Type::class, TrinaryLogic::class],
			'self',
		);

		$scope = $this->scope()->assignVariable('a', new IntegerType(), new MixedType(), TrinaryLogic::createYes());
		self::assertSame(
			['int', 'mixed', 'Yes'],
			[
				$scope->getVariableType('a')->describe(VerbosityLevel::precise()),
				$scope->getNativeType(new Variable('a'))->describe(VerbosityLevel::precise()),
				$scope->hasVariableType('a')->describe(),
			],
			self::message('MutatingScope::assignVariable() no longer keeps the PHPDoc and the native type apart'),
		);

		$maybe = $this->scope()->assignVariable('b', new StringType(), new MixedType(), TrinaryLogic::createMaybe());
		self::assertTrue(
			$maybe->hasVariableType('b')->maybe(),
			self::message('MutatingScope::assignVariable() no longer keeps the certainty'),
		);
	}

	public function testApplySpecifiedTypesOverwrites(): void
	{
		self::assertSignature(MutatingScope::class, 'applySpecifiedTypes', [SpecifiedTypes::class], 'self');

		$scope = $this->scope()->assignVariable('a', new StringType(), new StringType(), TrinaryLogic::createYes());
		$specified = $this->typeSpecifier()->create(
			new Variable('a'),
			new IntegerType(),
			TypeSpecifierContext::createTrue(),
			$scope,
		)->setAlwaysOverwriteTypes();
		$applied = $scope->applySpecifiedTypes($specified);
		self::assertSame(
			'int',
			$applied->getVariableType('a')->describe(VerbosityLevel::precise()),
			self::message('MutatingScope::applySpecifiedTypes() with overwriting specified types no longer overwrites'),
		);
	}

	public function testIssetExprSureNotTypeRemovesTheVariable(): void
	{
		$scope = $this->scope()->assignVariable('a', new IntegerType(), new IntegerType(), TrinaryLogic::createYes());
		$removed = $this->typeSpecifier()->create(
			new IssetExpr(new Variable('a')),
			new MixedType(),
			TypeSpecifierContext::createFalse(),
			$scope,
		);
		self::assertNotSame(
			[],
			$removed->getSureNotTypes(),
			self::message('TypeSpecifier::create() gives no sure-not type for a false IssetExpr'),
		);
		$never = $this->typeSpecifier()->create(
			new Variable('a'),
			new NeverType(),
			TypeSpecifierContext::createTrue(),
			$scope,
		);
		$applied = $scope->applySpecifiedTypes(
			(new SpecifiedTypes($never->getSureTypes(), $removed->getSureNotTypes()))->setAlwaysOverwriteTypes(),
		);
		self::assertSame(
			[[], []],
			[$applied->getDefinedVariables(), $applied->getMaybeDefinedVariables()],
			self::message(
				'a sure-not IssetExpr applied with MutatingScope::applySpecifiedTypes() no longer unsets the variable'
				. ' (SeedEffects: an unset variable stays never)',
			),
		);
	}

	public function testMergeWithMakesOneSidedVariablesMaybe(): void
	{
		self::assertSignature(MutatingScope::class, 'mergeWith', ['?self'], 'self');

		$scope = $this->scope()->assignVariable('b', new StringType(), new MixedType(), TrinaryLogic::createYes());
		$applied = $scope
			->assignVariable('a', new IntegerType(), new MixedType(), TrinaryLogic::createYes())
			->assignVariable('b', new IntegerType(), new MixedType(), TrinaryLogic::createYes());
		$merged = $scope->mergeWith($applied);
		self::assertSame(
			[['b'], ['a'], 'int|string', 'mixed'],
			[
				$merged->getDefinedVariables(),
				$merged->getMaybeDefinedVariables(),
				$merged->getVariableType('b')->describe(VerbosityLevel::precise()),
				$merged->getNativeType(new Variable('b'))->describe(VerbosityLevel::precise()),
			],
			self::message(
				'MutatingScope::mergeWith() no longer merges as an if without an else (one side: possibly defined, both: union)',
			),
		);
	}

	public function testProcessNodesIsReentrant(): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		$resolver = self::getContainer()->getByType(NodeScopeResolver::class);
		$outer = $parser->parseString('<?php $a = 1; $b = $a; $c = $b;');
		$inner = $parser->parseString('<?php $x = "inner"; $y = $x;');
		$seen = [];
		$resolver->processNodes(
			$outer,
			$this->scope(),
			function (Node $node, Scope $scope) use ($resolver, $inner, &$seen): void {
				if (!$node instanceof Stmt\Expression) {
					return;
				}

				if ($seen === []) {
					$resolver->processNodes(
						$inner,
						$this->scope(),
						static function (Node $node, Scope $scope) use (&$seen): void {
							if ($node instanceof Stmt\Expression && $scope->hasVariableType('x')->yes()) {
								$seen[] = 'inner ' . $scope->getVariableType('x')->describe(VerbosityLevel::precise());
							}
						},
					);
				}

				$seen[] = 'outer ' . ($scope->hasVariableType('a')->yes()
					? $scope->getVariableType('a')->describe(VerbosityLevel::precise())
					: '-');
			},
		);

		self::assertSame(
			['inner \'inner\'', 'outer -', 'outer 1', 'outer 1'],
			$seen,
			self::message(
				'NodeScopeResolver::processNodes() started inside a walk no longer leaves the outer walk intact',
			),
		);
	}

	public function testAThrowsTagOfAStatementIsItsThrowPoint(): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		$resolver = self::getContainer()->getByType(NodeScopeResolver::class);
		// PHPStan resolves a doc comment of the top level in a file with statements there.
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(
			ScopeContext::create(__DIR__ . '/../Typing/Fixtures/NotAnalysed/page.php'),
		);
		$thrown = [];
		foreach ([
			'' => 'include $argv[0];',
			'void' => "/** @throws void */\ninclude \$argv[0];",
			'class' => "/** @throws \\LogicException */\n/** @throws \\RuntimeException */\ninclude \$argv[0];",
			'namespace' => "namespace A;\nthrow new \\LogicException();",
		] as $case => $code) {
			$stmts = $parser->parseString("<?php\n" . $code);
			$result = $resolver->processStmtNodes(
				new FileNode($stmts),
				$stmts,
				$scope,
				static function (): void {
				},
				StatementContext::createTopLevel(),
			);
			$thrown[$case] = [];
			foreach ($result->getThrowPoints() as $throwPoint) {
				$thrown[$case][] = ($throwPoint->isExplicit() ? 'explicit ' : 'implicit ')
					. $throwPoint->getType()->describe(VerbosityLevel::precise());
			}
		}

		self::assertSame(
			['' => ['implicit Throwable'], 'void' => [], 'class' => ['explicit LogicException'], 'namespace' => []],
			$thrown,
			self::message('the throw points of NodeScopeResolver::processStmtNodes()'),
		);
	}

	public function testChecksOfAFunctionsThrowsAndReturn(): void
	{
		self::assertSignature(
			MissingCheckedExceptionInThrowsCheck::class,
			'check',
			['?' . Type::class, 'array'],
			'array',
		);
		self::assertSignature(TooWideThrowTypeCheck::class, 'check', [Type::class, 'array'], 'array');
		self::assertSignature(
			FunctionReturnTypeCheck::class,
			'checkReturnType',
			[Scope::class, Type::class, '?' . Expr::class, Node::class, 'string', 'string', 'string', 'string', 'bool'],
			'array',
		);
		foreach ([
			ReturnTypeRule::class,
			ThrowsVoidFunctionWithExplicitThrowPointRule::class,
			TooWideFunctionThrowTypeRule::class,
		] as $rule) {
			self::assertTrue(class_exists($rule), self::message('class ' . $rule));
		}
	}

	public function testAWalkGivesTheFilesItDependsOn(): void
	{
		self::assertSignature(
			NodeScopeResolver::class,
			'processFileNodes',
			['array', MutatingScope::class, 'callable'],
			'?' . Dependencies::class,
		);
		self::assertSignature(
			DependencyResolver::class,
			'resolveFileDependencies',
			['?' . Dependencies::class, 'array'],
			ResolvedDependencies::class,
		);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		$dependencies = self::getContainer()->getByType(NodeScopeResolver::class)->processFileNodes(
			$parser->parseString('<?php $test = new \\' . SyntheticTree::class . '();'),
			$this->scope(),
			static function (): void {
			},
		);
		$resolved = self::getContainer()->getByType(DependencyResolver::class)->resolveFileDependencies(
			$dependencies,
			[],
		);
		self::assertContains(
			(new ReflectionClass(SyntheticTree::class))->getFileName(),
			$resolved->fileDependencies,
			self::message(
				'the dependencies of NodeScopeResolver::processFileNodes() no longer give the file of a class',
			),
		);
	}

	public function testVariableAssignNode(): void
	{
		self::assertTrue(class_exists(VariableAssignNode::class), self::message('class VariableAssignNode'));
		self::assertSignature(VariableAssignNode::class, 'getVariable', [], Variable::class);
		self::assertSignature(VariableAssignNode::class, 'getAssignedExpr', [], Expr::class);
	}

	public function testNeonAdapterLoadsAConfigurationFile(): void
	{
		$configuration = (new NeonAdapter([]))->load(__DIR__ . '/../../../extension.neon');
		self::assertArrayHasKey('parameters', $configuration, self::message('NeonAdapter::load()'));
		self::assertArrayHasKey('services', $configuration, self::message('NeonAdapter::load()'));
	}

	public function testATextFixIsTheErrorWithADiff(): void
	{
		self::assertSignature(
			RuleErrorTransformer::class,
			'createFixedErrorDiff',
			['string', 'string', 'string'],
			FixedErrorDiff::class,
		);

		$transformer = self::getContainer()->getByType(RuleErrorTransformer::class);
		$node = new Stmt\Nop(['startLine' => 1]);
		$error = RuleErrorBuilder::message('Message.')->identifier('tests.message')->line(3)->tip('Tip.')->build();
		$scope = $this->scope();
		$fixed = (new TextFix(self::getContainer()))->of($error, $node, $scope, "a\nb\n", "b\n");
		self::assertNotSame($error, $fixed, self::message('the error has no fix'));

		$plain = $transformer->transform($error, $scope, [], $node, true);
		$transformed = $transformer->transform($fixed, $scope, [], $node, true);
		self::assertTrue($transformed->isFixable(), self::message('TransformedRuleError lost its fix'));
		$data = $transformed->jsonSerialize();
		self::assertIsArray($data);
		$plainData = $plain->jsonSerialize();
		self::assertIsArray($plainData);
		$fixes = array_diff_key($plainData, array_filter(
			$plainData,
			static fn ($value, $key): bool => $value === $data[$key],
			ARRAY_FILTER_USE_BOTH,
		));
		self::assertCount(
			1,
			$fixes,
			self::message('a transformed error differs from the reported one in ' . implode(', ', array_keys($fixes))),
		);

		$diffs = $transformed->getFixedErrorDiffs();
		self::assertCount(1, $diffs);
		$patched = (new Patcher())->apply([$scope->getFile() => "a\nb\n"], [$diffs]);
		self::assertSame([$scope->getFile() => "b\n"], $patched['contents'], self::message('Patcher::apply()'));
	}

	public function testInternalServices(): void
	{
		$container = self::getContainer();
		self::assertInstanceOf(
			Parser::class,
			$container->getService('currentPhpVersionRichParser'),
			self::message('service currentPhpVersionRichParser'),
		);
		self::assertNotSame(
			[],
			$container->findServiceNamesByType(FileFinder::class),
			self::message('FileFinder services'),
		);
		self::assertTrue($container->hasService('fileFinderAnalyse'), self::message('service fileFinderAnalyse'));
		self::assertSignature(FileFinder::class, 'findFiles', ['array'], FileFinderResult::class);
		self::assertSignature(CpuCoreCounter::class, 'getNumberOfCpuCores', [], 'int');
		self::assertNotSame(
			[],
			$container->findServiceNamesByType(CpuCoreCounter::class),
			self::message('CpuCoreCounter service'),
		);
		$parallel = $container->getParameter('parallel');
		self::assertIsArray($parallel);
		self::assertArrayHasKey(
			'maximumNumberOfProcesses',
			$parallel,
			self::message('parameter parallel.maximumNumberOfProcesses'),
		);
		self::assertTrue(
			class_exists(UnreachableStatementRule::class),
			self::message('class UnreachableStatementRule'),
		);
		self::assertTrue(
			interface_exists(ResultCacheMetaExtension::class),
			self::message('interface ResultCacheMetaExtension (deprecated)'),
		);
	}

	/**
	 * @param class-string $class
	 * @param list<string> $parameterTypes
	 */
	private static function assertSignature(
		string $class,
		string $method,
		array $parameterTypes,
		string $returnType
	): void
	{
		$reflection = new ReflectionMethod($class, $method);
		$actual = [];
		foreach ($reflection->getParameters() as $parameter) {
			$actual[] = self::typeName($parameter->getType(), $reflection);
		}

		self::assertSame(
			$parameterTypes,
			array_slice($actual, 0, count($parameterTypes)),
			self::message(sprintf('%s::%s() takes (%s)', $class, $method, implode(', ', $actual))),
		);
		self::assertLessThanOrEqual(
			count($parameterTypes),
			$reflection->getNumberOfRequiredParameters(),
			self::message(sprintf('%s::%s() requires more parameters', $class, $method)),
		);
		self::assertSame(
			$returnType,
			self::typeName($reflection->getReturnType(), $reflection),
			self::message(
				sprintf(
					'%s::%s() returns %s',
					$class,
					$method,
					self::typeName($reflection->getReturnType(), $reflection),
				),
			),
		);
	}

	/**
	 * PHP 8.5 reflects self as the declaring class.
	 */
	private static function typeName(?ReflectionType $type, ReflectionMethod $method): string
	{
		if (!$type instanceof ReflectionNamedType) {
			return $type === null ? '' : (string) $type;
		}

		$name = $type->getName() === $method->getDeclaringClass()->getName() ? 'self' : $type->getName();

		return ($type->allowsNull() && $name !== 'mixed' ? '?' : '') . $name;
	}

	private static function message(string $what): string
	{
		return sprintf(
			'PHPStan %s changed internal API this package relies on: %s. See docs/internals/phpstan-internals.md.',
			ComposerHelper::getPhpStanVersion(),
			$what,
		);
	}

	private function scope(): MutatingScope
	{
		return self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create(__FILE__));
	}

	private function typeSpecifier(): TypeSpecifier
	{
		return self::getContainer()->getByType(TypeSpecifier::class);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
