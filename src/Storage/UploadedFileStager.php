<?php

declare(strict_types=1);

namespace ON\Storage;

use DateTimeImmutable;
use finfo;
use InvalidArgumentException;
use ON\Storage\Exception\StorageException;
use ON\Storage\Exception\UploadValidationException;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

final class UploadedFileStager
{
	public function __construct(
		private readonly StorageManager $storage,
	) {
	}

	public static function validateDirectoryTemplate(string $directory): void
	{
		if ($directory === '') {
			return;
		}

		StorageKey::normalizeDirectory(strtr($directory, ['{Y}' => '2026', '{m}' => '01', '{d}' => '01', '{H}' => '00']));
	}

	/**
	 * Validate, inspect, and stream an uploaded file into a configured storage disk.
	 *
	 * @param array{
	 *   disk?: string|null,
	 *   directory?: string,
	 *   maxSize?: int|null,
	 *   allowedMimeTypes?: list<string>,
	 *   allowedExtensions?: list<string>,
	 *   preserveExtension?: bool,
	 *   computeChecksum?: bool,
	 *   checksumAlgo?: string,
	 *   readDimensions?: bool,
	 *   now?: DateTimeImmutable|null,
	 * } $options
	 */
	public function stage(UploadedFileInterface $file, array $options = []): StagedUpload
	{
		if ($file->getError() !== UPLOAD_ERR_OK) {
			throw new UploadValidationException($this->uploadErrorMessage($file->getError()));
		}

		$clientFilename = $this->sanitizeFilename($file->getClientFilename());
		$extension = strtolower((string) pathinfo($clientFilename, PATHINFO_EXTENSION));

		$allowedExtensions = array_values(array_filter(array_map(
			static fn (mixed $ext): string => ltrim(strtolower(trim((string) $ext)), '.'),
			is_array($options['allowedExtensions'] ?? null) ? $options['allowedExtensions'] : [],
		), static fn (string $v): bool => $v !== ''));
		if ($allowedExtensions !== [] && ($extension === '' || ! in_array($extension, $allowedExtensions, true))) {
			throw new UploadValidationException(sprintf(
				'File extension "%s" is not allowed.',
				$extension !== '' ? $extension : 'none',
			));
		}

		$maxSize = $options['maxSize'] ?? null;
		$reportedSize = $file->getSize();
		if ($maxSize !== null && $reportedSize !== null && $reportedSize > $maxSize) {
			throw new UploadValidationException(sprintf('Uploaded file exceeds the maximum allowed size of %d bytes.', $maxSize));
		}

		$allowedMimeTypes = array_values(array_filter(array_map(
			static fn (mixed $mime): string => strtolower(trim((string) $mime)),
			is_array($options['allowedMimeTypes'] ?? null) ? $options['allowedMimeTypes'] : [],
		), static fn (string $v): bool => $v !== ''));

		$computeChecksum = (bool) ($options['computeChecksum'] ?? false);
		$checksumAlgo = (string) ($options['checksumAlgo'] ?? 'sha256');
		if ($computeChecksum && ($checksumAlgo === '' || ! in_array($checksumAlgo, hash_algos(), true))) {
			throw new InvalidArgumentException("Unsupported checksum algorithm '{$checksumAlgo}'.");
		}
		$hashCtx = $computeChecksum ? hash_init($checksumAlgo) : null;

		$temp = @fopen('php://temp', 'w+b');
		if ($temp === false) {
			throw new StorageException('Unable to allocate temporary upload stream.');
		}

		try {
			$stream = $file->getStream();
			if ($stream->isSeekable()) {
				$stream->rewind();
			}

			$size = 0;
			$sniff = '';
			while (! $stream->eof()) {
				$chunk = $stream->read(8192);
				if ($chunk === '') {
					break;
				}
				$size += strlen($chunk);
				if ($maxSize !== null && $size > $maxSize) {
					throw new UploadValidationException(sprintf('Uploaded file exceeds the maximum allowed size of %d bytes.', $maxSize));
				}
				if (strlen($sniff) < 8192) {
					$sniff .= substr($chunk, 0, 8192 - strlen($sniff));
				}
				if ($hashCtx !== null) {
					hash_update($hashCtx, $chunk);
				}
				if (@fwrite($temp, $chunk) === false) {
					throw new StorageException('Failed buffering uploaded file.');
				}
			}

			$mimeType = $this->detectMimeType($sniff, $file->getClientMediaType());
			if ($allowedMimeTypes !== [] && ! $this->isAllowedMimeType($mimeType, $allowedMimeTypes)) {
				throw new UploadValidationException(sprintf('File MIME type "%s" is not allowed.', $mimeType));
			}

			$width = null;
			$height = null;
			if (($options['readDimensions'] ?? false) && str_starts_with($mimeType, 'image/') && function_exists('getimagesizefromstring')) {
				@rewind($temp);
				$imageBytes = @stream_get_contents($temp);
				if (is_string($imageBytes) && $imageBytes !== '') {
					$dimensions = @getimagesizefromstring($imageBytes);
					if (is_array($dimensions)) {
						$width = (int) $dimensions[0];
						$height = (int) $dimensions[1];
					}
				}
			}

			$now = ($options['now'] ?? null) instanceof DateTimeImmutable ? $options['now'] : new DateTimeImmutable();
			$directory = $this->expandDirectory((string) ($options['directory'] ?? ''), $now);
			$preserveExtension = (bool) ($options['preserveExtension'] ?? true);
			$safeExt = $preserveExtension && preg_match('/^[a-z0-9]{1,16}$/', $extension) === 1
				? '.' . $extension
				: '';
			$basename = bin2hex(random_bytes(16)) . $safeExt;
			$key = StorageKey::normalize($directory === '' ? $basename : $directory . '/' . $basename);

			$diskName = is_string($options['disk'] ?? null) && $options['disk'] !== ''
				? $options['disk']
				: $this->storage->getDefaultDiskName();
			@rewind($temp);
			$this->storage->disk($diskName)->putStream($key, $temp);
		} finally {
			@fclose($temp);
		}

		$stem = trim((string) pathinfo($clientFilename, PATHINFO_FILENAME));

		return new StagedUpload(
			disk: $diskName,
			key: $key,
			filename: $clientFilename,
			mimeType: $mimeType,
			size: $size,
			title: $stem !== '' ? $stem : $clientFilename,
			uploadedAt: $now,
			extension: $extension !== '' ? $extension : null,
			checksum: $hashCtx !== null ? hash_final($hashCtx) : null,
			width: $width,
			height: $height,
		);
	}

	public function deleteSilently(string $disk, string $key): void
	{
		try {
			$this->storage->disk($disk)->delete($key);
		} catch (Throwable) {
			// Best-effort cleanup never masks primary errors or fails committed writes.
		}
	}

	private function expandDirectory(string $template, DateTimeImmutable $now): string
	{
		if ($template === '') {
			return '';
		}

		$expanded = strtr($template, [
			'{Y}' => $now->format('Y'),
			'{m}' => $now->format('m'),
			'{d}' => $now->format('d'),
			'{H}' => $now->format('H'),
		]);

		return StorageKey::normalizeDirectory($expanded);
	}

	private function sanitizeFilename(?string $filename): string
	{
		$normalized = str_replace('\\', '/', (string) $filename);
		$base = trim(basename($normalized));
		$base = preg_replace('/[\x00-\x1F\x7F]/', '', $base) ?? '';

		return $base === '' || $base === '.' || $base === '..' ? 'upload' : $base;
	}

	private function detectMimeType(string $sniff, ?string $clientMediaType): string
	{
		if ($sniff !== '' && class_exists(finfo::class)) {
			$finfo = new finfo(FILEINFO_MIME_TYPE);
			$detected = $finfo->buffer($sniff);
			if (is_string($detected) && $detected !== '') {
				return strtolower($detected);
			}
		}

		$client = strtolower(trim(explode(';', (string) $clientMediaType, 2)[0]));

		return $client !== '' ? $client : 'application/octet-stream';
	}

	/**
	 * @param list<string> $allowed
	 */
	private function isAllowedMimeType(string $mimeType, array $allowed): bool
	{
		foreach ($allowed as $pattern) {
			if ($pattern === $mimeType) {
				return true;
			}
			if (str_ends_with($pattern, '/*') && str_starts_with($mimeType, substr($pattern, 0, -1))) {
				return true;
			}
		}

		return false;
	}

	private function uploadErrorMessage(int $error): string
	{
		return match ($error) {
			UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds the maximum allowed upload size.',
			UPLOAD_ERR_PARTIAL => 'Uploaded file was only partially uploaded.',
			UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
			UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary upload folder.',
			UPLOAD_ERR_CANT_WRITE => 'Failed to write uploaded file to disk.',
			UPLOAD_ERR_EXTENSION => 'File upload stopped by PHP extension.',
			default => 'Invalid file upload.',
		};
	}
}
