<?php declare(strict_types = 1);

$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');
if (!is_string($vendorDirectory) || $vendorDirectory === '') {
	$vendorDirectory = 'vendor';
}

require __DIR__ . '/../' . $vendorDirectory . '/autoload.php';

// PHPStan changes its output inside a coding agent (PHPStan\Internal\AgentDetector::ENV_VARS, phpstan 2.2.16).
foreach ([
	'AUGMENT_AGENT',
	'AMP_CURRENT_THREAD_ID',
	'AI_AGENT',
	'CURSOR_TRACE_ID',
	'CURSOR_AGENT',
	'GEMINI_CLI',
	'CODEX_SANDBOX',
	'CODEX_THREAD_ID',
	'OPENCODE_CLIENT',
	'OPENCODE',
	'CLAUDECODE',
	'CLAUDE_CODE',
	'REPL_ID',
] as $agentVariable) {
	putenv($agentVariable);
	unset($_SERVER[$agentVariable], $_ENV[$agentVariable]);
}
