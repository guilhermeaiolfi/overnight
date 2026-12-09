<?php

declare(strict_types=1);

namespace ON\DataIntegration\Mapper;

use Laminas\Stdlib\ArrayUtils;
use ON\Config\Config;
use ON\Data\Mapper\Metadata\ListItemTypeExtractorInterface;

final class DataMapperConfig extends Config
{
	/** @var list<class-string> */
	public array $components = [];

	/** @var list<class-string> */
	public array $prependedComponents = [];

	/**
	 * Custom list item type extractor class names passed to ConversionGateway::createDefault().
	 * Null keeps ON\Data's default chain (or the PHPDoc opt-in when $phpDocListItemTypes is set).
	 *
	 * @var list<class-string<ListItemTypeExtractorInterface>>|null
	 */
	public ?array $listItemTypeExtractors = null;

	/**
	 * Explicit opt-in/opt-out for PHPDoc list item type extraction (@var ItemDto[], list<ItemDto>, etc.)
	 * alongside #[MapCollection]. Null leaves ON\Data's default chain unchanged.
	 */
	public ?bool $phpDocListItemTypes = null;

	/**
	 * @param class-string $component
	 */
	public function register(string $component): self
	{
		$this->components[] = $component;

		return $this;
	}

	/**
	 * @param class-string $component
	 */
	public function prepend(string $component): self
	{
		$this->prependedComponents[] = $component;

		return $this;
	}

	/**
	 * @param class-string<ListItemTypeExtractorInterface> ...$extractors
	 */
	public function useListItemTypeExtractors(string ...$extractors): self
	{
		$this->listItemTypeExtractors = array_values($extractors);

		return $this;
	}

	public function enablePhpDocListItemTypes(bool $enabled = true): self
	{
		$this->phpDocListItemTypes = $enabled;

		return $this;
	}

	public function mergeConfig($obj): void
	{
		$values = $this->getArrayItems($obj);
		$existingExtractors = $this->items['listItemTypeExtractors'] ?? null;
		$existingPhpDoc = $this->items['phpDocListItemTypes'] ?? null;

		$hasIncomingExtractors = array_key_exists('listItemTypeExtractors', $values)
			&& $values['listItemTypeExtractors'] !== null;
		$hasIncomingPhpDoc = array_key_exists('phpDocListItemTypes', $values)
			&& $values['phpDocListItemTypes'] !== null;

		$nextExtractors = $hasIncomingExtractors
			? array_values($values['listItemTypeExtractors'])
			: $existingExtractors;
		$nextPhpDoc = $hasIncomingPhpDoc
			? (bool) $values['phpDocListItemTypes']
			: $existingPhpDoc;

		unset($values['listItemTypeExtractors'], $values['phpDocListItemTypes']);

		$this->items = ArrayUtils::merge($this->items, $values);
		$this->items['listItemTypeExtractors'] = $nextExtractors;
		$this->items['phpDocListItemTypes'] = $nextPhpDoc;
	}
}
