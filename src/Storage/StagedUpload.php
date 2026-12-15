<?php

declare(strict_types=1);

namespace ON\Storage;

use DateTimeImmutable;

final readonly class StagedUpload
{
	public function __construct(
		public string $disk,
		public string $key,
		public string $filename,
		public string $mimeType,
		public int $size,
		public string $title,
		public DateTimeImmutable $uploadedAt,
		public ?string $extension = null,
		public ?string $checksum = null,
		public ?int $width = null,
		public ?int $height = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function metadata(): array
	{
		return [
			'key' => $this->key,
			'disk' => $this->disk,
			'filename' => $this->filename,
			'mimeType' => $this->mimeType,
			'size' => $this->size,
			'title' => $this->title,
			'uploadedAt' => $this->uploadedAt,
			'extension' => $this->extension,
			'checksum' => $this->checksum,
			'width' => $this->width,
			'height' => $this->height,
		];
	}
}
