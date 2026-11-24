<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\MagicConst\File;
use PhpParser\Node\Scalar\String_;
use function count;
use function is_array;
use function is_int;
use function is_string;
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
	public static function encode(Expr $expr): ?array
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
			return ['concat', self::encode($expr->left), self::encode($expr->right)];
		}

		if ($expr instanceof InterpolatedString) {
			$parts = [];
			foreach ($expr->parts as $part) {
				$parts[] = $part instanceof InterpolatedStringPart ? ['part', $part->value] : self::encode($part);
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
				return ['dirname', self::encode($expr->args[0]->value), null];
			}

			if ($second instanceof Arg && $second->value instanceof Int_) {
				return ['dirname', self::encode($expr->args[0]->value), $second->value->value];
			}

			return null;
		}

		if ($expr instanceof ConstFetch) {
			return ['const', $expr->name->toString()];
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
			case 'const':
				return new ConstFetch(new Name(is_string($encoded[1] ?? null) ? $encoded[1] : ''));
			default:
				return new Expr\Error();
		}
	}

	/**
	 * @param mixed $encoded
	 */
	private static function decodeMixed($encoded): Expr
	{
		return self::decode(is_array($encoded) ? $encoded : null);
	}

}
