<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\HeaderTypes;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\Type;
use function array_push;
use function sprintf;
use function strpos;

/**
 * A header's @orisai-spaghetti-var-out or @orisai-spaghetti-var-optional tag that does not name a type and a variable,
 * or whose type, or the type of its @return, is unresolvable or names an unknown class.
 *
 * @implements Rule<FileNode>
 */
final class HeaderOutputTagRule implements Rule
{

	private SummaryStore $store;

	private FileTypeMapper $fileTypeMapper;

	private ReflectionProvider $reflectionProvider;

	private SiteFile $siteFile;

	private TypeDescriptions $descriptions;

	public function __construct(
		SummaryStore $store,
		FileTypeMapper $fileTypeMapper,
		ReflectionProvider $reflectionProvider,
		SiteFile $siteFile,
		TypeDescriptions $descriptions
	)
	{
		$this->descriptions = $descriptions;
		$this->siteFile = $siteFile;
		$this->store = $store;
		$this->fileTypeMapper = $fileTypeMapper;
		$this->reflectionProvider = $reflectionProvider;
	}

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$file = $this->siteFile->of($scope);
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($file));
		$summary = $this->store->get($file);
		if ($summary === null) {
			return [];
		}

		$errors = [];
		foreach ($summary->invalidOutputs as [$tag, $value, $line]) {
			$errors[] = Findings::message(sprintf(
				'PHPDoc tag %s has invalid value (%s): it needs a type and a variable.',
				$tag,
				$value,
			))
				->identifier('orisai.spaghetti.headerOutputInvalid')
				->line($line)
				->tip(strpos($tag, 'optional') !== false
					? 'Declare an optional input of the included file as @orisai-spaghetti-var-optional Type $name.'
					: 'Declare an output of the included file as @orisai-spaghetti-var-out Type $name.')
				->build();
		}

		// What PHPStan's InvalidPhpDocVarTagTypeRule reports of a @var tag, with its messages and identifiers.
		$tags = [];
		foreach ([$summary->outputTags, $summary->optionalTags] as $tagged) {
			foreach ($tagged as $name => [$type, $line, $tag]) {
				$tags[] = [$name, $type, $line, $tag];
			}
		}

		foreach ($tags as [$name, $type, $line, $tag]) {
			$varTag = $this->fileTypeMapper->getResolvedPhpDoc(
				$file,
				null,
				null,
				null,
				'/** @var ' . $type . ' $' . $name . ' */',
			)->getVarTags()[$name] ?? null;
			if ($varTag === null) {
				continue; // @codeCoverageIgnore the printed type always reads back
			}

			$described = sprintf('PHPDoc tag %s for variable $%s', $tag, $name);
			if (HeaderTypes::isUnresolvable($varTag->getType())) {
				$errors[] = Findings::message(sprintf('%s contains unresolvable type.', $described))
					->identifier('varTag.unresolvableType')
					->line($line)
					->build();
			} else {
				array_push($errors, ...$this->unknownClasses($varTag->getType(), $described, $line));
			}
		}

		$signature = $this->store->signatureOf($file);
		if ($signature !== null && $signature['unresolvable'] !== null) {
			$errors[] = Findings::message('PHPDoc tag @return contains unresolvable type.')
				->identifier('return.unresolvableType')
				->line($signature['unresolvable'])
				->build();
		}

		$returns = $signature['returns'] ?? null;
		if ($returns !== null) {
			array_push(
				$errors,
				...$this->unknownClasses($this->descriptions->resolve($returns[0]), 'PHPDoc tag @return', $returns[1]),
			);
		}

		return $errors;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	private function unknownClasses(Type $type, string $described, int $line): array
	{
		$errors = [];
		foreach ($type->getReferencedClasses() as $class) {
			if ($this->reflectionProvider->hasClass($class)) {
				continue;
			}

			$errors[] = Findings::message(sprintf('%s contains unknown class %s.', $described, $class))
				->identifier('class.notFound')
				->line($line)
				->tip('Learn more at https://phpstan.org/user-guide/discovering-symbols')
				->build();
		}

		return $errors;
	}

}
