<?php

declare(strict_types=1);

namespace ON\RestApi\Action\Directus;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\Schema\QueryRepresentationSchemaCompiler;
use ON\RestApi\Action\RestActionInterface;
use ON\RestApi\Error\RestApiError;
use ON\RestApi\Query\Parser\DirectusQueryParser;
use ON\RestApi\Query\QueryContext;
use ON\RestApi\RestApiConfig;
use ON\RestApi\Support\PrimaryKey;
use ON\RestApi\Support\RegistrySupportTrait;
use ON\RestApi\Support\RestIdentityResolver;
use UnitEnum;

final class GetAction implements RestActionInterface
{
	use RegistrySupportTrait;

	private DirectusQueryParser $parser;

	public function __construct(
		private Registry $registry,
		private DataRuntime $runtime,
		private RestApiConfig $config,
		private PolicyResolver $policies,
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
		$identity = PrimaryKey::of($collection)->parseUrlId((string) ($params['id'] ?? ''));
		$queryParams = is_array($payload['query'] ?? null) ? $payload['query'] : [];
		$user = $this->identity->resolve($options);
		$permission = ($options['permission'] ?? null) instanceof UnitEnum ? $options['permission'] : null;

		return $this->execute($collection, $identity, $queryParams, $user, (string) $options['output'], $permission);
	}

	/**
	 * @param array<string, mixed> $queryParams
	 * @return array{data: array<string, mixed>}
	 */
	public function execute(
		CollectionInterface $collection,
		Key $identity,
		array $queryParams,
		mixed $user,
		string $output = PhpRepresentation::class,
		?UnitEnum $permission = null,
	): array {
		$requestRuntime = $this->runtime->forUser($user);
		$operation = new OperationContext($collection, Action::Get, $user, $identity, permission: $permission);
		$context = QueryContext::fromConfig($this->config);
		$query = $this->parser->parse($collection, $queryParams, $context, $requestRuntime, $permission, $operation);
		$query->limit(1);

		$item = $query->fetchOne($identity);
		if (! is_array($item)) {
			throw RestApiError::notFound();
		}

		$nativeAliases = $context->hasNativeRelationAliases();
		if ($nativeAliases && $output !== PhpRepresentation::class) {
			$schema = $query->getFetchSchema() ?? (new QueryRepresentationSchemaCompiler())->compile($query, forWrite: false);
			$item = RelationAliases::mapNative($item, $schema, $output);
		}
		$item = map($item)->args($collection)->from(PhpRepresentation::class)->as($output)->to([]);
		if (! $nativeAliases) {
			$item = RelationAliases::apply($item, $context->getRelationResponseNames());
		}

		return ['data' => $item];
	}
}
