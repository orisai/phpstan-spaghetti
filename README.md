<h1 align="center">
	<img src="https://github.com/orisai/.github/blob/main/images/repo_title.png?raw=true" alt="Orisai"/>
	<br/>
	PHPStan Spaghetti
</h1>

<p align="center">
	Because <code>$connection</code> came from somewhere. PHPStan support for <code>include</code>/<code>require</code> in legacy scripts.
</p>

##

**Experimental.** Nothing is released, everything may change.

Legacy applications often consist of scripts which include each other: `init.php` sets up variables, `header.php`
reads them, a page script includes both and continues with what they defined. PHPStan analyses each of these files on
its own, so an included script sees its variables as `mixed` and possibly undefined, and the including script does
not see what the included one assigned.

This extension follows the includes. An included file is analysed with the variables of the places that include it,
and an include statement continues with what the included file assigned, returned or whether it ended the script.

## Installation

Requires PHP 7.4 – 8.6 and PHPStan 2.4.0 or newer. Install the extension into the same Composer project as PHPStan
itself, so that the autoloader PHPStan loads knows the extension's classes when it builds its container:

```sh
composer require --dev orisai/phpstan-spaghetti:1.x-dev orisai/phpstan-trace:1.x-dev phpstan/extension-installer
```

Neither package has a release yet: the extension requires the tracing core orisai/phpstan-trace `1.x-dev`, which
Composer installs only when your project allows it, by requiring it at `1.x-dev` too (above) or with
`"minimum-stability": "dev"` and `"prefer-stable": true`. With a Nette application, orisai/phpstan-nette works alongside
it (the forms of an included file).

[phpstan/extension-installer](https://github.com/phpstan/extension-installer) includes the configuration of the
extension and of the core. Without the installer, include both yourself (the extension does not include the core:
PHPStan rejects a file included twice, and every extension built on the core needs it):

```neon
includes:
	- vendor/orisai/phpstan-trace/extension.neon
	- vendor/orisai/phpstan-spaghetti/extension.neon
```

## What it does

- Include paths built from literal strings, `__DIR__`, `__FILE__`, `dirname()`, constants of a `define()` or `const`
  and class constants (`Paths::Root`, `self::Root`) in the analysed files, and variables holding a few literal strings,
  are followed; any other path is reported
  (`orisai.spaghetti.includeNotDiscoverable`). A relative path is resolved as PHP does: `./` and `../` from the working
  directory, any other one from the include path, then the including file's directory, then the working directory.
- An `include_once`/`require_once` of a file included on every path before is a no-op (`true`); of a file included
  on some paths it maybe runs (its value is `1|true`, what it assigns is possibly assigned); a file with a single
  include site is assumed to run there.
- An include of a file that does not exist is reported (`orisai.spaghetti.includedFileNotFound`; PHPStan's own
  `include.fileNotFound` may report it too): `include` gives `false` and the script continues, `require` ends it.
  Where a path may hold several strings of which some name no file, those are reported
  (`orisai.spaghetti.includedFilePossiblyNotFound`): `include` may give `false` and may change nothing, `require` may
  end the script.
- A path only the scope resolves (a variable holding a few literal strings) is followed like a literal one: its files
  are included-only, get their entries from it and are typed before it.
- A conditional include (`include $admin ? 'admin.php' : 'user.php';`, `include __DIR__ . ($admin ? '/a.php' :
  '/b.php');`, a `match` of literal arms, or a variable a branch, a `switch`, `?:` or `??` gave a few literal strings)
  includes one of its targets: each target gets the site's variables and its header is checked at the site, and after
  the include the including code continues with the join of the targets' results (a variable only one target assigns
  is possibly assigned). After such an `include_once` or `require_once`, a later `_once` include of one of the targets
  maybe runs. A path of more than 32 strings, or one that may also hold something else than a literal string, is
  reported as not discoverable.
- A file outside the analysed paths (excluded by `excludePaths`, in `scanDirectories`, in `vendor/`, or with an
  extension PHPStan does not analyse) is not followed: what it does is ignored and its value is `mixed`. Only its
  header counts: its `@var` tags are checked at the include sites, and its `@var-out` tags are what the includer sees
  afterwards (without them, the includer's variables are unchanged by it). An include of such a file containing PHP
  code is reported (`orisai.spaghetti.includedFileNotAnalysed`: "Included file vendor/lib/x.php is outside the
  analysed paths: what it does is not followed."), with a header or without; a file of plain HTML or text, with no
  PHP code, does nothing and is not reported, nor is Composer's `autoload.php` in the project's vendor directory
  (`config.vendor-dir` of `composer.json`, `COMPOSER_VENDOR_DIR`).
- An included file starts with the variables of all its include sites: their types are unioned, and a variable missing
  at some site is possibly undefined. The types are PHPDoc types, as if a `@var` tag declared them: PHP guarantees
  nothing natively about them, so `treatPhpDocTypesAsCertain` applies to them, and an inline `@var` is checked
  against them as against any PHPDoc type (`varTag.type`).
- After an include statement, the variables the included file assigned have the types it left them with when it ran
  with this site's variables (each site gets its own result, as PHP runs the file with them), the include
  expression has the type of the file's `return` (`1` without one), and an include of a file which always ends the
  script (`exit()`, a never-returning call) ends the including code too. A variable the included file only tests
  (`isset($flag)`, `empty()`, `??`) and nobody defined stays undefined, as in PHP.
- The types are computed before the analysis, in PHPStan's main process, and cached under `tmpDir` with what they
  depend on: a run with no change builds nothing, and an edit parses the edited file and recomputes only what it
  affects, also an edit of a class, function or constant a script uses. A new baseline entry, `ignoreErrors`, the error
  format, options PHPStan reads only to report errors and the update of a package neither the scripts nor a type
  extension use rebuild nothing; loading a PHP extension (a profiler) changes the cached types only when a script uses
  one of its functions, classes or constants.
- A cycle of plain includes is reported (`orisai.spaghetti.includeCycle`) and its files are not followed; an
  `include_once`/`require_once` of a file already included on the way there is a no-op whose value is `true`.
- A variable the included file `unset()`s is undefined after the include, or possibly undefined when the file unsets
  it conditionally or maybe runs.
- A PHPDoc at the top of an included file may declare its variables (`/** @var Foo $foo */`). It is the file's
  contract, like the parameter types of a method: inside the file a declared variable has the declared type, and every
  include site has to pass a subtype. A mismatch is reported at the include statement, as PHPStan reports a wrong
  argument at a call: `orisai.spaghetti.includedVariableType` ("Variable $count of included file header.php expects
  int, string given."), `orisai.spaghetti.includedVariableUndefined` where the site does not define a declared
  variable, `orisai.spaghetti.includedVariablePossiblyUndefined` where it may not define it. A variable the header does
  not declare is forwarded with the include sites' type. PHPStan checks the header itself (an unknown class in a tag);
  its check of the header against the native types of the forwarded variables (`varTag.nativeType`) is left out.
- A variable an included file reads unguarded at its top level without declaring it (not in `isset()`, `empty()` or
  the left side of `??`) and does not define itself before the read on any path is a requirement of the file, reported at each include site that does
  not define it: "Included file row.php reads $item, which is not defined here." (`includedVariableUndefined`; "…
  might not be defined here.", `includedVariablePossiblyUndefined`, where the site may not define it), with the line
  of the read in the tip. A file that passes the variable on to a file it includes requires it too, and the gap is
  reported at its own includers. PHPStan's own "Variable $item might not be defined." on that read inside the included
  file is left out, since the include sites are reported instead; in an entry point, an entry script and an included
  file no analysed file reaches it stays. A read of a variable the file defines itself on some paths only is the
  file's own "might not be defined", reported by PHPStan in the file, not at the include sites.
- The header may declare optional inputs: `/** @var-optional bool $requiresLogin */` (or `@phpstan-var-optional`). A
  site that does not define the variable is not reported; a site that does must pass the declared type. Inside the
  file the variable might not be defined: read it guarded or give it a default. After a default at the top level the
  variable is certainly defined with the declared type joined with the default's, in the file and for the includers;
  before it, read guarded, it is `mixed` (a PHPStan limitation, below). With `@var-optional int $x`:

  | Default at the file's top level | `$x` afterwards |
  |---|---|
  | `$x = $x ?? 'd';`, `$x ??= 'd';` | `'d'\|int` |
  | `if (!isset($x)) { $x = 'd'; }`, the same without braces, `if (isset($x) === false) { … }` | `'d'\|int` |
  | `if (isset($x)) { … } else { $x = 'd'; }` | `'d'\|int` |
  | `isset($x) \|\| $x = 'd';`, `isset($x) or $x = 'd';`, `!isset($x) && $x = 'd';` | `'d'\|int` |
  | `$x = isset($x) ? $x : 'd';` | `'d'\|int` |
  | `isset($x) \|\| exit;` | `int` |
  | `if (empty($x)) { $x = 'd'; }`, `$x = $x ?: 'd';` (falsy values are replaced too) | `'d'\|int<min, -1>\|int<1, max>` |
  | `if (!isset($x, $y)) { $x = 'd'; $y = 'e'; }` | `'d'\|int`, `'e'\|int` (each only where the body assigns it) |
  | `if (!array_key_exists('x', get_defined_vars())) { $x = 'd'; }` | `mixed`, possibly undefined (PHPStan does not read it) |
  | after `extract($defaults + get_defined_vars())` | `mixed`, possibly undefined (variables by name are not followed) |

  Any other statement after which PHPStan's scope has the variable certainly defined counts the same way, the values it
  assigns being the defaults; a statement that writes it in another way (by reference, with an operator, in a loop or
  a destructuring) or that may write variables by name (an include, `extract()`, `$$name`) leaves PHPStan's type.
- The header binds the included file too, as PHPStan checks what a method assigns to a by-reference parameter
  (`parameterByRef.type`): an assignment at the file's top level giving a declared variable a type the header does not
  accept is reported there (`orisai.spaghetti.headerVariableAssignType`: "Variable $count declared by the file header
  expects int, string assigned."), since the include sites continue with what the file assigns. Every way of
  assigning counts (`=`, `.=` and the other operators, a write through an offset, `foreach`, `catch`, a destructuring);
  assigning a subtype (narrowing) and `unset()` are fine, assignments in functions, methods and closures the file
  declares are not checked, and a `mixed` value is reported only with `checkExplicitMixed` (or `checkImplicitMixed`),
  as in PHPStan's rules; `treatPhpDocTypesAsCertain` does not change it, as it does not change PHPStan's rule. A file
  nobody includes is not checked: its header is a plain `@var`.
- The header may also declare the file's outputs, after PHPStan's `@param-out`: `/** @phpstan-var-out Foo $foo */` (or
  `@var-out`). At every point where the file goes back to the includer (each `return` and each uncaught `throw` at the
  top level, also a `throw` expression inside a top-level statement such as `$id = $_GET['id'] ?? throw new
  NotFound();`, but not one in a closure or an arrow function, and the end of the file; a path ending with `exit` or a
  never-returning call does not go back, nor a `throw` in a branch PHPStan knows never runs: `$input ?? throw …` once
  `$input` is known not to be null, `if (!is_string($s)) { throw …; }` of a string; a decision only PHPDoc types make
  counts as PHPStan's `treatPhpDocTypesAsCertain` says) a
  declared output must be defined with the declared type, as PHPStan types it there (after `assert()`, an inline
  `@var` or a condition narrowed it): `orisai.spaghetti.headerOutputUndefined`, `headerOutputPossiblyUndefined`,
  `headerOutputType`. A wrong type is reported at the writes that give it ("Variable $title declared as output by the
  file header expects string, string|null given at the end of the file, written here."; at an include whose file
  writes the variable, "… written by included file fill.php on line 2.", naming at most three lines, only those whose
  write gives the part of the type the declaration does not accept, and a write through further includes at its real
  line: "… written by included file inner.php on line 2, through outer.php on line 2."; at a reference binding that
  is the last write, `$alias = &$title`, `static $title` or `global $title`, "… bound here."). The writes are those
  that may be the last before that point: `unset()` ends a write, `??=` may keep the one before, a call that never
  returns ends its path, a branch PHPStan knows never runs writes nothing and a loop it knows runs (`foreach ([1, 2]
  …)`) replaces the write before it. Otherwise the finding is reported where the file goes back when no write explains it; a `mixed` value only with `checkExplicitMixed` (or `checkImplicitMixed`). An output may
  be an input too, with another type: inside the file it starts with the `@var` type. The includer continues with exactly the declared type. Once a
  file declares any output, its outputs are closed: a variable it defines, overwrites or unsets that the header does
  not declare and that the includer then reads is reported at the include (`orisai.spaghetti.undeclaredIncludeOutput`;
  `possiblyUndeclaredIncludeOutput` where the file writes it only on some paths or binds it by reference in a closure,
  `function () use (&$total)`, which writes it only if called), bootstrap include or not. Passing a
  variable to a by-reference parameter counts as a write (`sort($rows)`, a method's `&$into`), with the out type
  PHPStan resolves for the call (`@param-out`, also a conditional or generic one); it is certain only where the callee
  promises the write (a `@param-out`, an internal function's out type such as `preg_match()`'s `$matches`, or a
  function PHPStan models such as `sort()`, `array_push()` or `shuffle()`; not `end()`, `reset()` or `settype()`), otherwise a by-reference argument "may" overwrite the variable. A tag that does not name a type and a variable is reported (`orisai.spaghetti.headerOutputInvalid`), and its
  type is checked as PHPStan checks a `@var` type (`class.notFound`, `varTag.unresolvableType`); in a file nobody
  includes the tags do nothing. `@var-out` and `@var-optional` are read only in the header: anywhere else they are
  reported and ignored (`orisai.spaghetti.outputTagNotInHeader`, `optionalTagNotInHeader`).
- A header variable neither the file nor any file it includes at its top level, transitively, ever reads is reported
  on its tag (`orisai.spaghetti.headerVariableUnused`): the tag can be removed, and while it is there the include
  sites still have to pass the variable. Reading counts at the top level (also in `isset()`, `empty()`, `??`,
  `compact('name')`, a string, a closure's `use` or an arrow function, or passed by reference) and in a function or
  method through `global $x` or `$GLOBALS['x']`; only assigning, `unset()`ting or declaring a variable is not reading
  it, and a file included from a function does not see the top level. A file reading variables by name (`extract()`,
  `$$name`, `get_defined_vars()`, `$GLOBALS` at the top level, `eval`, `call_user_func('extract', …)` where PHP runs it
  in the calling scope, an include whose path is not resolved) reads every variable.
- A variable an include defines that the including code then reads is reported at the include, unless the include is
  a bootstrap include (`orisai.spaghetti.variableDefinedByInclude`: "Variable $filename read after the include is
  defined only by included file export.php."), once per include and variable. It is a weaker finding, a
  hidden output rather than a bug: the variable was not defined before the include (not even on some paths), and the
  code after the include, or a file it includes later in the same scope, reads it before assigning it again. A
  bootstrap include is the first include of the including code (its file's top level, or a function's body) before
  which that code assigns only variables the included file reads (`$requiresLogin = false; require 'init.php';`); the
  option `bootstrapFiles` replaces this criterion with a list of files.
- After an include the extension cannot follow (a path not discoverable, or naming no file), anything may be defined:
  the certain "not defined" findings after it are reported in their weaker tier (`includedVariablePossiblyUndefined`,
  `headerOutputPossiblyUndefined`); type findings stay. In a file declaring outputs, such an include may have written
  each of them: a wrong type where the file goes back to its includer is reported at the writes that give it, the
  include named in the finding's tip ("An include the package cannot follow on line 8 may also have written it."); when
  no write of the file explains the type, at the include ("… given at the end of the file, possibly written by an
  include the package cannot follow.").

## Configuration

```neon
parameters:
	orisai:
		spaghetti:
			# Directory ./ and ../ paths are resolved from; null: the directory of the including file
			workingDirectory: null
			# include_path the scripts run with; null: ['.']
			includePath: null
			# Processes walking the scripts when the types are computed; null: as many as PHPStan's parallel analysis
			# may use (parallel.maximumNumberOfProcesses; auto: the CPU cores, at most 20), 1: only the main process.
			# Forked where PHP can fork, else (without the pcntl and posix extensions, e.g. on Windows) subprocesses
			# booting the configuration, when the build has enough to compute to be worth them
			workers: null
			# Files whose includes are bootstrap includes (relative to the working directory or absolute): a variable
			# they define and the includer reads is not reported; null: the first include of the including code,
			# where that code assigned only variables the included file reads before it
			bootstrapFiles: null
			# Files analysed as entry scripts (accessed directly, starting with no variables) even where something
			# includes them, in addition to the files nobody includes (relative to the working directory or absolute,
			# * and ? as in fnmatch()); null: none
			entryScripts: null
```

## Assumptions

The analysis is only as good as these assumptions hold for your code:

- **Closed scope.** Every include of a file is visible to the analysis. An include whose path cannot be resolved breaks
  this, and is reported.
- **An included file is never accessed directly.** A file with at least one include site is analysed only with the
  variables of its include sites; a file nobody includes is an entry point, starting with no variables. A file that is
  both, included and accessed directly, is listed in `orisai.spaghetti.entryScripts`: it is analysed as an entry point
  and still followed at its include sites.
- **A file with a single include site runs there**, also through `include_once` or `require_once`.
- **The working directory and the include path are fixed.** The working directory is the including file's directory
  (a script requested directly runs in its own directory) unless `orisai.spaghetti.workingDirectory` names it; the
  include path is `.` unless `orisai.spaghetti.includePath` lists it. `chdir()` and `set_include_path()` in the code are
  not followed.

## Known limitations

Those that come from PHPStan itself are written up, with a reproduction and the change that would lift each, in
[docs/internals/phpstan-upstream.md](docs/internals/phpstan-upstream.md), to be raised with PHPStan's developers.

- A variable which is possibly undefined at the top level of a script is `mixed` in PHPStan, whatever its type at the
  include sites, and stays `mixed` (without `null`) after `isset()` or `??`. PHPStan treats any variable defined in
  only some branches at the top level this way. An optional input gets its declared type back after its default.
- `isset($x) || $x = 1;` (and `or`, `!isset($x) && …`) leaves `$x` possibly undefined in PHPStan; for an optional
  input the package recognises it as a default.
- A recursive type (PHPStan's recursive type aliases) crosses an include as its PHPDoc form; an
  anonymous one or a class-local alias that does not read back there becomes `mixed` in the included file or after
  the include.
- `@phpstan-var-out` and `@phpstan-var-optional` are unknown tags to PHPStan; the package drops PHPStan's report of
  them.
- A wrong output type at a `throw` expression is attributed to the writes that reach it, also those of the same
  statement made before it (`($row = fetch()) || throw new NotFound();`, `$a = f() and $b = g() or throw …`, a `match`
  arm, a nested ternary). In a `for` loop's header, a `throw` sees only the writes of its own expression list before
  it.
- The effects of an include used inside an expression (`if ((include 'x.php') === false)`) are not applied, only its
  value; an include statement and an include assigned to a variable (`$config = include 'config.php';`) apply them.
- A reference the included file creates (`$a = &$b;`) gives both variables their types, but does not link them after
  the include.
- An include reached through a called function is not followed from the caller: in
  `function load() { include 'config.php'; } load();` the include runs in `load()`'s own scope, and the caller's
  variables, `_once` state and `global` variables are not passed in or changed by it.
- A helper that includes a path it is given and `extract()`s variables into it is not followed, and its include is
  reported as not discoverable: `function render($file, $vars) { extract($vars); include $file; }`.
- With orisai/phpstan-nette, the fields of a Nette form do not cross an include: an included file sees the form's class,
  so `$form['email']` there is any component and a missing name is not reported; the includer does not see the fields
  the included file adds; after an include of a file that may read or write the form variable (or of one the package
  cannot resolve), a name the form lacks is only possibly missing and its values are open. An include of a file that
  never touches the variable leaves the form as it was: the package tells orisai/phpstan-nette which locals each
  include may reach, from the include graph (a file outside the analysed paths reaches only the variables its header
  names).
