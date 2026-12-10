<?php

declare(strict_types=1);

namespace ON\DB\Command;

use ON\Application;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\DB\DatabaseConfig;
use ON\DB\DatabaseManager;
use ON\DB\Migration\MigrationGenerator;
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
			->setDescription('Generate a PHP migration file from differences between ON\Data definitions and the live database.')
			->addArgument('name', InputArgument::OPTIONAL, 'Short descriptive migration name.')
			->addOption('database', null, InputOption::VALUE_REQUIRED, 'Target database connection name from DatabaseConfig.')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Output the generated migration PHP to stdout without writing a file.')
			->addOption('empty', null, InputOption::VALUE_NONE, 'Generate a blank migration template without diffing the database.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$nameArg = $input->getArgument('name');
		$name = is_string($nameArg) && trim($nameArg) !== '' ? trim($nameArg) : null;
		$dryRun = (bool) $input->getOption('dry-run');
		$empty = (bool) $input->getOption('empty');
		$requestedDb = $input->getOption('database');
		$requestedDb = is_string($requestedDb) ? $requestedDb : null;

		$migrationConfig = DatabaseCommandHelper::resolveMigrationConfig($this->dbCfg);
		$generator = new MigrationGenerator();
		$version = $generator->generateVersion($name);

		if ($empty) {
			$code = $generator->renderEmpty($name ?? 'Empty migration');
			if ($dryRun) {
				$output->write($code);

				return Command::SUCCESS;
			}

			$path = $generator->write($migrationConfig->getDirectory(), $version, $code);
			$io->success(sprintf('Created empty migration: %s', $path));

			return Command::SUCCESS;
		}

		['name' => $targetDb, 'connection' => $connection] = DatabaseCommandHelper::resolveConnection(
			$this->databaseManager,
			$this->dbCfg,
			$requestedDb,
			$this->app,
		);
		$databases = DatabaseCommandHelper::resolveCollectionDatabases($this->dbCfg, $targetDb);
		$synchronizer = new SchemaSynchronizer($this->gateway);
		$diff = $synchronizer->diff($this->registry, $connection, $databases);

		if ($diff->isEmpty()) {
			$io->success('No schema changes detected.');

			return Command::SUCCESS;
		}

		foreach ($diff->warnings as $warning) {
			$io->warning($warning);
		}

		$code = $generator->renderFromDiff($diff, $connection, $name ?? 'Generated schema diff');
		if ($dryRun) {
			$output->write($code);

			return Command::SUCCESS;
		}

		$path = $generator->write($migrationConfig->getDirectory(), $version, $code);
		$io->success(sprintf('Generated migration: %s', $path));

		return Command::SUCCESS;
	}
}
