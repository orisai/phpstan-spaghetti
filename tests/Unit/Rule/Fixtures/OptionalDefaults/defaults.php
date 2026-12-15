<?php
/**
 * @orisai-spaghetti-var-optional int $coalesce
 * @orisai-spaghetti-var-optional int $ternary
 * @orisai-spaghetti-var-optional int $negated
 * @orisai-spaghetti-var-optional int $assignOp
 * @orisai-spaghetti-var-optional int $short
 * @orisai-spaghetti-var-optional int|null $nullable
 * @orisai-spaghetti-var-optional int $wrongCoalesce
 * @orisai-spaghetti-var-optional int $wrongTernary
 * @orisai-spaghetti-var-optional int $wrongAssignOp
 * @orisai-spaghetti-var-optional int $unguarded
 * @var int $plain
 * @orisai-spaghetti-var-optional int $emptied
 */
$coalesce = $coalesce ?? 0;
$ternary = isset($ternary) ? $ternary : 0;
$negated = !isset($negated) ? 0 : $negated;
$assignOp ??= 0;
$short = $short ?: 1;
$nullable = $nullable ?? null;
$wrongCoalesce = $wrongCoalesce ?? 'd';
$wrongTernary = isset($wrongTernary) ? $wrongTernary : 'd';
$wrongAssignOp ??= 'd';
$unguarded = $unguarded;
$plain = $plain ?? 0;
$emptied = empty($emptied) ? 1 : $emptied;
echo $coalesce + $ternary + $negated + $assignOp + $short + (int) $nullable + $unguarded + $plain + $emptied;
