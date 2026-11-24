<?php declare(strict_types = 1);

namespace Marketvision;

final class Translator
{

	public function translate(string $message): string
	{
		return $message;
	}

}

/**
 * @return mixed
 */
function service(string $name)
{
	return $name;
}
