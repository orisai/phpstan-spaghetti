<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Behaviour;

use Closure;
use Nette\Forms\Container;
use Nette\Forms\Controls\TextInput;
use Nette\Forms\Form;
use Nette\InvalidArgumentException;
use Nette\InvalidStateException;
use PHPUnit\Framework\TestCase;
use function get_class;
use function orisai_spaghetti_form_in_function;

final class FormIncludeBehaviourTest extends TestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/forms';

	public function testAnIncludedFileReadsTheIncludersFormAndWhatItAddsStays(): void
	{
		$probe = self::probe();
		$seen = [];
		$form = new Form();
		$form->addText('email');
		$form->addSubmit('send');
		$built = $form;

		include self::Fixtures . '/handler.php';

		self::assertSame($built, $form);
		self::assertSame([TextInput::class, 'missing', ['email']], $seen);
		self::assertSame(TextInput::class, $probe($form, 'late'));
		self::assertSame('missing', $probe($form, 'nope'));
	}

	public function testAnIncludeInAFunctionAddsToTheFunctionsForm(): void
	{
		require_once self::Fixtures . '/in_function.php';

		self::assertSame(
			[TextInput::class, 'missing', ['email'], TextInput::class],
			orisai_spaghetti_form_in_function(self::probe()),
		);
	}

	public function testIncludeOnceAddsOnceAndARepeatedPlainIncludeFailsOnTheSecondAdd(): void
	{
		$form = new Form();

		include_once self::Fixtures . '/once.php';
		$again = include_once self::Fixtures . '/once.php';

		self::assertTrue($again);
		self::assertSame(['once'], self::names($form));

		$form = new Form();
		include self::Fixtures . '/once.php';
		self::assertSame(['once'], self::names($form));
		$this->expectException(InvalidStateException::class);
		$this->expectExceptionMessage("Component with name 'once' already exists.");
		include self::Fixtures . '/once.php';
	}

	public function testAConditionalIncludeAddsOnlyWhereItRuns(): void
	{
		foreach ([true, false] as $condition) {
			$probe = self::probe();
			$seen = [];
			$form = new Form();
			$form->addText('email');
			if ($condition) {
				include self::Fixtures . '/handler.php';
			}

			self::assertSame($condition ? TextInput::class : 'missing', $probe($form, 'late'));
			self::assertSame($condition ? [TextInput::class, 'missing', ['email']] : [], $seen);
		}
	}

	public function testAFileIncludedByTwoScriptsReadsTheFormOfEach(): void
	{
		$probe = self::probe();
		$seen = [];
		$form = new Form();
		$form->addText('email');
		include self::Fixtures . '/reads.php';
		$form = new Form();
		$form->addInteger('age');
		include self::Fixtures . '/reads.php';

		self::assertSame(
			[TextInput::class, 'missing', 'missing', 'missing', TextInput::class, 'missing'],
			$seen,
		);
		self::assertSame('missing', $probe($form, 'email'));
	}

	public function testAFileIncludedBeforeAnAddDoesNotSeeTheField(): void
	{
		$probe = self::probe();
		$seen = [];
		$form = new Form();
		$form->addText('email');
		include self::Fixtures . '/reads.php';
		$form->addText('later');

		self::assertSame([TextInput::class, 'missing', 'missing'], $seen);
		self::assertSame(TextInput::class, $probe($form, 'later'));
	}

	/**
	 * @return Closure(Container, string): string
	 */
	private static function probe(): Closure
	{
		return static function (Container $form, string $name): string {
			try {
				return get_class($form[$name]);
			} catch (InvalidArgumentException $e) {
				return 'missing';
			}
		};
	}

	/**
	 * @return list<string>
	 */
	private static function names(Container $form): array
	{
		$names = [];
		foreach ($form->getComponents() as $name => $component) {
			$names[] = (string) $name;
		}

		return $names;
	}

}
