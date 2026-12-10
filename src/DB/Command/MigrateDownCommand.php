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

class MigrateDownCommand extends Command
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
			->setName('db:migrate:down')
			->setDescription('Roll back executed database migrations.')
			->addOption('step', null, InputOption::VALUE_REQUIRED, 'Number of migrations to roll back.', '1')
			->addOption('batch', null, InputOption::VALUE_NONE, 'Roll back the entire latest migration batch.')
			->addOption('database', null, InputOption::VALUE_REQUIRED, 'Target database connection name from DatabaseConfig.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$batch = (bool) $input->getOption('batch');
		$stepOption = (string) ($input->getOption('step') ?? '1');

		if (! $batch && (! ctype_digit($stepOption) || (int) $stepOption < 1)) {
			$io->error('Option --step must be a positive integer.');

			return Command::FAILURE;
		}

		$step = $batch ? 1 : (int) $stepOption;
		$requestedDb = $input->getOption('database');
		$requestedDb = is_string($requestedDb) ? $requestedDb : null;

		['connection' => $connection] = DatabaseCommandHelper::resolveConnection(
			$this->databaseManager,
			$this->dbCfg,
			$requestedDb,
			$this->app,
		);
		$migrationConfig = DatabaseCommandHelper::resolveMigrationConfig($this->dbCfg);
		$runner = new MigrationRunner($connection, $migrationConfig);
		$rolledBack = $runner->migrateDown($step, $batch);

		if ($rolledBack === []) {
			$io->info('Nothing to roll back.');

			return Command::SUCCESS;
		}

		foreach ($rolledBack as $record) {
			$output->writeln(sprintf(
				'  <comment>ROLLED BACK</comment> %s (batch %d)',
				$record->version,
				$record->batch,
			));
		}

		$io->success(sprintf('Rolled back %d migration(s).', count($rolledBack)));

		return Command::SUCCESS;
	}
}
