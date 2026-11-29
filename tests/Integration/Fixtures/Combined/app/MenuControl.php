<?php declare(strict_types = 1);

namespace Combined;

use Nette\Application\UI\Control;

final class MenuControl extends Control
{

	public function render(): void
	{
		$this->template->title = 'Menu';
		$title = 'Menu';
		include __DIR__ . '/../legacy/widget.php';
		$this->template->count = 5;
		$this->template->render(__DIR__ . '/menu.latte');
	}

}
