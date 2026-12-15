<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use ON\Auth\Action;
use ON\Auth\Exception\AccessDeniedException;
use ON\Auth\PolicyGate;
use ON\Auth\PolicyResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Query\SelectQuery;
use ON\DataIntegration\BehaviorResolver;
use ON\DataIntegration\OperationContext;
use ON\DataIntegration\QueryScopePlanner;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Query\Parser\DirectusQueryParser;
use ON\RestApi\Query\QueryContext;
use ON\RestApi\Query\RestConditionTag;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\RegistrySupportTrait;
use ON\RestApi\Support\RestIdentityResolver;
use UnitEnum;

final class ListAction implements RestActionInterface
{
	use RegistrySupportTrait;

	private DirectusQueryParser $parser;

	public function __construct(
		private Registry $registry,
		private DataRuntime $runtime,
		private RestApiConfig $config,
		private PolicyGate $authorization,
		private PolicyResolver $policies,
		private BehaviorResolver $behaviors,
		private QueryScopePlanner $scopes,
		private RestIdentityResolver $identity,
		?DirectusQueryParser $parser = null,
	) {
		$this->parser = $parser ?? new DirectusQueryParser($runtime);
	}

	public function __invoke(array $params, mixed $payload = null, ?array $options = null): mixed
	{
		$payload = is_array($payload) ? $payload : [];
		$options = ($options ?? []) + [
			'output' => PhpRepresentation::class,
		];
		$collection = $this->getCollectionOrThrow($this->registry, (string) ($params['collection'] ?? ''));
		$queryParams = is_array($payload['query'] ?? null) ? $payload['query'] : [];
		$user = $this->identity->resolve($options);
		$permission = ($options['permission'] ?? null) instanceof UnitEnum ? $options['permission'] : null;

		return $this->execute($collection, $queryParams, $user, (string) $options['output'], $permission);
	}

	/**
	 * @param array<string, mixed> $queryParams
	 * @return array<string, mixed>
	 */
	public function execute(
		CollectionInterface $collection,
		array $queryParams,
		mixed $user,
		string $output = PhpRepresentation::class,
		?UnitEnum $permission = null,
	): array {
		if ($permission !== null && $permission !== Action::List && $this->behaviors->operationFor($collection, $permission) !== Action::List) {
			throw new AccessDeniedException($user);
		}
		$operation = new OperationContext($collection, Action::List, $user, permission: $permission);
		$context = QueryContext::fromConfig($this->config);
		$plan = $this->parser->authorize($operation, $queryParams, $context, $this->authorization, $this->policies);

		$next = function () use ($collection, $queryParams, $context, $operation, $plan, $output): array {
			$scopes = $this->scopes->plan($this->runtime->getScopes(), $plan->collections, $operation->user, $operation);
			$scopedRuntime = $this->runtime->withScopes($scopes);
			$query = $this->parser->parse($collection, $queryParams, $context, $scopedRuntime, $plan);

			if ($context->isAggregate()) {
				$result = $this->aggregate($query, $context);

				return [
					'data' => map($result)
						->args($collection)
						->from(PhpRepresentation::class)
						->as($output)
						->collection()
						->to([]),
				];
			}

			$result = $this->list($query, $context);
			$rows = array_map(
				static fn (array $row): array => $plan->stripUnreadableKeys($row),
				$result['data'],
			);
			if ($context->hasNativeRelationAliases() && $output !== PhpRepresentation::class) {
				$schema = $query->getFetchSchema();
				$rows = array_map(static fn (array $row): array => RelationAliases::mapNative($row, $schema, $output), $rows);
			}
			$result['data'] = map($rows)
				->args($collection)
				->from(PhpRepresentation::class)
				->as($output)
				->collection()
				->to([]);
			$aliases = $context->getRelationResponseNames();
			if (! $context->hasNativeRelationAliases() && $aliases !== []) {
				$result['data'] = array_map(static fn (array $row): array => RelationAliases::apply($row, $aliases), $result['data']);
			}

			if ($result['meta'] === []) {
				unset($result['meta']);
			}

			return $result;
		};

		foreach (array_reverse($this->behaviors->forCollection($collection)) as [$handler, $behaviorOptions]) {
			$next = static fn (): array => $handler->handle($operation, $next, $behaviorOptions);
		}

		return $next();
	}

	/**
	 * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
	 */
	private function list(SelectQuery $query, QueryContext $context): array
	{
		$meta = [];
		if (in_array('total_count', $context->getMeta(), true)) {
			$meta['total_count'] = $this->countAll($query);
		}

		if (in_array('filter_count', $context->getMeta(), true)) {
			$meta['filter_count'] = $this->countFiltered($query);
		}

		return [
			'data' => $query->fetchAll(),
			'meta' => $meta,
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function aggregate(SelectQuery $query, QueryContext $context): array
	{
		$rows = $query->fetchAll();
		$result = [];
		foreach ($rows as $row) {
			$entry = [];
			foreach ($context->getGroupBy() as $group) {
				$alias = $group['alias'];
				if (array_key_exists($alias, $row)) {
					$entry[$group['responseName']] = $row[$alias];
				}
			}

			foreach ($context->getAggregates() as $aggregate) {
				$alias = $aggregate['alias'];
				if (array_key_exists($alias, $row)) {
					$entry[$aggregate['function']][$aggregate['field']] = $row[$alias];
				}
			}

			$result[] = $entry;
		}

		return $result;
	}

	private function countAll(SelectQuery $query): int
	{
		return $query->copy()
			->withoutConditionPrefix(RestConditionTag::REQUEST)
			->count();
	}

	private function countFiltered(SelectQuery $query): int
	{
		return $query->count();
	}
}
