<?php

declare(strict_types=1);

namespace Tests\ON\GraphQL;

use GraphQL\Error\Error;
use GraphQL\GraphQL;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use InvalidArgumentException;
use ON\Auth\User\StandardUser;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Extension\AbstractExtension;
use ON\GraphQL\GraphQLExtension;
use ON\GraphQL\GraphQLOverrides;
use ON\GraphQL\GraphQLRegistryGenerator;
use ON\GraphQL\Type\UploadType;
use ON\Init\Attribute\Before;
use ON\Init\InitException;
use ON\Middleware\Init\Event\PipelineReadyEvent;
use ON\Testing\Preset\GraphQLPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\ON\GraphQL\Support\GraphQLTestFixtures;
use Tests\ON\GraphQL\Support\SqliteTestDatabase;
use UnexpectedValueException;

final class GraphQLOverridesTest extends TestCase
{
	use GraphQLTestFixtures;

	public function testBuiltInTypeNamesAndWrappersResolveCleanly(): void
	{
		$registry = new Definitions();
		$registry->collection('item')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->nullable(true)->metadata('gql::type', 'String!')->end()
			->field('tags', 'string')->nullable(true)->metadata('gql::type', '[String!]!')->end()
			->field('score', 'string')->nullable(true)->metadata('gql::type', 'Float')->end()
			->field('active', 'string')->nullable(true)->metadata('gql::type', 'Boolean')->end()
			->field('external_id', 'string')->nullable(true)->metadata('gql::type', 'ID')->metadata('gql::inputType', 'ID')->end()
			->field('file', 'string')->nullable(true)->metadata('gql::inputType', 'Upload')->end()
			->end();

		$schema = (new GraphQLRegistryGenerator($registry->build()))->generate();
		$schema->assertValid();

		$itemType = $schema->getType('Item');
		$labelType = $itemType->getField('label')->getType();
		$this->assertInstanceOf(NonNull::class, $labelType);
		$this->assertSame(Type::string(), $labelType->getWrappedType());

		$tagsType = $itemType->getField('tags')->getType();
		$this->assertInstanceOf(NonNull::class, $tagsType);
		$this->assertInstanceOf(ListOfType::class, $tagsType->getWrappedType());
		$innerTagType = $tagsType->getWrappedType()->getWrappedType();
		$this->assertInstanceOf(NonNull::class, $innerTagType);
		$this->assertSame(Type::string(), $innerTagType->getWrappedType());

		$this->assertSame(Type::float(), $itemType->getField('score')->getType());
		$this->assertSame(Type::boolean(), $itemType->getField('active')->getType());
		$this->assertSame(Type::id(), $itemType->getField('external_id')->getType());

		$inputType = $schema->getType('ItemInput');
		$this->assertSame(Type::id(), $inputType->getField('external_id')->getType());
		$this->assertInstanceOf(UploadType::class, $inputType->getField('file')->getType());
	}

	public function testLazyCustomTypeFactoryIsMemoizedAcrossMultipleFieldsAndVariables(): void
	{
		$factoryCalls = 0;
		$overrides = (new GraphQLOverrides())->registerType('Email', static function () use (&$factoryCalls): Type {
			$factoryCalls++;

			return new TestEmailScalarType();
		});

		$registry = new Definitions();
		$registry->collection('contact')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('primary_email', 'string')->metadata('gql::type', 'Email!')->metadata('gql::inputType', 'Email')->end()
			->field('backup_email', 'string')->nullable(true)->metadata('gql::type', 'Email')->metadata('gql::inputType', 'Email')->end()
			->metadata('gql::resolver::create', 'contact.create')
			->end();

		$overrides->registerResolver('contact.create', static fn (array $args): object => (object) [
			'id' => 1,
			'primary_email' => $args['input']['primary_email'],
			'backup_email' => $args['input']['backup_email'] ?? null,
		]);

		$schema = $this->createGenerator($registry, overrides: $overrides)->generate();
		$schema->assertValid();

		$this->assertSame(1, $factoryCalls);
		$contactType = $schema->getType('Contact');
		$primaryType = $contactType->getField('primary_email')->getType()->getWrappedType();
		$backupType = $contactType->getField('backup_email')->getType();
		$this->assertSame($primaryType, $backupType);

		$valid = GraphQL::executeQuery(
			$schema,
			'mutation ($email: Email!) { create_contact(input: { primary_email: $email }) { primary_email } }',
			variableValues: ['email' => 'Ada@Example.com'],
		)->toArray();
		$this->assertArrayNotHasKey('errors', $valid);
		$this->assertSame('ada@example.com', $valid['data']['create_contact']['primary_email']);

		$invalid = GraphQL::executeQuery(
			$schema,
			'mutation ($email: Email!) { create_contact(input: { primary_email: $email }) { primary_email } }',
			variableValues: ['email' => 'not-an-email'],
		)->toArray();
		$this->assertArrayHasKey('errors', $invalid);
		$this->assertStringContainsString('Invalid email address', $invalid['errors'][0]['message']);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testFieldResolverOverridePreservesSignatureAndReadableFieldPolicy(): void
	{
		$registry = new Definitions();
		$registry->collection('user')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->metadata('gql::resolver', 'user.name.format')->end()
			->field('secret', 'string')->nullable(true)->metadata('gql::resolver', 'user.secret.format')->end()
			->end();

		$policy = new class () extends AbstractPolicy {
			public function get(OperationContext $context): bool
			{
				return $context->user !== null;
			}

			public function readableFields(OperationContext $context): array
			{
				return ['id', 'name'];
			}
		};

		$db = new SqliteTestDatabase([
			'user' => [
				'columns' => ['id' => 'INTEGER PRIMARY KEY', 'name' => 'TEXT', 'secret' => 'TEXT'],
				'rows' => [
					['id' => 1, 'name' => 'Ada', 'secret' => 'hidden'],
				],
			],
		]);

		$secretResolverCalled = false;
		$overrides = new GraphQLOverrides(resolvers: [
			'user.name.format' => static fn (object $source, array $args, array $context): string => $context['prefix'] . $source->name,
			'user.secret.format' => static function () use (&$secretResolverCalled): string {
				$secretResolverCalled = true;

				return 'leaked';
			},
		]);

		$registry->collection('user')->policy($policy::class);
		$built = $this->buildRegistry($registry, services: [$policy::class => $policy], allowAllByDefault: false);

		$schema = $this->createGenerator(
			$built,
			$db,
			services: [$policy::class => $policy],
			allowAllByDefault: false,
			overrides: $overrides,
		)->generate();

		$allowed = GraphQL::executeQuery(
			$schema,
			'{ user_by_id(id: "1") { id name } }',
			contextValue: ['user' => new StandardUser('u1'), 'prefix' => 'Hello, '],
		)->toArray();
		$this->assertArrayNotHasKey('errors', $allowed);
		$this->assertSame(['id' => 1, 'name' => 'Hello, Ada'], $allowed['data']['user_by_id']);

		$denied = GraphQL::executeQuery(
			$schema,
			'{ user_by_id(id: "1") { id secret } }',
			contextValue: ['user' => new StandardUser('u1'), 'prefix' => 'Hello, '],
		)->toArray();
		$this->assertSame('FORBIDDEN', $denied['errors'][0]['extensions']['code']);
		$this->assertFalse($secretResolverCalled);
	}

	public function testMissingOverrideIdentifiersFailClearly(): void
	{
		$cases = [
			'missing gql::type' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('email', 'string')->metadata('gql::type', 'EmailType!')->end();
			},
			'missing gql::inputType' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('email', 'string')->metadata('gql::inputType', 'UnknownInput')->end();
			},
			'missing field gql::resolver' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('name', 'string')->metadata('gql::resolver', 'user.missing_field')->end();
			},
			'missing relation gql::resolver' => static function (Definitions $registry): void {
				$registry->collection('post')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->metadata('gql::resolver', 'user.missing_posts')->end();
			},
			'missing findAll resolver' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->metadata('gql::resolver::findAll', 'user.missing_findAll');
			},
			'missing findById resolver' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->metadata('gql::resolver::findById', 'user.missing_findById');
			},
			'missing create resolver' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->metadata('gql::resolver::create', 'user.missing_create');
			},
			'missing update resolver' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->metadata('gql::resolver::update', 'user.missing_update');
			},
			'missing delete resolver' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->metadata('gql::resolver::delete', 'user.missing_delete');
			},
		];

		foreach ($cases as $label => $define) {
			$registry = new Definitions();
			$define($registry);

			try {
				(new GraphQLRegistryGenerator($registry->build()))->generate();
				$this->fail("Expected InvalidArgumentException for {$label}.");
			} catch (InvalidArgumentException $exception) {
				$this->assertStringContainsString('Unknown GraphQL', $exception->getMessage(), $label);
			}
		}
	}

	public function testInvalidPlainMetadataOverrideValuesAreRejected(): void
	{
		$cases = [
			'int in gql::type' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('email', 'string')->metadata('gql::type', 42)->end();
			},
			'array in gql::inputType' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('email', 'string')->metadata('gql::inputType', ['ID'])->end();
			},
			'bool in field gql::resolver' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('name', 'string')->metadata('gql::resolver', true)->end();
			},
			'empty string in gql::type' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('email', 'string')->metadata('gql::type', '')->end();
			},
			'whitespace padded string in gql::resolver::create' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->metadata('gql::resolver::create', ' user.create ');
			},
		];

		foreach ($cases as $label => $define) {
			$registry = new Definitions();
			$define($registry);

			try {
				(new GraphQLRegistryGenerator($registry->build()))->generate();
				$this->fail("Expected InvalidArgumentException for {$label}.");
			} catch (InvalidArgumentException $exception) {
				$this->assertStringContainsString('must be a non-empty string override identifier', $exception->getMessage(), $label);
			}
		}
	}

	public function testNonCacheableMetadataOverridesAreRejected(): void
	{
		$invokable = new class () {
			public function __invoke(): array
			{
				return ['items' => [], 'totalCount' => 0];
			}
		};

		$cases = [
			'closure in gql::type' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('email', 'string')->metadata('gql::type', static fn (): Type => Type::string())->end();
			},
			'Type object in gql::type' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('email', 'string')->metadata('gql::type', Type::string())->end();
			},
			'Type object in gql::inputType' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('email', 'string')->metadata('gql::inputType', Type::id())->end();
			},
			'closure in field gql::resolver' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')
					->field('id', 'int')->end()
					->field('name', 'string')->metadata('gql::resolver', static fn (): string => 'x')->end();
			},
			'closure in relation gql::resolver' => static function (Definitions $registry): void {
				$registry->collection('post')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->metadata('gql::resolver', static fn (): array => [])->end();
			},
			'closure in collection gql::resolver::findAll' => static function (Definitions $registry): void {
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->metadata('gql::resolver::findAll', static fn (): array => ['items' => [], 'totalCount' => 0]);
			},
			'invokable object in gql::resolver::findAll' => static function (Definitions $registry) use ($invokable): void {
				$registry->collection('user')->primaryKey('id')->field('id', 'int')->end()
					->metadata('gql::resolver::findAll', $invokable);
			},
		];

		foreach ($cases as $label => $define) {
			$registry = new Definitions();

			try {
				$define($registry);
				(new GraphQLRegistryGenerator($registry->build()))->generate();
				$this->fail("Expected InvalidArgumentException for {$label}.");
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testArbitraryPhpFunctionStringsInMetadataAreNeverExecuted(): void
	{
		$registry = new Definitions();
		$registry->collection('user')->primaryKey('id')
			->field('id', 'int')->end()
			->metadata('gql::resolver::findAll', 'strtoupper')
			->end();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Unknown GraphQL resolver override 'strtoupper'");
		(new GraphQLRegistryGenerator($registry->build()))->generate();
	}

	public function testArbitraryPhpFunctionStringsInTypeMetadataAreNeverExecuted(): void
	{
		$registry = new Definitions();
		$registry->collection('user')->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->metadata('gql::type', 'strtoupper')->end();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Unknown GraphQL type override 'strtoupper'");
		(new GraphQLRegistryGenerator($registry->build()))->generate();
	}

	public function testInvalidGraphQLTypeSyntaxFailsClearly(): void
	{
		foreach (['!', '[]', 'String!!', '[String'] as $syntax) {
			$registry = new Definitions();
			$registry->collection('user')->primaryKey('id')
				->field('id', 'int')->end()
				->field('name', 'string')->metadata('gql::type', $syntax)->end();

			try {
				(new GraphQLRegistryGenerator($registry->build()))->generate();
				$this->fail("Expected InvalidArgumentException for '{$syntax}'.");
			} catch (InvalidArgumentException $exception) {
				$this->assertStringContainsString($syntax, $exception->getMessage());
			}
		}
	}

	public function testOverridesAreScopedPerGeneratorWithNoGlobalState(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')->primaryKey('id')
			->field('id', 'int')->end()
			->metadata('gql::resolver::findAll', 'user.findAll')
			->end();
		$registry = $definitions->build();

		$first = (new GraphQLRegistryGenerator($registry))
			->registerResolver('user.findAll', static fn (): array => ['items' => [], 'totalCount' => 0]);
		$first->generate();

		$second = new GraphQLRegistryGenerator($registry);
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Unknown GraphQL resolver override 'user.findAll'");
		$second->generate();
	}

	public function testObjectTypeCannotBeUsedAsMutationInput(): void
	{
		$registry = new Definitions();
		$registry->collection('post')->primaryKey('id')
			->field('id', 'int')->end()
			->field('author', 'string')->metadata('gql::inputType', 'Author')->end();

		$generator = new GraphQLRegistryGenerator($registry->build());
		$generator->registerType('Author', new ObjectType([
			'name' => 'Author',
			'fields' => ['name' => Type::string()],
		]));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Incompatible GraphQL type 'Author' in metadata 'gql::inputType' on field 'post.author'");
		$generator->generate();
	}

	public function testTypeFactoryReturningNonTypeFailsClearly(): void
	{
		$overrides = (new GraphQLOverrides())->registerType('Bad', static fn (): string => 'not-a-type');

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage("GraphQL type factory for override 'Bad' must return an instance of");
		$overrides->getType('Bad');
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testGraphQLExtensionWiresContainerServicesAndOverrides(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(GraphQLPreset::class, [
				'types' => [
					'Email' => TestEmailScalarType::class,
				],
				'resolvers' => [
					'user.findAll' => TestUserFindAllResolver::class,
				],
			])->withCollections(static function (Definitions $registry): void {
				$registry->collection('user')
					->policy(AllowAllPolicy::class)
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('email', 'string')->metadata('gql::type', 'Email!')->end()
					->metadata('gql::resolver::findAll', 'user.findAll')
					->end();
			});
		});

		$this->postJson('/graphql', [
			'query' => '{ user { totalCount items { id email } } }',
		])
			->assertOk()
			->assertJsonPath('data.user.totalCount', 1)
			->assertJsonPath('data.user.items.0.email', 'service@example.com');
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testGraphQLExtensionAcceptsContainerBoundGraphQLOverrides(): void
	{
		$overrides = (new GraphQLOverrides())
			->registerType('Email', new TestEmailScalarType())
			->registerResolver('user.findAll', static fn (): array => [
				'items' => [(object) ['id' => 9, 'email' => 'BOUND@EXAMPLE.COM']],
				'totalCount' => 1,
			]);

		$this->bootApp(static function (TestApplicationBuilder $builder) use ($overrides): void {
			$builder->with(GraphQLPreset::class)
				->fake(GraphQLOverrides::class, $overrides)
				->withCollections(static function (Definitions $registry): void {
					$registry->collection('user')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('email', 'string')->metadata('gql::type', 'Email!')->end()
						->metadata('gql::resolver::findAll', 'user.findAll')
						->end();
				});
		});

		$this->postJson('/graphql', [
			'query' => '{ user { totalCount items { id email } } }',
		])
			->assertOk()
			->assertJsonPath('data.user.items.0.email', 'bound@example.com');
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testGraphQLExtensionSupportsProgrammaticExtensionRegistration(): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder): void {
			$builder->with(GraphQLPreset::class)
				->withExtension(TestGraphQLOverrideRegistrarExtension::class)
				->withCollections(static function (Definitions $registry): void {
					$registry->collection('user')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end()
						->field('email', 'string')->metadata('gql::type', 'Email!')->end()
						->metadata('gql::resolver::findAll', 'user.programmatic')
						->end();
				});
		});

		$this->postJson('/graphql', [
			'query' => '{ user { totalCount items { id email } } }',
		])
			->assertOk()
			->assertJsonPath('data.user.items.0.email', 'ext@example.com');
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testGraphQLExtensionRejectsUnknownContainerServiceOverride(): void
	{
		try {
			$this->bootApp(static function (TestApplicationBuilder $builder): void {
				$builder->withExtension(GraphQLExtension::class, [
					'resolvers' => [
						'user.findAll' => 'strtoupper',
					],
				])->withData()->withCollections(static function (Definitions $registry): void {
					$registry->collection('user')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'int')->autoIncrement(true)->end();
				});
			});
			$this->fail('Expected unknown container service override to fail during boot.');
		} catch (InitException $exception) {
			$root = $exception;
			while ($root->getPrevious() !== null) {
				$root = $root->getPrevious();
			}
			$this->assertInstanceOf(InvalidArgumentException::class, $root);
			$this->assertStringContainsString(
				"GraphQL resolver override 'user.findAll' references unknown container service 'strtoupper'",
				$root->getMessage(),
			);
		}
	}
}

final class TestEmailScalarType extends ScalarType
{
	public string $name = 'Email';

	public function serialize(mixed $value): string
	{
		return strtolower((string) $value);
	}

	public function parseValue(mixed $value): string
	{
		$email = strtolower(trim((string) $value));
		if (! str_contains($email, '@')) {
			throw new Error('Invalid email address.');
		}

		return $email;
	}

	public function parseLiteral(Node $valueNode, ?array $variables = null): string
	{
		if (! $valueNode instanceof StringValueNode) {
			throw new Error('Email literal must be a string.');
		}

		return $this->parseValue($valueNode->value);
	}
}

final class TestUserFindAllResolver
{
	/**
	 * @param array<string, mixed> $args
	 * @return array{items: list<object>, totalCount: int}
	 */
	public function __invoke(array $args, mixed $context = null): array
	{
		return [
			'items' => [(object) ['id' => 42, 'email' => 'SERVICE@EXAMPLE.COM']],
			'totalCount' => 1,
		];
	}
}

final class TestGraphQLOverrideRegistrarExtension extends AbstractExtension
{
	#[Before]
	public function onPipelineReady(PipelineReadyEvent $event): void
	{
		/** @var GraphQLExtension $graphql */
		$graphql = $this->app->ext(GraphQLExtension::class);
		$graphql
			->registerType('Email', new TestEmailScalarType())
			->registerResolver('user.programmatic', static fn (): array => [
				'items' => [(object) ['id' => 7, 'email' => 'EXT@EXAMPLE.COM']],
				'totalCount' => 1,
			]);
	}
}
