<?php

declare(strict_types=1);

namespace Tests\ON\Storage;

use DateTimeImmutable;
use InvalidArgumentException;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ON\FS\Path;
use ON\FS\PathRegistry;
use ON\Storage\Driver\LocalStorageDriver;
use ON\Storage\Exception\InvalidStorageKeyException;
use ON\Storage\Exception\UploadValidationException;
use ON\Storage\StorageConfig;
use ON\Storage\StorageManager;
use ON\Storage\UploadedFileStager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;

final class UploadedFileStagerTest extends TestCase
{
	private const ONE_BY_ONE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-stager-' . bin2hex(random_bytes(8));
		mkdir($this->tempDir, 0777, true);
	}

	protected function tearDown(): void
	{
		$this->removeDirectory($this->tempDir);
	}

	public function testStagesFileWithDateTokensChecksumDimensionsAndCustomExtensionSetting(): void
	{
		$storage = new StorageManager(
			(new StorageConfig())->addDisk('local', new LocalStorageDriver(Path::from($this->tempDir))),
			new PathRegistry(['project' => $this->tempDir]),
		);
		$stager = new UploadedFileStager($storage);
		$now = new DateTimeImmutable('2026-07-04 11:22:33');
		$png = base64_decode(self::ONE_BY_ONE_PNG_BASE64, true);
		$this->assertIsString($png);

		$staged = $stager->stage($this->uploadedFile('hero-banner.PNG', $png, 'image/png'), [
			'directory' => 'uploads/{Y}/{m}/{d}/{H}',
			'computeChecksum' => true,
			'readDimensions' => true,
			'now' => $now,
		]);

		$this->assertSame('local', $staged->disk);
		$this->assertStringStartsWith('uploads/2026/07/04/11/', $staged->key);
		$this->assertStringEndsWith('.png', $staged->key);
		$this->assertSame('hero-banner.PNG', $staged->filename);
		$this->assertSame('hero-banner', $staged->title);
		$this->assertSame('png', $staged->extension);
		$this->assertSame('image/png', $staged->mimeType);
		$this->assertSame(strlen($png), $staged->size);
		$this->assertSame(hash('sha256', $png), $staged->checksum);
		$this->assertSame(1, $staged->width);
		$this->assertSame(1, $staged->height);
		$this->assertSame($now, $staged->uploadedAt);
		$this->assertSame($png, $storage->get($staged->key));

		$meta = $staged->metadata();
		$this->assertSame($staged->key, $meta['key']);
		$this->assertSame($staged->checksum, $meta['checksum']);

		// Non-image without extension preservation & null dimensions
		$text = $stager->stage($this->uploadedFile('notes.txt', 'hello', 'text/plain'), [
			'directory' => 'docs',
			'preserveExtension' => false,
			'readDimensions' => true,
		]);
		$this->assertStringStartsWith('docs/', $text->key);
		$this->assertStringNotContainsString('.txt', $text->key);
		$this->assertNull($text->width);
		$this->assertNull($text->height);

		// deleteSilently deletes existing and ignores missing disks/keys
		$stager->deleteSilently('local', $staged->key);
		$this->assertFalse($storage->exists($staged->key));
		$stager->deleteSilently('nonexistent-disk', 'missing.txt');
	}

	public function testRejectsInvalidUploadsAndDirectoryTemplates(): void
	{
		$storage = new StorageManager(
			(new StorageConfig())->addDisk('local', new LocalStorageDriver(Path::from($this->tempDir))),
			new PathRegistry(['project' => $this->tempDir]),
		);
		$stager = new UploadedFileStager($storage);

		UploadedFileStager::validateDirectoryTemplate('articles/{Y}/{m}');

		$cases = [
			'upload error code' => [$this->uploadedFile('a.txt', 'x', 'text/plain', UPLOAD_ERR_INI_SIZE), []],
			'disallowed extension' => [$this->uploadedFile('a.gif', 'GIF89a', 'image/gif'), ['allowedExtensions' => ['png']]],
			'too large via stream' => [
				new UploadedFile((new StreamFactory())->createStream('123456'), null, UPLOAD_ERR_OK, 'a.txt', 'text/plain'),
				['maxSize' => 5],
			],
			'spoofed mime' => [$this->uploadedFile('a.png', 'plain text', 'image/png'), ['allowedMimeTypes' => ['image/*']]],
		];

		foreach ($cases as $label => [$upload, $opts]) {
			try {
				$stager->stage($upload, $opts);
				$this->fail("Expected UploadValidationException for {$label}");
			} catch (UploadValidationException) {
				$this->addToAssertionCount(1);
			}
		}

		$this->assertSame([], iterator_to_array($storage->listContents('', recursive: true)));

		try {
			$stager->stage($this->uploadedFile('a.txt', 'hello', 'text/plain'), [
				'computeChecksum' => true,
				'checksumAlgo' => 'invalid-algo',
			]);
			$this->fail('Expected InvalidArgumentException for unsupported checksum algorithm.');
		} catch (InvalidArgumentException) {
			$this->addToAssertionCount(1);
		}

		$this->expectException(InvalidStorageKeyException::class);
		UploadedFileStager::validateDirectoryTemplate('../outside');
	}

	private function uploadedFile(
		string $filename,
		string $contents,
		string $mime,
		int $error = UPLOAD_ERR_OK,
	): UploadedFileInterface {
		return new UploadedFile(
			(new StreamFactory())->createStream($contents),
			strlen($contents),
			$error,
			$filename,
			$mime,
		);
	}

	private function removeDirectory(string $directory): void
	{
		if (! is_dir($directory)) {
			return;
		}
		foreach (scandir($directory) ?: [] as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$path = $directory . DIRECTORY_SEPARATOR . $entry;
			if (is_dir($path) && ! is_link($path)) {
				$this->removeDirectory($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($directory);
	}
}
