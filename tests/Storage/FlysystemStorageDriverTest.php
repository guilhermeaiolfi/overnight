<?php

declare(strict_types=1);

namespace Tests\ON\Storage;

use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\StreamFactory;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToWriteFile;
use ON\FS\PathRegistry;
use ON\Storage\Driver\FlysystemStorageDriver;
use ON\Storage\Exception\FileNotFoundException;
use ON\Storage\Exception\InvalidStorageKeyException;
use ON\Storage\Exception\StorageException;
use ON\Storage\StorageConfig;
use ON\Storage\StorageEntry;
use ON\Storage\StorageManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use stdClass;

final class FlysystemStorageDriverTest extends TestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testThrowsClearExceptionWhenFlysystemIsNotInstalled(): void
	{
		$this->assertFalse(interface_exists(FilesystemOperator::class));

		$thrown = 0;

		try {
			new FlysystemStorageDriver(new stdClass());
		} catch (StorageException $exception) {
			$this->assertStringContainsString('league/flysystem', $exception->getMessage());
			$thrown++;
		}

		try {
			FlysystemStorageDriver::fromAdapter(new stdClass());
		} catch (StorageException $exception) {
			$this->assertStringContainsString('league/flysystem', $exception->getMessage());
			$thrown++;
		}

		$this->assertSame(2, $thrown);
	}

	public function testAllStorageOperationsAndStorageManagerIntegrationWithStubs(): void
	{
		$this->loadStubs();

		$adapter = new class () implements FilesystemAdapter {
			public function read(string $path): string
			{
				return '';
			}
		};

		$driver = FlysystemStorageDriver::fromAdapter($adapter, ['visibility' => 'public'], 'https://s3.example.test/bucket');

		$driver->put('docs/hello.txt', 'hello flysystem');
		$this->assertTrue($driver->exists('docs/hello.txt'));
		$this->assertSame('hello flysystem', $driver->get('docs/hello.txt'));
		$this->assertSame(15, $driver->size('docs/hello.txt'));
		$this->assertSame('text/plain', $driver->mimeType('docs/hello.txt'));
		$this->assertSame(1700000000, $driver->lastModified('docs/hello.txt'));
		$this->assertSame('https://s3.example.test/bucket/docs/hello.txt', $driver->url('docs/hello.txt'));

		// Read stream & write stream (PSR-7 attach/detach + non-detachable fallback + PHP resource)
		$readStream = $driver->readStream('docs/hello.txt');
		$this->assertSame('hello flysystem', $readStream->getContents());
		$readStream->close();

		$psr = (new StreamFactory())->createStream('psr-stream');
		$driver->put('docs/psr.txt', $psr);
		$this->assertSame('psr-stream', $driver->get('docs/psr.txt'));

		$inner = new Stream('php://temp', 'w+b');
		$inner->write('undetachable-stream');
		$inner->rewind();
		$undetachable = new class ($inner) implements StreamInterface {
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
				return null;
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
		$driver->putStream('docs/undetachable.txt', $undetachable);
		$inner->close();
		$this->assertSame('undetachable-stream', $driver->get('docs/undetachable.txt'));

		$res = fopen('php://temp', 'w+b');
		$this->assertNotFalse($res);
		fwrite($res, 'raw-resource');
		$driver->putStream('docs/resource.txt', $res);
		fclose($res);
		$this->assertSame('raw-resource', $driver->get('docs/resource.txt'));

		// Directory, copy, move, listContents, delete
		$driver->createDirectory('docs/sub');
		$driver->copy('docs/hello.txt', 'docs/sub/copied.txt');
		$driver->move('docs/sub/copied.txt', 'docs/moved.txt');
		$this->assertFalse($driver->exists('docs/sub/copied.txt'));
		$this->assertSame('hello flysystem', $driver->get('docs/moved.txt'));

		$listing = iterator_to_array($driver->listContents('docs', recursive: true));
		$this->assertSame(
			['docs/hello.txt', 'docs/moved.txt', 'docs/psr.txt', 'docs/resource.txt', 'docs/sub', 'docs/undetachable.txt'],
			array_map(static fn (StorageEntry $entry): string => $entry->path, $listing),
		);

		$driver->delete('docs/moved.txt');
		$this->assertFalse($driver->exists('docs/moved.txt'));

		$driver->deleteDirectory('docs');
		$this->assertFalse($driver->exists('docs/hello.txt'));

		// StorageConfig / StorageManager flysystem wiring
		$config = (new StorageConfig())->addFlysystemDisk('s3', $adapter, baseUrl: 'https://cdn.example.test/s3');
		$manager = new StorageManager($config, new PathRegistry(['project' => __DIR__]));
		$manager->disk('s3')->put('a/b.txt', 'via-manager');
		$this->assertSame('via-manager', $manager->disk('s3')->get('a/b.txt'));
		$this->assertSame('https://cdn.example.test/s3/a/b.txt', $manager->disk('s3')->url('a/b.txt'));

		// Invalid root delete & key normalization
		$this->expectException(InvalidStorageKeyException::class);
		$driver->deleteDirectory('');
	}

	public function testExceptionTranslationAndConstructorValidation(): void
	{
		$this->loadStubs();

		$failingOperator = new class () implements FilesystemOperator {
			public function write(string $location, string $contents, array $config = []): void
			{
				throw new UnableToWriteFile('Write denied');
			}

			public function writeStream(string $location, mixed $contents, array $config = []): void
			{
			}

			public function read(string $location): string
			{
				return '';
			}

			public function readStream(string $location): mixed
			{
				return null;
			}

			public function delete(string $location): void
			{
			}

			public function fileExists(string $location): bool
			{
				return false;
			}

			public function fileSize(string $location): int
			{
				return 0;
			}

			public function mimeType(string $location): string
			{
				return '';
			}

			public function lastModified(string $location): int
			{
				return 0;
			}

			public function copy(string $source, string $destination, array $config = []): void
			{
			}

			public function move(string $source, string $destination, array $config = []): void
			{
			}

			public function createDirectory(string $location, array $config = []): void
			{
			}

			public function deleteDirectory(string $location): void
			{
			}

			public function listContents(string $location, bool $deep = false): iterable
			{
				return [];
			}
		};

		$driver = new FlysystemStorageDriver($failingOperator);
		$this->assertNull($driver->url('key.txt'));

		try {
			$driver->put('key.txt', 'data');
			$this->fail('Expected StorageException.');
		} catch (StorageException $exception) {
			$this->assertSame('Write denied', $exception->getMessage());
		}

		$emptyFs = new Filesystem(new class () implements FilesystemAdapter {
			public function read(string $path): string
			{
				return '';
			}
		});
		$fsDriver = new FlysystemStorageDriver($emptyFs);

		try {
			$fsDriver->get('absent.txt');
			$this->fail('Expected FileNotFoundException.');
		} catch (FileNotFoundException) {
			$this->addToAssertionCount(1);
		}

		try {
			$fsDriver->size('absent.txt');
			$this->fail('Expected FileNotFoundException.');
		} catch (FileNotFoundException) {
			$this->addToAssertionCount(1);
		}

		$this->expectException(InvalidArgumentException::class);
		new FlysystemStorageDriver(new stdClass());
	}

	private function loadStubs(): void
	{
		require_once __DIR__ . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'FlysystemStubs.php';
	}
}
