<?php

declare(strict_types=1);

namespace ON\DB\Command;

use ON\Application;
use ON\Data\Database\Schema\Exception\DestructiveSchemaChangeException;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class SchemaPushCommand extends Command
{
	public function __construct(
		protected DatabaseManager $databaseManager,
		protected DatabaseConfig $dbCfg,
		protected Application $app,
		protected Registry $registry,
		protected ConversionGateway $gateway,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('schema:push')
			->setDescription('Diff ON\Data definitions against the live database and apply DDL directly (development helper).')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show planned SQL statements without executing them.')
			->addOption('accept-data-loss', null, InputOption::VALUE_NONE, 'Allow destructive schema changes such as dropping columns or tables.')
			->addOption('force', null, InputOption::VALUE_NONE, 'Allow running schema:push when application debug mode is disabled.')
			->addOption('database', null, InputOption::VALUE_REQUIRED, 'Target database connection name from DatabaseConfig.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dryRun = (bool) $input->getOption('dry-run');
		$acceptDataLoss = (bool) $input->getOption('accept-data-loss');
		$force = (bool) $input->getOption('force');
		$requestedDb = $input->getOption('database');
		$requestedDb = is_string($requestedDb) ? $requestedDb : null;

		if (! $dryRun && ! $this->app->isDebug() && ! $force) {
			$io->error('Refusing to run schema:push when debug mode is disabled. Use --dry-run to preview or --force to override.');

			return Command::FAILURE;
		}

		['name' => $targetDb, 'connection' => $connection] = DatabaseCommandHelper::resolveConnection(
			$this->databaseManager,
			$this->dbCfg,
			$requestedDb,
			$this->app,
		);
		$databases = DatabaseCommandHelper::resolveCollectionDatabases($this->dbCfg, $targetDb);
		$synchronizer = new SchemaSynchronizer($this->gateway);

		try {
			$result = $synchronizer->push(
				registry: $this->registry,
				connection: $connection,
				databases: $databases,
				dryRun: $dryRun,
				acceptDataLoss: $acceptDataLoss,
			);
		} catch (DestructiveSchemaChangeException $exception) {
			$io->error('Refusing to apply destructive schema changes without --accept-data-loss:');
			foreach ($exception->diff->destructiveOperations() as $operation) {
				$io->writeln('  - ' . $operation->describe());
			}
			$io->note('Re-run with --accept-data-loss to apply, or use --dry-run to inspect the SQL.');

			return Command::FAILURE;
		}

		foreach (array_unique(array_merge($result->diff->warnings, $result->plan->warnings)) as $warning) {
			$io->warning($warning);
		}

		if ($result->isEmpty()) {
			$io->success('Database schema is already in sync.');

			return Command::SUCCESS;
		}

		if ($dryRun) {
			$io->section(sprintf('Planned SQL for database "%s"', $targetDb));
			foreach ($result->plan->statements as $statement) {
				$prefix = $statement->destructive ? '-- DESTRUCTIVE: ' : '';
				if ($prefix !== '') {
					$output->writeln($prefix . ($statement->comment ?? 'destructive change'));
				}
				$output->writeln($statement->sql . ';');
			}
			if ($result->diff->hasDestructiveOperations() && ! $acceptDataLoss) {
				$io->note('Destructive operations detected; applying requires --accept-data-loss.');
			}

			return Command::SUCCESS;
		}

		$io->success(sprintf(
			'Applied %d schema statement(s) to database "%s".',
			count($result->plan->statements),
			$targetDb,
		));

		return Command::SUCCESS;
	}
}
