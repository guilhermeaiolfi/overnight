<?php

declare(strict_types=1);

namespace ON\GraphQL\Resolver;

use GraphQL\Language\AST\BooleanValueNode;
use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\AST\VariableNode;
use GraphQL\Type\Definition\ResolveInfo;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\GraphQL\GraphQLOverrides;

/**
 * Directive-aware GraphQL AST selection extractor.
 *
 * Evaluates @skip and @include directives against operation variables,
 * expands inline and named fragments, resolves aliases back to canonical
 * schema field names, strips introspection meta-fields (__*), and builds
 * recursive selection trees compatible with AuthorizedSelection.
 */
final class SelectionExtractor
{
	/**
	 * Extract direct schema field names (depth 0) selected on the current ResolveInfo.
	 *
	 * @return list<string>|null
	 */
	public static function extractFields(?ResolveInfo $info): ?array
	{
		if ($info === null) {
			return null;
		}

		$nodes = [];
		foreach ($info->fieldNodes as $fieldNode) {
			if ($fieldNode->selectionSet !== null) {
				self::collectFieldNodes($fieldNode->selectionSet, $info, $nodes, []);
			}
		}

		return array_keys($nodes);
	}

	/**
	 * Extract a recursive AuthorizedSelection field tree for a collection.
	 * Custom gql::resolver relations are excluded from SQL selection and reported
	 * separately so PolicyGate can still validate readability on the parent.
	 *
	 * @return array{fields: array<int|string, mixed>|null, customRelations: list<string>}
	 */
	public static function extractTree(?ResolveInfo $info, CollectionInterface $collection): array
	{
		if ($info === null) {
			return ['fields' => null, 'customRelations' => []];
		}

		$nodes = [];
		foreach ($info->fieldNodes as $fieldNode) {
			if ($fieldNode->selectionSet !== null) {
				self::collectFieldNodes($fieldNode->selectionSet, $info, $nodes, []);
			}
		}

		return self::buildCollectionTree($nodes, $collection, $info);
	}

	/**
	 * Extract connection-level selection metadata (`items` recursive selection tree and `totalCount`).
	 *
	 * @return array{items: array<int|string, mixed>|null, customRelations: list<string>, totalCount: bool}
	 */
	public static function extractConnectionSelection(?ResolveInfo $info, CollectionInterface $collection): array
	{
		if ($info === null) {
			return ['items' => null, 'customRelations' => [], 'totalCount' => true];
		}

		$topNodes = [];
		foreach ($info->fieldNodes as $fieldNode) {
			if ($fieldNode->selectionSet !== null) {
				self::collectFieldNodes($fieldNode->selectionSet, $info, $topNodes, []);
			}
		}

		$hasTotalCount = isset($topNodes['totalCount']);
		if (! isset($topNodes['items'])) {
			return ['items' => null, 'customRelations' => [], 'totalCount' => $hasTotalCount];
		}

		$itemNodes = [];
		foreach ($topNodes['items'] as $itemFieldNode) {
			if ($itemFieldNode->selectionSet !== null) {
				self::collectFieldNodes($itemFieldNode->selectionSet, $info, $itemNodes, []);
			}
		}

		$built = self::buildCollectionTree($itemNodes, $collection, $info);

		return [
			'items' => $built['fields'],
			'customRelations' => $built['customRelations'],
			'totalCount' => $hasTotalCount,
		];
	}

	/**
	 * @param array<string, list<FieldNode>> $fieldNodesByName
	 * @return array{fields: array<int|string, mixed>, customRelations: list<string>}
	 */
	private static function buildCollectionTree(
		array $fieldNodesByName,
		CollectionInterface $collection,
		ResolveInfo $info,
	): array {
		$fields = [];
		$customRelations = [];

		foreach ($fieldNodesByName as $name => $fieldNodes) {
			if ($collection->hasField($name)) {
				$fields[] = $name;

				continue;
			}

			$relation = $collection->getRelation($name);
			if ($relation === null) {
				continue;
			}

			if (GraphQLOverrides::parseMetadataId($relation->getMetadata('gql::resolver'), 'gql::resolver', "relation '{$collection->getName()}.{$name}'") !== null) {
				$customRelations[] = $name;

				continue;
			}

			$target = $relation->getCollection();
			$childNodes = [];
			foreach ($fieldNodes as $fieldNode) {
				if ($fieldNode->selectionSet !== null) {
					self::collectFieldNodes($fieldNode->selectionSet, $info, $childNodes, []);
				}
			}

			$childBuilt = self::buildCollectionTree($childNodes, $target, $info);
			$fields[$name] = $childBuilt['fields'];
		}

		return ['fields' => $fields, 'customRelations' => $customRelations];
	}

	/**
	 * @param array<string, list<FieldNode>> $nodes
	 * @param array<string, true> $visitedFragments
	 */
	private static function collectFieldNodes(
		SelectionSetNode $selectionSet,
		ResolveInfo $info,
		array &$nodes,
		array $visitedFragments,
	): void {
		foreach ($selectionSet->selections as $selection) {
			if (
				($selection instanceof FieldNode || $selection instanceof InlineFragmentNode || $selection instanceof FragmentSpreadNode)
				&& ! self::shouldInclude($selection->directives, $info->variableValues)
			) {
				continue;
			}

			if ($selection instanceof FieldNode) {
				$name = $selection->name->value;
				if (! str_starts_with($name, '__')) {
					$nodes[$name][] = $selection;
				}
			} elseif ($selection instanceof InlineFragmentNode) {
				self::collectFieldNodes($selection->selectionSet, $info, $nodes, $visitedFragments);
			} elseif ($selection instanceof FragmentSpreadNode) {
				$fragName = $selection->name->value;
				if (isset($visitedFragments[$fragName]) || ! isset($info->fragments[$fragName])) {
					continue;
				}
				$visitedFragments[$fragName] = true;
				self::collectFieldNodes($info->fragments[$fragName]->selectionSet, $info, $nodes, $visitedFragments);
			}
		}
	}

	/**
	 * @param NodeList<DirectiveNode> $directives
	 * @param array<string, mixed> $variableValues
	 */
	private static function shouldInclude(NodeList $directives, array $variableValues): bool
	{
		foreach ($directives as $directive) {
			$name = $directive->name->value;
			if ($name !== 'skip' && $name !== 'include') {
				continue;
			}

			$ifValue = self::resolveBooleanArgument($directive, 'if', $variableValues);
			if ($ifValue === null) {
				continue;
			}

			if ($name === 'skip' && $ifValue) {
				return false;
			}

			if ($name === 'include' && ! $ifValue) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $variableValues
	 */
	private static function resolveBooleanArgument(
		DirectiveNode $directive,
		string $argName,
		array $variableValues,
	): ?bool {
		foreach ($directive->arguments as $argument) {
			if ($argument->name->value !== $argName) {
				continue;
			}

			$valueNode = $argument->value;
			if ($valueNode instanceof BooleanValueNode) {
				return $valueNode->value;
			}

			if ($valueNode instanceof VariableNode) {
				$varName = $valueNode->name->value;
				$value = $variableValues[$varName] ?? null;

				return is_bool($value) ? $value : null;
			}
		}

		return null;
	}
}
