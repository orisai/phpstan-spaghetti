# Object identity

The rule, its classes, the allowed patterns and how to test them are the core's
[object identity guide](https://github.com/orisai/phpstan-trace/blob/v1.x/docs/internals/object-identity.md): an object's
id is used only within one process run and only while the object is provably alive — **a** the entry keeps the object
(or a `WeakReference`) and compares it on read, **b** the map's owner holds the objects for the map's lifetime, **c**
the map lives within a call holding the objects, or is looked up only by objects alive when every entry was made. Never
**d** (nothing keeps the object alive) or **e** (the id leaves the process: a persisted cache, a stored answer, a
message, an output order). `spl_object_hash()` is not called: it is the same identity, reused the same way, as a
longer string.

`Unit\Architecture\ObjectIdentityTest` lists every `spl_object_id()` call of `src/` by file and method with its class
and fails on a call not listed (or listed and gone) and on any `spl_object_hash()` call.

| File::method | Keyed | Lifetime | Class, holder |
|---|---|---|---|
| `Seam/Effects/FileFlow::assumptions`, `positions` | a call of the file's top level | the `FileFlow`, an attribute of the file's node | b: its statements (`$stmts`, and the facts of the body over them) |
| `Seam/Effects/FileVariables::of` ×2, `writtenIn` | a top-level statement | the `FileVariables` | b: `$parts` (each part keeps its statement) |
| `Seam/Effects/FileVariables::of` ×2 | a part's node, an annotation's node | one call | c |
| `Rule/IncludeDefinedVariableRule` (the index visitor's `enterNode`, `written`) | a written variable | one traversal of the parsed file | b: the nodes traversed |
| `Seam/Effects/Selection::assignedAsHeaderPlacement`, `mentions`, `readOps`, `globalReads` | a variable of the body's facts | one call | c: dedup, iterated in insertion order (`assignedAsHeaderPlacement` sorts by position) |

Counts: 13 calls; b 7, c 6; no a, no d, no e. No id orders output or leaves the process: the persisted summaries
(`SourceFacts`, `SummaryStore`, `WalkCache`) are keyed by content hashes, files and graph digests.
