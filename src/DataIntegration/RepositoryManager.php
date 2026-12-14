<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use InvalidArgumentException;
use ON\Auth\Action;
use ON\Auth\AuthorizationServiceInterface;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\User\UserInterface;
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
		private AuthorizationServiceInterface $authorization,
		private BehaviorResolver $behaviors,
		private QueryScopePlanner $scopes,
		private ExecutedWriteValidator $validate,
	) {
	}

	public function list(string $collection, array $fields = ['*'], ?UserInterface $user = null): array
	{
		return $this->read(new OperationContext($this->collection($collection), Action::List, $user, fields: $fields));
	}

	public function get(string $collection, Key|array|int|string $key, array $fields = ['*'], ?UserInterface $user = null): ?array
	{
		$source = $this->collection($collection);

		return $this->read(new OperationContext($source, Action::Get, $user, $source->getKey($key), fields: $fields));
	}

	public function create(string $collection, array $data, ?UserInterface $user = null): FlushResult
	{
		return $this->write(new OperationContext($this->collection($collection), Action::Create, $user, data: $data));
	}

	public function update(string $collection, Key|array|int|string $key, array $data, ?UserInterface $user = null): FlushResult
	{
		$source = $this->collection($collection);

		return $this->write(new OperationContext($source, Action::Update, $user, $source->getKey($key), $data));
	}

	public function delete(string $collection, Key|array|int|string $key, ?UserInterface $user = null): FlushResult
	{
		$source = $this->collection($collection);

		return $this->write(new OperationContext($source, Action::Delete, $user, $source->getKey($key)));
	}

	private function read(OperationContext $operation): ?array
	{
		return $this->run($operation, function () use ($operation) {
			$projection = new ReadProjection($operation, $this->authorization);
			$scopes = $this->scopes->plan($this->runtime->getScopes(), $projection->collections(), $operation->user);
			$query = $this->runtime->withScopes($scopes)->query($operation->collection);
			$projection->select($query);
			if ($operation->key === null) {
				return array_map($projection->export(...), $query->fetchAll());
			}
			$row = $query->fetchOne($operation->key);

			return $row === null ? null : $projection->export($row);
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
