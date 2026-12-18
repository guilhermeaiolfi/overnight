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

interface UploadStrategyInterface
{
	/** Add fields or update their metadata on the mutable collection builder. */
	public function define(Collection $collection, UploadFieldOptions $options): void;

	/**
	 * @return array{checksum: bool, dimensions: bool}
	 */
	public function stagingRequirements(CollectionInterface $collection, UploadFieldOptions $options): array;

	public function prepare(
		Session $session,
		CollectionInterface $collection,
		StagedUpload $staged,
		UploadFieldOptions $options,
		OperationContext $context,
	): mixed;

	/**
	 * @return array<string, mixed> Field values (or ValueRefs) to apply onto the RowEffect.
	 */
	public function apply(
		FlushDraft $draft,
		RowEffect $effect,
		StagedUpload $staged,
		mixed $prepared,
		UploadFieldOptions $options,
	): array;

	/**
	 * @return array<string, mixed> Additional column updates when the upload field is cleared to null.
	 */
	public function applyClear(RowEffect $effect, UploadFieldOptions $options): array;

	/**
	 * @return list<string> Extra column names needed from the existing DB row before replace/delete.
	 */
	public function previousColumns(UploadFieldOptions $options): array;

	/**
	 * @param array<string, mixed> $previous
	 */
	public function captureCleanup(CollectionInterface $collection, array $previous, UploadFieldOptions $options): mixed;

	public function shouldCleanupAfterUpdate(ExecutedWrite $write, mixed $captured, UploadFieldOptions $options): bool;

	public function cleanupSignature(mixed $captured): ?string;

	public function cleanupCommitted(mixed $captured): void;

	/**
	 * @param array<string, ExecutedWrite> $appliedByHash
	 */
	public function cleanupOrphan(mixed $prepared, array $appliedByHash): void;
}
