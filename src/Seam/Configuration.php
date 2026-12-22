<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\InferenceInputs;

/**
 * What the configuration gives PHPStan's inference and its parser, through the tracing core's reader of it.
 *
 * @phpstan-type Code array{files: array<string, string>, packages: array<string, string>}
 */
final class Configuration
{

	private InferenceInputs $inputs;

	public function __construct(InferenceInputs $inputs)
	{
		$this->inputs = $inputs;
	}

	/**
	 * @param list<string> $leftOut parameters no answer depends on
	 * @return array{parameters: array<string, mixed>, files: array<string, string|null>, configFiles: array<string, string>, extensions: Code}
	 */
	public function ofInference(array $leftOut): array
	{
		return [
			'parameters' => $this->inputs->parameters($leftOut),
			'files' => $this->inputs->files(),
			'configFiles' => $this->inputs->definitions(),
			'extensions' => $this->inputs->extensions(),
		];
	}

	/**
	 * @param list<string> $tags
	 * @return Code
	 */
	public function codeOfServices(array $tags): array
	{
		return $this->inputs->classFiles($this->inputs->classesTagged($tags));
	}

	/**
	 * @param class-string $class
	 * @return Code
	 */
	public function codeOf(string $class): array
	{
		return $this->inputs->classFiles([$class]);
	}

}
