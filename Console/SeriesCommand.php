<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Console;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\BatchSelection;
use KramKit\UrlRewriteRepair\Model\BatchSeries;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class SeriesCommand extends Command
{
    public function __construct(private readonly BatchSeries $series)
    {
        parent::__construct('kramkit:rewrite:series');
    }

    protected function configure(): void
    {
        $this->setDescription('Review and approve a series of store-specific route repair batches.')
            ->addArgument('action', InputArgument::REQUIRED, 'preview, show, apply or undo')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Preview entity type (product, category or cms)')
            ->addOption('ids', null, InputOption::VALUE_REQUIRED, sprintf(
                'Up to %d distinct IDs, for example 1,3,6-12',
                BatchSelection::LIMIT * BatchSelection::SERIES_BATCH_LIMIT
            ))
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED, 'IDs or ranges to leave out of the selection')
            ->addOption('allow-suffixless', null, InputOption::VALUE_NONE, 'Approve catalog routes without a suffix')
            ->addOption('batches', null, InputOption::VALUE_REQUIRED, 'Comma-separated batch IDs in review order')
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Series digest for the chosen action');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->runAction($input);
            $status = match (true) {
                $result['status'] === 'interrupted' => self::FAILURE,
                $result['status'] === 'preview' && isset($result['counts']['blocked']) => 3,
                default => self::SUCCESS
            };
        } catch (InvalidArgumentException|DomainException $error) {
            $result = ['status' => 'blocked', 'message' => $error->getMessage()];
            $status = self::INVALID;
        } catch (Throwable) {
            $result = ['status' => 'failed', 'message' => 'The series could not be reviewed. Check the batch history.'];
            $status = self::FAILURE;
        }
        $output->writeln(json_encode(
            $result,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
                | JSON_INVALID_UTF8_SUBSTITUTE
        ), OutputInterface::OUTPUT_RAW);
        return $status;
    }

    private function runAction(InputInterface $input): array
    {
        $store = (string) $input->getOption('store');
        $action = $input->getArgument('action');
        $batches = $input->getOption('batches');
        $confirm = $input->getOption('confirm');
        $actor = function_exists('posix_geteuid') ? 'cli:' . posix_geteuid() : 'cli';
        if ($action === 'preview') {
            if ($batches !== null || $confirm !== null) {
                throw new InvalidArgumentException('Preview takes a fresh selection. Omit --batches and --confirm.');
            }
            return $this->series->preview(
                $store,
                (string) $input->getOption('type'),
                (string) $input->getOption('ids'),
                (string) $input->getOption('exclude'),
                (bool) $input->getOption('allow-suffixless'),
                $actor
            );
        }
        if ($input->getOption('ids') !== null || $input->getOption('exclude') !== null
            || $input->getOption('type') !== null || $input->getOption('allow-suffixless')
        ) {
            throw new InvalidArgumentException('Only preview accepts selection options.');
        }
        if ($batches === null) {
            throw new InvalidArgumentException('Use --batches with the saved batch IDs.');
        }
        if ($action === 'show' && $confirm === null) {
            return $this->series->show($store, $batches);
        }
        if (in_array($action, ['apply', 'undo'], true) && $confirm !== null) {
            return $this->series->change($store, $batches, $confirm, $actor, $action === 'undo');
        }
        throw new InvalidArgumentException('Use show or supply --confirm with apply or undo.');
    }
}
