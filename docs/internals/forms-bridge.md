Maintainer documentation; the user-facing guide is ../../README.md.

# Forms across includes

The owner asked (2026-11-28): "are e.g. forms created in main file and handled in included file understood? Now that we
have also phpstan-spaghetti". This note records what both extensions give today, how common the pattern is in the
reference application, and the design of a bridge. Its first step is built (2026-11-28, [below](#first-step-and-test-plan));
the owner's answers to the decisions it needs are at the end.

## What is reported today

Measured with both extensions loaded (`Integration\CombinedExtensionsTest`, fixtures `Fixtures/Combined/legacy/forms/`,
every profile) against what PHP does (`Unit\Behaviour\FormIncludeBehaviourTest`, nette/forms 3.1, 3.2 and 3.3 on PHP 7.4
and 8.4). `testFormsAcrossIncludes` pins every finding of the fixtures; each `testGap…` method pins the findings of one
gap, so a fix flips exact assertions.

| Scenario (fixture) | PHP | Reported today |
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
| the same after an include of a file that never touches `$form` (`unrelated/`, since the first step) | exception, `ArrayHash{email}` | `noSuchComponent`, `ArrayHash{email: string}` (closed) |
| form from a factory service, the factory from an included bootstrap (`service/`) | the factory's form | traced: `TextInput`, `Checkbox`, the whole shape; this package types `$factory` from the bootstrap and the trace asks the scope for it |
| file included by two scripts building different forms (`shared/`) | each includer's form | `IComponent` for both names |
| a repeated plain include of a file adding a field (behaviour test only) | `Nette\InvalidStateException` on the second add | not modelled |

Why. This package forwards a variable's PHPStan type into the included file. The form's shape is no PHPStan type: a
`FormShapeType` (`Nette\Forms\Form{email: string, …}`) does not read back from its description, so it travels as the
class (`Summary\TypeDescriptions` generalizes it). The sibling answers a read of a local from the trace of the read's
own body (`FormShapes::script(file, variable, at)`): the included file's top level never assigns `$form`, so the trace
holds no form there and the read falls back to the adds visible on the receiver, else `IComponent`; nothing is judged.
In the includer, the trace treats an `include` as a statement reaching every local (`Tracing\Summary\ScopeAccess`): each
object a local holds is handed to the hooks' `exposed()`, and the component tree opens it (`unfollowed_call`). Known
names keep their class; every other name becomes possible, the values open. Without this package the included file sees
`$form` as `mixed` and possibly undefined (28 `variable.undefined` and a `mixed` finding per use in the fixtures).

## How common it is in the reference application

Counted on 2026-11-28 over `content/`, `template/`, `index.php` and `maintenance.php` of the reference application
(`scanDirectories` `app/`, `libs/` and the vendor packages `nette`, `latte`, `dibi`, `tracy`, `kdyby`, `nextras`;
`phpVersion` 70400), with this package's own summaries and include graph (the build run standalone, 9.5 s cold with
20 workers) and a syntax pass over the scripts. The script and its tables are kept in the round's scratch directory
(`sp12/count`), not in the repository.

- (i) Scripts building or obtaining a form at their top level: 31 forms in 24 files (`new` of a form class 5, a
  factory's `createForNonApp()`, `createForApp()`, `create()` or `createForm()` 26) and 4 containers held in a variable
  from `addContainer()`.
- (ii) An included file reading a form variable it does not assign: **0**. No include-only file has a forms container
  among its entry variables (the union of what every include site passes for the names the file mentions); the only
  entry variable of a `*Form` class is an `ArrayAccess` entity (`Marketvision\RegistrationTestForm`).
- (iii) An included file adding to a form that arrives through an include: **0**.
- (iv) An include after a form is built whose target mentions the form variable: **0** (5 hits were a data grid
  facade, not a form).
- (v) Reads of a form after an include that follows its build, the target never mentioning the form: **117 reads in 6
  files** (`user_show.php` 62 after `template/user_status_holder.php`, `category_show.php` 25, `project_show.php` 14
  after a static `.html`, `groups_import.php` 10, `user_list.php` 4, `form_edit.php` 2). Each is judged against the
  form the include opened.
- Includes inside functions: none in these scripts.

The baseline (`tests/phpstan.baseline.php`, 10,560 entries) holds 18 entries (21 findings) of the kinds a bridge could
touch on these 24 files: `possiblyNoSuchComponent` and `possiblyMissingValue` in `copy_project.php` (4 entries) and
`user_show.php` (3), fields added under a condition, not across an include; `IComponent` in `overview.php` (2, a computed
name), `user_import.php` (8, replicator rows) and `user_info_show.php` (1, a factory the trace does not follow). Their
other form entries are value types (`possiblyWriteWiderThanRead`, `writeUnknownValues`) and `mixed` of non-form
variables. **None would be removed by a bridge.**
What a bridge changes there are the 117 reads of (v): a name absent from the builder would be `noSuchComponent` instead
of possibly missing, and `getValues()` there would be closed. The pattern the owner asked about does not occur in the
application today with nette/forms; the include opening the includer's form does.

The owner noted (2026-11-28) that the forms his application passes across includes are custom legacy form code, not
nette/forms, which is why the counts above find none: there the bridge's value depends on the trace knowing those
classes (a model or a tracing domain of their own), not on nette/forms. The mechanism (the include hook, the join, the
requirements checked at the sites) is neutral; only the domain consuming it would differ.

## Design

The sibling must not depend on this package; this package reaches the sibling only through `OriPhpstan\Spaghetti\Seam\`.
So the sibling's neutral tracing core gets a hook, and this package implements it from its include graph.

### The options

**(A) The trace follows an include as code run in the including scope.** What PHP does, and this package's first ruling
("An include runs in the including scope"). The composer, at an include statement whose targets the hook resolves, runs
each target's top level (`MethodSummaries::scriptNode()`) in a frame sharing the including frame's locals, then goes on
with the paths it leaves. Every core construct carries over:

- a conditional include is an include in a branch arm: the arm runs it, the join makes its adds maybe;
- an include in a loop runs zero or more times as the loop body does;
- `_once`: a path variable per file (`\0included\0<file>`, a `PathState` variable, which keeps paths apart), set after
  any include of the file; a `_once` site of a set flag is a no-op, of an unset one runs, which is this package's
  `IncludeRuns` on the trace's own paths;
- several targets (a variable holding a few literal paths): one arm per target, joined;
- `return` in the target: its paths go on after the include; `exit`, `throw` and a domain's abort: the includer's exits;
- a cycle: the hook's plain cycles are left out (this package reports and skips them); a target already on the trace's
  include stack is not entered again; both fall back to today's exposure;
- an unresolved path, a target outside the first-party paths, an include inside an expression other than a statement
  or an assignment, a spent budget: today's exposure (`exposedScope()`, every local opened);
- an include in a function or method: the frame is that body's, so its locals and `$this` are shared, as PHP does.

The includer's reads after the include are then exact per site (what this package calls per-site exits). The included
file's own reads need one answer, since PHPStan analyses the file once: the join over the traces that run it (C below).

**(B) Per including site**: the included file traced once per site with that site's traced state, like this package's
context-sensitive walks. For the includer this is what (A) gives without a second mechanism; for the included file it
gives one answer per site, of which PHPStan's single analysis of the file can only use the join. Not a design of its own.

**(C) The join over the includers.** The included file's answer is what every trace running it holds at each read, joined,
as "a non-private method's form parameter takes the join of its callers". Unlike a public method's callers, every
includer is known under this package's closed-scope assumption, so the join is not opened for unknown includers.

**Recommended: (A) for the includer, (C) for the included file**, which is one mechanism: the traces that inline the
file are observed at the file's positions. The prototype below shows it. Per the owner's answers
([below](#answered-questions)), (C) gives the included file's reads their types only; a name an included file requires
and one includer's form lacks is reported at that includer's include site, not in the included file.

### Against the rulings

- This package: "An include runs in the including scope" (A literally); "Exits are per include site" (inlining is per
  site); "the entry PHPStan analyses an include-only file with stays the union over its sites" (C).
- "The header is the included file's contract": a header declares the class only. The sibling has no PHPDoc syntax for a
  form's shape (its `@form-*` tags describe controls and methods, not a variable), so a header cannot declare one. A
  method parameter declared `Form $form` still takes its callers' shapes in the sibling; the same here keeps the class as
  the contract and lets the shape flow (answer 3: it flows).
- "A mismatch is reported at the include site": with (C) alone, a name one includer's form lacks is
  `possiblyNoSuchComponent` in the shared file, a finding one bad includer puts on it (answer 1: the requirement is
  checked at the include sites instead).
- The sibling's closed shapes and "a certain finding is never wrong": a certain finding in an included file needs every
  path of every trace running it to lack the name, which holds under the closed-scope assumption; an unresolved include
  anywhere breaks that assumption, as it breaks this package's typing (answer 2: downgraded to possible).
- Dynamic access is unchanged.

### What it needs from the sibling

A neutral interface in its tracing core, for example `OriPhpstan\Nette\Tracing\Compose\IncludeResolver`:

```php
interface IncludeResolver
{
	/** @return list<string>|null */
	public function targets(string $file, Include_ $include): ?array;

	/** @return list<string>|null */
	public function reads(string $file, Include_ $include): ?array;

	/** @return list<array{string, string|null}>|null */
	public function roots(string $file): ?array;

	public function fingerprint(string $file): string;
}
```

- `targets()`: the files the include may run (null: not resolved, the site exposes the scope as today; `[]`: none
  exists, `include` gives `false`).
- `reads()`: the local names the targets may reach, transitively over their top-level includes (null: by name).
- `roots()`: the bodies whose traces run the file: for each include site its enclosing body (the file with `null` for
  its top level, or a function, as `functionLocal()` names it); a site at the top level of an include-only file is
  replaced by that file's roots. `[]`: an entry point; null: not known.
- `fingerprint()`: a digest of what the other methods answer for the file and for the files its roots reach, recorded
  as a contributor fingerprint (`Forms\Cache\FingerprintValidator`, the `\0fingerprint` keys of `DependencyRecorder`),
  so that a new includer, a removed one or a changed read set re-validates the stored answers and, through
  `FormsValueExtension`, re-analyses the readers.

The default implementation answers null, `[]` and a constant: today's behaviour. The resolver is found by a DI tag
(`orisai.nette.tracing.includeResolver`), so the sibling needs no service of this package.

Where it hooks in:

1. `Composer::program()`, the `Leaf` branch, before `exposedScope()`: an include statement (`Expression` or `Assign` of
   an `Include_`) with resolved first-party targets runs each target's program (`$this->summaries->of(scriptNode)
   ->getProgram()`) in `$frame->including($target, $node)`, its `RETURN` paths joining `NEXT`, its other exits
   absorbed; the target's file is added to `$this->readFiles`; the observer is told the inlined frame was left
   (`PathObserver::left()`), or reads of an assignment target and `getValues()` in the included file have no answer
   (the prototype shows it). An include not inlined but with known `reads()` exposes only those locals (and `$this` when
   the targets mention it), with the reach an opaque call gives a handed value.
2. `Frame::including(string $file, Function_ $node): self`: a clone with the target's file, standing and node and the
   including frame's activation (so the locals, `$this` and the bound parameters are shared).
3. `TracedFormShapes::computeScript()` (and `computeFunction()` for a body a root names): where `roots()` is not empty,
   the file's positions (`BodyPositions` of the file) are observed over a trace of each root, with one hooks instance,
   and `positionAnswers()` projects the join; null roots open the answer (`UNRESOLVED_ORIGIN`); the dependencies are
   the read files of every root's trace and the fingerprint.

This package implements it in `Seam\` (one more class naming `OriPhpstan\Nette\`, `Architecture\SeamTest`) from what it
has: the include graph (targets per site, `getSitesOf()` reversed for the roots, the no-op, cycle and unfollowed
sites), the read sets of `Includes\SourceFacts` and the graph's digest. Missing: the enclosing body of a site
(`IncludeSite` has only `inFunction`; the facts would record the function or method name), and the graph in the
analysis workers without the walks (it needs only the facts and the constant table, both cached, so the resolver builds
it lazily and does not wait for the summaries; the sibling may ask during this package's own walks, which already
re-enter the sibling's trace through `ScopeValueTyper`).

### Cost

Warm runs read persisted answers only: every answer is stored with the files its traces read and the fingerprint, as
now. Cold: a script whose form-typed local is read is traced once per process as now, and its trace now runs the
statements of the files it includes (templates of mostly `echo` statements, entering only calls handed a traced value;
bounded by `Composer::MAX_BODY_ENTRIES`). An included file's answer traces each of its roots, asked only where the file
reads a form-typed local: in the reference application no included file does, so `template/header.php`'s 41 includers
would never be traced for it. Not measured; the measurement belongs to the implementation.

### Feasibility, prototype

A throwaway copy of the sibling's `src/` (in the round's scratch directory, loaded over the installed one through the
Composer class loader, `--debug`) with three changes: `Frame::including()`, an inlining branch in `Composer::program()`
resolving only `__DIR__ . '/x.php'`, and `TracedFormShapes::computeScript()` tracing the scripts of the same directory
that name the file. On the fixtures:

| Read | Today | Prototype |
|---|---|---|
| `built/handler.php` `$form['email']`, `$form` | `IComponent`, `Form` | `TextInput`, `Form{email: string}` |
| `built/handler.php` `$form['nope']` | `IComponent`, nothing | `*ERROR*`, `noSuchComponent` |
| `early/handler.php` `$form['later']` (added after the include) | `IComponent`, nothing | `*ERROR*`, `noSuchComponent` |
| `service/render.php` `$form['email']`, `['agree']`, `['nope']` | `IComponent` ×3 | `TextInput`, `Checkbox`, `noSuchComponent` |
| `function/`, `once/` main `$form['late']`/`['once']` after the include | `IComponent`, `possiblyNoSuchComponent` | `TextInput` |
| `conditional/main.php` `$form['extra']` | `IComponent`, `possiblyNoSuchComponent` | `TextInput`, `possiblyNoSuchComponent` |
| `shared/fields.php` `$form['email']`, `['age']` | `IComponent` ×2 | `TextInput` and `possiblyNoSuchComponent`; `age` `noSuchComponent` (PHP throws at `email` for the second includer, so only the first one's path reaches `age`) |
| `unrelated/main.php` `getValues()`, `$form['nope']` | open values, `possiblyNoSuchComponent` | `ArrayHash{email: string}`, `noSuchComponent` |
| `built/handler.php` `getValues()`, `service/render.php` `$values` | bare `ArrayHash`, `mixed` | the same (the inlined frame is never left, item 1 above) |

A read of a name certainly missing throws in the trace as in PHP, so the paths end there: `built/main.php` and
`service/main.php` have no answer after including a handler reading `$form['nope']` (bare `Form`, `IComponent`), and
`$form['once']` read twice by `include_once` is not checked yet (the prototype runs `_once` as a plain include).

### First step and test plan

1. **The exposure narrowed to what the targets may read** (`targets()` and `reads()` only, no inlining): an include of
   a file that never mentions the form leaves it closed. This alone is everything the reference application has: the
   117 reads of (v). Flips `testGapAnIncludeOpensTheIncludersForm` for `unrelated/`. **Built** 2026-11-28: the sibling's
   contract (`Tracing\Includes\IncludeResolver`, its commit `5725c957`: per site a file and byte offset, the answer
   targets, variables read or written, dependencies, and a fingerprint) is implemented by `Seam\IncludeResolver`
   ([architecture.md](architecture.md#the-seam-to-orisaiphpstan-nette)); the `unrelated/` expectations flipped.
   Recounted over the reference application with the standalone build (scratch `sp14/count`): the 117 reads follow
   14 include sites (`template/user_status_holder.php` at 4 sites, `content/form_edit_javascript.php` at 1, 9 static
   `.html` files of `project_show.php`), every one answered with a bounded set without the form variable (6 names for
   `user_status_holder.php`, 31 for `form_edit_javascript.php`, none for the `.html` files, which are outside the
   analysed paths): no include there exposes the form any more, so all 117 reads are judged against the closed form.
2. **Inlining for the includer and the join for the included file** (the hook complete, `Frame::including()`, `_once`
   flags, the observer's `left()`). Flips `testGapAnIncludedFileReadsTheIncludersFieldsAsBareComponents`,
   `…ReadsANameTheIncludersFormLacksSilently`, `…ReadsTheIncludersValuesUntyped`,
   `testGapTheIncluderDoesNotSeeWhatTheIncludedFileAdded` and the rest of `testGapAnIncludeOpensTheIncludersForm`.
   Before flipping, move each read of a name certainly missing (`built/handler.php` and `service/render.php`
   `$form['nope']`) into a fixture of its own or last, so the includers' reads after the include keep their answers.
   New fixtures: a repeated plain include adding a field (PHP throws), `include_once` twice with a read in between, a
   handler included from a method (`$this`), a target with `return`, `exit` in a target, a cycle through `_once`, an
   unresolved path (exposure as today), several targets of a variable path.

The sibling's own suites must stay green with the default resolver; its tests of the hook use a fixture resolver, not
this package.

## Answered questions

Asked 2026-11-28, answered by the owner the same day; the rulings are in
[design-rulings.md](design-rulings.md#traced-facts-across-includes).

1. **Where does a form mismatch of one includer show?** `shared/first.php` builds `email`, `shared/second.php` builds
   `age`, both include `shared/fields.php`, which reads `$form['email']`. With the join alone it would be
   `possiblyNoSuchComponent` in `fields.php`, one finding on the shared file. **Answer: at the include site**, "I'd say
   at the include site too for consistency". The owner's doubt, an included file doing
   `if (!isset($form['email'])) { $form->addText('email'); }`, is resolved this way (the coordinator's reading, to be
   confirmed): a guarded read requires nothing and nothing is reported anywhere; what an included file reads unguarded,
   on a path where the name must exist, is its requirement, checked at each site against the site's form ("Form
   component 'email' read by included file shared/fields.php does not exist." at `second.php`'s include, "… may not
   exist." where the site's form possibly lacks it). The included file is never reported for what an includer passes;
   its reads keep the join's types.
2. **Certain findings under an unresolved include.** `early/handler.php` reads `$form['later']` and every known includer
   adds `later` after the include: `noSuchComponent`, certain. **Answer: "Downgrade"**: while the project has an include
   this package reports as not discoverable that could reach the file, such a finding is possible, not certain, as the
   closed-scope assumption it breaks requires.
3. **A header declaring the form variable.** `/** @var \Nette\Forms\Form $form */` at the top of `built/handler.php`.
   **Answer: the shape flows; the class is the contract.** "That goes against the 'header is contract', but there is
   only so much the contract can define. With form values, query builders and others we will have same problem of
   values that can't be in contract. So it is a no [to cutting]." The header constrains the type; traced facts about
   the value cross the include regardless.
4. **A shape in a header.** `@var Form{email: TextInput} $form` or a `@form-*` tag for a file the analysis sees no
   includer of. **Answer: "Not needed".**
