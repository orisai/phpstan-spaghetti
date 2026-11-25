<?php declare(strict_types = 1);

use App\Model\Forms\ProjectFormFacade;

echo $translator->translate('Access');
/** @var ProjectFormFacade $facade */
echo $facade->name();
/** @var list<int> $ids */
$count = count($ids);
if (isset($project_id)) {
	echo $project_id;
}
$sorted = [3, 1];
