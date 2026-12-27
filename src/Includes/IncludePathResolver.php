<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\MagicConst\File;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use function array_keys;
use function array_merge;
use function count;
use function dirname;
use function explode;
use function implode;
use function in_array;
use function is_file;
use function strpos;
use function strtolower;
use function substr;

final class IncludePathResolver
{

	private const MaxCandidates = 32;

	private ?string $workingDirectory;

	/** @var list<string> */
	private array $includePath;

	private ConstantTable $constants;

	private ConfiguredPaths $configuredPaths;

	/**
	 * @param list<string>|null $includePath
	 */
	public function __construct(
		?string $workingDirectory,
		?array $includePath,
		ConstantTable $constants,
		ConfiguredPaths $configuredPaths
	)
	{
		$this->configuredPaths = $configuredPaths;
		$this->workingDirectory = $workingDirectory;
		$this->includePath = $includePath ?? ['.'];
		$this->constants = $constants;
	}

	/**
	 * @return list<string>|null
	 */
	public function resolve(Expr $path, string $file, ?Scope $scope = null): ?array
	{
		$strings = $this->fold($path, $file, $scope);
		if ($strings === null) {
			return null;
		}

		$files = [];
		foreach ($strings as $string) {
			$found = $this->find($string, $file, $scope);
			if ($found !== null) {
				$files[$found] = true;
			}
		}

		return array_keys($files);
	}

	/**
	 * The paths the expression may hold that name no file.
	 *
	 * @return list<string>
	 */
	public function missing(Expr $path, string $file, ?Scope $scope = null): array
	{
		$missing = [];
		foreach ($this->fold($path, $file, $scope) ?? [] as $string) {
			if ($this->find($string, $file, $scope) === null) {
				$missing[] = $string;
			}
		}

		return $missing;
	}

	private function find(string $path, string $file, ?Scope $scope): ?string
	{
		foreach ($this->candidates($path, $file) as $candidate) {
			if (is_file($candidate)) {
				return $this->configuredPaths->nameOf($candidate);
			}

			// Its appearing gives the include another target. PHPStan depends on an included file only where it exists.
			if (
				$scope instanceof DependencyTracker
				&& strpos($candidate, '://') === false
				&& strpos($candidate, "\0") === false
			) {
				$scope->trackFileDependency($candidate);
			}
		}

		return null;
	}

	/**
	 * @return list<string>|null
	 */
	public function fold(Expr $expr, string $file, ?Scope $scope): ?array
	{
		if ($expr instanceof String_) {
			return [$expr->value];
		}

		if ($expr instanceof Dir) {
			return [dirname($file)];
		}

		if ($expr instanceof File) {
			return [$file];
		}

		if ($expr instanceof Concat) {
			$left = $this->fold($expr->left, $file, $scope);
			$right = $this->fold($expr->right, $file, $scope);
			if ($left === null || $right === null) {
				return null;
			}

			return $this->product($left, $right);
		}

		if ($expr instanceof InterpolatedString) {
			$strings = [''];
			foreach ($expr->parts as $part) {
				$partStrings = $part instanceof InterpolatedStringPart
					? [$part->value]
					: $this->fold($part, $file, $scope);
				if ($partStrings === null) {
					return null;
				}

				$strings = $this->product($strings, $partStrings);
				if ($strings === null) {
					return null;
				}
			}

			return $strings;
		}

		if ($expr instanceof FuncCall && $this->isDirname($expr)) {
			$first = $expr->args[0];
			if (!$first instanceof Arg) {
				return null;
			}

			$levels = 1;
			$second = $expr->args[1] ?? null;
			if ($second !== null) {
				if (!$second instanceof Arg || !$second->value instanceof Int_ || $second->value->value < 1) {
					return null;
				}

				$levels = $second->value->value;
			}

			$inner = $this->fold($first->value, $file, $scope);
			if ($inner === null) {
				return null;
			}

			$strings = [];
			foreach ($inner as $string) {
				$strings[] = dirname($string, $levels);
			}

			return $strings;
		}

		if ($expr instanceof Ternary || $expr instanceof Match_) {
			return ($scope !== null ? $this->scopeStrings($expr, $scope) : null) ?? $this->branches(
				$expr,
				$file,
				$scope,
			);
		}

		if ($expr instanceof ConstFetch) {
			$strings = $this->constants->get($expr->name->toString());
			if ($strings !== null) {
				return $strings;
			}
		}

		$classConstant = ConstantTable::classConstantName(
			$expr,
			$scope !== null && $scope->isInClass() ? $scope->getClassReflection()->getName() : null,
		);
		if ($classConstant !== null) {
			$strings = $this->constants->get($classConstant);
			if ($strings !== null) {
				return $strings;
			}
		}

		return $scope !== null ? $this->scopeStrings($expr, $scope) : null;
	}

	/**
	 * @return list<string>|null
	 */
	private function scopeStrings(Expr $expr, Scope $scope): ?array
	{
		$constantStrings = $scope->getType($expr)->getConstantStrings();
		if ($constantStrings === [] || count($constantStrings) > self::MaxCandidates) {
			return null;
		}

		$strings = [];
		foreach ($constantStrings as $constantString) {
			$strings[] = $constantString->getValue();
		}

		return $strings;
	}

	/**
	 * The strings of each branch the expression may take, for branches the scope does not type as constant strings
	 * (`__DIR__ . '/a.php'`).
	 *
	 * @param Ternary|Match_ $expr
	 * @return list<string>|null
	 */
	private function branches(Expr $expr, string $file, ?Scope $scope): ?array
	{
		if ($expr instanceof Match_) {
			$branches = [];
			foreach ($expr->arms as $arm) {
				if (!$arm->body instanceof Throw_) {
					$branches[] = $this->fold($arm->body, $file, $scope);
				}
			}

			return self::union($branches);
		}

		if ($expr->if === null) {
			$values = $this->fold($expr->cond, $file, $scope);
			if ($values === null) {
				return null;
			}

			$truthy = [];
			foreach ($values as $value) {
				if ($value !== '' && $value !== '0') {
					$truthy[] = $value;
				}
			}

			return $truthy === $values ? $values : self::union([$truthy, $this->fold($expr->else, $file, $scope)]);
		}

		$condition = $scope !== null ? $scope->getType($expr->cond)->toBoolean() : null;
		if ($condition !== null && $condition->isTrue()->yes()) {
			return $this->fold($expr->if, $file, $scope);
		}

		if ($condition !== null && $condition->isFalse()->yes()) {
			return $this->fold($expr->else, $file, $scope);
		}

		return self::union([$this->fold($expr->if, $file, $scope), $this->fold($expr->else, $file, $scope)]);
	}

	/**
	 * @param list<list<string>|null> $branches
	 * @return list<string>|null
	 */
	private static function union(array $branches): ?array
	{
		$union = [];
		foreach ($branches as $strings) {
			if ($strings === null) {
				return null;
			}

			foreach ($strings as $string) {
				if (!in_array($string, $union, true)) {
					$union[] = $string;
				}
			}
		}

		return $union === [] || count($union) > self::MaxCandidates ? null : $union;
	}

	/**
	 * @return list<string>
	 */
	private function candidates(string $path, string $file): array
	{
		if ($path === '') {
			return [];
		}

		if ($path[0] === '/' || strpos($path, '://') !== false) {
			return [$this->normalize($path)];
		}

		$workingDirectory = $this->workingDirectory ?? dirname($file);
		if (strpos($path, './') === 0 || strpos($path, '../') === 0) {
			return [$this->normalize($workingDirectory . '/' . $path)];
		}

		$candidates = [];
		foreach ($this->includePath as $directory) {
			if ($directory === '.') {
				$directory = $workingDirectory;
			} elseif ($directory === '' || ($directory[0] !== '/' && strpos($directory, '://') === false)) {
				$directory = $workingDirectory . '/' . $directory;
			}

			$candidates[] = $this->normalize($directory . '/' . $path);
		}

		$candidates[] = $this->normalize(dirname($file) . '/' . $path);
		$candidates[] = $this->normalize($workingDirectory . '/' . $path);

		return $candidates;
	}

	private function normalize(string $path): string
	{
		$scheme = '';
		$schemeEnd = strpos($path, '://');
		if ($schemeEnd !== false) {
			$scheme = substr($path, 0, $schemeEnd + 3);
			$path = substr($path, $schemeEnd + 3);
		}

		$parts = [];
		foreach (explode('/', $path) as $segment) {
			if ($segment === '' || $segment === '.') {
				continue;
			}

			if ($segment === '..') {
				if ($parts !== []) {
					unset($parts[count($parts) - 1]);
					$parts = array_merge($parts);
				}

				continue;
			}

			$parts[] = $segment;
		}

		return $scheme . '/' . implode('/', $parts);
	}

	private function isDirname(FuncCall $call): bool
	{
		return $call->name instanceof Name
			&& strtolower($call->name->toString()) === 'dirname'
			&& $call->args !== []
			&& count($call->args) <= 2;
	}

	/**
	 * @param list<string> $left
	 * @param list<string> $right
	 * @return list<string>|null
	 */
	private function product(array $left, array $right): ?array
	{
		if (count($left) * count($right) > self::MaxCandidates) {
			return null;
		}

		$strings = [];
		foreach ($left as $l) {
			foreach ($right as $r) {
				$strings[] = $l . $r;
			}
		}

		return $strings;
	}

}
