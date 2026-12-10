<?php

declare(strict_types=1);

namespace ON\DB\Command;

use InvalidArgumentException;
use ON\Application;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Diff\SchemaComparator;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\Introspector\SchemaIntrospectorFactory;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Database\Sql\Dialect\MySqlDialect;
use ON\Data\Database\Sql\Dialect\PostgresDialect;
use ON\Data\Database\Sql\Dialect\SqliteDialect;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use ON\DB\Migration\MigrationGenerator;
use ON\DB\Migration\MigrationRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class SchemaDiffCommand extends Command
{
	public function __construct(
		protected DatabaseManager $databaseManager,
		protected DatabaseConfig $dbCfg,
		protected Registry $registry,
		protected ConversionGateway $gateway,
		protected Application $app,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('schema:diff')
			->setDescription('Generate a PHP migration file from differences between ON\Data definitions and the schema snapshot or live database.')
			->addArgument('name', InputArgument::OPTIONAL, 'Short descriptive migration name.')
			->addOption('database', null, InputOption::VALUE_REQUIRED, 'Target database connection name from DatabaseConfig.')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Output the generated migration PHP to stdout without writing files.')
			->addOption('empty', null, InputOption::VALUE_NONE, 'Generate a blank migration template without diffing.')
			->addOption('from-db', null, InputOption::VALUE_NONE, 'Diff ON\Data definitions against the live database instead of .snapshot.json.')
			->addOption('sql', null, InputOption::VALUE_NONE, 'Emit dialect-specific raw SQL statements instead of portable schema blueprints.')
			->addOption('dialect', null, InputOption::VALUE_REQUIRED, 'SQL dialect for --sql offline generation (sqlite, mysql, mariadb, pgsql).')
			->addOption('reversible', null, InputOption::VALUE_NONE, 'Implement ReversibleMigrationInterface with a down() method.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$nameArg = $input->getArgument('name');
		$name = is_string($nameArg) && trim($nameArg) !== '' ? trim($nameArg) : null;
		$dryRun = (bool) $input->getOption('dry-run');
		$empty = (bool) $input->getOption('empty');
		$fromDb = (bool) $input->getOption('from-db');
		$emitSql = (bool) $input->getOption('sql');
		$reversible = (bool) $input->getOption('reversible');
		$dialectArg = $input->getOption('dialect');
		$dialectName = is_string($dialectArg) && trim($dialectArg) !== '' ? trim($dialectArg) : null;
		$requestedDb = $input->getOption('database');
		$requestedDb = is_string($requestedDb) && trim($requestedDb) !== '' ? trim($requestedDb) : null;

		if ($dialectName !== null && ! $emitSql) {
			$io->error('Option --dialect can only be used together with --sql.');

			return Command::FAILURE;
		}

		$migrationConfig = DatabaseCommandHelper::resolveMigrationConfig($this->dbCfg);
		$generator = new MigrationGenerator();
		$version = $generator->generateVersion($name);

		if ($empty) {
			$code = $generator->renderEmpty($name ?? 'Empty migration', $reversible);
			if ($dryRun) {
				$output->write($code);

				return Command::SUCCESS;
			}

			$path = $generator->write($migrationConfig->getDirectory(), $version, $code);
			$io->success(sprintf('Created empty migration: %s', $path));

			return Command::SUCCESS;
		}

		$synchronizer = new SchemaSynchronizer($this->gateway);
		$description = $name ?? 'Generated schema diff';
		[
			'diff' => $diff,
			'snapshot' => $snapshotToSave,
			'sqlDialect' => $sqlDialect,
		] = $this->resolveDiff(
			fromDb: $fromDb,
			emitSql: $emitSql,
			dialectName: $dialectName,
			requestedDb: $requestedDb,
			directory: $migrationConfig->getDirectory(),
			synchronizer: $synchronizer,
		);

		if ($diff->isEmpty()) {
			$io->success('No schema changes detected.');

			return Command::SUCCESS;
		}

		$code = $sqlDialect !== null
			? $generator->renderSqlFromDiff($diff, $sqlDialect, $description, $reversible)
			: $generator->renderPortableFromDiff($diff, $description, $reversible);

		foreach ($diff->warnings as $warning) {
			$io->warning($warning);
		}

		if ($dryRun) {
			$output->write($code);

			return Command::SUCCESS;
		}

		$path = $generator->write($migrationConfig->getDirectory(), $version, $code);
		MigrationRepository::writeSnapshot($migrationConfig->getDirectory(), $snapshotToSave);
		$io->success(sprintf('Generated migration: %s', $path));

		return Command::SUCCESS;
	}

	/**
	 * @return array{diff: SchemaDiff, snapshot: DatabaseSchema, sqlDialect: ?DialectInterface}
	 */
	private function resolveDiff(
		bool $fromDb,
		bool $emitSql,
		?string $dialectName,
		?string $requestedDb,
		string $directory,
		SchemaSynchronizer $synchronizer,
	): array {
		$comparator = new SchemaComparator();

		if ($fromDb) {
			['name' => $targetDb, 'connection' => $connection] = DatabaseCommandHelper::resolveConnection(
				$this->databaseManager,
				$this->dbCfg,
				$requestedDb,
				$this->app,
			);
			$databases = DatabaseCommandHelper::resolveCollectionDatabases($this->dbCfg, $targetDb);
			$prefix = $connection->tablePrefix();
			$unprefixedDesired = $synchronizer->buildSchema($this->registry, $databases, tablePrefix: '');
			$prefixedDesired = $synchronizer->buildSchema($this->registry, $databases, $prefix);
			$actual = SchemaIntrospectorFactory::forConnection($connection)->introspect($connection, $prefixedDesired->tableNames());
			$connectionDialect = DialectFactory::forConnection($connection);

			if ($emitSql) {
				$sqlDialect = $dialectName !== null ? $this->parseDialectOption($dialectName) : $connectionDialect;

				return [
					'diff' => $comparator->compare($actual, $prefixedDesired, $sqlDialect),
					'snapshot' => $unprefixedDesired,
					'sqlDialect' => $sqlDialect,
				];
			}

			return [
				'diff' => $comparator->compare($actual->stripTablePrefix($prefix), $unprefixedDesired, $connectionDialect),
				'snapshot' => $unprefixedDesired,
				'sqlDialect' => null,
			];
		}

		$databases = $this->resolveOfflineCollectionDatabases($requestedDb);
		$unprefixedDesired = $synchronizer->buildSchema($this->registry, $databases, tablePrefix: '');
		$baseline = MigrationRepository::readSnapshot($directory) ?? new DatabaseSchema();

		if ($emitSql && $dialectName === null) {
			['name' => $targetDb, 'connection' => $connection] = DatabaseCommandHelper::resolveConnection(
				$this->databaseManager,
				$this->dbCfg,
				$requestedDb,
				$this->app,
			);
			$dialect = DialectFactory::forConnection($connection);
			$prefix = $connection->tablePrefix();
			$prefixedDesired = $synchronizer->buildSchema($this->registry, $databases, $prefix);

			return [
				'diff' => $comparator->compare($baseline->withTablePrefix($prefix), $prefixedDesired, $dialect),
				'snapshot' => $unprefixedDesired,
				'sqlDialect' => $dialect,
			];
		}

		return [
			'diff' => $comparator->compare($baseline, $unprefixedDesired),
			'snapshot' => $unprefixedDesired,
			'sqlDialect' => $emitSql ? $this->parseDialectOption($dialectName) : null,
		];
	}

	/**
	 * @return list<string>|null
	 */
	private function resolveOfflineCollectionDatabases(?string $requestedDb): ?array
	{
		if ($requestedDb !== null) {
			return [$requestedDb];
		}

		$default = $this->dbCfg->getDefaultName();
		if (is_string($default) && $default !== '') {
			return DatabaseCommandHelper::resolveCollectionDatabases($this->dbCfg, $default);
		}

		return null;
	}

	private function parseDialectOption(string $dialectName): DialectInterface
	{
		return match (strtolower($dialectName)) {
			'sqlite' => new SqliteDialect(),
			'mysql' => new MySqlDialect(),
			'mariadb' => new MySqlDialect(DatabaseFamily::MariaDB, true),
			'pgsql', 'postgres', 'postgresql' => new PostgresDialect(),
			default => throw new InvalidArgumentException(sprintf('Unsupported SQL dialect "%s". Use sqlite, mysql, mariadb, or pgsql.', $dialectName)),
		};
	}
}
