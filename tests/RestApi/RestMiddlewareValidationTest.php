<?php

declare(strict_types=1);

namespace Tests\ON\RestApi;

use ON\Data\Definition\Registry;
use ON\RestApi\Event\AuthorizationAwareEventInterface;
use ON\RestApi\Hook\RestHooks;
use ON\Testing\Preset\RestApiPreset;
use ON\Testing\TestApplicationBuilder;
use ON\Testing\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('pdo_sqlite')]
final class RestMiddlewareValidationTest extends TestCase
{
	public function testCreateReturnsConfiguredValidationMessages(): void
	{
		$this->bootValidationApp(['rule.required' => 'The :attribute field is required.']);

		$this->postJson('/items/user', ['name' => 'Jo'])
			->assertBadRequest()
			->assertJsonPath('errors.0.extensions.code', 'VALIDATION_ERROR')
			->assertJsonPath('errors.0.extensions.validationErrors.name', ['Name must be at least 3 characters.']);
	}

	public function testPatchOnlyValidatesPresentFields(): void
	{
		$this->bootValidationApp();
		$this->fixtures()->create('user', ['id' => 1, 'name' => 'Existing user', 'bio' => 'Existing biography']);

		$this->patchJson('/items/user/1', ['name' => 'Al'])
			->assertBadRequest()
			->assertJsonPathExists('errors.0.extensions.validationErrors.name')
			->assertJsonPathMissing('errors.0.extensions.validationErrors.bio');
	}

	/** @param array<string, string> $messages */
	private function bootValidationApp(array $messages = []): void
	{
		$this->bootApp(static function (TestApplicationBuilder $builder) use ($messages): void {
			$builder->with(RestApiPreset::class, ['validationMessages' => $messages])
				->withCollections(static function (Registry $registry): void {
					$user = $registry->collection('user')
						->primaryKey('id')
						->field('id', 'int')->nullable(false)->end()
						->field('name', 'string')->nullable(true)
							->validation('required|min:3', ['min' => 'Name must be at least :min characters.'])
							->end()
						->field('bio', 'string')->nullable(true)->validation('required')->end();

					RestHooks::for($user)
						->on('create.before', AllowValidationWrite::class)
						->on('update.before', AllowValidationWrite::class);
				});
		});
	}
}

final class AllowValidationWrite
{
	public function __invoke(AuthorizationAwareEventInterface $event): void
	{
		$event->allow(true);
	}
}
