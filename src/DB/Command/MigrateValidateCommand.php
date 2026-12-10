<?php

declare(strict_types=1);

namespace ON\DB\Command;

use ON\Application;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use ON\DB\Migration\MigrationRunner;
use ON\DB\Migration\MigrationValidationIssue;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class MigrateValidateCommand extends Command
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
			->setName('db:migrate:validate')
			->setDescription('Validate executed migration files against stored checksums.')
			->addOption('rehash', null, InputOption::VALUE_NONE, 'Update stored checksums for modified executed migrations.')
			->addOption('database', null, InputOption::VALUE_REQUIRED, 'Target database connection name from DatabaseConfig.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$rehash = (bool) $input->getOption('rehash');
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

		if ($rehash) {
			$updated = $runner->rehash();
			$io->success(sprintf('Updated checksum for %d migration(s).', $updated));

			return Command::SUCCESS;
		}

		$issues = $runner->validate();
		if ($issues === []) {
			$io->success('All executed migrations match their recorded checksums.');

			return Command::SUCCESS;
		}

		$io->error(sprintf('Detected %d migration checksum issue(s):', count($issues)));
		foreach ($issues as $issue) {
			$detail = $issue->reason === MigrationValidationIssue::REASON_MISSING_FILE
				? 'missing on disk'
				: 'modified after execution';
			$output->writeln(sprintf('  - %s (%s)', $issue->version, $detail));
		}
		$io->note('Run "db:migrate:validate --rehash" to accept intentional changes.');

		return Command::FAILURE;
	}
}
