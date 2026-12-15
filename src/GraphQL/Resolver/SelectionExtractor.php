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

/**
 * Directive-aware GraphQL AST selection extractor.
 *
 * Evaluates @skip and @include directives against operation variables,
 * expands inline and named fragments, resolves aliases back to canonical
 * schema field names, and strips introspection meta-fields (__*).
 */
final class SelectionExtractor
{
	/**
	 * Extract direct schema field names selected on the current ResolveInfo.
	 * Returns null when ResolveInfo is absent (e.g., direct programmatic resolver calls).
	 *
	 * @return list<string>|null
	 */
	public static function extractFields(?ResolveInfo $info): ?array
	{
		if ($info === null) {
			return null;
		}

		$fields = [];
		foreach ($info->fieldNodes as $fieldNode) {
			if ($fieldNode->selectionSet === null) {
				continue;
			}
			self::collectFields($fieldNode->selectionSet, $info, $fields, []);
		}

		return array_keys($fields);
	}

	/**
	 * Extract connection-level selection metadata (`items` child fields and `totalCount`).
	 *
	 * @return array{items: list<string>|null, totalCount: bool}
	 */
	public static function extractConnectionSelection(?ResolveInfo $info): array
	{
		if ($info === null) {
			return ['items' => null, 'totalCount' => true];
		}

		$itemFields = [];
		$hasItems = false;
		$hasTotalCount = false;

		foreach ($info->fieldNodes as $fieldNode) {
			if ($fieldNode->selectionSet === null) {
				continue;
			}
			self::collectConnectionSelection(
				$fieldNode->selectionSet,
				$info,
				$itemFields,
				$hasItems,
				$hasTotalCount,
				[],
			);
		}

		return [
			'items' => $hasItems ? array_keys($itemFields) : null,
			'totalCount' => $hasTotalCount,
		];
	}

	/**
	 * @param array<string, true> $fields
	 * @param array<string, true> $visitedFragments
	 */
	private static function collectFields(
		SelectionSetNode $selectionSet,
		ResolveInfo $info,
		array &$fields,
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
					$fields[$name] = true;
				}
			} elseif ($selection instanceof InlineFragmentNode) {
				self::collectFields($selection->selectionSet, $info, $fields, $visitedFragments);
			} elseif ($selection instanceof FragmentSpreadNode) {
				$fragName = $selection->name->value;
				if (isset($visitedFragments[$fragName]) || ! isset($info->fragments[$fragName])) {
					continue;
				}
				$visitedFragments[$fragName] = true;
				self::collectFields($info->fragments[$fragName]->selectionSet, $info, $fields, $visitedFragments);
			}
		}
	}

	/**
	 * @param array<string, true> $itemFields
	 * @param array<string, true> $visitedFragments
	 */
	private static function collectConnectionSelection(
		SelectionSetNode $selectionSet,
		ResolveInfo $info,
		array &$itemFields,
		bool &$hasItems,
		bool &$hasTotalCount,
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
				if ($name === 'totalCount') {
					$hasTotalCount = true;
				} elseif ($name === 'items') {
					$hasItems = true;
					if ($selection->selectionSet !== null) {
						self::collectFields($selection->selectionSet, $info, $itemFields, []);
					}
				}
			} elseif ($selection instanceof InlineFragmentNode) {
				self::collectConnectionSelection(
					$selection->selectionSet,
					$info,
					$itemFields,
					$hasItems,
					$hasTotalCount,
					$visitedFragments,
				);
			} elseif ($selection instanceof FragmentSpreadNode) {
				$fragName = $selection->name->value;
				if (isset($visitedFragments[$fragName]) || ! isset($info->fragments[$fragName])) {
					continue;
				}
				$visitedFragments[$fragName] = true;
				self::collectConnectionSelection(
					$info->fragments[$fragName]->selectionSet,
					$info,
					$itemFields,
					$hasItems,
					$hasTotalCount,
					$visitedFragments,
				);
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
