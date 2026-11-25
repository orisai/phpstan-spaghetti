<?php declare(strict_types = 1);

use App\Model\CatalogFacade;

echo $translator->translate('Orders');
/** @var CatalogFacade $facade */
echo $facade->name();
/** @var list<int> $ids */
$count = count($ids);
if (isset($site_id)) {
	echo $site_id;
}
$sorted = [3, 1];
