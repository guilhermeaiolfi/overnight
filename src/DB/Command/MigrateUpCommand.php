<?php

declare(strict_types=1);

namespace ON\DB\Command;

use ON\Application;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use ON\DB\Migration\MigrationRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class MigrateUpCommand extends Command
{
	public function __construct(
		protected DatabaseManager $databaseManager,
		protected DatabaseConfig $dbCfg,
		protected Application $app,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('db:migrate:up')
			->setAliases(['migrate', 'db:migrate:all'])
			->setDescription('Run pending database migrations. Aliases: migrate, db:migrate:all')
			->addOption('step', null, InputOption::VALUE_REQUIRED, 'Maximum number of pending migrations to execute.')
			->addOption('database', null, InputOption::VALUE_REQUIRED, 'Target database connection name from DatabaseConfig.')
			->addOption('no-validate', null, InputOption::VALUE_NONE, 'Skip migration integrity checksum validation before executing.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$stepOption = $input->getOption('step');
		$step = null;

		if ($stepOption !== null) {
			$stepString = (string) $stepOption;
			if (! ctype_digit($stepString) || (int) $stepString < 1) {
				$io->error('Option --step must be a positive integer.');

				return Command::FAILURE;
			}
			$step = (int) $stepString;
		}

		$requestedDb = $input->getOption('database');
		$requestedDb = is_string($requestedDb) ? $requestedDb : null;
		$validate = ! (bool) $input->getOption('no-validate');

		['connection' => $connection] = DatabaseCommandHelper::resolveConnection(
			$this->databaseManager,
			$this->dbCfg,
			$requestedDb,
			$this->app,
		);
		$migrationConfig = DatabaseCommandHelper::resolveMigrationConfig($this->dbCfg);
		$runner = new MigrationRunner($connection, $migrationConfig);
		$applied = $runner->migrateUp($step, validate: $validate);

		if ($applied === []) {
			$io->success('Database migrations are already up to date.');

			return Command::SUCCESS;
		}

		foreach ($applied as $record) {
			$output->writeln(sprintf(
				'  <info>DONE</info> %s (batch %d, %dms)',
				$record->version,
				$record->batch,
				$record->executionTimeMs,
			));
		}

		$io->success(sprintf('Executed %d migration(s).', count($applied)));

		return Command::SUCCESS;
	}
}
