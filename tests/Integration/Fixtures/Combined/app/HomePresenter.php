<?php declare(strict_types = 1);

namespace Combined;

use Nette\Application\UI\Presenter;

final class HomePresenter extends Presenter
{

	public function actionDefault(): void
	{
		$title = 'Home';
		include __DIR__ . '/../legacy/widget.php';
		$this['menu']->render();
		$this['nope']->render();
		echo $title;
	}

	protected function createComponentMenu(): MenuControl
	{
		return new MenuControl();
	}

}
