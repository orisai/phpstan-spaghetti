<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Comment\Doc;
use PhpParser\Node\Stmt;
use function array_unshift;
use function preg_match;

/**
 * The `@throws` of an included file's header as a doc comment of the include statement, where PHPStan reads one.
 */
final class IncludedThrows extends Doc
{

	/**
	 * Gives the statement the doc comment, or takes the one of another walk away (null).
	 */
	public static function set(Stmt $stmt, ?string $type): void
	{
		$comments = [];
		foreach ($stmt->getComments() as $comment) {
			if ($comment instanceof self) {
				continue;
			}

			if (
				$comment instanceof Doc
				&& preg_match(
					'~@(?:phan-|phpstan-|psalm-)?throws\b~',
					$comment->getText(),
				) === 1
			) {
				$type = null;
			}

			$comments[] = $comment;
		}

		if ($type !== null) {
			// The place of the first comment: PHPStan's fixer keeps the code from there on.
			$first = $comments[0] ?? $stmt;
			// First, as PHPStan takes the first @throws and the rules look at the last doc comment.
			array_unshift($comments, new self(
				'/** @throws ' . $type . ' */',
				$first->getStartLine(),
				$first->getStartFilePos(),
				$first->getStartTokenPos(),
				$first->getStartLine(),
				$first->getStartFilePos(),
				$first->getStartTokenPos(),
			));
		}

		$stmt->setAttribute('comments', $comments);
	}

}
