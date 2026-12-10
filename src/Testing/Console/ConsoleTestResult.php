<?php

declare(strict_types=1);

namespace ON\Testing\Console;

use PHPUnit\Framework\Assert;
use Symfony\Component\Console\Command\Command;

final readonly class ConsoleTestResult
{
	public function __construct(
		private int $statusCode,
		private string $output,
	) {
	}

	public function statusCode(): int
	{
		return $this->statusCode;
	}

	public function output(): string
	{
		return $this->output;
	}

	public function assertExitCode(int $expected): self
	{
		Assert::assertSame(
			$expected,
			$this->statusCode,
			"Expected console exit code {$expected}, got {$this->statusCode}. Output:\n{$this->output}"
		);

		return $this;
	}

	public function assertSuccessful(): self
	{
		return $this->assertExitCode(Command::SUCCESS);
	}

	public function assertFailed(): self
	{
		Assert::assertNotSame(
			Command::SUCCESS,
			$this->statusCode,
			"Expected console command to fail, but it succeeded. Output:\n{$this->output}"
		);

		return $this;
	}

	public function assertOutputContains(string $needle): self
	{
		Assert::assertStringContainsString($needle, $this->output);

		return $this;
	}

	public function assertOutputNotContains(string $needle): self
	{
		Assert::assertStringNotContainsString($needle, $this->output);

		return $this;
	}
}
