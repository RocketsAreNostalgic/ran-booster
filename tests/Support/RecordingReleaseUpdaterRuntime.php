<?php

declare(strict_types=1);

namespace RAN\Tests\Support;

/** Records native-target registrar arguments for host composition tests. */
final class RecordingReleaseUpdaterRuntime {
	public string $method = '';

	/** @var array<array-key, mixed> */
	public array $arguments = array();

	public function plugin( mixed ...$arguments ): object {
		$this->method    = 'plugin';
		$this->arguments = $arguments;

		return new class() {};
	}

	public function theme( mixed ...$arguments ): object {
		$this->method    = 'theme';
		$this->arguments = $arguments;

		return new class() {};
	}

	public function releases( mixed ...$arguments ): object {
		$this->method    = 'releases';
		$this->arguments = $arguments;

		return new class() {};
	}
}
