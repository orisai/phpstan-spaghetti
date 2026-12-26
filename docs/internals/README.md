Maintainer documentation; the user-facing guide is ../../README.md.

# Internals

- [design.md](design.md): the design rules every rule, finding and change of the include model follows, with their
  reasons.
- [architecture.md](architecture.md): how the types of an include site reach PHPStan's analysis of the included file
  and back: the include graph, the summary build, the markers, the caches, the workers, the read and write sets, the
  seam to the tracing core and orisai/phpstan-nette, the cost.
- [forms-bridge.md](forms-bridge.md): Nette forms across includes.
- [phpstan-internals.md](phpstan-internals.md): the PHPStan API outside its backward compatibility promise the package
  uses, and why.
- [phpstan-upstream.md](phpstan-upstream.md): PHPStan limitations to raise upstream, each with a reproduction and the
  change that would lift it.
- [object-identity.md](object-identity.md): every `spl_object_id()` of the package and what keeps its object alive.
- [development.md](development.md): the tests, the gates, the coverage check and the text rules.
- [performance.md](performance.md): the instruction-count benchmarks and the rules that keep the build fast.
- [follow-ups.md](follow-ups.md): open work.
