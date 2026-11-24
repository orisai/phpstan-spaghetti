<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Nette\Support\PhpstanConfigSalt;
use PHPStan\DependencyInjection\Container;

final class ConfigSalt
{

	private PhpstanConfigSalt $salt;

	public function __construct(Container $container)
	{
		$this->salt = new PhpstanConfigSalt($container);
	}

	public function get(): string
	{
		return $this->salt->get();
	}

}
