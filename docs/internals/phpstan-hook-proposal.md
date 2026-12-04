Maintainer documentation; the user-facing guide is ../../README.md.

# A hook in PHPStan for includes (design note)

A note for the owner, not a proposal submitted anywhere. It describes what PHPStan would have to offer for this
package to need no up-front build, how that maps onto PHPStan's internals as of 2.3.7 (unchanged in 2.4.0), and the smallest part worth
proposing. Why the build exists is in [architecture.md](architecture.md#what-is-slow-in-plain-terms).

## What the package needs

Two directions, which PHPStan's model of "every file analysed on its own, in any order, in any worker" cannot give
today:

1. **Return** (the including file). At `include $path`, continue with the scope the included file leaves when it runs
   with the current scope, and type the expression with its `return`. This is local: everything needed is the current
   scope and the included file's statements.
2. **Entry** (the included file). Analyse an include-only file with the union of the scopes of its include sites. This
   is global: it needs every includer inferred up to its site before the file's own analysis starts.

## The hook

1. **An include extension point**, asked by the analyser when it meets an `Include_` expression it can resolve:

   ```php
   interface IncludeExpressionExtension
   {
       /** null: PHPStan's default (mixed, afterExtractCall()) */
       public function processInclude(Include_ $include, string $file, MutatingScope $scope, IncludeProcessor $processor): ?IncludeResult;
   }

   interface IncludeProcessor
   {
       /** Runs $file's statements in $scope: the resulting scope, the return type, whether it always terminates. */
       public function process(string $file, MutatingScope $scope): IncludeResult;
   }
   ```

   The default implementation of the processor is what PHP does: parse the file, run
   `NodeScopeResolver::processStmtNodes()` over its statements with the given scope (its functions and classes are
   global, its `return` statements give the value), and hand back the merged exit scope. The extension decides
   whether and how (`_once` state, memoising per entry restricted to what the file reads, cycles), as this package's
   builder does now.

   Mapping: `ExprHandler\IncludeHandler::processExpr()` today processes the path, calls `afterExtractCall()` and
   returns `mixed`; it would ask the registered extensions first and use the returned scope and type. Rules must not
   run on the included file's nodes during the includer's analysis (the node callback would be a no-op wrapper, as the
   build's walks use), and the included file's errors stay with the included file. Re-entering `processNodes()` from
   an extension already works (it suspends the running walk's gatherers), so the processor is mostly plumbing.

   Result cache: the includer's result depends on the included file's content (and, transitively, on what that file
   includes). `IncludeHandler` already records the included files as dependencies (`Dependencies::create(...,
   $includedFiles)`), so an edit of the included file re-analyses the includers; the extension could add value
   dependencies for anything else it reads.

   Parallelism: none lost; each worker infers what its own files include, memoised in memory. A cache shared between
   workers (a file per entry digest) would avoid inferring a shared template in every worker.

2. **An initial-scope provider for the entry direction**, fed by a project-wide pre-pass:

   ```php
   interface FileScopeProvider
   {
       /** Called once in the main process, before the files go to the workers. */
       public function prepare(list<string> $analysedFiles): void;

       /** The scope a file's analysis starts with; null: an empty scope. */
       public function initialScope(string $file, MutatingScope $empty): ?MutatingScope;
   }
   ```

   `prepare()` is what the deprecated `ResultCacheMetaExtension` is abused for now (the only hook run once in the main
   process before the workers start); `initialScope()` replaces the entry markers. Mapping: `FileAnalyser::analyseFile()`
   creates the file's scope with `ScopeFactory::create(ScopeContext::create($file))`; it would ask the providers
   first. With the include extension point, `prepare()` reduces to inferring each entry point up to its last include
   site and taking the scopes there, one pass over the pages, which is what the build does now, minus the return
   direction's walks it no longer has to persist.

   The alternative, a way to declare "analyse B after A, with data from A's analysis", would need the parallel
   scheduler (`ParallelAnalyser`, which hands out files in batches) to order batches and pass data between workers,
   and the result cache to invalidate B when A's data changes; a much larger change for the same effect.

## The smallest version worth proposing

The include extension point alone (1), with the default processor. It is local, keeps PHPStan's model of independent
files, and is useful beyond this package (any project with `require`d configuration or templates that return values).
It removes the walks of the return direction and the markers' leave statements; the entry direction would still need
the pre-pass, which PHPStan could later offer as (2), or which a project avoids with headers declaring every variable
an include-only file reads (the header is then the entry, and nothing global remains).
