<?php

declare(strict_types=1);

namespace ON\DataIntegration;

use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\Data\ORM\Persistence\FlushResult;
use UnitEnum;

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
		private bool $authorize = true,
	) {
	}

	/** Return an immutable manager that bypasses collection policies while keeping behaviors and validation active. */
	public function withoutAuthorization(): self
	{
		if (! $this->authorize) {
			return $this;
		}

		return new self(
			$this->registry,
			$this->runtime,
			$this->authorization,
			$this->policies,
			$this->behaviors,
			$this->scopes,
			$this->validate,
			false,
		);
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

	/** Translate a registered permission without accepting caller-supplied write values. */
	public function perform(
		string $collection,
		UnitEnum $permission,
		mixed $user = null,
		Key|array|int|string|null $key = null,
		?array $fields = null,
	): array|FlushResult|null {
		$source = $this->collection($collection);
		$operation = $this->behaviors->operationFor($source, $permission) ?? throw new AccessDeniedException($user);

		$read = $operation === Action::List || $operation === Action::Get;
		$needsKey = $operation !== Action::List && $operation !== Action::Create;
		if ($needsKey !== ($key !== null) || (! $read && $fields !== null)) {
			throw new InvalidArgumentException("Invalid key or selection for permission '$permission->name'.");
		}

		$context = new OperationContext(
			$source,
			$operation,
			$user,
			$key === null ? null : $source->getKey($key),
			fields: $fields ?? ($read ? ['*'] : []),
			permission: $permission,
		);

		return $read ? $this->read($context) : $this->write($context);
	}

	private function read(OperationContext $context): ?array
	{
		return $this->run($context, function () use ($context) {
			$selection = new AuthorizedSelection($context, $this->authorization, $this->policies, $this->authorize);
			$scopes = $this->scopes->plan($this->runtime->getScopes(), $selection->collections(), $context->user, $context, $this->authorize);
			$query = $this->runtime->withScopes($scopes)->query($context->collection);
			$selection->select($query);
			if ($context->key === null) {
				return array_map($selection->export(...), $query->fetchAll());
			}
			$row = $query->fetchOne($context->key);

			return $row === null ? null : $selection->export($row);
		});
	}

	private function write(OperationContext $context): FlushResult
	{
		$authorized = clone $context;

		return $this->run($context, function () use ($context, $authorized) {
			$collection = $context->collection;
			$scopes = $this->scopes->plan($this->runtime->getScopes(), [$collection], $context->user, $context, $this->authorize);
			if ($context->key !== null) {
				// Also check owners with relation-only patches, which may emit no owner UPDATE.
				$query = $this->runtime->withScopes($scopes)->query($collection);
				$query->select(...array_map($query->field(...), $collection->getPrimaryKey()));
				if ($query->fetchOne($context->key) === null) {
					throw new AccessDeniedException($context->user);
				}
			}

			$session = $this->runtime->session();
			if ($context->operation === Action::Delete) {
				$session->remove($session->identify($collection, $context->key));
			} else {
				if ($context->permission !== $context->operation && $context->operation === Action::Update && $context->data === []) {
					throw new LogicException("Behavior permission '{$context->permission->name}' must supply write data.");
				}
				$graph = new WriteGraph($session, $this->runtime, $this->authorization, $this->authorize);
				// Pending representation intents are weakly held until admitted.
				$session->sync($graph->stage($context, $authorized));
			}

			$hooks = new FlushHooks($this->behaviors, $context, $scopes);
			$result = $session->flush(
				transformer: $hooks,
				beforeCommit: ($this->validate)(...),
			);
			$hooks->afterCommit($result);

			return $result;
		});
	}

	private function run(OperationContext $context, Closure $next): mixed
	{
		if ($this->authorize) {
			$this->authorization->authorize($context);
		}
		foreach (array_reverse($this->behaviors->forCollection($context->collection)) as [$handler, $options]) {
			$next = static fn () => $handler->handle($context, $next, $options);
		}

		return $next();
	}

	private function collection(string $name): CollectionInterface
	{
		return $this->registry->getCollection($name) ?? throw new InvalidArgumentException("Unknown collection '$name'.");
	}
}
