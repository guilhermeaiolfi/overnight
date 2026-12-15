<?php

declare(strict_types=1);

namespace ON\Storage;

use ON\Config\Config;

class StorageConfig extends Config
{
	public ?string $default = null;

	/** @var array<string, mixed> */
	public array $disks = [];

	public ?string $diskResolver = null;

	/** @var array<string, StorageDriverInterface|callable|array<string, mixed>|string> */
	private array $runtimeDisks = [];

	/** @var list<callable|string> */
	private array $runtimeDiskResolvers = [];

	public function setDefault(string $name): self
	{
		$this->set('default', $name);

		return $this;
	}

	public function getDefault(): string
	{
		$default = $this->get('default');

		return is_string($default) && $default !== '' ? $default : 'local';
	}

	/**
	 * @param array<string, mixed>|string|StorageDriverInterface|callable $config
	 */
	public function addDisk(string $name, array|string|StorageDriverInterface|callable $config): self
	{
		if (is_string($config) || (is_array($config) && $this->isExportableArray($config))) {
			unset($this->runtimeDisks[$name]);
			$this->set("disks.{$name}", $config);
		} else {
			$this->runtimeDisks[$name] = $config;
		}

		if (! $this->has('default') || $this->get('default') === null || $this->get('default') === '') {
			$this->set('default', $name);
		}

		return $this;
	}

	public function addLocalDisk(
		string $name,
		?string $root = null,
		string $path = 'var',
		?string $subpath = null,
		?string $baseUrl = null,
		int $directoryPermissions = 0755,
		int $filePermissions = 0644,
	): self {
		$definition = [
			'driver' => 'local',
			'path' => $path,
			'directoryPermissions' => $directoryPermissions,
			'filePermissions' => $filePermissions,
		];

		if ($root !== null) {
			$definition['root'] = $root;
		}
		if ($subpath !== null) {
			$definition['subpath'] = $subpath;
		}
		if ($baseUrl !== null) {
			$definition['baseUrl'] = $baseUrl;
		}

		return $this->addDisk($name, $definition);
	}

	/**
	 * @param array<string, mixed> $config
	 */
	public function addFlysystemDisk(
		string $name,
		object|string $adapterOrFilesystem,
		bool $isFilesystem = false,
		array $config = [],
		?string $baseUrl = null,
	): self {
		if (is_object($adapterOrFilesystem)) {
			$this->runtimeDisks[$name] = [
				'driver' => 'flysystem',
				$isFilesystem ? 'filesystem' : 'adapter' => $adapterOrFilesystem,
				'config' => $config,
				'baseUrl' => $baseUrl,
			];

			if (! $this->has('default') || $this->get('default') === null || $this->get('default') === '') {
				$this->set('default', $name);
			}

			return $this;
		}

		return $this->addDisk($name, [
			'driver' => 'flysystem',
			$isFilesystem ? 'filesystem' : 'adapter' => $adapterOrFilesystem,
			'config' => $config,
			'baseUrl' => $baseUrl,
		]);
	}

	public function getDisk(string $name): mixed
	{
		if (array_key_exists($name, $this->runtimeDisks)) {
			return $this->runtimeDisks[$name];
		}

		return $this->get("disks.{$name}");
	}

	public function hasDisk(string $name): bool
	{
		return array_key_exists($name, $this->runtimeDisks) || $this->has("disks.{$name}");
	}

	public function hasAnyDisk(): bool
	{
		return $this->runtimeDisks !== [] || $this->get('disks', []) !== [];
	}

	public function setDiskResolver(callable|string|null $resolver): self
	{
		if ($resolver === null || is_string($resolver)) {
			$this->set('diskResolver', $resolver);

			return $this;
		}

		$this->runtimeDiskResolvers[] = $resolver;

		return $this;
	}

	/**
	 * @return list<callable|string>
	 */
	public function getDiskResolvers(): array
	{
		$resolvers = $this->runtimeDiskResolvers;
		$configured = $this->get('diskResolver');
		if (is_string($configured) && $configured !== '') {
			$resolvers[] = $configured;
		}

		return $resolvers;
	}

	private function isExportableArray(array $value): bool
	{
		foreach ($value as $item) {
			if (is_object($item) || is_resource($item)) {
				return false;
			}
			if (is_array($item) && ! $this->isExportableArray($item)) {
				return false;
			}
		}

		return true;
	}
}
