<?php

declare(strict_types=1);

namespace ON\Storage;

final readonly class StorageEntry
{
	public function __construct(
		public string $path,
		public bool $isDirectory,
		public ?int $size = null,
		public ?int $lastModified = null,
	) {
	}
}
