<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti;

use InvalidArgumentException;
use function array_keys;
use function implode;
use function in_array;
use function sprintf;

/**
 * The options under parameters.orisai.spaghetti, every one defaulted by extension.neon; an unknown one is rejected.
 */
final class SpaghettiConfiguration
{

	private const Path = ['parameters', 'orisai', 'spaghetti'];

	private const Options = ['workingDirectory', 'includePath', 'bootstrapFiles', 'entryScripts', 'unseenCallsMayRead'];

	/** @var array<mixed> */
	private array $config;

	/**
	 * @param array<mixed> $config
	 */
	public function __construct(array $config)
	{
		foreach (array_keys($config) as $option) {
			if (!in_array($option, self::Options, true)) {
				throw new InvalidArgumentException(
					sprintf("Unexpected item '%s'.", implode("\u{a0}›\u{a0}", [...self::Path, $option])),
				);
			}
		}

		$this->config = $config;
	}

	/**
	 * @return mixed
	 */
	public function get(string $option)
	{
		return $this->config[$option];
	}

}
