<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam;

use OriPhpstan\Spaghetti\Seam\MainRun;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function escapeshellarg;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function getmypid;
use function is_array;
use function is_file;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function serialize;
use function stream_get_contents;
use function time;
use function touch;
use function unserialize;
use const PHP_BINARY;

final class MainRunTest extends TestCase
{

	private const Checked = ['path' => '/store.ser', 'identity' => 'abc'];

	private const Worker = ['worker', '--port', '1', '--identifier=x'];

	private string $directory;

	protected function setUp(): void
	{
		if (!is_file('/proc/self/stat')) {
			self::markTestSkipped('The system tells no parent of a parent.');
		}

		$this->directory = TempDirectory::path('main-run');
	}

	public function testAWorkerReadsWhatTheProcessThatSpawnedItPublished(): void
	{
		self::assertNull($this->askedBy(self::Worker));
		$run = new MainRun($this->directory);
		$run->publish(self::Checked);

		self::assertEquals(self::Checked, $this->askedBy(self::Worker));
		self::assertEquals(self::Checked, $this->askedBy(self::Worker, true));
		self::assertNull($run->ofMain());
	}

	public function testAnotherCommandReadsNothing(): void
	{
		(new MainRun($this->directory))->publish(self::Checked);

		self::assertNull($this->askedBy(['analyse', '--port', '1', '--identifier=x']));
		self::assertNull($this->askedBy(['worker', '--port', '1']));
		self::assertNull($this->askedBy(['worker', '--port', '1', '--', '--identifier=x']));
	}

	public function testTheFileOfAnEarlierProcessOfTheSameIdIsNotRead(): void
	{
		(new MainRun($this->directory))->publish(self::Checked);
		$path = $this->directory . '/' . getmypid();
		$published = unserialize((string) file_get_contents($path), ['allowed_classes' => false]);
		self::assertIsArray($published);
		file_put_contents($path, serialize(['started' => '1'] + $published));

		self::assertNull($this->askedBy(self::Worker));
	}

	public function testTheFilesKilledProcessesLeftAreDeleted(): void
	{
		$run = new MainRun($this->directory);
		$run->publish(self::Checked);
		touch($this->directory . '/1', time() - 100_000);
		touch($this->directory . '/2', time() - 1_000);
		$run->publish(self::Checked);

		self::assertFileDoesNotExist($this->directory . '/1');
		self::assertFileExists($this->directory . '/2');
	}

	/**
	 * @param list<string> $arguments
	 * @return array<mixed>|null
	 */
	private function askedBy(array $arguments, bool $throughShell = false): ?array
	{
		$command = [PHP_BINARY, __DIR__ . '/main-run.php', ...$arguments];
		if ($throughShell) {
			$line = '';
			foreach ($command as $part) {
				$line .= escapeshellarg($part) . ' ';
			}

			$command = ['/bin/sh', '-c', $line . '; exit $?'];
		}

		$process = proc_open(
			$command,
			[1 => ['pipe', 'w']],
			$pipes,
			null,
			['MAIN_RUN_DIRECTORY' => $this->directory] + getenv(),
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		proc_close($process);

		$answer = json_decode($output, true);
		self::assertTrue($answer === null || is_array($answer), $output);

		return $answer;
	}

}
