<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior\Upload;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Session;
use ON\Storage\StagedUpload;

abstract class AbstractUploadStrategy implements UploadStrategyInterface
{
	public function define(Collection $collection, UploadFieldOptions $options): void
	{
		$field = $collection->hasField($options->field)
			? $collection->field($options->field)
			: $collection->field($options->field, 'string')->nullable(true);
		$field->metadata('upload', true);
	}

	public function stagingRequirements(CollectionInterface $collection, UploadFieldOptions $options): array
	{
		return ['checksum' => false, 'dimensions' => false];
	}

	public function prepare(
		Session $session,
		CollectionInterface $collection,
		StagedUpload $staged,
		UploadFieldOptions $options,
		OperationContext $context,
	): mixed {
		return null;
	}

	public function apply(
		FlushDraft $draft,
		RowEffect $effect,
		StagedUpload $staged,
		mixed $prepared,
		UploadFieldOptions $options,
	): array {
		return [$options->field => $staged->key];
	}

	public function applyClear(RowEffect $effect, UploadFieldOptions $options): array
	{
		return [];
	}

	public function previousColumns(UploadFieldOptions $options): array
	{
		return [];
	}

	public function captureCleanup(CollectionInterface $collection, array $previous, UploadFieldOptions $options): mixed
	{
		return null;
	}

	public function shouldCleanupAfterUpdate(ExecutedWrite $write, mixed $captured, UploadFieldOptions $options): bool
	{
		return true;
	}

	public function cleanupSignature(mixed $captured): ?string
	{
		return null;
	}

	public function cleanupCommitted(mixed $captured): void
	{
	}

	public function cleanupOrphan(mixed $prepared, array $appliedByHash): void
	{
	}
}
