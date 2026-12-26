<?php

use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;

final class BodyValueExtension implements ResultCacheValueExtension
{

	public static function returnedIn(string $file, string $function): string
	{
		return preg_match(
			"~function $function\\(\\).*?return '(\\w*)'~s",
			(string) file_get_contents($file),
			$match,
		) === 1 ? $match[1] : '';
	}

	public function getValue(string $key): string
	{
		return self::returnedIn($key, 'valued');
	}

	public function keyToResultCache(string $key): string
	{
		return $key;
	}

	public function keyFromResultCache(string $storedKey): string
	{
		return $storedKey;
	}

}
