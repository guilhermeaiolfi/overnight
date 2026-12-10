<?php

declare(strict_types=1);

namespace ON\DB\Command;

use ON\Application;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use ON\DB\Migration\MigrationRunner;
use ON\DB\Migration\MigrationValidationIssue;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class MigrateStatusCommand extends Command
{
	private ?Registry $registry = null;

	private ?ConversionGateway $gateway = null;

	public function __construct(
		protected DatabaseManager $databaseManager,
		protected DatabaseConfig $dbCfg,
		protected Application $app,
		protected ContainerInterface $container,
	) {
		parent::__construct();
	}

	public function setRegistry(Registry $registry, ?ConversionGateway $gateway = null): self
	{
		$this->registry = $registry;
		$this->gateway = $gateway;

		return $this;
	}

	protected function configure(): void
	{
		$this
			->setName('db:migrate:status')
			->setDescription('Show executed/pending migrations and schema drift against ON\Data definitions.')
			->addOption('database', null, InputOption::VALUE_REQUIRED, 'Target database connection name from DatabaseConfig.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$requestedDb = $input->getOption('database');
		$requestedDb = is_string($requestedDb) ? $requestedDb : null;

		['name' => $targetDb, 'connection' => $connection] = DatabaseCommandHelper::resolveConnection(
			$this->databaseManager,
			$this->dbCfg,
			$requestedDb,
			$this->app,
		);
		$migrationConfig = DatabaseCommandHelper::resolveMigrationConfig($this->dbCfg);
		$runner = new MigrationRunner($connection, $migrationConfig);
		$status = $runner->status();

		$lastExecuted = $status->executed !== [] ? $status->executed[array_key_last($status->executed)] : null;
		$nextPending = $status->pending !== [] ? $status->pending[0] : null;

		$io->definitionList(
			['Database' => $targetDb],
			['Tracking table' => $status->tableExists ? $runner->getRepository()->tableName() . ' (ready)' : $runner->getRepository()->tableName() . ' (not initialized)'],
			['Executed migrations' => (string) count($status->executed)],
			['Pending migrations' => (string) count($status->pending)],
			['Current version' => $lastExecuted !== null ? $lastExecuted->version : 'None'],
			['Next pending' => $nextPending !== null ? $nextPending->version : 'Up to date'],
		);

		$rows = [];
		foreach ($status->executed as $record) {
			$rows[] = [
				$record->version,
				'executed',
				(string) $record->batch,
				$record->executedAt,
				$record->executionTimeMs . 'ms',
				$record->description,
			];
		}
		foreach ($status->pending as $file) {
			$rows[] = [
				$file->version,
				'pending',
				'-',
				'-',
				'-',
				'',
			];
		}

		if ($rows !== []) {
			$table = new Table($output);
			$table->setHeaders(['Version', 'Status', 'Batch', 'Executed At (UTC)', 'Duration', 'Description']);
			$table->setRows($rows);
			$table->render();
		}

		if ($status->missingFiles !== []) {
			$io->warning(sprintf(
				'%d executed migration(s) are missing their PHP files on disk: %s',
				count($status->missingFiles),
				implode(', ', array_map(static fn ($r): string => $r->version, $status->missingFiles)),
			));
		}

		$modified = array_values(array_filter(
			$runner->validate(),
			static fn ($issue): bool => $issue->reason === MigrationValidationIssue::REASON_MODIFIED,
		));
		if ($modified !== []) {
			$io->warning(sprintf(
				'%d executed migration(s) have modified checksums: %s (run db:migrate:validate --rehash to accept).',
				count($modified),
				implode(', ', array_map(static fn ($i): string => $i->version, $modified)),
			));
		}

		[$registry, $gateway] = $this->resolveRegistryAndGateway();
		if ($registry !== null) {
			$databases = DatabaseCommandHelper::resolveCollectionDatabases($this->dbCfg, $targetDb);
			$diff = (new SchemaSynchronizer($gateway))->diff($registry, $connection, $databases);
			if ($diff->isEmpty()) {
				$io->success('Schema drift: database is in sync with ON\Data definitions.');
			} else {
				$io->section(sprintf('Schema drift: %d pending operation(s)', count($diff->operations)));
				foreach ($diff->operations as $operation) {
					$output->writeln('  - ' . $operation->describe());
				}
			}
		}

		return Command::SUCCESS;
	}

	/**
	 * @return array{0: ?Registry, 1: ?ConversionGateway}
	 */
	private function resolveRegistryAndGateway(): array
	{
		if ($this->registry !== null) {
			return [$this->registry, $this->gateway];
		}

		if (! $this->app->hasExtension('data')) {
			return [null, null];
		}

		if (! $this->container->has(Registry::class)) {
			return [null, null];
		}

		$registry = $this->container->get(Registry::class);
		$gateway = $this->container->has(ConversionGateway::class)
			? $this->container->get(ConversionGateway::class)
			: null;

		return [
			$registry instanceof Registry ? $registry : null,
			$gateway instanceof ConversionGateway ? $gateway : null,
		];
	}
}
