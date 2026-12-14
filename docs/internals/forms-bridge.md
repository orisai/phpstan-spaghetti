Maintainer documentation; the user-facing guide is ../../README.md.

# Forms across includes

How orisai/phpstan-nette's forms domain sees a form built in one file and used in a file it includes, and the design of
a bridge between the two packages. The first step (the exposure narrowed to what an include may reach) is built; the
second (the trace running an included file in the including frame) is open
([follow-ups.md](follow-ups.md#forms-across-includes)). The rules the design follows are in
[design.md](design.md#traced-facts-across-includes).

## What is reported today

Measured with both extensions loaded (`Integration\CombinedExtensionsTest`, fixtures `Fixtures/Combined/legacy/forms/`,
every profile) against what PHP does (`Unit\Behaviour\FormIncludeBehaviourTest`, nette/forms 3.1, 3.2 and 3.3 on PHP 7.4
and 8.4). `testFormsAcrossIncludes` pins every finding of the fixtures; each `testGap…` method pins the findings of one
gap, so a fix flips exact assertions.

| Scenario (fixture) | PHP | Reported |
|---|---|---|
| included file reads a field the includer added: `$form['email']` (`built/handler.php`, `service/render.php`, `function/`, `once/`, `conditional/`, `early/`) | the control (`TextInput`) | `$form` is `Nette\Forms\Form` (this package forwards the class), the read is `IComponent`, `dumpComponent()` the bare class |
| included file reads a name the includer's form lacks: `$form['nope']`, and `$form['later']` read before the includer adds it (`early/`) | `Nette\InvalidArgumentException` | `IComponent`, nothing reported |
| included file reads the values: `$form->getValues()`, `->email` (`built/`, `service/`) | `ArrayHash` of the includer's fields | bare `ArrayHash`, `mixed` |
| included file adds a field and reads it: `$form->addText('late'); $form['late']` | `TextInput` | `TextInput` (the add is visible on the same receiver) |
| includer reads what the included file added: `$form['late']` after the include (`built/`, `function/`, `once/`) | `TextInput` | `IComponent` and `possiblyNoSuchComponent` |
| the same after a conditional include (`conditional/`) | present on some paths | `IComponent` and `possiblyNoSuchComponent` (the finding is right, the type is not) |
| includer reads its own field after the include: `$form['email']` (`built/`, `service/`, `conditional/`, `early/`, `unrelated/`) | `TextInput` | `TextInput` |
| includer reads a name nobody adds after an include of a file reaching `$form` (`built/`) | exception | `IComponent` and `possiblyNoSuchComponent` (certain without the include) |
| includer reads the values after an include of a file reaching `$form` (`built/`) | `ArrayHash{email}` | `ArrayHash{email: string, ...<mixed>}` (open) |
| the same after an include of a file that never touches `$form` (`unrelated/`) | exception, `ArrayHash{email}` | `noSuchComponent`, `ArrayHash{email: string}` (closed) |
| form from a factory service, the factory from an included bootstrap (`service/`) | the factory's form | traced: `TextInput`, `Checkbox`, the whole shape; this package types `$factory` from the bootstrap and the trace asks the scope for it |
| file included by two scripts building different forms (`shared/`) | each includer's form | `IComponent` for both names |
| a repeated plain include of a file adding a field (behaviour test only) | `Nette\InvalidStateException` on the second add | not modelled |

Why. This package forwards a variable's PHPStan type into the included file. The form's shape is no PHPStan type: a
`FormShapeType` (`Nette\Forms\Form{email: string, …}`) does not read back from its description, so it travels as the
class (`Summary\TypeDescriptions` generalizes it). The forms domain answers a read of a local from the trace of the
read's own body (`FormShapes::script(file, variable, at)`): the included file's top level never assigns `$form`, so the
trace holds no form there and the read falls back to the adds visible on the receiver, else `IComponent`; nothing is
judged. In the includer, the trace treats an include the resolver gives no answer for, or one whose answer names the
local, as a statement reaching it (`Summary\ScopeAccess`): each object such a local holds is handed to the hooks'
`exposed()`, and the component tree opens it (`unfollowed_call`). Known names keep their class; every other name
becomes possible, the values open. Without this package the included file sees `$form` as `mixed` and possibly
undefined (28 `variable.undefined` and a `mixed` finding per use in the fixtures).

## Where the pattern occurs

In legacy applications using nette/forms, an included file reading or extending a form it does not assign is rare; the
common case is an includer reading its form after including a template or page part that never mentions the form. The
first step closes exactly that case: such an include leaves the form closed, so a name absent from the builder is
`noSuchComponent` and `getValues()` is closed. Forms passed across includes in legacy code are often custom classes,
not nette/forms; there the bridge's value depends on the trace knowing those classes (a model or a tracing domain of
their own). The mechanism (the include hook, the join, the requirements checked at the sites) is neutral; only the
domain consuming it differs.

## Design

The packages do not depend on each other's internals: the hook lives in the neutral tracing core (orisai/phpstan-trace),
this package implements it from its include graph in `OriPhpstan\Spaghetti\Seam\`, and the forms domain
(orisai/phpstan-nette) consumes the trace.

### The options

**(A) The trace follows an include as code run in the including scope.** What PHP does, and this package's include
model ([design.md](design.md#include-model)). The composer, at an include statement whose targets the hook resolves,
runs each target's top level (`MethodSummaries::scriptNode()`) in a frame sharing the including frame's locals, then
goes on with the paths it leaves. Every core construct carries over:

- a conditional include is an include in a branch arm: the arm runs it, the join makes its adds maybe;
- an include in a loop runs zero or more times as the loop body does;
- `_once`: a path variable per file (`\0included\0<file>`, a `PathState` variable, which keeps paths apart), set after
  any include of the file; a `_once` site of a set flag is a no-op, of an unset one runs, which is this package's
  `IncludeRuns` on the trace's own paths;
- several targets (a variable holding a few literal paths): one arm per target, joined;
- `return` in the target: its paths go on after the include; `exit`, `throw` and a domain's abort: the includer's exits;
- a cycle: the plain cycles this package reports and skips are left out; a target already on the trace's include stack
  is not entered again; both fall back to the exposure;
- an unresolved path, a target outside the first-party paths, an include inside an expression other than a statement
  or an assignment, a spent budget: the exposure (`exposedScope()`, the locals the answer names, or every local);
- an include in a function or method: the frame is that body's, so its locals and `$this` are shared, as PHP does.

The includer's reads after the include are then exact per site, as this package's exits are per site. The included
file's own reads need one answer, since PHPStan analyses the file once: the join over the traces that run it (C).

**(B) Per including site**: the included file traced once per site with that site's traced state, like this package's
context-sensitive walks. For the includer this is what (A) gives without a second mechanism; for the included file it
gives one answer per site, of which PHPStan's single analysis of the file can only use the join. Not a design of its own.

**(C) The join over the includers.** The included file's answer is what every trace running it holds at each read,
joined, as a non-private method's form parameter takes the join of its callers. Unlike a public method's callers, every
includer is known under this package's closed-scope assumption, so the join is not opened for unknown includers.

**The design: (A) for the includer, (C) for the included file**, which is one mechanism: the traces that inline the
file are observed at the file's positions. The [prototype](#prototype) shows it.

### How it fits the include model

- An include runs in the including scope (A literally); exits are per include site (inlining is per site); the entry
  PHPStan analyses an include-only file with stays the union over its sites (C).
- The header is the included file's contract, and it declares the form's class only: there is no PHPDoc syntax for a
  form's shape (the forms domain's `@form-*` tags describe controls and methods, not a variable), and none is planned,
  not even for a file the analysis sees no includer of. The shape flows across the include whatever the header
  declares, as a method parameter declared `Form $form` takes its callers' shapes.
- (C) gives the included file's reads their types only. What an included file reads unguarded, on a path where the name
  must exist, is its requirement, checked at each include site against the site's form ("Form component 'email' read by
  included file shared/fields.php does not exist." at the site whose form lacks it, "… may not exist." where the site's
  form possibly lacks it). A guarded read (`if (!isset($form['email'])) { $form->addText('email'); }`) requires nothing,
  so nothing is reported anywhere. The included file is never reported for what an includer passes: with the join alone
  one bad includer would put a `possiblyNoSuchComponent` on the shared file.
- A certain finding in an included file needs every path of every trace running it to lack the name, which holds under
  the closed-scope assumption. While the project has an include this package reports as not discoverable that could
  reach the file, such a finding is reported as possible.
- Dynamic access is unchanged.

### What it needs from the sibling

**Built: the include resolver.** The core's `Includes\IncludeResolver` (`resolve(IncludeSite): ?IncludeAnswer`,
`fingerprint()`, found by the DI tag `orisai.trace.includeResolver`) answers per site, identified by file and byte
offset: the targets (null: not resolved, the site exposes the scope; `[]`: none exists, `include` gives `false`), the
locals the targets may read or write (null: any), and the files the answer depends on. An include not inlined but with
known variables exposes only those locals (and `$this` when the answer names it), with the reach an opaque call gives a
handed value. `Seam\IncludeResolver` implements it
([architecture.md](architecture.md#the-seam-to-orisaiphpstan-nette)); without a resolver the core behaves as if every
include reached every local. The core's own suites stay green without this package; its tests of the hook use a
fixture resolver.

**Open: the roots of a file.** For (C) the forms domain needs, per file, the bodies whose traces run it: for each
include site its enclosing body (the file with `null` for its top level, or a function, as `functionLocal()` names it);
a site at the top level of an include-only file is replaced by that file's roots. `[]`: an entry point; null: not
known. The roots and what they reach go into what the stored answers depend on (the forms domain records it as a
contributor fingerprint, `Forms\Cache\FingerprintValidator`, the `\0fingerprint` keys of `DependencyRecorder`), so a
new includer, a removed one or a changed read set re-validates the stored answers and, through `FormsValueExtension`,
re-analyses the readers.

Where it hooks in:

1. `Composer::program()`, the `Leaf` branch, before `exposedScope()`: an include statement (`Expression` or `Assign` of
   an `Include_`) with resolved first-party targets runs each target's program (`$this->summaries->of(scriptNode)
   ->getProgram()`) in `$frame->including($target, $node)`, its `RETURN` paths joining `NEXT`, its other exits
   absorbed; the target's file is added to `$this->readFiles`; the observer is told the inlined frame was left
   (`PathObserver::left()`), or reads of an assignment target and `getValues()` in the included file have no answer.
2. `Frame::including(string $file, Function_ $node): self`: a clone with the target's file, standing and node and the
   including frame's activation (so the locals, `$this` and the bound parameters are shared).
3. `TracedFormShapes::computeScript()` (and `computeFunction()` for a body a root names): where the roots are not
   empty, the file's positions (`BodyPositions` of the file) are observed over a trace of each root, with one hooks
   instance, and `positionAnswers()` projects the join; null roots open the answer (`UNRESOLVED_ORIGIN`); the
   dependencies are the read files of every root's trace and the roots' fingerprint.

This package answers the roots from its include graph (`getSitesOf()` reversed, the no-op, cycle and unfollowed sites
left out), persisted in `Includes\IncludeReach` with the other answers so a worker answers from the summaries it loads.
Missing: the enclosing body of a site (`IncludeSite` records only `inFunction`; the facts would record the function or
method name).

### Cost

Warm runs read persisted answers only: every answer is stored with the files its traces read and the fingerprint. Cold:
a script whose form-typed local is read is traced once per process, and its trace then runs the statements of the files
it includes (templates of mostly `echo` statements, entering only calls handed a traced value; bounded by
`Composer::MAX_BODY_ENTRIES`). An included file's answer traces each of its roots, asked only where the file reads a
form-typed local, so a shared template that never reads a form is never traced for its includers. Not measured; the
measurement belongs to the implementation.

### Prototype

A prototype of step 2 (not kept: the core's `src/` loaded over the installed one) with three changes:
`Frame::including()`, an inlining branch in `Composer::program()` resolving only `__DIR__ . '/x.php'`, and
`TracedFormShapes::computeScript()` tracing the scripts of the same directory that name the file. On the fixtures:

| Read | Today | Prototype |
|---|---|---|
| `built/handler.php` `$form['email']`, `$form` | `IComponent`, `Form` | `TextInput`, `Form{email: string}` |
| `built/handler.php` `$form['nope']` | `IComponent`, nothing | `*ERROR*`, `noSuchComponent` |
| `early/handler.php` `$form['later']` (added after the include) | `IComponent`, nothing | `*ERROR*`, `noSuchComponent` |
| `service/render.php` `$form['email']`, `['agree']`, `['nope']` | `IComponent` ×3 | `TextInput`, `Checkbox`, `noSuchComponent` |
| `function/`, `once/` main `$form['late']`/`['once']` after the include | `IComponent`, `possiblyNoSuchComponent` | `TextInput` |
| `conditional/main.php` `$form['extra']` | `IComponent`, `possiblyNoSuchComponent` | `TextInput`, `possiblyNoSuchComponent` |
| `shared/fields.php` `$form['email']`, `['age']` | `IComponent` ×2 | `TextInput` and `possiblyNoSuchComponent`; `age` `noSuchComponent` (PHP throws at `email` for the second includer, so only the first one's path reaches `age`) |
| `built/handler.php` `getValues()`, `service/render.php` `$values` | bare `ArrayHash`, `mixed` | the same (the inlined frame is never left, item 1 above) |

A read of a name certainly missing throws in the trace as in PHP, so the paths end there: `built/main.php` and
`service/main.php` have no answer after including a handler reading `$form['nope']` (bare `Form`, `IComponent`), and
`$form['once']` read twice by `include_once` is not checked (the prototype runs `_once` as a plain include).

## Test plan

1. **The exposure narrowed to what the targets may read** (targets and variables, no inlining), built: an include of a
   file that never mentions the form leaves it closed. Pinned by `Unit\Seam\IncludeResolverTest` and by the
   `unrelated/` scenario of `CombinedExtensionsTest`.
2. **Inlining for the includer and the join for the included file** (the roots, `Frame::including()`, `_once` flags,
   the observer's `left()`), open. Flips `testGapAnIncludedFileReadsTheIncludersFieldsAsBareComponents`,
   `…ReadsANameTheIncludersFormLacksSilently`, `…ReadsTheIncludersValuesUntyped`,
   `testGapTheIncluderDoesNotSeeWhatTheIncludedFileAdded` and the rest of `testGapAnIncludeOpensTheIncludersForm`.
   Before flipping, move each read of a name certainly missing (`built/handler.php` and `service/render.php`
   `$form['nope']`) into a fixture of its own or last, so the includers' reads after the include keep their answers.
   New fixtures: a repeated plain include adding a field (PHP throws), `include_once` twice with a read in between, a
   handler included from a method (`$this`), a target with `return`, `exit` in a target, a cycle through `_once`, an
   unresolved path (exposure as today), several targets of a variable path, an includer whose form lacks a name an
   included file requires (the finding at its include site), a guarded read, and an unresolved include reaching a file
   with a certain finding (reported as possible).
