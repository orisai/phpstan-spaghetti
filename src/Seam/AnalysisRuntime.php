<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\BootstrapFilesLoader;
use OriPhpstan\Trace\Support\PhpstanRuntimeStubs;

final class AnalysisRuntime
{

	private BootstrapFilesLoader $bootstrapFilesLoader;

	public function __construct(BootstrapFilesLoader $bootstrapFilesLoader)
	{
		$this->bootstrapFilesLoader = $bootstrapFilesLoader;
	}

	public function prepare(): void
	{
		PhpstanRuntimeStubs::ensureLoaded();
		$this->bootstrapFilesLoader->load();
	}

}
