<?php

declare(strict_types=1);

namespace Console;

use App\Environment;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;

#[AsCommand(name: 'migrations:drop-all-tables-views', description: 'Drops all tables from the database')]
class MigrationsDropCommand extends Command
{
    public function __construct(private EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Allow execution outside the testing environment');
    }

    /** @throws Exception */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $isTestingEnvironment = Environment::get('APP_ENV') === 'ci' || Environment::get('DB_TEST') === 'true';

        if (! $isTestingEnvironment && ! $input->getOption('force')) {
            $output->writeln('Cannot run on non testing environment without --force.');

            return Command::FAILURE;
        }

        $conn = $this->em->getConnection();
        $schemaManager = $conn->createSchemaManager();

        // Drop tables
        $tables = $schemaManager->listTables();
        $conn->executeStatement('SET foreign_key_checks = 0');
        foreach ($tables as $table) {
            $tableName = $table->getName();
            $conn->executeStatement(sprintf('DROP TABLE %s', $tableName));
            $output->writeln(sprintf('Dropped table %s', $tableName));
        }

        // Drop views
        $views = $schemaManager->listViews();
        foreach ($views as $view) {
            $viewName = $view->getName();
            $conn->executeStatement(sprintf('DROP VIEW %s', $viewName));
            $output->writeln(sprintf('Dropped view %s', $viewName));
        }

        return Command::SUCCESS;
    }
}
