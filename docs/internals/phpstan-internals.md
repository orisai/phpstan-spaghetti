Maintainer documentation; the user-facing guide is ../../README.md.

# PHPStan internals used

Every PHPStan symbol the package uses outside PHPStan's backward compatibility promise, why, and what would replace it.
`Unit\PhpstanApi\ApiFreshnessTest` checks each one as the package uses it (signature and behaviour) and fails naming
the PHPStan version and the symbol; the inference and CLI tests pin the whole. All of it is run on the floor and the
newest PHPStan, on PHP 7.4 and 8.4: `make tests-profiles` (`make tests`, `PROFILE=php74`, `PROFILE=lowest`,
`PROFILE=php74-lowest`).

## Supported versions

One row per line (`major.minor`) of a package: the lowest release supported and the newest release checked against
the symbols below. `composer.json` allows exactly these lines, each from its lowest release (`~2.4.0`), so a new PHPStan
minor is not installed until it is checked and added, while its patch releases are.
`Unit\Architecture\SupportedVersionsTest` checks the constraints against the table; `Releases\NewestReleasesTest`, left
out of the suite (`make tests-releases [PROFILE=php74]`, the `Newest releases` CI job, which no status check requires),
fails when an installed release is newer than the newest checked one of its line, a patch release included, naming
both. To check a release, run `ApiFreshnessTest` and the suite on it, then raise the newest checked release.

The profile `php74-lowest` installs the lowest releases of the Nette packages orisai/phpstan-nette brings, which have
security advisories (nette/http, nette/php-generator, nette/utils): the profile names exactly those advisories with
their reason in `audit-ignore`, which `tools/profile.php` writes to `config.audit.ignore`, so Composer, which leaves out a release with
an advisory during an update, installs it for the tests. Blocking stays on for every other advisory.

| Package | Line | Lowest supported | Newest checked |
|---|---|---|---|
| `phpstan/phpstan` | 2.4 | 2.4.0 | 2.4.1 |
| `nikic/php-parser` | 5.9 | 5.9.0 | 5.9.0 |
| `nikic/php-parser` | 5.10 | 5.10.0 | 5.10.0 |

## Symbols

| Symbol | Used by | Why | Fallback when it changes |
|---|---|---|---|
| `PHPStan\Analyser\StmtHandler` (`supports()`, `processStmt()`), tag `phpstan.stmtHandler` | `Typing\SeedStatementHandler` | handles the marker statements; the only place a statement can change the scope without an expression rules would see | an expression marker with a `StaticMethodTypeSpecifyingExtension` (pinned by the `Spike\` tests): forwarded types become native types (`varTag.nativeType`/`varTag.type` false positives on inline `@var`s) |
| the order of `phpstan.stmtHandler` services: no core handler supports a `Stmt\TraitUseAdaptation\Alias` outside a trait use | `Typing\SeedStatement` | the marker class is one every printer knows; a core handler claiming it first would swallow the markers | another printer-known statement class nobody handles (`Stmt\Nop` is taken by `NopHandler`); see architecture.md for why not a class of its own |
| `PHPStan\Analyser\InternalStatementResult::__construct()` (scope, hasYield, isAlwaysTerminating, exitPoints, throwPoints, impurePoints) | `SeedStatementHandler` | the return value of a statement handler | follow the new constructor |
| `PHPStan\Analyser\ExpressionResultStorage`, `StatementContext` | `SeedStatementHandler` (parameter types) | part of `processStmt()` | follow the signature |
| `MutatingScope::assignVariable(string, Type, Type, TrinaryLogic)` | `SeedStatementHandler` | gives a forwarded variable its type as a PHPDoc type over a native `mixed`, keeping its certainty | specified types alone (native = PHPDoc type) |
| `MutatingScope::applySpecifiedTypes()` with `SpecifiedTypes::setAlwaysOverwriteTypes()` | `SeedStatementHandler` | applies the effects of a marker computed by `Typing\SeedEffects` | an expression marker through a type-specifying extension, which PHPStan applies the same way |
| sure-not `IssetExpr` route: `TypeSpecifier::create(new IssetExpr($var), …, createFalse())` applied by `applySpecifiedTypes()` removes the variable (`@api` class, undocumented behaviour) | `SeedEffects` (unset variables) | how PHPStan's own conditional `isset()` holders remove a variable | the unset variable stays `never` (a read is an error, never a silent `mixed`); `MutatingScope::invalidateExpression()`/`unsetExpression()` in the handler |
| `MutatingScope::mergeWith(?self)` | `SeedStatementHandler` (`enterMaybe`, `leaveMaybe`) | what happens on some paths only, merged as an `if` without an `else` | an explicit conditional marker in the AST (an `if (Seed::maybe())` around the effects) |
| `NodeScopeResolver::processNodes()` started inside a running one (from an expression type resolver), which suspends and restores the running walk's node gatherers and expression-result storage | `Summary\SummaryBuilder` (an included file walked for a site's context in the middle of the includer's walk) | the walk is suspended at the include with the real scope, as PHP runs the included file there | sweeps: walk the included files with provisional entries and the pages again until nothing changes |
| tag `phpstan.parser.richParserNodeVisitor` | `Typing\SeedVisitor` | inserts the markers into the analysed AST | a parser decorator replacing `defaultAnalysisParser` |
| service `currentPhpVersionRichParser` | `Includes\SourceFiles` | parses the universe with the markers for the summary build | build the rich parser from `@api` services |
| service `fileFinderAnalyse`, `FileFinder::findFiles()`, `FileFinderResult` | `Summary\FileUniverse` | the universe is the analysed files with PHPStan's own `excludePaths` | an own finder over `%paths%`/`%analysedPaths%` honouring `excludePaths` |
| `OptimizedSingleFileSourceLocatorRepository`, `OptimizedDirectorySourceLocatorRepository`, their locators' `getPresentSymbols()` and `getSymbolMaps()`, and the order `BetterReflectionSourceLocatorFactory` asks them in (`analysedPaths` before the configured paths, files before directories) | `Summary\GivenPaths` | whether paths given on the command line change which declaration is found | every run given paths keeps summaries of its own (correct, slower) |
| the arguments of PHPStan's `worker` command (`--port`, `--identifier`) | `Seam\MainRun` | tells a worker from its main process | every worker checks the summaries itself (correct, slower) |
| `PHPStan\Process\CpuCoreCounter`, parameter `parallel.maximumNumberOfProcesses` (an int or `auto`, which `PHPStan\Parallel\Scheduler` caps at its `AUTO_PROCESSES_LIMIT`), through the tracing core's `Support\ForkedRunner` and `Support\SpawnedRunner` | `Seam\BuildWorkers` | as many summary workers as PHPStan's parallel analysis | an option of the package's own, or one process |
| PHPStan's `diagnose` command and tag `phpstan.diagnoseExtension`, through the tracing core's `Support\SpawnedRunner` and `SpawnedJobs` | `Seam\BuildJob` | a subprocess booting the project's container, where PHP cannot fork | the build serial in the main process |
| `NodeScopeResolver::processFileNodes()` (what `processNodes()` runs, returning the walk's `?Dependencies`), `PHPStan\Dependency\DependencyResolver::resolveFileDependencies()`, `ResolvedDependencies::getFileDependencies()`, `getUsedTraitFileDependencies()` and `getPackageDependencies()` | `Summary\SummaryBuilder`, `Seam\WalkDependencies` (the tracing core's `Support\RecordedDependencies`) | the files and packages a walk reflected, as PHPStan's result cache tracks an analysed file, so that a walk is redone when a class, function or constant it used is declared differently | the walk's own `DependencyResolver`-like collection from the node callback (types of the expressions, the classes they reference), or every non-universe declaration's file in the salt (any edit rebuilds every walk) |
| `PHPStan\DependencyInjection\NeonAdapter::load()` | `Seam\Configuration` (the tracing core's `Support\InferenceInputs`), for `Summary\SummarySalt` | reads a configuration file as PHPStan does, to digest what it declares besides parameters (a baseline adds nothing) | Nette's NEON decoder, or the whole file's hash (a baseline edit rebuilds) |
| `PHPStan\Rules\DeadCode\UnreachableStatementRule` (service lookup by class) | `Typing\UnreachableAfterMarkerRule` | reports dead code after an include that ends the script only where PHPStan's own rule is registered | always report, or never |
| a `@throws` on any statement is its throw point: the first doc comment with one, `void` gives none, else one explicit throw point (undocumented behaviour) | `Typing\IncludedThrows`, set by the `Seed::Throws` marker on the include statement after it | what the header of an included file declares reaches `catch` clauses and the `exceptions` checks | the implicit throw point PHPStan gives an include (every `catch` around it runs) |
| `NodeScopeResolver::processStmtNodes()` started inside a running walk, `StatementResult::getThrowPoints()`; a namespace statement gives no throw points | `Rule\HeaderThrowsRule` | the throw points of a file's top level, for which PHPStan has no node ([request](phpstan-upstream.md#no-node-after-a-files-top-level-walk)) | no check of a header's `@throws` in the file |
| `PHPStan\Rules\Exceptions\MissingCheckedExceptionInThrowsCheck::check()`, `TooWideThrowTypeCheck::check()`, service lookup of `TooWideFunctionThrowTypeRule` and `ThrowsVoidFunctionWithExplicitThrowPointRule` | `Rule\HeaderThrowsRule` | the `@throws` of a header judged as that of a function, on the same levels | the checks over the throw points with the `@api` `ExceptionTypeResolver` |
| `PHPStan\Rules\FunctionReturnTypeCheck::checkReturnType()`, service lookup of `PHPStan\Rules\Functions\ReturnTypeRule` | `Rule\HeaderReturnRule` | the `@return` of a header judged as that of a function, on the same level | `RuleLevelHelper::accepts()` |
| `PHPStan\Analyser\RuleErrorTransformer::createFixedErrorDiff()`, `FixedErrorDiff`, `Error::__construct()`, `PHPStan\Rules\RuleErrors\TransformedRuleError`, and how `PHPStan\Fixable\Patcher` applies a diff (by its line numbers; an overlapping one waits for the next round) | `Rule\TextFix`, `Rule\HeaderTagRemoval` | a fix of a doc comment made in the text: `fixNode()` reprints the comment and the statement after it, losing blank lines, tabs and CRLF, and the header's `Nop` has no position ([the request](phpstan-upstream.md#other-internal-api)) | the finding is reported without a fix (`Rule\TextFixTest`) |
| `PHPStan\Node\VariableAssignNode` (`getVariable()`, `getAssignedExpr()`), the virtual node PHPStan's own `ParameterOutAssignedTypeRule` checks | `Rule\HeaderAssignmentCheck` (for `HeaderVariableAssignTypeRule` and `HeaderOutputAssignCollector`), `Summary\SummaryBuilder` (the walks' typed write sets: by-reference arguments) | one node for every way a variable is assigned (`=`, assignment operators, writes through an offset, `foreach`, `catch`, destructuring), with the written value | a rule on `Assign`, `AssignOp`, `AssignRef` and `Foreach_` computing the written type itself (offset writes and destructuring lose precision) |
| `ResultCacheMetaExtension` (deprecated), tag `phpstan.resultCacheMetaExtension` | `Summary\SummaryResultCacheMeta` | the only hook PHPStan runs once in the main process before the files go to the workers | build lazily in each worker (correct, slower) |
| `PHPStan\Internal\ComposerHelper::getPhpStanVersion()` | `Summary\SummarySalt`, the freshness test's messages | the PHPStan version in the salts of the summaries and the per-file facts, as PHPStan's own result cache has it | `Composer\InstalledVersions` of the analysed project, or a hash of `phpstan.phar` |
