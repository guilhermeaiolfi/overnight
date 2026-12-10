<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use ON\Data\DataRuntime;
use ON\Data\Definition\Registry;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\Condition\ComparisonCondition;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Condition\ExistsCondition;
use ON\Data\Query\Condition\InCondition;
use ON\Data\Query\Condition\LogicalCondition;
use ON\Data\Query\Condition\NotCondition;
use ON\Data\Query\Condition\NullCondition;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Expression\AggregateExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\FunctionCallExpression;
use ON\Data\Query\Expression\LiteralExpression;
use ON\Data\Query\Expression\RawSqlExpression;
use ON\Data\Query\Expression\SourceFieldExpression;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\SubqueryExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Expression\ValueOperationExpression;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Join;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Event\ItemList;
use ON\RestApi\Hook\RestHookDispatcher;
use ON\RestApi\Query\Parser\DirectusQueryParser;
use ON\RestApi\Query\Parser\QueryParserInterface;
use ON\RestApi\Query\QueryContext;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\RegistrySupportTrait;

final class ListAction implements RestActionInterface
{
	use RegistrySupportTrait;

	private QueryParserInterface $parser;

	public function __construct(
		private Registry $registry,
		private DataRuntime $runtime,
		private RestApiConfig $config,
		private RestHookDispatcher $hooks,
		?QueryParserInterface $parser = null,
	) {
		$this->parser = $parser ?? new DirectusQueryParser($runtime);
	}

	public function __invoke(array $params, mixed $payload = null, ?array $options = null): mixed
	{
		$payload = is_array($payload) ? $payload : [];
		$options = ($options ?? []) + [
			'dispatchEvents' => true,
			'output' => PhpRepresentation::class,
		];
		$collection = $this->getCollectionOrThrow($this->registry, (string) ($params['collection'] ?? ''));
		$queryParams = is_array($payload['query'] ?? null) ? $payload['query'] : [];
		$context = $this->createContext();
		$query = $this->parser->parse($collection, $queryParams, $context);

		if ($context->isAggregate()) {
			if (! $options['dispatchEvents']) {
				return ['data' => $this->aggregate($query, $context)];
			}

			$event = new ItemList($collection, $query, $context, $options);
			$this->hooks->dispatch($collection, 'list', $event);
			$query = $event->getQuery();
			$context = $event->getContext();

			if ($event->isDefaultPrevented()) {
				return ['data' => $event->getResult() ?? []];
			}

			$result = $this->aggregate($query, $context);
			$responseOptions = $event->getOptions() + ['output' => $options['output']];
			$event->setResult($result);

			return [
				'data' => map($result)
					->args($collection)
					->from(PhpRepresentation::class)
					->as($responseOptions['output'])
					->collection()
					->to([]),
			];
		}

		$requestConditions = [];
		if ($this->parser instanceof DirectusQueryParser && ($options['dispatchEvents'] || in_array('total_count', $context->getMeta(), true))) {
			$requestConditions = $query->getConditionList()->getByTag(ConditionTag::USER);
		}

		$event = null;
		$responseOptions = null;
		if ($options['dispatchEvents']) {
			$event = new ItemList($collection, $query, $context, $options);
			$this->hooks->dispatch($collection, 'list', $event);
			$query = $event->getQuery();
			$context = $event->getContext();
			$responseOptions = $event->getOptions() + ['output' => $options['output']];

			if ($event->isDefaultPrevented()) {
				$response = ['data' => $event->getResult() ?? []];
				if ($event->getTotalCount() !== null) {
					$response['meta'] = ['filter_count' => $event->getTotalCount()];
				}

				return $response;
			}
		}

		$result = $this->list($query, $context, $requestConditions);
		if (isset($event)) {
			$event->setResult($result['data'], $result['meta']['filter_count'] ?? null);
		}

		$output = ($responseOptions ?? $options)['output'];
		$rows = $result['data'];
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
	}

	/**
	 * @param list<ConditionInterface> $requestConditions
	 * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
	 */
	private function list(SelectQuery $query, QueryContext $context, array $requestConditions = []): array
	{
		$meta = [];
		if (in_array('total_count', $context->getMeta(), true)) {
			$meta['total_count'] = $this->countAll($query, $requestConditions);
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

	/**
	 * @param list<ConditionInterface> $requestConditions
	 */
	private function countAll(SelectQuery $query, array $requestConditions = []): int
	{
		$unfiltered = $query->copy();

		if ($requestConditions !== []) {
			$items = $query->getConditionList()->getItems();
			$remaining = $requestConditions;
			$excludedIndices = [];

			// Match exact object instances first so an identical hook predicate cannot shadow a live request condition.
			foreach ($items as $index => $item) {
				if ($item->getTag() !== ConditionTag::USER) {
					continue;
				}
				foreach ($remaining as $reqKey => $requestCondition) {
					if ($item->getCondition() === $requestCondition) {
						$excludedIndices[$index] = true;
						unset($remaining[$reqKey]);

						break;
					}
				}
			}

			if ($remaining !== []) {
				foreach ($items as $index => $item) {
					if (isset($excludedIndices[$index]) || $item->getTag() !== ConditionTag::USER) {
						continue;
					}
					foreach ($remaining as $reqKey => $requestCondition) {
						if (self::conditionsMatch($item->getCondition(), $requestCondition)) {
							$excludedIndices[$index] = true;
							unset($remaining[$reqKey]);

							break;
						}
					}
					if ($remaining === []) {
						break;
					}
				}
			}

			if ($excludedIndices !== []) {
				$conditions = $unfiltered->getConditionList();
				$copiedItems = $conditions->getItems();
				$conditions->clear();
				foreach ($copiedItems as $index => $item) {
					if (! isset($excludedIndices[$index])) {
						$conditions->add($item->getCondition(), $item->getTag());
					}
				}
			}
		}

		return $unfiltered->count();
	}

	private static function conditionsMatch(ConditionInterface $left, ConditionInterface $right): bool
	{
		if ($left === $right) {
			return true;
		}
		if ($left::class !== $right::class) {
			return false;
		}

		if ($left instanceof ComparisonCondition && $right instanceof ComparisonCondition) {
			return $left->getOperator() === $right->getOperator()
				&& self::expressionsMatch($left->getLeft(), $right->getLeft())
				&& self::expressionsMatch($left->getRight(), $right->getRight());
		}

		if ($left instanceof InCondition && $right instanceof InCondition) {
			if ($left->isNegated() !== $right->isNegated() || ! self::expressionsMatch($left->getExpression(), $right->getExpression())) {
				return false;
			}
			$leftSet = $left->getSet();
			$rightSet = $right->getSet();
			if (is_array($leftSet) && is_array($rightSet)) {
				if (count($leftSet) !== count($rightSet)) {
					return false;
				}
				foreach ($leftSet as $index => $leftItem) {
					if (! self::expressionsMatch($leftItem, $rightSet[$index])) {
						return false;
					}
				}

				return true;
			}

			return $leftSet instanceof SubqueryExpression
				&& $rightSet instanceof SubqueryExpression
				&& self::expressionsMatch($leftSet, $rightSet);
		}

		if ($left instanceof NullCondition && $right instanceof NullCondition) {
			return $left->getOperator() === $right->getOperator()
				&& self::expressionsMatch($left->getExpression(), $right->getExpression());
		}

		if ($left instanceof LogicalCondition && $right instanceof LogicalCondition) {
			if ($left->getOperator() !== $right->getOperator()) {
				return false;
			}
			$leftChildren = $left->getConditions();
			$rightChildren = $right->getConditions();
			if (count($leftChildren) !== count($rightChildren)) {
				return false;
			}
			foreach ($leftChildren as $index => $leftChild) {
				if (! self::conditionsMatch($leftChild, $rightChildren[$index])) {
					return false;
				}
			}

			return true;
		}

		if ($left instanceof NotCondition && $right instanceof NotCondition) {
			return self::conditionsMatch($left->getCondition(), $right->getCondition());
		}

		if ($left instanceof ExistsCondition && $right instanceof ExistsCondition) {
			return $left->isNegated() === $right->isNegated()
				&& self::queriesMatch($left->getQuery(), $right->getQuery());
		}

		return false;
	}

	private static function queriesMatch(SelectQuery $left, SelectQuery $right): bool
	{
		if ($left === $right) {
			return true;
		}
		if (
			$left->getSourceName() !== $right->getSourceName()
			|| $left->getLimit() !== $right->getLimit()
			|| $left->getOffset() !== $right->getOffset()
		) {
			return false;
		}

		$leftConditions = $left->getConditions();
		$rightConditions = $right->getConditions();
		if (count($leftConditions) !== count($rightConditions)) {
			return false;
		}
		foreach ($leftConditions as $index => $leftCondition) {
			if (! self::conditionsMatch($leftCondition, $rightConditions[$index])) {
				return false;
			}
		}

		$leftJoins = $left->getJoins();
		$rightJoins = $right->getJoins();
		if (count($leftJoins) !== count($rightJoins)) {
			return false;
		}
		foreach ($leftJoins as $index => $leftJoin) {
			$rightJoin = $rightJoins[$index];
			if (
				$leftJoin->getName() !== $rightJoin->getName()
				|| $leftJoin->getType() !== $rightJoin->getType()
				|| $leftJoin->getCollection()->getName() !== $rightJoin->getCollection()->getName()
			) {
				return false;
			}
			$leftJoinConditions = $leftJoin->getConditions();
			$rightJoinConditions = $rightJoin->getConditions();
			if (count($leftJoinConditions) !== count($rightJoinConditions)) {
				return false;
			}
			foreach ($leftJoinConditions as $condIndex => $leftJoinCondition) {
				if (! self::conditionsMatch($leftJoinCondition, $rightJoinConditions[$condIndex])) {
					return false;
				}
			}
		}

		return true;
	}

	private static function expressionsMatch(
		ValueExpressionInterface|StarExpression $left,
		ValueExpressionInterface|StarExpression $right,
	): bool {
		if ($left === $right) {
			return true;
		}
		if ($left::class !== $right::class) {
			return false;
		}

		if ($left instanceof FieldRef && $right instanceof FieldRef) {
			return $left->getName() === $right->getName()
				&& $left->getField()->getName() === $right->getField()->getName()
				&& self::sourceIdentity($left->getSource()) === self::sourceIdentity($right->getSource());
		}

		if ($left instanceof SourceFieldExpression && $right instanceof SourceFieldExpression) {
			return $left->getName() === $right->getName()
				&& self::sourceIdentity($left->getSource()) === self::sourceIdentity($right->getSource());
		}

		if ($left instanceof LiteralExpression && $right instanceof LiteralExpression) {
			return $left->getValue() === $right->getValue();
		}

		if ($left instanceof FunctionCallExpression && $right instanceof FunctionCallExpression) {
			return $left->getFunction() === $right->getFunction()
				&& self::expressionListsMatch($left->getArguments(), $right->getArguments());
		}

		if ($left instanceof ValueOperationExpression && $right instanceof ValueOperationExpression) {
			return $left->getOperation() === $right->getOperation()
				&& self::expressionListsMatch($left->getArguments(), $right->getArguments());
		}

		if ($left instanceof AggregateExpression && $right instanceof AggregateExpression) {
			return $left->getFunction() === $right->getFunction()
				&& self::expressionsMatch($left->getExpression(), $right->getExpression());
		}

		if ($left instanceof SubqueryExpression && $right instanceof SubqueryExpression) {
			return self::queriesMatch($left->getQuery(), $right->getQuery());
		}

		if ($left instanceof RawSqlExpression && $right instanceof RawSqlExpression) {
			return $left->getSql() === $right->getSql()
				&& $left->getParameters() === $right->getParameters();
		}

		if ($left instanceof StarExpression && $right instanceof StarExpression) {
			return self::sourceIdentity($left->getSource()) === self::sourceIdentity($right->getSource());
		}

		return false;
	}

	/**
	 * @param list<ValueExpressionInterface> $left
	 * @param list<ValueExpressionInterface> $right
	 */
	private static function expressionListsMatch(array $left, array $right): bool
	{
		if (count($left) !== count($right)) {
			return false;
		}
		foreach ($left as $index => $leftItem) {
			if (! self::expressionsMatch($leftItem, $right[$index])) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @return array{0: string, 1: ?string, 2: list<string>}
	 */
	private static function sourceIdentity(FieldSourceInterface $source): array
	{
		return match (true) {
			$source instanceof SelectQuery => ['select', $source->getSourceName(), $source->getPath()],
			$source instanceof RelationRef => ['relation', $source->getCollection()->getName(), $source->getPath()],
			$source instanceof Join => ['join', $source->getCollection()->getName(), $source->getPath()],
			$source instanceof DerivedSelectQuery => ['derived', $source->getAlias(), $source->getPath()],
			$source instanceof CollectionFieldSource => ['collection', $source->getCollection()->getName(), $source->getPath()],
			default => [$source::class, null, $source->getPath()],
		};
	}

	private function countFiltered(SelectQuery $query): int
	{
		return $query->count();
	}

	private function createContext(): QueryContext
	{
		return QueryContext::fromConfig($this->config);
	}
}
