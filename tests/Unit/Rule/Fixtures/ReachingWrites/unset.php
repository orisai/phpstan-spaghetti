<?php
/**
 * @var-out string $gone
 */
$gone = 1.5;
unset($gone);
similar_text('a', 'b', $gone);
