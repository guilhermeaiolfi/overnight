<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior\Upload;

/**
 * Per-flush staging and post-commit cleanup state shared across all roots in a single batch.
 *
 * @internal
 */
final class UploadFlushState
{
	/** @var list<array<string, mixed>> */
	public array $staged = [];

	/** @var array<string, array<string, array<string, mixed>>> */
	public array $pending = [];

	/** @var array<string, array<string, array<string, mixed>>> */
	public array $cleanupOnUpdate = [];

	/** @var array<string, array<string, array<string, mixed>>> */
	public array $cleanupOnDelete = [];
}
