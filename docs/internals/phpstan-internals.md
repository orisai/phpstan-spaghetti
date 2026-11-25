Maintainer documentation; the user-facing guide is ../../README.md.

# PHPStan internals used

Every PHPStan symbol the package uses outside PHPStan's backward compatibility promise, why, and what would replace it.
`Unit\PhpstanApi\ApiFreshnessTest` checks each one as the package uses it (signature and behaviour) and fails naming
the PHPStan version and the symbol; the inference and CLI tests pin the whole. All of it is run on the floor (2.3.6)
and the newest PHPStan, on PHP 7.4 and 8.4: `make tests-profiles` (`make tests`, `PROFILE=php74`, `PROFILE=lowest`,
`PROFILE=php74-lowest`).

| Symbol | Used by | Why | Fallback when it changes |
|---|---|---|---|
| `PHPStan\Analyser\StmtHandler` (`supports()`, `processStmt()`), tag `phpstan.stmtHandler` | `Typing\SeedStatementHandler` | handles the marker statements; the only place a statement can change the scope without an expression rules would see | an expression marker with a `StaticMethodTypeSpecifyingExtension` (the design before 2026-11-24, `Spike\`): forwarded types become native types again (`varTag.nativeType`/`varTag.type` false positives on inline `@var`s) |
| the order of `phpstan.stmtHandler` services: no core handler supports a `Stmt\TraitUseAdaptation\Alias` outside a trait use | `Typing\SeedStatement` | the marker class is one every printer knows; a core handler claiming it first would swallow the markers | another printer-known statement class nobody handles (`Stmt\Nop` is taken by `NopHandler`); see architecture.md for why not a class of its own |
| `PHPStan\Analyser\InternalStatementResult::__construct()` (scope, hasYield, isAlwaysTerminating, exitPoints, throwPoints, impurePoints) | `SeedStatementHandler` | the return value of a statement handler | follow the new constructor |
| `PHPStan\Analyser\ExpressionResultStorage`, `StatementContext` | `SeedStatementHandler` (parameter types) | part of `processStmt()` | follow the signature |
| `MutatingScope::assignVariable(string, Type, Type, TrinaryLogic)` | `SeedStatementHandler` | gives a forwarded variable its type as a PHPDoc type over a native `mixed`, keeping its certainty | specified types alone (native = PHPDoc type) |
| `MutatingScope::applySpecifiedTypes()` with `SpecifiedTypes::setAlwaysOverwriteTypes()` | `SeedStatementHandler` | applies the effects of a marker computed by `Typing\SeedEffects` | an expression marker through a type-specifying extension, which PHPStan applies the same way |
| sure-not `IssetExpr` route: `TypeSpecifier::create(new IssetExpr($var), …, createFalse())` applied by `applySpecifiedTypes()` removes the variable (`@api` class, undocumented behaviour) | `SeedEffects` (unset variables) | how PHPStan's own conditional `isset()` holders remove a variable | the unset variable stays `never` (a read is an error, never a silent `mixed`), as the owner's ruling requires; `MutatingScope::invalidateExpression()`/`unsetExpression()` in the handler |
| `MutatingScope::mergeWith(?self)` | `SeedStatementHandler` (`enterMaybe`, `leaveMaybe`) | what happens on some paths only, merged as an `if` without an `else` | an explicit conditional marker in the AST (an `if (Seed::maybe())` around the effects) |
| `NodeScopeResolver::processNodes()` started inside a running one (from an expression type resolver), which suspends and restores the running walk's node gatherers and expression-result storage | `Summary\SummaryBuilder` (an included file walked for a site's context in the middle of the includer's walk) | the walk is suspended at the include with the real scope, as PHP runs the included file there | the sweeps of before 2026-11-25: walk the included files with provisional entries and the pages again until nothing changes |
| tag `phpstan.parser.richParserNodeVisitor` | `Typing\SeedVisitor` | inserts the markers into the analysed AST | a parser decorator replacing `defaultAnalysisParser` |
| service `currentPhpVersionRichParser` | `Includes\SourceFiles` | parses the universe with the markers for the summary build | build the rich parser from `@api` services |
| service `fileFinderAnalyse`, `FileFinder::findFiles()`, `FileFinderResult` | `Summary\FileUniverse` | the universe is the analysed files with PHPStan's own `excludePaths` | an own finder over `%paths%`/`%analysedPaths%` honouring `excludePaths` |
| `PHPStan\Process\CpuCoreCounter`, parameter `parallel.maximumNumberOfProcesses` | `Summary\WalkRunner` | as many summary workers as PHPStan's parallel analysis | `orisai.spaghetti.workers` required, or one process |
| `PHPStan\Rules\DeadCode\UnreachableStatementRule` (service lookup by class) | `Typing\UnreachableAfterMarkerRule` | reports dead code after an include that ends the script only where PHPStan's own rule is registered | always report, or never |
| `ResultCacheMetaExtension` (deprecated), tag `phpstan.resultCacheMetaExtension` | `Summary\SummaryResultCacheMeta` | the only hook PHPStan runs once in the main process before the files go to the workers | build lazily in each worker (the sibling's ruling: correct, slower) |
| `PHPStan\Internal\ComposerHelper::getPhpStanVersion()` | `Summary\SummarySalt`, the freshness test's messages | the PHPStan version in the salts of the summaries and the per-file facts, as PHPStan's own result cache has it | `Composer\InstalledVersions` of the analysed project, or a hash of `phpstan.phar` |
