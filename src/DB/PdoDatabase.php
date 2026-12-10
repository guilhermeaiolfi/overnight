<?php

declare(strict_types=1);

namespace ON\DB;

use Exception;
use ON\DB\DebugPDO\DebugPDO;
use ON\DB\DebugPDO\LoggingPDOStatement;
use PDO;
use Throwable;

class PdoDatabase implements ClosableDatabaseInterface
{
	protected $resource;
	protected $connection;
	protected ?PDO $rawConnection = null;
	protected bool $persistent = false;
	protected string $prefix = '';
	protected ?bool $insertReturning = null;

	public function __construct(
		protected string $name,
		protected DatabaseConfig $config
	) {
		$parameters = $config->get("databases.{$name}");

		$dsn = ! empty($parameters["dsn"]) ? $parameters["dsn"] : null;
		$username = ! empty($parameters["username"]) ? $parameters["username"] : null;
		$password = ! empty($parameters["password"]) ? $parameters["password"] : null;
		$options = ! empty($parameters["options"]) ? $parameters["options"] : [];
		$this->prefix = is_string($parameters['prefix'] ?? null) ? $parameters['prefix'] : '';
		$this->insertReturning = is_bool($parameters['insert_returning'] ?? null) ? $parameters['insert_returning'] : null;

		// Persistent connections
		if (! empty($parameters["persistent"]) && empty($options[PDO::ATTR_PERSISTENT])) {
			$options[PDO::ATTR_PERSISTENT] = true;
		}
		$this->persistent = ! empty($options[PDO::ATTR_PERSISTENT]);

		try {
			$this->rawConnection = $this->connection = $this->resource = new PDO($dsn, $username, $password, $options);

			if (! empty($parameters["wrapper_class"]) && class_exists($parameters["wrapper_class"])) {
				$this->connection = $this->resource = new $parameters["wrapper_class"]($this->connection);
			}

			// If no PDO wrapper is active, use a logging statement class for prepare/execute.
			if (! empty($parameters["debug"]) && ! $this->connection instanceof DebugPDO) {
				$this->connection->setAttribute(
					PDO::ATTR_STATEMENT_CLASS,
					[LoggingPDOStatement::class, []]
				);
			}

			// default connection attributes
			$attributes = [
				// lets generate exceptions instead of silent failures
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			];

			if (is_array($parameters['attributes'])) {
				foreach ((array)$parameters['attributes'] as $key => $value) {
					$attributes[is_string($key) && strpos($key, '::') ? constant($key) : $key] = is_string($value) && strpos($value, '::') ? constant($value) : $value;
				}
			}

			foreach ($attributes as $key => $value) {
				$this->connection->setAttribute($key, $value);
			}

			if (isset($parameters["init_queries"]) && is_array($parameters["init_queries"])) {
				foreach ((array)$parameters['init_queries'] as $query) {
					$this->connection->exec($query);
				}
			}
		} catch (Exception $e) {
			throw new Exception($e->getMessage(), 0, $e);
		}
	}

	public function getConnection(): mixed
	{
		return $this->connection;
	}

	public function getResource(): mixed
	{
		return $this->resource;
	}

	public function setConnection($connection)
	{
		$this->connection = $connection;
		$this->rawConnection = $connection instanceof PDO ? $connection : null;
		$this->persistent = false;
		if ($this->rawConnection !== null) {
			try {
				$this->persistent = (bool) $this->rawConnection->getAttribute(PDO::ATTR_PERSISTENT);
			} catch (Throwable) {
				$this->persistent = false;
			}
		}
	}

	public function setResource($resource)
	{
		$this->resource = $resource;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getPrefix(): string
	{
		return $this->prefix;
	}

	public function getInsertReturning(): ?bool
	{
		return $this->insertReturning;
	}

	public function getRawConnection(): ?PDO
	{
		return $this->rawConnection;
	}

	public function setName(string $name): void
	{
		$this->name = $name;
	}

	public function close(): void
	{
		$rawConnection = $this->rawConnection;
		$connection = $this->connection;
		$this->rawConnection = null;
		$this->connection = null;
		$this->resource = null;

		if ($this->persistent) {
			return;
		}

		$pdo = $rawConnection ?? ($connection instanceof PDO ? $connection : null);
		if ($pdo !== null && $pdo->inTransaction()) {
			$pdo->rollBack();
		}
	}
}
