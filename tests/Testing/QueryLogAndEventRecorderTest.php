<?php

declare(strict_types=1);

namespace Tests\ON\Testing;

use ON\Auth\Storage\ArrayStorage;
use ON\DB\DebugPDO\DebugPDO;
use ON\DB\DebugPDO\DebugStatement;
use ON\Event\EventDispatcher;
use ON\Event\NamedEvent;
use ON\Testing\Event\EventRecorder;
use ON\Testing\Event\TestingEventDispatcher;
use ON\Testing\Query\QueryEntry;
use ON\Testing\Query\QueryLog;
use PDO;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class QueryLogAndEventRecorderTest extends TestCase
{
	#[RequiresPhpExtension('pdo_sqlite')]
	public function testDebugPdoRecordsIntoPluggableQueryRecorder(): void
	{
		$log = new QueryLog();
		$pdo = new DebugPDO(new PDO('sqlite::memory:'), $log);

		$pdo->exec('CREATE TABLE widgets (id INTEGER PRIMARY KEY, name TEXT)');
		$stmt = $pdo->prepare('INSERT INTO widgets (name) VALUES (?)');
		$stmt->execute(['<gear>']);

		$select = $pdo->prepare('SELECT * FROM widgets WHERE id = ?');
		$select->execute([1]);
		$rows = $select->fetchAll(PDO::FETCH_ASSOC);

		$this->assertCount(1, $rows);
		$log->assertCount(3)
			->assertExecuted('INSERT INTO widgets');

		$entries = $log->all();
		$this->assertSame(['<gear>'], $entries[1]->parameters);
	}

	public function testQueryEntryNormalizesLiteralsAndDetectsTransactionControl(): void
	{
		$tx = new QueryEntry('  savepoint ondata_abc ');
		$this->assertTrue($tx->isTransactionControl());

		$q1 = new QueryEntry("SELECT * FROM posts WHERE author_id = 42 AND status = 'draft' AND id IN (1, 2, 3)");
		$q2 = new QueryEntry("SELECT   * FROM posts WHERE author_id = 99 AND status = 'published' AND id IN (4)");

		$this->assertFalse($q1->isTransactionControl());
		$this->assertSame($q1->normalizedSql(), $q2->normalizedSql());

		$log = new QueryLog([$tx, $q1, $q2]);
		$this->assertSame(2, $log->count());
		$this->assertSame(3, $log->count(includeTransactionControl: true));
		$this->assertCount(1, $log->duplicates());
	}

	public function testDebugStatementExposesRawAndEscapedParameters(): void
	{
		$stmt = new DebugStatement('SELECT ?', ['<b>bold</b>']);
		$this->assertSame(['<b>bold</b>'], $stmt->getRawParameters());
		$this->assertSame(['&lt;b&gt;bold&lt;/b&gt;'], $stmt->getParameters());
	}

	public function testEventRecorderRecordsAndSelectivelySuppressesListeners(): void
	{
		$inner = new EventDispatcher();
		$recorder = new EventRecorder();
		$dispatcher = $recorder->wrap($inner);

		$this->assertInstanceOf(TestingEventDispatcher::class, $dispatcher);

		$executed = 0;
		$wildcardExecuted = 0;
		$dispatcher->on('item.saved', static function () use (&$executed): void {
			$executed++;
		});
		$dispatcher->on('*', static function () use (&$wildcardExecuted): void {
			$wildcardExecuted++;
		});

		$dispatcher->dispatch(new NamedEvent('item.saved'));
		$this->assertSame(1, $executed);
		$this->assertSame(1, $wildcardExecuted);
		$recorder->assertDispatchedTimes('item.saved', 1);

		// fake() suppresses both specific and app wildcard listeners while still recording
		$recorder->fake();
		$dispatcher->dispatch(new NamedEvent('item.saved'));
		$this->assertSame(1, $executed);
		$this->assertSame(1, $wildcardExecuted);
		$recorder->assertDispatchedTimes('item.saved', 2);
		$recorder->assertDispatchedTimes('item.*', 2);

		$recorder->restore();
		$dispatcher->dispatch(new NamedEvent('item.saved'));
		$this->assertSame(2, $executed);
		$this->assertSame(2, $wildcardExecuted);
		$recorder->assertDispatchedTimes('item.saved', 3);

		$recorder->clear();
		$recorder->assertNothingDispatched();
	}

	public function testEventRecorderFailsCleanlyWhenNothingDispatchedExpectationFails(): void
	{
		$recorder = new EventRecorder();
		$dispatcher = $recorder->wrap(new EventDispatcher());
		$dispatcher->dispatch(new NamedEvent('something.happened'));

		$this->expectException(AssertionFailedError::class);
		$recorder->assertNothingDispatched();
	}

	public function testArrayStorageStoresClearsAndReadsIdentityInMemory(): void
	{
		$storage = new ArrayStorage();
		$this->assertTrue($storage->isEmpty());
		$this->assertNull($storage->read());

		$storage->write(['id' => 7]);
		$this->assertFalse($storage->isEmpty());
		$this->assertSame(['id' => 7], $storage->read());

		$storage->clear();
		$this->assertTrue($storage->isEmpty());
		$this->assertNull($storage->read());
	}
}
