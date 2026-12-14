<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use InvalidArgumentException;
use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PermissionAuthorizationInterface;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\Data\ORM\Persistence\FlushResult;

final readonly class RepositoryManager
{
	public function __construct(
		private Registry $registry,
		private DataRuntime $runtime,
		private PermissionAuthorizationInterface $authorization,
		private PolicyResolver $policies,
		private BehaviorResolver $behaviors,
		private QueryScopePlanner $scopes,
		private ExecutedWriteValidator $validate,
	) {
	}

	public function list(string $collection, array $fields = ['*'], mixed $user = null): array
	{
		return $this->read(new OperationContext($this->collection($collection), Action::List, $user, fields: $fields));
	}

	public function get(string $collection, Key|array|int|string $key, array $fields = ['*'], mixed $user = null): ?array
	{
		$source = $this->collection($collection);

		return $this->read(new OperationContext($source, Action::Get, $user, $source->getKey($key), fields: $fields));
	}

	public function create(string $collection, array $data, mixed $user = null): FlushResult
	{
		return $this->write(new OperationContext($this->collection($collection), Action::Create, $user, data: $data));
	}

	public function update(string $collection, Key|array|int|string $key, array $data, mixed $user = null): FlushResult
	{
		$source = $this->collection($collection);

		return $this->write(new OperationContext($source, Action::Update, $user, $source->getKey($key), $data));
	}

	public function delete(string $collection, Key|array|int|string $key, mixed $user = null): FlushResult
	{
		$source = $this->collection($collection);

		return $this->write(new OperationContext($source, Action::Delete, $user, $source->getKey($key)));
	}

	private function read(OperationContext $operation): ?array
	{
		return $this->run($operation, function () use ($operation) {
			$selection = new AuthorizedSelection($operation, $this->authorization, $this->policies);
			$scopes = $this->scopes->plan($this->runtime->getScopes(), $selection->collections(), $operation->user);
			$query = $this->runtime->withScopes($scopes)->query($operation->collection);
			$selection->select($query);
			if ($operation->key === null) {
				return array_map($selection->export(...), $query->fetchAll());
			}
			$row = $query->fetchOne($operation->key);

			return $row === null ? null : $selection->export($row);
		});
	}

	private function write(OperationContext $operation): FlushResult
	{
		return $this->run($operation, function () use ($operation) {
			$collection = $operation->collection;
			$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $operation->user);
			if ($operation->key !== null) {
				// Also check owners with relation-only patches, which may emit no owner UPDATE.
				$query = $this->runtime->withScopes($scopes)->query($collection);
				$query->select(...array_map($query->field(...), $collection->getPrimaryKey()));
				if ($query->fetchOne($operation->key) === null) {
					throw new AccessDeniedException($operation->user);
				}
			}

			$session = $this->runtime->session();
			if ($operation->action === Action::Delete) {
				$session->remove($session->identify($collection, $operation->key));
			} else {
				$graph = new WriteGraph($session, $this->runtime, $this->authorization);
				// Pending representation intents are weakly held until admitted.
				$session->sync($graph->stage($operation));
			}

			return $session->flush(
				transformer: new FlushHooks($this->behaviors, $operation, $scopes),
				beforeCommit: ($this->validate)(...),
			);
		});
	}

	private function run(OperationContext $operation, Closure $next): mixed
	{
		$this->authorization->authorize($operation);
		foreach (array_reverse($this->behaviors->forCollection($operation->collection)) as [$handler, $options]) {
			$next = static fn () => $handler->handle($operation, $next, $options);
		}

		return $next();
	}

	private function collection(string $name): CollectionInterface
	{
		return $this->registry->getCollection($name) ?? throw new InvalidArgumentException("Unknown collection '$name'.");
	}
}
