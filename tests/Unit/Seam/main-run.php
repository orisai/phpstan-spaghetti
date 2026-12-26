<?php declare(strict_types = 1);

use OriPhpstan\Spaghetti\Seam\MainRun;

require __DIR__ . '/../../bootstrap.php';

echo json_encode((new MainRun((string) getenv('MAIN_RUN_DIRECTORY')))->ofMain());
