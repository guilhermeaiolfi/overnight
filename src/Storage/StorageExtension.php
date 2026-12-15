<?php

declare(strict_types=1);

namespace ON\Storage;

use ON\Config\Init\Event\ConfigConfigureEvent;
use ON\Config\Init\Event\ConfigReadyEvent;
use ON\Container\Init\Event\ContainerConfigureEvent;
use ON\Extension\AbstractExtension;
use ON\Init\Attribute\Before;
use ON\Init\Attribute\On;
use ON\Storage\Container\StorageManagerFactory;

class StorageExtension extends AbstractExtension
{
	public const ID = 'storage';

	#[Before]
	public function onConfigConfigure(ConfigConfigureEvent $event): void
	{
		$config = $event->config->get(StorageConfig::class);

		if (is_string($this->options['default'] ?? null) && $this->options['default'] !== '') {
			$config->setDefault($this->options['default']);
		}

		$disks = $this->options['disks'] ?? null;
		if (is_array($disks)) {
			foreach ($disks as $name => $definition) {
				if (! is_string($name)) {
					continue;
				}
				if ((is_string($definition) && $definition !== '') || (is_array($definition) && $this->isExportableArray($definition))) {
					$config->addDisk($name, $definition);
				}
			}
		}

		$resolver = $this->options['diskResolver'] ?? null;
		if (is_string($resolver) && $resolver !== '') {
			$config->setDiskResolver($resolver);
		}
	}

	#[Before]
	public function onConfigReady(ConfigReadyEvent $event): void
	{
		$config = $event->config->get(StorageConfig::class);

		$disks = $this->options['disks'] ?? null;
		if (is_array($disks)) {
			foreach ($disks as $name => $definition) {
				if (! is_string($name)) {
					continue;
				}
				if ($definition instanceof StorageDriverInterface || is_callable($definition)) {
					$config->addDisk($name, $definition);
				} elseif (is_array($definition) && ! $this->isExportableArray($definition)) {
					$config->addDisk($name, $definition);
				}
			}
		}

		$resolver = $this->options['diskResolver'] ?? null;
		if (is_callable($resolver)) {
			$config->setDiskResolver($resolver);
		}

		if (! $config->hasAnyDisk()) {
			$config->addLocalDisk('local', path: 'var', subpath: 'storage');
		}
	}

	#[On]
	public function onContainerConfigure(ContainerConfigureEvent $event): void
	{
		$event->containerConfig->addFactory(StorageManager::class, StorageManagerFactory::class);
		$event->containerConfig->addAlias(StorageDriverInterface::class, StorageManager::class);
	}

	private function isExportableArray(array $value): bool
	{
		foreach ($value as $item) {
			if (is_object($item)) {
				return false;
			}
			if (is_array($item) && ! $this->isExportableArray($item)) {
				return false;
			}
		}

		return true;
	}
}
