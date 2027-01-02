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

## Configuration

```neon
parameters:
	orisai:
		spaghetti:
			# Directory ./ and ../ paths are resolved from; null: the directory of the including file
			workingDirectory: null
			# include_path the scripts run with; null: ['.']
			includePath: null
			# Files whose includes are bootstrap includes (relative to the working directory or absolute): a variable
			# they define and the includer reads is not reported; null: the first include on its path in the
			# including code, where that code assigned before it only variables the included file reads
			bootstrapFiles: null
			# Files analysed as entry scripts (accessed directly, starting with no variables) even where something
			# includes them, besides the files nobody includes (relative to the working directory or absolute,
			# * and ? as in fnmatch()); null: none
			entryScripts: null
			# Whether what a call does not show may use a variable as a global: a callee not known, a method of an
			# interface or of an object a called function holds, an overridden method, __toString(), calls deeper than
			# four, an include in a called function; true: headerVariableReadsOpaque in place of headerVariableUnused,
			# "might not be defined" in place of "is not defined"
			unseenCallsMayRead: false
```

The types are computed before the analysis, in processes that follow PHPStan's settings for the analysis:

```neon
parameters:
	parallel:
		maximumNumberOfProcesses: 4 # fewer processes use less memory; 1: only the main process
		loadLimit: 0.5 # the part of the CPU cores to use
		processTimeout: 1800.0 # seconds one process may take over one file; PHPStan raises less than 600 to 600
```

Without the pcntl and posix extensions (e.g. on Windows) subprocesses are spawned instead of forks, when there is
enough to compute for them.

Turn on PHPStan's check of `@var` tags, unless phpstan/phpstan-strict-rules is installed, which sets it:

```neon
parameters:
	reportWrongPhpDocTypeInVarTag: true
```

Without it, a wrong inline `@var` above a variable the include sites pass, or one an include defined, is not reported.

## What it does

- **Include paths** built from literal strings, `__DIR__`, `__FILE__`, `dirname()`, constants of a `define()` or
  `const`, class constants (`Paths::Root`, `self::Root`, inherited ones too) and variables holding a few literal strings are followed. A
  relative path is resolved as PHP does: `./` and `../` from the working directory, any other one from the include
  path, then the including file's directory, then the working directory.
- **Conditional includes** (`include $admin ? 'admin.php' : 'user.php';`, a `match` of literal arms, a variable a
  branch, `switch`, `?:` or `??` gave a few literal strings) include one of their targets: each target gets the site's
  variables and the code after the include continues with the join of their results. A path of more than 32 strings
  is not discoverable.
- **Into an included file** go the variables of all its include sites, their types unioned; a variable missing at
  some site is possibly undefined. They are PHPDoc types, as from a `@var` tag: `treatPhpDocTypesAsCertain` applies
  to them and, with `reportWrongPhpDocTypeInVarTag: true`, an inline `@var` is checked against them.
- **After an include** the variables the file assigned or `unset()` have what it left them with for this site's
  variables, the include expression has the type of the file's `return` (`1` without one), and an include of a file
  that always ends the script (`exit()`, a never-returning call) ends the including code too. A variable the file
  only tests (`isset($flag)`, `??`) stays undefined, as in PHP.
  What is known of the properties of an object the file changes, or may change, is forgotten.
- **`include_once`/`require_once`** of a file included on every path before does nothing (`true`); of a file included
  on some paths it maybe runs. A file with a single include site runs there.
- **A file outside the analysed paths** (`scanDirectories`, `vendor/`, an extension PHPStan does not analyse) is followed
  for what it does to the includer's variables, with what it includes itself; nothing is reported in it, and what its
  functions include is not followed. One with a header is described by the header alone: its inputs (`@var`,
  `@orisai-spaghetti-var-optional`) are checked at the include site, its `@orisai-spaghetti-var-out` tags are what the
  includer sees after it, its value is the header's `@return` (`mixed` without one). A variable its code writes but the header does not name is `mixed` after the
  include, and reported when the includer reads it.
- **A file `excludePaths` leaves out** is never followed and its header is ignored: the include is reported, otherwise
  the file is as if it did nothing. It may be broken or huge: only its tokens are looked at, for a use of a header
  variable.
- **An include the extension cannot follow** (not discoverable, or naming no file) may define anything: the "not
  defined" findings after it are reported in their weaker tier (`includedVariablePossiblyUndefined`,
  `headerOutputPossiblyUndefined`). So are the variables an include needs and the declared outputs a function called before may define
  through `global $x`.
- **The types are cached** under `tmpDir`: a run with no change computes nothing, an edit recomputes only what it
  affects (also an edit of a class, function or constant a script uses). A new baseline entry, `ignoreErrors`,
  reporting options or an unrelated package update recompute nothing.
- `--fix` of other rules works in scripts with includes; dead code after an include of a file that ends the script is
  reported.

## The file header

A PHPDoc at the top of an included file is its contract, like the signature of a method:

```php
<?php
/**
 * @var Connection $connection                        an input: every include site must pass it
 * @orisai-spaghetti-var-optional bool $requiresLogin an input a site may leave undefined
 * @orisai-spaghetti-var-out list<Row> $rows          an output: defined with this type wherever the file goes back
 * @throws ConnectionFailed                           what the include may throw
 * @return int                                        the value of the include
 */
```

The header is the first doc block, up to the first statement, with a `@var` or one of the `@orisai-spaghetti-*` tags naming a variable. A licence or a
description before it is fine, and a `@var` for the variable the first statement assigns is not a header.

- **`@var Type $name`**: inside the file the variable has the declared type; every include site must pass a subtype.
  The file's own top-level assignments of the variable must keep the declared type (narrowing and `unset()` are
  fine). A variable the header does not declare is forwarded with the include sites' type.
- **`@orisai-spaghetti-var-optional Type $name`**: a site may leave it undefined; a site that defines it
  must pass the declared type. Read it guarded or give it a default at the top level; after the default it is defined
  with the declared type joined with the default's:

  | Default at the file's top level, with `@orisai-spaghetti-var-optional int $x` | `$x` afterwards |
  |---|---|
  | `$x = $x ?? 'd';`, `$x ??= 'd';`, `$x = isset($x) ? $x : 'd';` | `'d'\|int` |
  | `if (!isset($x)) { $x = 'd'; }`, `if (isset($x)) { … } else { $x = 'd'; }` | `'d'\|int` |
  | `isset($x) \|\| $x = 'd';`, `isset($x) or $x = 'd';`, `!isset($x) && $x = 'd';` | `'d'\|int` |
  | `isset($x) \|\| exit;` | `int` |
  | `if (empty($x)) { $x = 'd'; }`, `$x = $x ?: 'd';` (falsy values are replaced too) | `'d'\|int<min, -1>\|int<1, max>` |
  | `if (!isset($x, $y)) { $x = 'd'; $y = 'e'; }` | `'d'\|int`, `'e'\|int` (each only where the body assigns it) |
  | after `extract($defaults + get_defined_vars())`, `array_key_exists('x', get_defined_vars())` | `mixed`, possibly undefined |

  Any other statement after which PHPStan has the variable certainly defined counts the same way; one that writes it
  by reference, with an operator, in a loop or a destructuring, or that may write variables by name, leaves PHPStan's
  type.
  A default the declared type does not accept (`'d'` above) is reported (`headerVariableAssignType`), as any assignment
  of the variable is.
- **`@orisai-spaghetti-var-out Type $name`**, after PHPStan's `@param-out`: wherever the file goes back to the
  includer (each top-level `return`, each `throw` no top-level `catch` takes, also a `throw` expression such as
  `$id = $_GET['id'] ?? throw new NotFound();`, and the end of the file) the variable must be defined with the
  declared type, as PHPStan types it there (after `assert()`, an inline `@var` or a condition). A path ending in
  `exit`, a never-returning call or a branch PHPStan knows never runs does not go back. The includer continues with
  exactly the declared type. An output may be an input too, with another type: inside the file it starts with the
  `@var` type.
- **`@throws` and `@return`** in the header mean for the include what they mean for a call of a function: a `catch`
  around it that nothing reaches is reported, a checked exception has to be declared by the including function, the value has the
  declared type and code after an include of a file with `@return never` is dead. Without `@throws` anything may be
  thrown, without `@return` the value is computed. PHPStan judges an analysed file by them as a function, with
  your [`exceptions`](https://phpstan.org/blog/bring-your-exceptions-under-control) settings and its own identifiers
  (`throws.unusedType`, `throws.void`, `missingType.checkedException`, `return.type`, `return.missing`, …). A `@throws` at
  the include statement itself is stronger.
- **`@orisai-spaghetti-var-clobbered $name`**, for a file [others include](#files-others-include): the file uses the
  variable for itself, do not count on it afterwards; reading it after the include before writing it again is reported.
  After a file outside the analysed paths, or one that writes by name (`extract()`), it is `mixed` and possibly undefined.
- A file with a header may not change the includer's variables silently: one it overwrites or unsets without declaring
  it, which the includer then reads, is reported. In a loop an include, also the same one, may read on the next pass what
  this one left: initialise the variable in the included file before using it, or declare it. Once it declares any
  output, its outputs are **closed**: a variable it creates is reported too.
- Passing a variable to a by-reference parameter is a write with the out type PHPStan resolves for the call
  (`@param-out`, also a conditional or generic one). It is certain only where the callee promises the write (a
  `@param-out`, an internal function's out type such as `preg_match()`'s `$matches`, or a function PHPStan models such
  as `sort()`, `array_push()`, `shuffle()`; not `end()`, `reset()`, `settype()`).
- The `@orisai-spaghetti-*` tags are read only in the header doc block; in a file
  nobody includes the tags do nothing.

### Files others include

In a library (PHPStan's [`projectType: open`](https://phpstan.org/config-reference), the default) code you do not see may
include your files, and then knows of a file with a header only what the header says. So name every variable such a file
may write, loop variables and temporaries too:

```php
/**
 * @var list<Row> $rows
 * @orisai-spaghetti-var-out int $count
 * @orisai-spaghetti-var-clobbered $row
 */
$count = 0;
foreach ($rows as $row) {
	$count++;
}
```

- A file without a header needs nothing: its code is followed.
- Mark a file only your package includes `@internal`, in its header or in a doc comment of its own before the code. Nothing
  has to be named there, and an include of it from another package is reported.
- In an application set `projectType: closed`: every includer is known, no file needs `@orisai-spaghetti-var-clobbered`.

## Findings

All rules are on at every level. Each identifier is prefixed `orisai.spaghetti.`.

| Identifier | Means | Fix |
|---|---|---|
| `includeNotDiscoverable` | The include path cannot be resolved to specific files ("Path of the included file cannot be resolved to specific files."). | Build the path from literal strings, `__DIR__`, constants or a variable of a few literal strings. |
| `includedFileNotFound` | The path names no file: `include` gives `false` and goes on, `require` ends the script. | Fix the path. |
| `includedFilePossiblyNotFound` | Some of the strings the path may hold name no file. | Fix or remove those strings. |
| `includedFileExcluded` | The included file has PHP code but `excludePaths` leaves it out of the analysis: what it does is not followed. | Remove it from `excludePaths`; its header is ignored. |
| `includedFileNotAnalysed` | The included file is outside the analysed paths and not everything it does is known: it has a header, which alone describes it, cannot be parsed, is larger than 512 KiB, or includes such a file without a header, an excluded one or one whose path cannot be resolved (the message names it). Composer's `autoload.php` is not reported. | Add the file to `paths`, or declare what it gives the includer with a header. |
| `includeCycle` | The file is on a cycle of plain includes; its files are not followed. | Break the cycle, or use `include_once`/`require_once` for the back edge. |
| `includedVariableType` | The include site passes a type the header's `@var` does not accept ("Variable $count of included file header.php expects int, string given."). | Pass the declared type, or widen the header. |
| `includedVariableUndefined` | The site does not define a variable the header declares, or one the included file reads unguarded without defining it itself ("Included file row.php reads $item, which is not defined here."; the tip names the file reading it). | Define the variable before the include, or declare it `@orisai-spaghetti-var-optional` and give it a default. |
| `includedVariablePossiblyUndefined` | The same, where the site may not define it, or something before the include or the read may have: `extract()`, `$$name`, `eval`, an include the extension cannot follow. With `unseenCallsMayRead: true` also a call that does not show what it runs. A write of a known name (`extract(['a' => 1])`, `$name = 'a'; $$name = 1;`) weakens only the findings about that variable. | Define the variable on every path before the include. |
| `headerVariableAssignType` | An assignment at the included file's top level gives a header variable a type the header does not accept ("Variable $count declared by the file header expects int, string assigned."). A `mixed` value only with `checkExplicitMixed`. | Assign the declared type, or widen the header. |
| `headerVariableAssignType`, `headerVariablePossiblyAssignType` | The same by an include: what the included file writes leaves a header variable with a type the header does not accept, reported at the include ("Variable $count declared by the file header expects int, string assigned by included file fill.php."). Possibly: the write is not seen exactly: by a name that is not known, by an include that cannot be resolved, or by a function called there through `global $count`. | Assign the declared type there, declare the variable `@orisai-spaghetti-var-out` with the type it ends with, or widen the header. |
| `headerVariableUnused` | Neither the file nor any file it includes at its top level reads the header variable (a file outside the analysed paths with a header uses what the header declares); a read after the file assigned it on every path does not count. A function called there, up to four calls deep, that names the variable by `global $count` or `$GLOBALS['count']` counts as a read; what a call does not show only with `unseenCallsMayRead`. | Remove the tag, by hand or with [`--fix`](#removing-unused-header-tags); while it is there the include sites still have to pass the variable. |
| `headerVariableReadsOpaque` | No known code reads the header variable, but the file, or one it includes, has an include that cannot be resolved to a file, includes a file that is not followed and may read it (excluded, too large or not parseable, or including a further file in a function), or reads variables by a name that is not known (`$$name`, `compact($names)`, `get_defined_vars()`, `$GLOBALS[$key]`, `eval`; not `extract($row)` or `$$name = …`, which only write, nor a name PHPStan knows, as after `$name = 'title'`). With `unseenCallsMayRead: true` also where a function called there includes a file or uses variables by a name that is not known, or where a call does not show what it runs: a callee not known (`$callback()`, `new $class`, a method of a `mixed`), a method of an interface, an abstract or an overridden one, a method of an object other than `$this` in a called function, an object converted to a string by its `__toString()`, calls deeper than four. Whether the variable is used is not judged. The message names the file of the first such place. | Resolve the include path, add the included file to `paths` or give it a header (an excluded one: remove it from `excludePaths`), name the variable where it is used, or remove the tag if nothing uses the variable there. |
| `headerOutputUndefined`, `headerOutputPossiblyUndefined` | A declared output is (possibly) not defined where the file goes back to its includer. | Define it on every path, or remove the `@orisai-spaghetti-var-out` tag. |
| `headerOutputType` | A declared output has a wrong type where the file goes back, reported at the writes that give it ("… expects string, string\|null given at the end of the file, written here."; "… written by included file fill.php."; "… bound here." for a reference binding). A `mixed` value only with `checkExplicitMixed`. | Assign the declared type, narrow it (`assert()`, a condition), or widen the tag. |
| `includedFileInternal` | The included file is marked `@internal` and belongs to another package. | Use what the package offers instead. |
| `headerWriteUndeclared` | With `projectType: open`, a file with a header, not marked `@internal`, or what it includes may write a variable the header does not name. | Add `@orisai-spaghetti-var-clobbered $name`, or `@orisai-spaghetti-var-out Type $name` when it is for the includer; mark the file `@internal`; or set `projectType: closed`. |
| `headerClobberedUnused` | With `projectType: open`, an `@orisai-spaghetti-var-clobbered` tag for a variable nothing writes, or for a declared output. | Remove the tag. |
| `clobberedTagNotNeeded` | An `@orisai-spaghetti-var-clobbered` tag in an `@internal` file or with `projectType: closed`; it is ignored, every includer is known and the code tells what the file writes. | Remove the tag. |
| `headerOutputInvalid` | An `@orisai-spaghetti-var-out` tag that does not name a type and a variable; its type is checked as a `@var` type (`class.notFound`, `varTag.unresolvableType`). With `projectType: open` also an `@orisai-spaghetti-var-clobbered` tag without a variable. | Write `@orisai-spaghetti-var-out Type $name`, `@orisai-spaghetti-var-clobbered $name`. |
| `outputTagNotInHeader`, `optionalTagNotInHeader`, `clobberedTagNotInHeader` | An `@orisai-spaghetti-var-out`, `@orisai-spaghetti-var-optional` or (with `projectType: open`) `@orisai-spaghetti-var-clobbered` tag outside the file's header doc block; it is ignored. | Move it to the header. |
| `undeclaredIncludeOutput`, `possiblyUndeclaredIncludeOutput` | A file with a header overwrites or unsets a variable of the includer it does not declare or declares as clobbered, or one with declared outputs defines it, and the includer reads it afterwards (possibly: only on some paths, through a by-reference argument the callee does not promise to write, or a closure's `use (&$x)`). | Declare the output, or stop writing the variable. |
| `unknownTag` | An `@orisai-spaghetti-*` tag of an unknown name in an analysed file; it is ignored. | Fix the name. |
| `variableDefinedByInclude` | A variable only the include defines is read after it ("Variable $filename read after the include is defined only by included file export.php."): a hidden output. Not reported at a bootstrap include, the first include on its path in the including code, where that code assigned before it only variables the included file reads, or a file of `bootstrapFiles`; nor for a variable declared as an output by the file defining it, or as an input by each later included file reading it when the including code does not read it itself. | Define the variable before the include, declare it with `@orisai-spaghetti-var-out` in the defining file or `@var` in the included file reading it, or list the file in `bootstrapFiles`. |

An unguarded read of a variable the header does not declare is reported by PHPStan in the included file ("Variable $item
might not be defined.") and, when the file never defines the variable itself, also at each include site that does not
always pass it. When the file defines it itself on some paths, only the file is reported: define the variable on every
path there. Declare it in the header instead to state that the includers pass it: only the sites that do not are
reported then.

### Removing unused header tags

`vendor/bin/phpstan analyse --fix` removes the tags `headerVariableUnused` reports, and the doc block when nothing is
left in it; `--fix-ignored` also those in the baseline. The variable's `@var` (`@phpstan-var`, `@psalm-var`) and
`@orisai-spaghetti-var-optional` tags go together, an `@orisai-spaghetti-var-out` tag stays.

- An import (`use`) only the removed tag needed stays; remove it with your coding standard.
- A tag whose removal could give another finding is reported without a fix, among others where an included file declares
  the variable too, or where the file writes the variable and an including file may read it
  afterwards. Remove it by hand.

## In an editor

PHPStan's editor mode reports what an unsaved edit changes, at the include sites and in the included files too:

```sh
vendor/bin/phpstan analyse --tmp-file /tmp/edit/header.php --instead-of src/header.php
```

- Run the whole analysis once before, its caches are what makes these runs short.
- PHPStan resolves `__DIR__` in the copy from the copy's directory and may report `include.fileNotFound` for a file that
  exists; the extension resolves it from the file's directory.

## Assumptions

The analysis is only as good as these assumptions hold for your code:

- **Closed scope.** Every include of a file is visible to the analysis. An include whose path cannot be resolved breaks
  this, and is reported.
- **An included file is never accessed directly.** A file with at least one include site is analysed only with the
  variables of its include sites; a file nobody includes is an entry point, starting with no variables. List a file
  that is both in `entryScripts`: it is analysed as an entry point and still followed at its include sites.
- **A file with a single include site runs there**, also through `include_once` or `require_once`.
- **The working directory and the include path are fixed**: `workingDirectory` (default the including file's
  directory) and `includePath` (default `.`). `chdir()` and `set_include_path()` are not followed.
- **A variable used by name holds what PHPStan types it as.** `$k = 'y'; echo $$k;` reads `$y`. A name a called
  function changes through `global` is not followed.

## Known limitations

Those that come from PHPStan itself are written up, with a reproduction and the change that would lift each, in
[docs/internals/phpstan-upstream.md](docs/internals/phpstan-upstream.md).

- A variable which is possibly undefined at the top level of a script is `mixed` in PHPStan, whatever its type at the
  include sites, and stays `mixed` (without `null`) after `isset()` or `??`. An optional input has its declared type
  in a guarded read and after its default.
- A recursive type (PHPStan's recursive type aliases) crosses an include as its PHPDoc form; an anonymous one or a
  class-local alias that does not read back there becomes `mixed`.
- A wrong output type at a `throw` expression is attributed to the writes that reach it, also those of the same
  statement made before it (`($row = fetch()) || throw new NotFound();`). In a `for` loop's header, a `throw` sees only
  the writes of its own expression list before it.
- The effects of an include used inside an expression (`if ((include 'x.php') === false)`) are not applied, only its
  value; an include statement and an include assigned to a variable (`$config = include 'config.php';`) apply them.
- A reference the included file creates (`$a = &$b;`) gives both variables their types, but does not link them after
  the include.
- In a `catch` around an include the variables have their values from before it, not what the file wrote before it threw.
- Static properties and `$GLOBALS['x']` an included file writes keep their types in the including code, as after a call.
- PHP runs a file included from a method inside the class, PHPStan analyses it outside: `self::`, `static::` and private
  or protected members in it are reported. Ignore the identifiers for such files:

  ```neon
  parameters:
  	ignoreErrors:
  		-
  			identifiers:
  				- outOfClass.parent
  				- outOfClass.self
  				- outOfClass.static
  				- method.private
  				- property.private
  				# also .protected, and the same of classConstant, staticMethod and staticProperty
  			paths: [templates/*]
  ```
- An include reached through a called function is not followed from the caller: in
  `function load() { include 'config.php'; } load();` the include runs in `load()`'s own scope, and the caller's
  variables, `_once` state and `global` variables are not passed in or changed by it.
- A called function that changes the type of a global of the page (`function reset() { global $x; $x = null; }`) or unsets
  it is not seen: PHPStan, and with it the include after the call, goes on with the type from before.
- A helper that includes a path it is given and `extract()`s variables into it is reported as not discoverable:
  `function render($file, $vars) { extract($vars); include $file; }`.
- With orisai/phpstan-nette, the fields of a Nette form do not cross an include: an included file sees the form's
  class, the includer does not see the fields the included file adds, and after an include of a file that may touch
  the form variable a name the form lacks is only possibly missing. An include of a file that never touches the
  variable leaves the form as it was.

## Development

The maintainer documentation is in [docs/internals](docs/internals/README.md).
