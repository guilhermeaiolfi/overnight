<?php

declare(strict_types=1);

namespace ON\DataIntegration\Behavior;

use InvalidArgumentException;
use ON\Auth\CollectionPolicyInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Registry;
use ON\DataIntegration\BehaviorCompiler;

final class FilesCollection
{
	public const DEFAULT_NAME = 'files';

	/**
	 * Define a Directus-compatible global files collection and optionally attach FileUpload + a policy.
	 *
	 * @param array<string, mixed> $uploadOptions
	 * @param class-string<CollectionPolicyInterface>|null $policy
	 */
	public static function define(
		Registry $registry,
		?BehaviorCompiler $hooks = null,
		string $name = self::DEFAULT_NAME,
		string $idType = 'int',
		?string $disk = null,
		string $directory = '',
		array $uploadOptions = [],
		?string $policy = null,
	): CollectionInterface {
		if (! in_array($idType, ['int', 'string'], true)) {
			throw new InvalidArgumentException("FilesCollection idType must be 'int' or 'string'.");
		}

		$collection = $registry->collection($name)->primaryKey('id');
		if ($idType === 'int') {
			$collection->field('id', 'int')->autoIncrement(true)->end();
		} else {
			$collection->field('id', 'string')->maxLength(36)->generator(UuidGenerator::class)->end();
		}

		$collection
			->field('storage', 'string')->maxLength(64)->nullable(false)->end()
			->field('filename_disk', 'string')->maxLength(255)->nullable(false)->end()
			->field('filename_download', 'string')->maxLength(255)->nullable(true)->end()
			->field('title', 'string')->maxLength(255)->nullable(true)->end()
			->field('type', 'string')->maxLength(128)->nullable(true)->end()
			->field('filesize', 'int')->nullable(true)->end()
			->field('uploaded_on', 'datetime')->nullable(true)->end();

		if ($hooks !== null) {
			$behaviorOptions = array_replace(
				[
					'field' => 'filename_disk',
					'disk' => $disk,
					'directory' => $directory,
					'metadata' => [
						'disk' => 'storage',
						'filename' => 'filename_download',
						'title' => 'title',
						'mimeType' => 'type',
						'size' => 'filesize',
						'uploadedAt' => 'uploaded_on',
					],
				],
				$uploadOptions,
			);

			$collectionHooks = $hooks->collection($name)->use(FileUpload::class, $behaviorOptions);
			if ($policy !== null) {
				$collectionHooks->policy($policy);
			}
		}

		return $collection;
	}
}
