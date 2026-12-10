<?php

declare(strict_types=1);

namespace ON\DB;

use ON\Config\Config;
use ON\DB\Migration\MigrationConfig;

class DatabaseConfig extends Config
{
	public function addDatabase(
		string $name,
		?string $dsn = null,
		?array $attributes = [],
		?string $username = "",
		?string $password = "",
		?string $class = PdoDatabase::class,
		?string $wrapper_class = null,
		?array $options = [],
		bool $persistent = false,
		bool $debug = false,
		string $prefix = '',
		?bool $insert_returning = null,
	) {
		$this->set("databases.{$name}", [
			"dsn" => $dsn,
			"attributes" => $attributes,
			"username" => $username,
			"password" => $password,
			"class" => $class,
			"wrapper_class" => $wrapper_class,
			"options" => $options,
			"persistent" => $persistent,
			"debug" => $debug,
			"prefix" => $prefix,
			"insert_returning" => $insert_returning,
		]);

		if (! $this->get('default')) {
			$this->set('default', $name);
		}

		return $this;
	}

	/**
	 * @param MigrationConfig|array<string, mixed> $config
	 */
	public function setMigrationConfig(MigrationConfig|array $config): self
	{
		$migration = is_array($config) ? MigrationConfig::fromArray($config) : $config;
		$this->set('migration', $migration);

		return $this;
	}

	public function getMigrationConfig(): MigrationConfig
	{
		$migration = $this->get('migration');
		if ($migration instanceof MigrationConfig) {
			return $migration;
		}
		if (is_array($migration)) {
			return MigrationConfig::fromArray($migration);
		}

		return new MigrationConfig();
	}

	public function hasDefault(): bool
	{
		return $this->has('default');
	}

	public function setDefault(string $name)
	{
		$this->set('default', $name);

		return $this;
	}

	public function getDatabase(string $name): array
	{
		return $this->get("databases.{$name}");
	}

	public function getDefault()
	{
		if (! $this->hasDefault()) {
			return null;
		}
		$name = $this->get('default');

		return $this->get("databases.{$name}");
	}

	public function getDefaultName()
	{
		return $this->get('default');
	}
}
