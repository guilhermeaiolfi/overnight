<?php

declare(strict_types=1);

namespace Tests\ON\Testing;

use DateTimeImmutable;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\SqlDefault;
use ON\Testing\TestCase;
use PDOException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

enum PostStatusEnum: string
{
	case Draft = 'draft';
	case Published = 'published';
}

#[RequiresPhpExtension('pdo_sqlite')]
final class RegistryFixtureTest extends TestCase
{
	public function testMakeAndCreateGenerateValidCanonicalValuesAcrossFieldTypes(): void
	{
		$this->bootFixtureApp();

		$inMemory = $this->fixtures()->make('item');
		$this->assertArrayNotHasKey('id', $inMemory);
		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $inMemory['uid']);
		$this->assertSame(PostStatusEnum::Draft, $inMemory['status']);
		$this->assertSame('contact_email_1', $inMemory['contact_email']);
		$this->assertSame('homepage_1', $inMemory['homepage']);
		$this->assertSame('stage_1', $inMemory['stage']);
		$this->assertSame('1.00', $inMemory['amount']);
		$this->assertIsFloat($inMemory['rating']);
		$this->assertIsBool($inMemory['active']);
		$this->assertInstanceOf(DateTimeImmutable::class, $inMemory['published_on']);
		$this->assertInstanceOf(DateTimeImmutable::class, $inMemory['scheduled_at']);
		$this->assertSame([], $inMemory['meta']);
		$this->assertLessThanOrEqual(8, strlen((string) $inMemory['short_code']));
		$this->assertArrayNotHasKey('owner_id', $inMemory);
		$this->assertArrayNotHasKey('created_at', $inMemory);
		$this->assertArrayNotHasKey('optional_note', $inMemory);

		// DB should still have 0 rows after make()
		$this->assertSame(0, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM item')->fetchColumn());

		$owner = $this->fixtures()->create('owner', ['name' => 'Explicit Owner']);
		$item = $this->fixtures()->create('item', [
			'owner_id' => $owner['id'],
			'amount' => '42.50',
		]);

		$this->assertIsInt($item['id']);
		$this->assertInstanceOf(DateTimeImmutable::class, $item['created_at']);
		$this->assertSame($owner['id'], $item['owner_id']);
		$this->assertSame('42.50', $item['amount']);
		$this->assertSame(1, (int) $this->testApp()->pdo()->query('SELECT COUNT(*) FROM owner')->fetchColumn());
	}

	public function testDefineCreateManyAndSeedWorkTogether(): void
	{
		$this->bootFixtureApp();

		$this->fixtures()->define('owner', static fn (int $seq): array => [
			'name' => "Defined Owner {$seq}",
		]);
		$this->fixtures()->define('item', static fn (int $seq): array => [
			'contact_email' => "contact{$seq}@example.test",
			'homepage' => 'https://example.test/',
			'stage' => 'open',
		]);

		$owners = $this->fixtures()->createMany('owner', 2, static fn (int $i): array => $i === 2 ? ['name' => 'Custom Second'] : []);
		$this->assertSame('Defined Owner 1', $owners[0]['name']);
		$this->assertSame('Custom Second', $owners[1]['name']);

		$seeded = $this->fixtures()->seed([
			'owner' => [['name' => 'Seeded Alpha']],
			'item' => [['owner_id' => $owners[0]['id'], 'stage' => 'closed']],
		]);

		$this->assertSame('Seeded Alpha', $seeded['owner'][0]['name']);
		$this->assertSame('closed', $seeded['item'][0]['stage']);
		$this->assertSame('contact1@example.test', $seeded['item'][0]['contact_email']);
		$this->assertSame($owners[0]['id'], $seeded['item'][0]['owner_id']);
	}

	public function testRequiredForeignKeysMustBeSuppliedByTheFixture(): void
	{
		$this->bootFixtureApp();
		$this->fixtures()->create('owner');

		$this->expectException(PDOException::class);
		$this->expectExceptionMessage('item.owner_id');
		$this->fixtures()->create('item');
	}

	private function bootFixtureApp(): void
	{
		$this->bootApp(static function ($builder): void {
			$builder->withCollections(static function (Definitions $definitions): void {
				$definitions->collection('owner')
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('name', 'string')->validation('required')->end()
					->end();

				$definitions->collection('item')
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end()
					->field('uid', 'string')->generator(UuidGenerator::class)->end()
					->field('status', PostStatusEnum::class)->end()
					->field('contact_email', 'string')->validation('required|email')->end()
					->field('homepage', 'string')->validation('required|url')->end()
					->field('stage', 'string')->validation('required|in:open,closed')->end()
					->field('amount', 'decimal')->decimal(10, 2)->end()
					->field('rating', 'float')->end()
					->field('active', 'bool')->end()
					->field('published_on', 'date')->end()
					->field('scheduled_at', 'datetime')->end()
					->field('meta', 'json')->end()
					->field('short_code', 'string')->maxLength(8)->end()
					->field('optional_note', 'string')->nullable(true)->validation('required')->end()
					->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
					->field('owner_id', 'int')->nullable(false)->end()
					->belongsTo('owner', 'owner')->innerKey('owner_id')->outerKey('id')->nullable(false)->end()
					->end();
			});
		});
	}
}
