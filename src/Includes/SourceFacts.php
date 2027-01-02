<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use OriPhpstan\Spaghetti\Seam\BuildJob;
use OriPhpstan\Spaghetti\Seam\BuildWorkers;
use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Spaghetti\Seam\Effects\ReadVariables;
use OriPhpstan\Spaghetti\Seam\Packages;
use OriPhpstan\Spaghetti\Summary\HeaderTags;
use OriPhpstan\Spaghetti\Summary\ScopeVariables;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use OriPhpstan\Spaghetti\Typing\Seed;
use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\PhpDoc\GenericTagValueNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_push;
use function array_slice;
use function arsort;
use function basename;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function getmypid;
use function glob;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_string;
use function mkdir;
use function rename;
use function serialize;
use function sha1;
use function strpos;
use function strtolower;
use function substr;
use function token_get_all;
use function trim;
use function unlink;
use function unserialize;
use const T_INLINE_HTML;

/**
 * What the rich parse of a file gives the summary build besides the walk, cached per file under its content's hash and
 * what the parse depends on.
 *
 * @phpstan-type OutsideHeader array{header: array{string, int, array<string, true>, bool}|null, outputs: array<string, array{string, int, string}>, optionals: array<string, array{string, int, string}>, clobbered: array<string, true>}
 * @phpstan-type Facts array{
 *     constants: list<array{string, Encoded}>,
 *     classes: list<array{string, string|null, list<string>}>,
 *     sites: list<array{int, int, bool, bool, Encoded, int}>,
 *     script: bool,
 *     byName: bool,
 *     arguments: list<string>,
 *     reads: array<string, true>|null,
 *     mentions: array<string, true>|null,
 *     values: array<string, true>,
 *     onlyGlobals: array<string, true>,
 *     dynamicReads: array<int, ByName>,
 *     reachesAny: bool,
 *     nameExpressions: array<string, string>,
 *     settled: array<int, true>,
 *     assignedBefore: array<int, array<string, true>>,
 *     writes: array<string, true>|null,
 *     assigns: array<string, true>,
 *     globals: array<string, true>,
 *     dynamicGlobals: array<int, ByName>,
 *     readFirst: array<string, true>,
 *     defines: array<string, true>,
 *     readOrigins: array<int, Origins>,
 *     distinctOrigins: list<Origins>,
 *     includeOrigins: array<int, array<string, int>>,
 *     unsets: array<string, true>,
 *     certain: array{writes: array<string, true>, includes: array<int, true>, arguments: array<int, true>},
 *     writeLines: list<array{int, string|null, bool}>,
 *     this: bool,
 *     names: list<string>,
 *     php: bool,
 *     valid: bool,
 *     header: array{string, int, array<string, true>, bool}|null,
 *     outputs: array<string, array{string, int, string}>,
 *     invalidOutputs: list<array{string, string, int}>,
 *     optionals: array<string, array{string, int, string}>,
 *     clobbered: array<string, true>,
 *     internal: bool,
 *     outside: OutsideHeader|null,
 * }
 * @phpstan-import-type Encoded from PathExpressions
 * @phpstan-import-type Origins from ReadVariables
 * @phpstan-import-type ByName from ReadVariables
 */
final class SourceFacts
{

	private const KeptConfigurations = 4;

	private SourceFiles $sources;

	private Lexer $phpDocLexer;

	private PhpDocParser $phpDocParser;

	private PhpVersion $phpVersion;

	private HeaderTags $headerTags;

	private Packages $packages;

	private string $directory;

	private ?string $salt = null;

	/** @var array<string, array{hash: string, facts: Facts}>|null */
	private ?array $cached = null;

	/** @var array<string, array{hash: string, facts: Facts}> */
	private array $used = [];

	private bool $changed = false;

	private int $misses = 0;

	public function __construct(
		SourceFiles $sources,
		Lexer $phpDocLexer,
		PhpDocParser $phpDocParser,
		PhpVersion $phpVersion,
		HeaderTags $headerTags,
		Packages $packages,
		string $cacheDirectory
	)
	{
		$this->packages = $packages;
		$this->headerTags = $headerTags;
		$this->sources = $sources;
		$this->phpDocLexer = $phpDocLexer;
		$this->phpDocParser = $phpDocParser;
		$this->phpVersion = $phpVersion;
		$this->directory = $cacheDirectory . '/orisai-spaghetti';
	}

	public function useSalt(string $salt): void
	{
		if ($this->salt !== $salt) {
			$this->salt = $salt;
			$this->cached = null;
			$this->used = [];
		}
	}

	/**
	 * @return Facts
	 */
	public function of(string $file): array
	{
		if (isset($this->used[$file])) {
			return $this->used[$file]['facts'];
		}

		$hash = $this->sources->hashOf($file);
		$cached = $this->load()[$file] ?? null;
		if ($cached === null || $cached['hash'] !== $hash) {
			$this->misses++;
			$this->changed = true;
			$cached = ['hash' => $hash, 'facts' => $this->extract($file)];
		}

		$this->used[$file] = $cached;

		return $cached['facts'];
	}

	/**
	 * The facts of a file outside the analysed paths: its header may name clobbered variables.
	 *
	 * @return Facts
	 */
	public function ofOutside(string $file): array
	{
		$facts = $this->of($file);

		return $facts['outside'] !== null ? $facts['outside'] + $facts : $facts;
	}

	/**
	 * Extracts the facts of the files whose content changed, several at once in worker processes when they may.
	 *
	 * @param list<string> $files
	 */
	public function prefetch(array $files, BuildWorkers $workers): void
	{
		$missing = [];
		$hashes = [];
		foreach ($files as $file) {
			if (isset($this->used[$file])) {
				continue;
			}

			$hash = $this->sources->hashOf($file);
			$cached = $this->load()[$file] ?? null;
			if ($cached !== null && $cached['hash'] === $hash) {
				$this->used[$file] = $cached;

				continue;
			}

			$missing[] = $file;
			$hashes[$file] = $hash;
		}

		if ($missing === []) {
			return;
		}

		/** @var array<string, Facts> $extracted */
		$extracted = $workers->run(BuildJob::Facts, $missing);
		foreach ($extracted as $file => $facts) {
			$this->misses++;
			$this->changed = true;
			$this->used[$file] = ['hash' => $hashes[$file], 'facts' => $facts];
		}
	}

	/**
	 * The names the files use, read from a store of their own while no file changes: a process that builds nothing needs
	 * no other fact.
	 *
	 * @param list<string> $files
	 * @return list<string>
	 */
	public function namesOf(array $files, BuildWorkers $workers): array
	{
		$hashes = [];
		foreach ($files as $file) {
			$hashes[$file] = $this->sources->hashOf($file);
		}

		$digest = sha1(serialize([$this->salt, $hashes]));
		$path = $this->path('names');
		$contents = is_file($path) ? @file_get_contents($path) : false;
		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : null;
		if (is_array($data) && ($data['digest'] ?? null) === $digest) {
			/** @var list<string> $stored */
			$stored = $data['names'];

			return $stored;
		}

		$this->prefetch($files, $workers);
		$names = [];
		foreach ($files as $file) {
			foreach ($this->of($file)['names'] as $name) {
				$names[$name] = true;
			}
		}

		$names = array_keys($names);
		$this->write($path, ['digest' => $digest, 'names' => $names]);

		return $names;
	}

	public function getMissCount(): int
	{
		return $this->misses;
	}

	/** Ends a build: a later one hashes the files again and reads the facts from the store. */
	public function persist(): void
	{
		$this->save();
		$this->used = [];
		$this->cached = null;
	}

	/**
	 * Writes the facts used so far, which a spawned worker of the build reads.
	 */
	public function save(): void
	{
		$used = $this->used;
		if ($this->salt === null || $used === [] || (!$this->changed && $used === $this->cached)) {
			$this->changed = false;

			return;
		}

		$this->write($this->path('facts'), ['salt' => $this->salt, 'files' => $used]);
		$this->cached = $used;
		$this->changed = false;
	}

	/**
	 * Writes a store whole and deletes those of its kind that are not kept.
	 *
	 * @param array<string, mixed> $data
	 */
	private function write(string $path, array $data): void
	{
		if (!is_dir($this->directory)) {
			@mkdir($this->directory, 0777, true); // @codeCoverageIgnore IO: the directory removed during the run
		}

		$temporary = $path . '.' . getmypid();
		if (@file_put_contents($temporary, serialize($data)) === false || !@rename($temporary, $path)) {
			@unlink($temporary); // @codeCoverageIgnore IO: writing or renaming the store failed
		}

		// The temporaries of the processes killed writing one.
		$kind = dirname($path) . '/' . explode('-', basename($path))[0];
		$leftovers = glob($kind . '-*.ser.*');
		foreach ($leftovers !== false ? $leftovers : [] as $leftover) {
			@unlink($leftover);
		}

		$others = [];
		$paths = glob($kind . '-*.ser');
		foreach ($paths !== false ? $paths : [] as $other) {
			if ($other !== $path) {
				$others[$other] = (int) @filemtime($other);
			}
		}

		arsort($others);
		foreach (array_slice(array_keys($others), self::KeptConfigurations - 1) as $other) {
			@unlink($other);
		}
	}

	/**
	 * @return array<string, array{hash: string, facts: Facts}>
	 */
	private function load(): array
	{
		if ($this->cached !== null) {
			return $this->cached;
		}

		$path = $this->path('facts');
		$contents = is_file($path) ? @file_get_contents($path) : false;
		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : null;
		/** @var array<string, array{hash: string, facts: Facts}> $files */
		$files = is_array($data) && ($data['salt'] ?? null) === $this->salt && is_array($data['files'] ?? null)
			? $data['files']
			: [];

		return $this->cached = $files;
	}

	private function path(string $kind): string
	{
		return $this->directory . '/' . $kind . '-' . substr((string) $this->salt, 0, 16) . '.ser';
	}

	/**
	 * @return Facts
	 */
	public function extract(string $file): array
	{
		$nodes = $this->sources->parse($file);
		$variables = FileVariables::of($nodes, $this->phpVersion->getVersionId());
		$reads = $variables->read();
		$writes = $variables->written();

		$names = [];
		foreach ((new NodeFinder())->findInstanceOf($nodes, Name::class) as $name) {
			$names[$name->toString()] = true;
			$namespaced = $name->getAttribute('namespacedName');
			if ($namespaced instanceof Name) {
				$names[$namespaced->toString()] = true;
			}
		}

		$header = SeedVisitor::header($nodes, $this->headerTags);
		$internal = SeedVisitor::isInternal($nodes, $this->headerTags);
		[$outputs, $invalidOutputs] = $this->tagged($header, '@orisai-spaghetti-var-out');
		[$optionals, $invalidOptionals] = $this->tagged($header, '@orisai-spaghetti-var-optional');

		$sites = self::sites($nodes);
		$script = (new NodeFinder())->findFirst(
			$nodes,
			static fn (Node $node): bool => $node instanceof SeedStatement && $node->seed === Seed::End,
		) !== null;
		$facts = [
			'constants' => self::constants($nodes),
			'classes' => self::classes($nodes),
			'sites' => $sites,
			'script' => $script,
			'byName' => (new NodeFinder())->findFirst(
				$nodes,
				static fn (Node $node): bool => $node instanceof SeedStatement && $node->seed === Seed::Named,
			) !== null,
			'arguments' => $this->arguments($file),
			'reads' => $reads->all ? null : $reads->forwarded + self::judged($reads, $outputs, $optionals),
			'mentions' => $reads->all ? null : $reads->names + array_fill_keys(array_keys($outputs), true),
			'values' => $reads->values,
			'onlyGlobals' => $reads->onlyGlobals,
			'dynamicReads' => $reads->dynamicReads,
			'reachesAny' => $reads->reachesAny,
			'nameExpressions' => $reads->nameExpressions,
			'settled' => $reads->settled,
			'assignedBefore' => $reads->assignedBefore,
			'writes' => $writes->mayWrite(),
			'assigns' => $writes->names,
			'globals' => $reads->globals,
			'dynamicGlobals' => $reads->dynamicGlobals,
			'readFirst' => $reads->readFirst,
			'defines' => $reads->defined,
			'readOrigins' => $reads->readOrigins,
			'distinctOrigins' => $reads->distinctOrigins,
			'includeOrigins' => $reads->includeOrigins,
			'unsets' => $writes->unset,
			'certain' => self::certainRegion($nodes),
			'writeLines' => self::writeLines($nodes, $variables),
			'this' => self::reachesThis($nodes),
			'names' => array_keys($names),
			'php' => $this->hasCode($file),
			'valid' => $this->sources->isValid($file),
			'header' => $header,
			'outputs' => $outputs,
			'invalidOutputs' => array_merge($invalidOutputs, $invalidOptionals),
			'optionals' => $optionals,
			'clobbered' => $header !== null && !$internal && $this->packages->isOpen()
				? $this->headerTags->clobbered($header[0])
				: [],
			'internal' => $internal,
			'outside' => $this->outsideHeader($nodes),
		];
		if ($sites === [] && !$script) {
			$this->sources->forget($file);
		}

		return $facts;
	}

	/**
	 * The variables whose value on entry a header tag PHPStan does not know is checked against: an optional input where
	 * the file is included, an output where the file stops with that value.
	 *
	 * @param array<string, mixed> $outputs
	 * @param array<string, mixed> $optionals
	 * @return array<string, true>
	 */
	private static function judged(ReadVariables $reads, array $outputs, array $optionals): array
	{
		$judged = array_fill_keys(array_keys($optionals), true);
		foreach (ScopeVariables::names($outputs) as $name) {
			if (!isset($reads->names[$name]) || isset($reads->thrown[$name])) {
				$judged[$name] = true;
			}
		}

		return $judged;
	}

	/**
	 * @return list<string> the variables PHP defines for a script (`$argc`, `$argv`) the file may name
	 */
	private function arguments(string $file): array
	{
		$names = [];
		foreach (OnceFlags::Arguments as $name) {
			if (strpos((string) $this->sources->read($file), $name) !== false) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * Whether PHP runs any code of the file: a file of inline HTML only (a static page) does nothing when included.
	 */
	private function hasCode(string $file): bool
	{
		$contents = $this->sources->read($file);
		if ($contents === false) {
			return false; // @codeCoverageIgnore IO: a file is_file() but cannot be read
		}

		foreach (token_get_all($contents) as $token) {
			if (!is_array($token) || $token[0] !== T_INLINE_HTML) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The header's tags of a name.
	 *
	 * @param array{string, int, array<string, true>, bool}|null $header
	 * @return array{array<string, array{string, int, string}>, list<array{string, string, int}>} the declared type of
	 *     each variable by name, with the tag's line, and the tags that do not name a type and a variable
	 */
	private function tagged(?array $header, string $tagName): array
	{
		if ($header === null) {
			return [[], []];
		}

		[$doc, $line] = $header;
		$phpDoc = $this->phpDocParser->parse(new TokenIterator($this->phpDocLexer->tokenize($doc)));
		$outputs = [];
		$invalid = [];
		foreach ($phpDoc->getTagsByName($tagName) as $tag) {
			$value = $tag->value instanceof GenericTagValueNode ? trim($tag->value->value) : '';
			$startLine = $tag->getAttribute('startLine');
			$tagLine = $line + (is_int($startLine) ? $startLine : 1) - 1;
			$parsed = $this->phpDocParser->parse(
				new TokenIterator($this->phpDocLexer->tokenize('/** @var ' . $value . ' */')),
			)->getVarTagValues();
			if (count($parsed) !== 1 || $parsed[0]->variableName === '') {
				$invalid[] = [$tagName, $value, $tagLine];

				continue;
			}

			$outputs[substr($parsed[0]->variableName, 1)] = [(string) $parsed[0]->type, $tagLine, $tagName];
		}

		return [$outputs, $invalid];
	}

	/**
	 * The header of the file where it is outside the analysed paths.
	 *
	 * @param array<Node> $nodes
	 * @return OutsideHeader|null null where no variable is clobbered, so that it is the header of an analysed file
	 */
	private function outsideHeader(array $nodes): ?array
	{
		$header = SeedVisitor::header($nodes, $this->headerTags, true);
		$clobbered = $header !== null ? $this->headerTags->clobbered($header[0]) : [];

		return $clobbered !== []
			? [
				'header' => $header,
				'outputs' => $this->tagged($header, HeaderTags::Output)[0],
				'optionals' => $this->tagged($header, HeaderTags::Optional)[0],
				'clobbered' => $clobbered,
			]
			: null;
	}

	/**
	 * What the top level does on every path back to an includer, before the first statement that may return.
	 *
	 * @param array<Node> $nodes
	 * @return array{writes: array<string, true>, includes: array<int, true>, arguments: array<int, true>} the variables
	 *     a statement writes (an assignment, a destructuring, `unset()`, `global`), the lines of the include
	 *     statements, and the positions of the variables passed directly to a call that is a statement (or the value a
	 *     statement assigns), which PHPStan writes where the parameter is by reference
	 */
	private static function certainRegion(array $nodes): array
	{
		$region = ['writes' => [], 'includes' => [], 'arguments' => []];
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				return self::certainRegion($node->stmts);
			}

			if (self::mayReturn($node)) {
				break;
			}

			$targets = [];
			if ($node instanceof Stmt\Expression) {
				$expr = $node->expr;
				if ($expr instanceof Expr\Assign || $expr instanceof Expr\AssignRef || $expr instanceof Expr\AssignOp) {
					$targets[] = $expr->var;
					$expr = $expr->expr;
				}

				if ($expr instanceof Include_) {
					$region['includes'][$expr->getStartLine()] = true;
				} elseif ($expr instanceof Expr\CallLike && !$expr->isPartialFunctionApplication()) {
					foreach ($expr->getArgs() as $arg) {
						if ($arg->value instanceof Expr\Variable && is_string($arg->value->name)) {
							$region['arguments'][$arg->value->getStartFilePos()] = true;
						}
					}
				}
			} elseif ($node instanceof Stmt\Unset_ || $node instanceof Stmt\Global_) {
				$targets = $node->vars;
			}

			while ($targets !== []) {
				$target = array_pop($targets);
				if ($target instanceof Expr\Variable && is_string($target->name)) {
					$region['writes'][$target->name] = true;
				} elseif ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
					foreach ($target->items as $item) {
						if ($item !== null) {
							$targets[] = $item->value;
						}
					}
				}
			}
		}

		return $region;
	}

	/**
	 * The writes of the top level in the order of its statements.
	 *
	 * @param array<Stmt> $nodes
	 * @return list<array{int, string|null, bool}> each write as [line, name, whether it replaces the writes before] (a
	 *     statement assigning, unsetting or declaring global the variable directly, before any statement that may
	 *     return), an include as [line, null, whether it is such a statement]
	 */
	private static function writeLines(array $nodes, FileVariables $variables): array
	{
		$lines = [];
		$certain = true;
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				$lines = [...$lines, ...self::writeLines($node->stmts, $variables)];

				continue;
			}

			$certain = $certain && !self::mayReturn($node);
			$direct = $certain ? self::certainRegion([$node]) : ['writes' => [], 'includes' => []];
			$writes = $variables->writtenIn($node);
			foreach ($writes->includeLines as $line => $_) {
				$lines[] = [$line, null, isset($direct['includes'][$line])];
			}

			foreach ($writes->lines as $name => $at) {
				foreach ($at as $line => $_) {
					$lines[] = [$line, $name, count($at) === 1 && isset($direct['writes'][$name])];
				}
			}
		}

		return $lines;
	}

	private static function mayReturn(Node $node): bool
	{
		$visitor = new class extends NodeVisitorAbstract {

			public bool $found = false;

			public function enterNode(Node $node): ?int
			{
				if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
					return NodeVisitor::DONT_TRAVERSE_CHILDREN;
				}

				if ($node instanceof Stmt\Return_) {
					$this->found = true;

					return NodeVisitor::STOP_TRAVERSAL;
				}

				return null;
			}

		};
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse([$node]);

		return $visitor->found;
	}

	/**
	 * Whether the top level may reach $this of a method including the file: by name, through a closure binding it, or
	 * by a call of self::, static:: or parent:: that may run an instance method.
	 *
	 * @param array<Node> $nodes
	 */
	private static function reachesThis(array $nodes): bool
	{
		$visitor = new class extends NodeVisitorAbstract {

			public bool $reaches = false;

			public function enterNode(Node $node): ?int
			{
				if (
					$node instanceof Stmt\Function_
					|| $node instanceof Stmt\ClassLike
					|| (($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) && $node->static)
				) {
					return NodeVisitor::DONT_TRAVERSE_CHILDREN;
				}

				if (
					($node instanceof Expr\Variable && $node->name === 'this')
					|| $node instanceof Expr\Closure
					|| $node instanceof Expr\ArrowFunction
					|| (
						$node instanceof Expr\StaticCall
						&& $node->class instanceof Name
						&& in_array($node->class->toLowerString(), ['self', 'static', 'parent'], true)
					)
				) {
					$this->reaches = true;

					return NodeVisitor::STOP_TRAVERSAL;
				}

				return null;
			}

		};
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);

		return $visitor->reaches;
	}

	/**
	 * The lowercased names of every class, interface, trait and enum, its parent and what else gives it constants: the
	 * traits, then the interfaces.
	 *
	 * @param array<Node> $nodes
	 * @return list<array{string, string|null, list<string>}>
	 */
	private static function classes(array $nodes): array
	{
		$classes = [];
		foreach ((new NodeFinder())->findInstanceOf($nodes, Stmt\ClassLike::class) as $node) {
			// An anonymous class leaves its namespaced name uninitialized.
			if (!isset($node->namespacedName)) {
				continue;
			}

			$others = [];
			foreach ($node->getTraitUses() as $use) {
				array_push($others, ...$use->traits);
			}

			if ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_) {
				array_push($others, ...$node->implements);
			} elseif ($node instanceof Stmt\Interface_) {
				array_push($others, ...$node->extends);
			}

			$parent = $node instanceof Stmt\Class_ && $node->extends !== null
				? $node->extends->toLowerString()
				: null;
			if ($parent !== null || $others !== []) {
				$classes[] = [
					$node->namespacedName->toLowerString(),
					$parent,
					array_map(static fn (Name $name): string => $name->toLowerString(), $others),
				];
			}
		}

		return $classes;
	}

	/**
	 * Every define() and const outside functions and classes.
	 *
	 * @param array<Node> $nodes
	 * @return list<array{string, Encoded}>
	 */
	private static function constants(array $nodes): array
	{
		$visitor = new class extends NodeVisitorAbstract {

			/** @var list<array{string, array<mixed>|null}> */
			public array $found = [];

			public function enterNode(Node $node): ?int
			{
				// An anonymous class leaves its namespaced name uninitialized.
				if ($node instanceof Stmt\ClassLike && isset($node->namespacedName)) {
					$class = $node->namespacedName->toLowerString();
					foreach ($node->getConstants() as $constants) {
						foreach ($constants->consts as $const) {
							$this->found[] = [
								$class . '::' . $const->name->toString(),
								PathExpressions::encode($const->value, $class),
							];
						}
					}
				}

				if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
					return NodeVisitor::DONT_TRAVERSE_CHILDREN;
				}

				if (
					$node instanceof FuncCall
					&& $node->name instanceof Name
					&& strtolower($node->name->toString()) === 'define'
					&& isset($node->args[0], $node->args[1])
					&& $node->args[0] instanceof Arg
					&& $node->args[0]->value instanceof String_
					&& $node->args[1] instanceof Arg
				) {
					$this->found[] = [$node->args[0]->value->value, PathExpressions::encode($node->args[1]->value)];
				} elseif ($node instanceof Stmt\Const_) {
					foreach ($node->consts as $const) {
						$name = $const->namespacedName !== null
							? $const->namespacedName->toString()
							: $const->name->toString();
						$this->found[] = [$name, PathExpressions::encode($const->value)];
					}
				}

				return null;
			}

		};
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);

		return $visitor->found;
	}

	/**
	 * @param array<Node> $nodes
	 * @return list<array{int, int, bool, bool, Encoded, int}>
	 */
	private static function sites(array $nodes): array
	{
		$visitor = new class extends NodeVisitorAbstract {

			/** @var list<array{int, int, bool, bool, array<mixed>|null, int}> */
			public array $sites = [];

			private int $functionDepth = 0;

			private int $loopDepth = 0;

			/** @var list<string|null> */
			private array $classes = [];

			public function enterNode(Node $node): ?Node
			{
				if ($node instanceof Node\FunctionLike) {
					$this->functionDepth++;
				}

				if ($node instanceof Stmt\ClassLike) {
					$this->classes[] = isset($node->namespacedName) ? $node->namespacedName->toLowerString() : null;
				}

				if (self::isLoop($node)) {
					$this->loopDepth++;
				}

				if ($node instanceof Include_) {
					$this->sites[] = [
						$node->getStartLine(),
						$node->type,
						$this->functionDepth > 0,
						$this->loopDepth > 0,
						PathExpressions::encode($node->expr, $this->classes[count($this->classes) - 1] ?? null),
						$node->getStartFilePos(),
					];
				}

				return null;
			}

			public function leaveNode(Node $node): ?Node
			{
				if ($node instanceof Node\FunctionLike) {
					$this->functionDepth--;
				}

				if ($node instanceof Stmt\ClassLike) {
					array_pop($this->classes);
				}

				if (self::isLoop($node)) {
					$this->loopDepth--;
				}

				return null;
			}

			private static function isLoop(Node $node): bool
			{
				return $node instanceof Stmt\For_
					|| $node instanceof Stmt\Foreach_
					|| $node instanceof Stmt\While_
					|| $node instanceof Stmt\Do_;
			}

		};
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);
		$sites = $visitor->sites;
		// A goto may jump back, so any site may run again.
		if ((new NodeFinder())->findFirstInstanceOf($nodes, Stmt\Goto_::class) !== null) {
			foreach ($sites as $index => $site) {
				$sites[$index][3] = true;
			}
		}

		return $sites;
	}

}
