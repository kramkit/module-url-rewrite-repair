<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Console;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\ReviewContext;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class BatchCommand extends Command
{
    public function __construct(
        private readonly Batch $batch,
        private readonly ReviewContext $context
    ) {
        parent::__construct('kramkit:rewrite:batch');
    }

    protected function configure(): void
    {
        $this->setDescription('Review, apply or undo a store-specific batch of missing direct routes.')
            ->addArgument('action', InputArgument::REQUIRED, 'preview, review (interactive), show, history, apply or undo')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Preview entity type: product, category or cms')
            ->addOption('ids', null, InputOption::VALUE_REQUIRED, 'Up to 100 IDs, for example 1,3,6-12')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact product SKU. Repeat for multiple products.')
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED, 'IDs or ranges to leave out of the selection')
            ->addOption('allow-suffixless', null, InputOption::VALUE_NONE, 'Approve catalog routes without a suffix')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Saved batch ID for show, apply or undo')
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Digest of the reviewed batch state');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $review = $input->getArgument('action') === 'review';
            if ($review && !$this->interactive($input)) {
                throw new InvalidArgumentException('Review requires an interactive terminal. Use preview and apply for automation.');
            }
            $actor = function_exists('posix_geteuid') ? 'cli:' . posix_geteuid() : 'cli';
            $before = $review ? $this->context->snapshot() : [];
            $result = $this->runAction($input, $actor);
            if ($review && in_array('ready', array_column($result['items'], 'status'), true)) {
                $result = $this->approve($result, $before, $actor);
            }
            $status = isset($result['warning']) ? self::FAILURE : self::SUCCESS;
            if ($result['state'] ?? null) {
                $result['counts'] = array_count_values(array_column($result['items'], 'status'));
                if (($review || $input->getArgument('action') === 'preview')
                    && $result['state'] === 'preview' && isset($result['counts']['blocked'])
                ) {
                    $status = 3;
                }
            }
        } catch (InvalidArgumentException|DomainException $error) {
            $result = ['status' => 'blocked', 'message' => $error->getMessage()];
            $status = self::INVALID;
        }
        $output->writeln(json_encode(
            $result,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        ), OutputInterface::OUTPUT_RAW);
        return $status;
    }

    private function interactive(InputInterface $input): bool
    {
        return $input->isInteractive() && defined('STDIN') && defined('STDERR')
            && function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDERR);
    }

    private function approve(array $preview, array $before, string $actor): array
    {
        $preview['counts'] = array_count_values(array_column($preview['items'], 'status'));
        // Escape control characters and render raw JSON, including merchant-provided text.
        $review = json_encode($preview, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $prompt = $review . "\nApply only ready rows. Enter the full confirmation digest or press Enter to cancel. ";
        if (fwrite(STDERR, $prompt) !== strlen($prompt)) {
            throw new DomainException('The full preview could not be displayed. Review the saved batch.');
        }
        $answer = fgets(STDIN, 68);
        if ($answer === false || !str_ends_with($answer, "\n")
            || !hash_equals($preview['confirm'], rtrim($answer, "\r\n"))
        ) {
            throw new DomainException('Approval cancelled. The batch was saved for later review.');
        }
        if ($before !== $this->context->snapshot()) {
            throw new DomainException('Store settings changed during review. Start a fresh preview.');
        }
        return $this->batch->apply($preview['store'], $preview['batch_id'], $preview['confirm'], $actor);
    }

    private function runAction(InputInterface $input, string $actor): array
    {
        $store = (string) $input->getOption('store');
        $action = $input->getArgument('action');
        $id = $input->getOption('batch');
        $confirm = $input->getOption('confirm');
        if ($action === 'preview' || $action === 'review') {
            if ($id !== null || $confirm !== null) {
                throw new InvalidArgumentException('Preview takes a fresh selection. Omit --batch and --confirm.');
            }
            return $this->batch->preview(
                $store,
                (string) $input->getOption('type'),
                (string) $input->getOption('ids'),
                (string) $input->getOption('exclude'),
                (bool) $input->getOption('allow-suffixless'),
                $actor,
                $input->getOption('sku')
            );
        }
        if ($input->getOption('sku') || $input->getOption('ids') !== null || $input->getOption('exclude') !== null
            || $input->getOption('type') !== null || $input->getOption('allow-suffixless')
        ) {
            throw new InvalidArgumentException('Only preview and review accept selection options.');
        }
        if ($action === 'history' && $id === null && $confirm === null) {
            return ['store' => $store, 'history' => $this->batch->history($store)];
        }
        if (!is_string($id) || !ctype_digit($id) || (int) $id < 1 || (int) $id > 4294967295) {
            throw new InvalidArgumentException('Use --batch with the saved batch ID.');
        }
        return match (true) {
            $action === 'show' && $confirm === null => $this->batch->get($store, (int) $id),
            $action === 'apply' && $confirm !== null => $this->batch->apply($store, (int) $id, $confirm, $actor),
            $action === 'undo' && $confirm !== null => $this->batch->undo($store, (int) $id, $confirm, $actor),
            default => throw new InvalidArgumentException('Use show or supply --confirm with apply or undo.')
        };
    }
}
