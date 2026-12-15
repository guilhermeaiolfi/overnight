<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use InvalidArgumentException;
use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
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
		private PolicyGate $authorization,
		private PolicyResolver $policies,
		private BehaviorResolver $behaviors,
		private QueryScopePlanner $scopes,
		private ExecutedWriteValidator $validate,
	) {
	}

	public function list(string $collection, array $fields = ['*'], mixed $user = null, ?BehaviorAction $intent = null): array
	{
		return $this->read(new OperationContext($this->collection($collection), Action::List, $user, fields: $fields, intent: $intent));
	}

	public function get(string $collection, Key|array|int|string $key, array $fields = ['*'], mixed $user = null, ?BehaviorAction $intent = null): ?array
	{
		$source = $this->collection($collection);

		return $this->read(new OperationContext($source, Action::Get, $user, $source->getKey($key), fields: $fields, intent: $intent));
	}

	public function create(string $collection, array $data, mixed $user = null, ?BehaviorAction $intent = null): FlushResult
	{
		return $this->write(new OperationContext($this->collection($collection), Action::Create, $user, data: $data, intent: $intent));
	}

	public function update(string $collection, Key|array|int|string $key, array $data, mixed $user = null, ?BehaviorAction $intent = null): FlushResult
	{
		$source = $this->collection($collection);

		return $this->write(new OperationContext($source, Action::Update, $user, $source->getKey($key), $data, intent: $intent));
	}

	public function delete(string $collection, Key|array|int|string $key, mixed $user = null, ?BehaviorAction $intent = null): FlushResult
	{
		$source = $this->collection($collection);

		return $this->write(new OperationContext($source, Action::Delete, $user, $source->getKey($key), intent: $intent));
	}

	private function read(OperationContext $operation): ?array
	{
		return $this->run($operation, function () use ($operation) {
			$selection = new AuthorizedSelection($operation, $this->authorization, $this->policies);
			$scopes = $this->scopes->plan($this->runtime->getScopes(), $selection->collections(), $operation->user, $operation);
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
			$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $operation->user, $operation);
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

			$hooks = new FlushHooks($this->behaviors, $operation, $scopes);
			$result = $session->flush(
				transformer: $hooks,
				beforeCommit: ($this->validate)(...),
			);
			$hooks->afterCommit($result);

			return $result;
		});
	}

	private function run(OperationContext $operation, Closure $next): mixed
	{
		$this->authorization->authorize($operation);
		$intent = $operation->intent;
		if ($intent !== null) {
			if (! BehaviorResolver::has($operation->collection, $intent->behavior())) {
				throw new AccessDeniedException($operation->user);
			}
			$this->authorization->authorize(new OperationContext(
				$operation->collection,
				$intent,
				$operation->user,
				$operation->key,
				$operation->data,
				$operation->fields,
			));
		}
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
