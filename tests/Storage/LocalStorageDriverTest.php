<?php

declare(strict_types=1);

namespace Tests\ON\Storage;

use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\StreamFactory;
use ON\FS\Path;
use ON\FS\PathRegistry;
use ON\Storage\Driver\LocalStorageDriver;
use ON\Storage\Exception\FileNotFoundException;
use ON\Storage\Exception\InvalidStorageKeyException;
use ON\Storage\Exception\StorageException;
use ON\Storage\StorageEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Throwable;

final class LocalStorageDriverTest extends TestCase
{
	private string $tempRoot;

	protected function setUp(): void
	{
		$this->tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'overnight-local-storage-' . bin2hex(random_bytes(8));
		mkdir($this->tempRoot, 0777, true);
	}

	protected function tearDown(): void
	{
		$this->removeDirectory($this->tempRoot);
	}

	public function testPutGetReadStreamOverwriteMetadataAndDelete(): void
	{
		$driver = new LocalStorageDriver(Path::from($this->tempRoot), baseUrl: 'https://cdn.example.test/files');

		$this->assertFalse($driver->exists('docs/readme.txt'));

		$driver->put('docs/readme.txt', 'hello world');
		$this->assertTrue($driver->exists('docs/readme.txt'));
		$this->assertSame('hello world', $driver->get('docs/readme.txt'));
		$this->assertSame(11, $driver->size('docs/readme.txt'));
		$this->assertSame('text/plain', $driver->mimeType('docs/readme.txt'));
		$this->assertGreaterThan(0, $driver->lastModified('docs/readme.txt'));
		$this->assertSame('https://cdn.example.test/files/docs/readme.txt', $driver->url('docs/readme.txt'));

		// Atomic overwrite
		$driver->put('docs/readme.txt', 'updated');
		$this->assertSame('updated', $driver->get('docs/readme.txt'));

		// Read via PSR-7 stream and close resource promptly on Windows
		$stream = $driver->readStream('docs/readme.txt');
		$this->assertSame('updated', $stream->getContents());
		$stream->close();

		// Delete & idempotent repeat
		$driver->delete('docs/readme.txt');
		$this->assertFalse($driver->exists('docs/readme.txt'));
		$driver->delete('docs/readme.txt');

		$noUrlDriver = new LocalStorageDriver(Path::from($this->tempRoot));
		$this->assertNull($noUrlDriver->url('docs/readme.txt'));
	}

	public function testPutStreamAcceptsResourcesAndPsr7StreamsIncludingUnseekable(): void
	{
		$driver = new LocalStorageDriver(Path::from($this->tempRoot));

		// PHP stream resource (starts mid-stream to verify rewind)
		$resource = fopen('php://temp', 'w+b');
		$this->assertNotFalse($resource);
		fwrite($resource, 'resource-body');
		fseek($resource, 4);
		$driver->putStream('streams/from-resource.txt', $resource);
		fclose($resource);
		$this->assertSame('resource-body', $driver->get('streams/from-resource.txt'));

		// PSR-7 StreamInterface via put()
		$psrStream = (new StreamFactory())->createStream('psr7-body');
		$psrStream->read(3);
		$driver->put('streams/from-psr.txt', $psrStream);
		$psrStream->close();
		$this->assertSame('psr7-body', $driver->get('streams/from-psr.txt'));

		// Non-seekable PSR-7 StreamInterface wrapper
		$inner = new Stream('php://temp', 'w+b');
		$inner->write('unseekable-body');
		$inner->rewind();
		$nonSeekable = new class ($inner) implements StreamInterface {
			public function __construct(private readonly StreamInterface $inner)
			{
			}

			public function __toString(): string
			{
				return (string) $this->inner;
			}

			public function close(): void
			{
				$this->inner->close();
			}

			public function detach(): mixed
			{
				return $this->inner->detach();
			}

			public function getSize(): ?int
			{
				return $this->inner->getSize();
			}

			public function tell(): int
			{
				return $this->inner->tell();
			}

			public function eof(): bool
			{
				return $this->inner->eof();
			}

			public function isSeekable(): bool
			{
				return false;
			}

			public function seek(int $offset, int $whence = SEEK_SET): void
			{
			}

			public function rewind(): void
			{
			}

			public function isWritable(): bool
			{
				return false;
			}

			public function write(string $string): int
			{
				return 0;
			}

			public function isReadable(): bool
			{
				return true;
			}

			public function read(int $length): string
			{
				return $this->inner->read($length);
			}

			public function getContents(): string
			{
				return $this->inner->getContents();
			}

			public function getMetadata(?string $key = null): mixed
			{
				return $this->inner->getMetadata($key);
			}
		};

		$driver->putStream('streams/non-seekable.txt', $nonSeekable);
		$inner->close();
		$this->assertSame('unseekable-body', $driver->get('streams/non-seekable.txt'));

		$this->expectException(InvalidArgumentException::class);
		$driver->putStream('streams/invalid.txt', 'not-a-stream');
	}

	public function testCopyMoveDirectoriesListingAndPathRegistry(): void
	{
		$paths = new PathRegistry([
			'project' => $this->tempRoot,
			'var' => 'runtime-var',
		]);
		$driver = LocalStorageDriver::fromPathRegistry($paths, path: 'var', subpath: 'uploads/public', baseUrl: '/media/');

		$expectedRoot = rtrim($paths->get('var')->getAbsolutePath(), '/\\')
			. DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'public';
		$this->assertSame($expectedRoot, rtrim($driver->getRoot()->getAbsolutePath(), '/\\'));
		$this->assertSame(
			$expectedRoot . DIRECTORY_SEPARATOR . '2026' . DIRECTORY_SEPARATOR . 'a.txt',
			$driver->resolvePath('2026/a.txt'),
		);

		$driver->createDirectory('empty/sub');
		$this->assertDirectoryExists($expectedRoot . DIRECTORY_SEPARATOR . 'empty' . DIRECTORY_SEPARATOR . 'sub');

		$driver->put('2026/a.txt', 'alpha');
		$driver->copy('2026/a.txt', '2026/a-copy.txt');
		$driver->copy('2026/a.txt', '2026/a.txt');
		$this->assertSame('alpha', $driver->get('2026/a-copy.txt'));

		$driver->move('2026/a-copy.txt', 'archive/b.txt');
		$driver->move('archive/b.txt', 'archive/b.txt');
		$this->assertFalse($driver->exists('2026/a-copy.txt'));
		$this->assertSame('alpha', $driver->get('archive/b.txt'));
		$this->assertSame('/media/archive/b.txt', $driver->url('archive/b.txt'));

		$shallow = iterator_to_array($driver->listContents('', recursive: false));
		$shallowPaths = array_map(static fn (StorageEntry $entry): string => $entry->path, $shallow);
		$this->assertSame(['2026', 'archive', 'empty'], $shallowPaths);

		$recursive = iterator_to_array($driver->listContents('', recursive: true));
		$recursiveMap = [];
		foreach ($recursive as $entry) {
			$recursiveMap[$entry->path] = $entry->isDirectory;
		}
		$this->assertTrue($recursiveMap['2026']);
		$this->assertFalse($recursiveMap['2026/a.txt']);
		$this->assertFalse($recursiveMap['archive/b.txt']);
		$this->assertTrue($recursiveMap['empty/sub']);

		$driver->deleteDirectory('archive');
		$this->assertFalse($driver->exists('archive/b.txt'));

		// Missing sub directory is idempotent
		$driver->deleteDirectory('non-existent');

		$this->expectException(InvalidStorageKeyException::class);
		$driver->deleteDirectory('');
	}

	public function testMissingKeysThrowFileNotFoundException(): void
	{
		$driver = new LocalStorageDriver(Path::from($this->tempRoot));

		foreach ([
			static fn () => $driver->get('missing.txt'),
			static fn () => $driver->readStream('missing.txt'),
			static fn () => $driver->size('missing.txt'),
			static fn () => $driver->mimeType('missing.txt'),
			static fn () => $driver->lastModified('missing.txt'),
			static fn () => $driver->copy('missing.txt', 'copy.txt'),
			static fn () => $driver->move('missing.txt', 'moved.txt'),
		] as $call) {
			try {
				$call();
				$this->fail('Expected FileNotFoundException.');
			} catch (FileNotFoundException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	#[DataProvider('unsafeKeyProvider')]
	public function testRejectsUnsafeAndTraversalKeys(string $badKey): void
	{
		$driver = new LocalStorageDriver(Path::from($this->tempRoot));

		foreach ([
			static fn () => $driver->resolvePath($badKey),
			static fn () => $driver->put($badKey, 'x'),
			static fn () => $driver->exists($badKey),
			static fn () => $driver->delete($badKey),
		] as $call) {
			try {
				$call();
				$this->fail(sprintf('Expected InvalidStorageKeyException for key "%s".', $badKey));
			} catch (InvalidStorageKeyException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	/**
	 * @return iterable<string, array{0: string}>
	 */
	public static function unsafeKeyProvider(): iterable
	{
		yield 'empty' => [''];
		yield 'whitespace' => ['   '];
		yield 'single-slash' => ['/'];
		yield 'dot' => ['.'];
		yield 'double-dot' => ['..'];
		yield 'parent-traversal' => ['../secret.txt'];
		yield 'nested-traversal' => ['a/../../secret.txt'];
		yield 'normalized-dot-segment' => ['a/../b.txt'];
		yield 'dot-segment-middle' => ['a/./b.txt'];
		yield 'absolute-posix' => ['/etc/passwd'];
		yield 'absolute-backslash' => ['\\etc\\passwd'];
		yield 'windows-backslash' => ['a\\b.txt'];
		yield 'windows-drive-forward' => ['C:/windows/win.ini'];
		yield 'windows-drive-backslash' => ['C:\\win.ini'];
		yield 'scheme-prefix' => ['file://etc/passwd'];
		yield 'null-byte' => ["a\0b.txt"];
		yield 'newline-control' => ["bad\nname.txt"];
		yield 'windows-ads-colon' => ['folder/file.txt:stream'];
		yield 'trailing-dot' => ['bad.'];
		yield 'trailing-space' => ['bad '];
		yield 'trailing-slash' => ['folder/'];
		yield 'empty-middle-segment' => ['a//b.txt'];
	}

	public function testRejectsSymlinkEscapingDiskRoot(): void
	{
		$diskRoot = $this->tempRoot . DIRECTORY_SEPARATOR . 'disk';
		$outsideDir = $this->tempRoot . DIRECTORY_SEPARATOR . 'outside';
		mkdir($diskRoot, 0777, true);
		mkdir($outsideDir, 0777, true);
		file_put_contents($outsideDir . DIRECTORY_SEPARATOR . 'secret.txt', 'top-secret');

		$linkPath = $diskRoot . DIRECTORY_SEPARATOR . 'escape';
		if (! @symlink($outsideDir, $linkPath)) {
			$this->markTestSkipped('Symbolic link creation is not permitted in this environment.');
		}

		$driver = new LocalStorageDriver(Path::from($diskRoot));
		$this->assertFalse($driver->exists('escape/secret.txt'));

		try {
			$driver->put('escape/pwn.txt', 'nope');
			$this->fail('Expected symlink traversal to be rejected.');
		} catch (Throwable $exception) {
			$this->assertInstanceOf(StorageException::class, $exception);
		}

		$this->expectException(InvalidStorageKeyException::class);
		$driver->resolvePath('escape/secret.txt');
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
			if (is_link($path)) {
				if (is_dir($path) && DIRECTORY_SEPARATOR === '\\') {
					@rmdir($path);
				} else {
					@unlink($path);
				}
			} elseif (is_dir($path)) {
				$this->removeDirectory($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($directory);
	}
}
