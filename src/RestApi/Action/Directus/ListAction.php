<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\SelectQuery;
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
		PolicyResolver $policies,
		private RestIdentityResolver $identity,
		?DirectusQueryParser $parser = null,
	) {
		$this->parser = $parser ?? new DirectusQueryParser($runtime, $policies);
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
		$requestRuntime = $this->runtime->forUser($user);
		$operation = new OperationContext($collection, Action::List, $user, permission: $permission);
		$context = QueryContext::fromConfig($this->config);
		$query = $this->parser->parse($collection, $queryParams, $context, $requestRuntime, $permission, $operation);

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

		$counts = array_intersect_key([
			'total_count' => [RestConditionTag::REQUEST],
			'filter_count' => [],
		], array_flip($context->getMeta()));
		['rows' => $rows, 'counts' => $meta] = $query->fetchWithCounts($counts);

		if ($context->hasNativeRelationAliases() && $output !== PhpRepresentation::class) {
			$schema = $query->getFetchSchema();
			$rows = array_map(static fn (array $row): array => RelationAliases::mapNative($row, $schema, $output), $rows);
		}
		$data = map($rows)
			->args($collection)
			->from(PhpRepresentation::class)
			->as($output)
			->collection()
			->to([]);
		$aliases = $context->getRelationResponseNames();
		if (! $context->hasNativeRelationAliases() && $aliases !== []) {
			$data = array_map(static fn (array $row): array => RelationAliases::apply($row, $aliases), $data);
		}

		$result = ['data' => $data];
		if ($meta !== []) {
			$result['meta'] = $meta;
		}

		return $result;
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
}
