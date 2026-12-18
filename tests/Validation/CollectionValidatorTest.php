<?php

declare(strict_types=1);

namespace Tests\ON\Validation;

use ON\Data\Definition\Definitions;
use ON\Validation\CollectionValidator;
use ON\Validation\ValidationFailedException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class CollectionValidatorTest extends TestCase
{
	public function testFieldRuleShorthandOverridesAppDefault(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->field('name', 'string')->type('string')->nullable(true)
				->validation('required|min:3', [
					'min' => 'Name must be at least :min characters.',
				])
				->end()
			->end();
		$registry = $definitions->build();

		$validator = new CollectionValidator([
			'rule.min' => 'Generic minimum is :min.',
		]);

		try {
			$validator->validate($registry->getCollection('user'), ['name' => 'Jo']);
			$this->fail('Expected validation to fail.');
		} catch (ValidationFailedException $e) {
			$this->assertSame(
				['name' => ['Name must be at least 3 characters.']],
				$e->getErrors()
			);
		}
	}

	public function testAppDefaultOverridesLibraryMessage(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->field('email', 'string')->type('string')->nullable(true)
				->validation('required')
				->end()
			->end();
		$registry = $definitions->build();

		$validator = new CollectionValidator([
			'rule.required' => 'The :attribute field is required.',
		]);

		try {
			$validator->validate($registry->getCollection('user'), []);
			$this->fail('Expected validation to fail.');
		} catch (ValidationFailedException $e) {
			$this->assertSame(
				['email' => ['The email field is required.']],
				$e->getErrors()
			);
		}
	}

	public function testFieldLevelFallbackMessageIsUsed(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->field('email', 'string')->type('string')->nullable(true)
				->validation('required|email', [
					'email' => 'Please provide a valid email address.',
				])
				->end()
			->end();
		$registry = $definitions->build();

		$validator = new CollectionValidator();

		try {
			$validator->validate($registry->getCollection('user'), ['email' => 'not-an-email']);
			$this->fail('Expected validation to fail.');
		} catch (ValidationFailedException $e) {
			$this->assertSame(
				['email' => ['Please provide a valid email address.']],
				$e->getErrors()
			);
		}
	}

	public function testPartialValidationSkipsAbsentFields(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->field('name', 'string')->type('string')->nullable(true)
				->validation('required|min:3')
				->end()
			->field('bio', 'string')->type('string')->nullable(true)
				->validation('required')
				->end()
			->end();
		$registry = $definitions->build();

		$validator = new CollectionValidator();

		$validator->validate($registry->getCollection('user'), ['name' => 'Jane'], partial: true);
		$this->addToAssertionCount(1);
	}

	public function testSkipPrimaryKeyMatchesGraphqlBehavior(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->type('int')->nullable(false)
				->validation('required')
				->end()
			->field('name', 'string')->type('string')->nullable(true)
				->validation('required|min:3')
				->end()
			->end();
		$registry = $definitions->build();

		$validator = new CollectionValidator();

		try {
			$validator->validate(
				$registry->getCollection('user'),
				['name' => 'Jo'],
				skipPrimaryKey: true,
			);
			$this->fail('Expected validation to fail.');
		} catch (ValidationFailedException $e) {
			$this->assertArrayHasKey('name', $e->getErrors());
			$this->assertArrayNotHasKey('id', $e->getErrors());
		}
	}

	public function testFullMessageKeysArePassedThrough(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->field('email', 'string')->type('string')->nullable(true)
				->validation('required', [
					'email:required' => 'Email is mandatory.',
					'rule.required' => 'Should not be used for this field.',
				])
				->end()
			->end();
		$registry = $definitions->build();

		$validator = new CollectionValidator([
			'rule.required' => 'Generic required message.',
		]);

		try {
			$validator->validate($registry->getCollection('user'), []);
			$this->fail('Expected validation to fail.');
		} catch (ValidationFailedException $e) {
			$this->assertSame(
				['email' => ['Email is mandatory.']],
				$e->getErrors()
			);
		}
	}

	public function testReusesValidationFactoryWithoutLeakingPerFieldMessages(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user_custom')
			->field('email', 'string')->type('string')->nullable(true)
				->validation('required', [
					'required' => 'Custom user email required.',
				])
				->end()
			->end();
		$definitions->collection('user_default')
			->field('email', 'string')->type('string')->nullable(true)
				->validation('required')
				->end()
			->end();
		$registry = $definitions->build();

		$validator = new CollectionValidator([
			'rule.required' => 'Default required for :attribute.',
		]);
		$factoryProp = new ReflectionProperty(CollectionValidator::class, 'factory');

		$this->assertNull($factoryProp->getValue($validator));

		try {
			$validator->validate($registry->getCollection('user_custom'), []);
			$this->fail('Expected validation to fail.');
		} catch (ValidationFailedException $e) {
			$this->assertSame(['email' => ['Custom user email required.']], $e->getErrors());
		}

		$factoryAfterFirst = $factoryProp->getValue($validator);
		$this->assertNotNull($factoryAfterFirst);

		try {
			$validator->validate($registry->getCollection('user_default'), []);
			$this->fail('Expected validation to fail.');
		} catch (ValidationFailedException $e) {
			$this->assertSame(['email' => ['Default required for email.']], $e->getErrors());
		}

		$this->assertSame($factoryAfterFirst, $factoryProp->getValue($validator));
	}
}
