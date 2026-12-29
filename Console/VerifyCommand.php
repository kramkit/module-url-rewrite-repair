<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Console;

use DomainException;
use InvalidArgumentException;
use JsonException;
use KramKit\UrlRewriteRepair\Model\Storefront\CheckHistory;
use KramKit\UrlRewriteRepair\Model\Storefront\MigrationList;
use KramKit\UrlRewriteRepair\Model\Storefront\Verification;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class VerifyCommand extends Command
{
    public function __construct(
        private readonly Verification $verification,
        private readonly MigrationList $migrationList,
        private readonly CheckHistory $history
    ) {
        parent::__construct('kramkit:rewrite:verify');
    }

    protected function configure(): void
    {
        $many = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $this->setDescription('Check reviewed URLs against the public storefront and its rendered entity marker.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Reviewed batch ID')
            ->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Exact HTTPS store link URL with trailing slash')
            ->addOption('ids', null, InputOption::VALUE_REQUIRED, 'Up to 20 eligible IDs or ranges')
            ->addOption('source', null, $many, 'Start from a migration alias, ID=path')
            ->addOption('via', null, $many, 'Approve an intermediate redirect, ID=path')
            ->addOption('migration-list', null, InputOption::VALUE_NONE, 'Read a migration CSV from standard input')
            ->addOption('require-canonical', null, InputOption::VALUE_NONE, 'Require a matching HTML canonical')
            ->addOption('compare', null, InputOption::VALUE_NONE, 'Read an earlier JSON report from standard input')
            ->addOption('save', null, InputOption::VALUE_NONE, 'Save a 30-day summary for authorized Admin users')
            ->addOption('local', null, InputOption::VALUE_NONE, 'Developer mode only, configured HTTP loopback store');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $id = (string) $input->getOption('batch');
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int) $id > 4294967295) {
                throw new InvalidArgumentException('Choose a valid batch ID.');
            }
            $options = $input->getOptions();
            if ($options['migration-list']) {
                if ($options['ids'] !== null || $options['source'] || $options['via'] || $options['compare']) {
                    throw new InvalidArgumentException('Use --migration-list without --ids, --source, --via or --compare.');
                }
                $options = array_replace($options, $this->migrationList->read(STDIN));
            }
            $report = $this->verification->run(
                (string) $input->getOption('store'),
                (int) $id,
                (string) $input->getOption('base-url'),
                $options,
                $input->getOption('compare') ? $this->previous() : null
            );
            if ($options['save']) {
                $report['check_id'] = $this->history->save($report, $options['local']);
            }
            $exit = ($report['counts']['verified'] ?? 0) === count($report['results']) ? self::SUCCESS : 3;
        } catch (InvalidArgumentException | DomainException $error) {
            $report = ['status' => 'blocked', 'message' => $error->getMessage()];
            $exit = self::INVALID;
        } catch (Throwable) {
            $report = ['status' => 'error', 'message' => 'Verification failed. Check the store and HTTP configuration.'];
            $exit = self::FAILURE;
        }
        $output->writeln(json_encode(
            $report,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        ), OutputInterface::OUTPUT_RAW);
        return $exit;
    }

    private function previous(): array
    {
        if (stream_isatty(STDIN)) {
            throw new InvalidArgumentException('Pipe a previous verification report into standard input.');
        }
        $raw = stream_get_contents(STDIN, 262145);
        try {
            $data = json_decode((string) $raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        if (!is_array($data) || strlen((string) $raw) > 262144) {
            throw new InvalidArgumentException('Supply a verification report up to 256 KiB.');
        }
        return $data;
    }
}
