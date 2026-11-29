<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Error;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\MagicConst\File;
use PhpParser\Node\Scalar\String_;
use function array_reverse;
use function count;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function strtolower;

/**
 * An include path or a constant's value as plain arrays, for the per-file cache: the parts IncludePathResolver::fold()
 * folds without a scope, anything else as null, which folds to null as the original expression does.
 *
 * @phpstan-type Encoded array<mixed>|null
 */
final class PathExpressions
{

	/**
	 * @return Encoded
	 */
	public static function encode(Expr $expr, ?string $class = null): ?array
	{
		if ($expr instanceof String_) {
			return ['s', $expr->value];
		}

		if ($expr instanceof Dir) {
			return ['dir'];
		}

		if ($expr instanceof File) {
			return ['file'];
		}

		if ($expr instanceof Concat) {
			return ['concat', self::encode($expr->left, $class), self::encode($expr->right, $class)];
		}

		if ($expr instanceof InterpolatedString) {
			$parts = [];
			foreach ($expr->parts as $part) {
				$parts[] = $part instanceof InterpolatedStringPart
					? ['part', $part->value]
					: self::encode($part, $class);
			}

			return ['interpolated', $parts];
		}

		if (
			$expr instanceof FuncCall
			&& $expr->name instanceof Name
			&& strtolower($expr->name->toString()) === 'dirname'
			&& $expr->args !== []
			&& count($expr->args) <= 2
			&& $expr->args[0] instanceof Arg
		) {
			$second = $expr->args[1] ?? null;
			if ($second === null) {
				return ['dirname', self::encode($expr->args[0]->value, $class), null];
			}

			if ($second instanceof Arg && $second->value instanceof Int_) {
				return ['dirname', self::encode($expr->args[0]->value, $class), $second->value->value];
			}

			return null;
		}

		if ($expr instanceof Ternary) {
			return $expr->if === null
				? ['shortTernary', self::encode($expr->cond, $class), self::encode($expr->else, $class)]
				: ['branches', [self::encode($expr->if, $class), self::encode($expr->else, $class)]];
		}

		if ($expr instanceof Match_) {
			$branches = [];
			foreach ($expr->arms as $arm) {
				if (!$arm->body instanceof Throw_) {
					$branches[] = self::encode($arm->body, $class);
				}
			}

			return ['branches', $branches];
		}

		if ($expr instanceof ConstFetch) {
			return ['const', $expr->name->toString()];
		}

		$name = ConstantTable::classConstantName($expr, $class);
		if ($name !== null) {
			return ['classConst', $name];
		}

		return null;
	}

	/**
	 * @param Encoded $encoded
	 */
	public static function decode(?array $encoded): Expr
	{
		switch ($encoded[0] ?? null) {
			case 's':
				return new String_(is_string($encoded[1] ?? null) ? $encoded[1] : '');
			case 'dir':
				return new Dir();
			case 'file':
				return new File();
			case 'concat':
				return new Concat(self::decodeMixed($encoded[1] ?? null), self::decodeMixed($encoded[2] ?? null));
			case 'interpolated':
				$parts = [];
				foreach (is_array($encoded[1] ?? null) ? $encoded[1] : [] as $part) {
					$parts[] = is_array($part) && ($part[0] ?? null) === 'part' && is_string($part[1] ?? null)
						? new InterpolatedStringPart($part[1])
						: self::decodeMixed($part);
				}

				return new InterpolatedString($parts);
			case 'dirname':
				$args = [new Arg(self::decodeMixed($encoded[1] ?? null))];
				if (is_int($encoded[2] ?? null)) {
					$args[] = new Arg(new Int_($encoded[2]));
				}

				return new FuncCall(new Name('dirname'), $args);
			case 'shortTernary':
				return new Ternary(
					self::decodeMixed($encoded[1] ?? null),
					null,
					self::decodeMixed($encoded[2] ?? null),
				);
			case 'branches':
				// The branches as a chain of ternaries of unknown conditions, which fold to the union of the branches.
				$branches = is_array($encoded[1] ?? null) ? $encoded[1] : [];
				$expr = null;
				foreach (array_reverse($branches) as $branch) {
					$branchExpr = self::decodeMixed($branch);
					$expr = $expr === null ? $branchExpr : new Ternary(new Error(), $branchExpr, $expr);
				}

				return $expr ?? new Error();
			case 'const':
				return new ConstFetch(new Name(is_string($encoded[1] ?? null) ? $encoded[1] : ''));
			case 'classConst':
				$parts = explode('::', is_string($encoded[1] ?? null) ? $encoded[1] : '::', 2);

				return new ClassConstFetch(new Name\FullyQualified($parts[0]), new Identifier($parts[1] ?? ''));
			default:
				return new Expr\Error();
		}
	}

	/**
	 * The keys of the constant table an encoded expression names.
	 *
	 * @param mixed $encoded
	 * @return array<string, true>
	 */
	public static function constantNames($encoded): array
	{
		if (!is_array($encoded)) {
			return [];
		}

		if (($encoded[0] ?? null) === 'const' || ($encoded[0] ?? null) === 'classConst') {
			return is_string($encoded[1] ?? null) ? [ltrim($encoded[1], '\\') => true] : [];
		}

		$names = [];
		foreach ($encoded as $part) {
			$names += self::constantNames($part);
		}

		return $names;
	}

	/**
	 * @param mixed $encoded
	 */
	private static function decodeMixed($encoded): Expr
	{
		return self::decode(is_array($encoded) ? $encoded : null);
	}

}
