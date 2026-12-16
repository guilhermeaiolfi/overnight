<?php

declare(strict_types=1);

namespace ON\Storage;

use InvalidArgumentException;
use ON\FS\DirectoryPathInterface;
use ON\FS\Path;
use ON\FS\PathRegistry;
use ON\Storage\Driver\FlysystemStorageDriver;
use ON\Storage\Driver\LocalStorageDriver;
use ON\Storage\Exception\DiskNotConfiguredException;
use ON\Storage\Exception\StorageException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\StreamInterface;

final class StorageManager implements StorageDriverInterface
{
	/** @var array<string, StorageDriverInterface> */
	private array $drivers = [];

	/** @var list<callable|string> */
	private array $diskResolvers = [];

	public function __construct(
		private readonly StorageConfig $config,
		private readonly PathRegistry $paths,
		private readonly ?ContainerInterface $container = null,
	) {
		foreach ($config->getDiskResolvers() as $resolver) {
			$this->diskResolvers[] = $resolver;
		}
	}

	public function register(string $name, StorageDriverInterface $driver): self
	{
		$this->drivers[$name] = $driver;

		return $this;
	}

	public function addDiskResolver(callable|string $resolver): self
	{
		$this->diskResolvers[] = $resolver;

		return $this;
	}

	public function setDefaultDisk(string $name): self
	{
		$this->config->setDefault($name);

		return $this;
	}

	public function getDefaultDiskName(): string
	{
		return $this->config->getDefault();
	}

	public function hasDisk(string $name): bool
	{
		return isset($this->drivers[$name]) || $this->config->hasDisk($name);
	}

	public function disk(?string $name = null): StorageDriverInterface
	{
		$diskName = $name === null || $name === '' ? $this->getDefaultDiskName() : $name;

		if (isset($this->drivers[$diskName])) {
			return $this->drivers[$diskName];
		}

		$definition = $this->config->getDisk($diskName);
		if ($definition === null) {
			$definition = $this->resolveDynamicDisk($diskName);
		}

		if ($definition === null) {
			throw new DiskNotConfiguredException(sprintf('Storage disk "%s" is not configured.', $diskName));
		}

		return $this->drivers[$diskName] = $this->instantiateDriver($diskName, $definition);
	}

	public function put(string $key, string|StreamInterface $contents, array $options = []): void
	{
		$this->disk()->put($key, $contents, $options);
	}

	public function putStream(string $key, mixed $stream, array $options = []): void
	{
		$this->disk()->putStream($key, $stream, $options);
	}

	public function get(string $key): string
	{
		return $this->disk()->get($key);
	}

	public function readStream(string $key): StreamInterface
	{
		return $this->disk()->readStream($key);
	}

	public function delete(string $key): void
	{
		$this->disk()->delete($key);
	}

	public function exists(string $key): bool
	{
		return $this->disk()->exists($key);
	}

	public function size(string $key): int
	{
		return $this->disk()->size($key);
	}

	public function mimeType(string $key): ?string
	{
		return $this->disk()->mimeType($key);
	}

	public function lastModified(string $key): int
	{
		return $this->disk()->lastModified($key);
	}

	public function url(string $key): ?string
	{
		return $this->disk()->url($key);
	}

	public function copy(string $source, string $destination): void
	{
		$this->disk()->copy($source, $destination);
	}

	public function move(string $source, string $destination): void
	{
		$this->disk()->move($source, $destination);
	}

	public function createDirectory(string $directory): void
	{
		$this->disk()->createDirectory($directory);
	}

	public function deleteDirectory(string $directory): void
	{
		$this->disk()->deleteDirectory($directory);
	}

	public function listContents(string $directory = '', bool $recursive = false): iterable
	{
		return $this->disk()->listContents($directory, $recursive);
	}

	private function resolveDynamicDisk(string $diskName): mixed
	{
		foreach ($this->diskResolvers as $resolver) {
			$callable = $this->resolveCallable($resolver);
			$resolved = $callable($diskName, $this);
			if ($resolved !== null) {
				return $resolved;
			}
		}

		return null;
	}

	private function instantiateDriver(string $diskName, mixed $definition): StorageDriverInterface
	{
		if ($definition instanceof StorageDriverInterface) {
			return $definition;
		}

		if (is_callable($definition)) {
			$driver = $definition($this, $diskName);
			if (! $driver instanceof StorageDriverInterface) {
				throw new StorageException(sprintf('Storage disk "%s" factory must return %s.', $diskName, StorageDriverInterface::class));
			}

			return $driver;
		}

		if (is_string($definition) && $this->container !== null && $this->container->has($definition)) {
			$driver = $this->container->get($definition);
			if (! $driver instanceof StorageDriverInterface) {
				throw new StorageException(sprintf('Storage disk "%s" service "%s" must implement %s.', $diskName, $definition, StorageDriverInterface::class));
			}

			return $driver;
		}

		if (! is_array($definition)) {
			throw new StorageException(sprintf('Invalid configuration for storage disk "%s".', $diskName));
		}

		$driverType = $definition['driver'] ?? 'local';
		if (! is_string($driverType) || $driverType === '') {
			throw new StorageException(sprintf('Storage disk "%s" driver must be a non-empty string.', $diskName));
		}

		if ($driverType === 'local') {
			return $this->buildLocalDriver($definition);
		}

		if ($driverType === 'flysystem') {
			return $this->buildFlysystemDriver($diskName, $definition);
		}

		if ($this->container !== null && $this->container->has($driverType)) {
			$driver = $this->container->get($driverType);
			if (! $driver instanceof StorageDriverInterface) {
				throw new StorageException(sprintf('Storage driver "%s" must implement %s.', $driverType, StorageDriverInterface::class));
			}

			return $driver;
		}

		if (class_exists($driverType) && is_a($driverType, StorageDriverInterface::class, true)) {
			return new $driverType(...(array) ($definition['options'] ?? []));
		}

		throw new DiskNotConfiguredException(sprintf('Unsupported driver "%s" for storage disk "%s".', $driverType, $diskName));
	}

	/**
	 * @param array<string, mixed> $definition
	 */
	private function buildLocalDriver(array $definition): LocalStorageDriver
	{
		$baseUrl = isset($definition['baseUrl']) && is_string($definition['baseUrl']) ? $definition['baseUrl'] : null;
		$dirPermissions = (int) ($definition['directoryPermissions'] ?? 0755);
		$filePermissions = (int) ($definition['filePermissions'] ?? 0644);

		$root = $definition['root'] ?? null;
		if ($root instanceof DirectoryPathInterface) {
			return new LocalStorageDriver($root, $baseUrl, $dirPermissions, $filePermissions);
		}

		if (is_string($root) && trim($root) !== '') {
			$resolvedRoot = Path::from($root, $this->paths->get('project'));

			return new LocalStorageDriver($resolvedRoot, $baseUrl, $dirPermissions, $filePermissions);
		}

		$pathName = is_string($definition['path'] ?? null) && $definition['path'] !== ''
			? $definition['path']
			: 'var';
		$subpath = isset($definition['subpath']) && is_string($definition['subpath'])
			? $definition['subpath']
			: (! array_key_exists('path', $definition) ? 'storage' : null);

		return LocalStorageDriver::fromPathRegistry(
			$this->paths,
			$pathName,
			$subpath,
			$baseUrl,
			$dirPermissions,
			$filePermissions,
		);
	}

	/**
	 * @param array<string, mixed> $definition
	 */
	private function buildFlysystemDriver(string $diskName, array $definition): FlysystemStorageDriver
	{
		$baseUrl = isset($definition['baseUrl']) && is_string($definition['baseUrl']) ? $definition['baseUrl'] : null;

		if (isset($definition['filesystem'])) {
			$filesystem = $this->resolveServiceOrCallable($definition['filesystem'], $diskName);
			if (! is_object($filesystem)) {
				throw new StorageException(sprintf('Flysystem disk "%s" requires a FilesystemOperator object.', $diskName));
			}

			return new FlysystemStorageDriver($filesystem, $baseUrl);
		}

		if (isset($definition['adapter'])) {
			$adapter = $this->resolveServiceOrCallable($definition['adapter'], $diskName);
			if (! is_object($adapter)) {
				throw new StorageException(sprintf('Flysystem disk "%s" requires a FilesystemAdapter object.', $diskName));
			}

			return FlysystemStorageDriver::fromAdapter(
				$adapter,
				is_array($definition['config'] ?? null) ? $definition['config'] : [],
				$baseUrl,
			);
		}

		throw new StorageException(sprintf('Flysystem disk "%s" requires either "filesystem" or "adapter".', $diskName));
	}

	private function resolveServiceOrCallable(mixed $value, string $diskName): mixed
	{
		if (is_callable($value)) {
			return $value($this, $diskName);
		}

		if (is_string($value)) {
			if ($this->container !== null && $this->container->has($value)) {
				return $this->container->get($value);
			}
			if (class_exists($value)) {
				return new $value();
			}
		}

		return $value;
	}

	private function resolveCallable(callable|string $resolver): callable
	{
		if (is_callable($resolver)) {
			return $resolver;
		}

		if ($this->container !== null && $this->container->has($resolver)) {
			$resolved = $this->container->get($resolver);
			if (is_callable($resolved)) {
				return $resolved;
			}
		}

		if (class_exists($resolver)) {
			$instance = new $resolver();
			if (is_callable($instance)) {
				return $instance;
			}
		}

		throw new InvalidArgumentException(sprintf('Storage disk resolver "%s" is not callable.', $resolver));
	}
}
