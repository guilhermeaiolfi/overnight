<?php

declare(strict_types=1);

namespace ON\Auth\Storage;

final class ArrayStorage implements StorageInterface
{
	private mixed $contents = null;

	private bool $empty = true;

	public function __construct(mixed $identity = null)
	{
		if ($identity !== null) {
			$this->write($identity);
		}
	}

	public function isEmpty(): bool
	{
		return $this->empty;
	}

	public function read(): mixed
	{
		return $this->contents;
	}

	public function write(mixed $contents): void
	{
		$this->contents = $contents;
		$this->empty = false;
	}

	public function clear(): void
	{
		$this->contents = null;
		$this->empty = true;
	}
}
