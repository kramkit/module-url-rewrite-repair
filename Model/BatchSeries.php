<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use DomainException;
use InvalidArgumentException;
use Throwable;

class BatchSeries
{
    public function __construct(
        private readonly Batch $batch,
        private readonly BatchSelection $selection,
        private readonly SeriesPaths $seriesPaths
    ) {
    }

    public function preview(
        string $store,
        string $type,
        string $ids,
        string $exclude,
        bool $allowSuffixless,
        string $actor
    ): array {
        if (!in_array($type, ['product', 'category', 'cms'], true)) {
            throw new InvalidArgumentException((string) __('Choose product, category or cms.'));
        }
        $selection = $this->selection->parseSeries($ids, $exclude);
        $batches = [];
        foreach (array_chunk($selection, BatchSelection::LIMIT, true) as $chunk) {
            try {
                $batch = $this->batch->preview(
                    $store,
                    $type,
                    implode(',', array_keys($chunk)),
                    implode(',', array_keys($chunk, false, true)),
                    $allowSuffixless,
                    $actor
                );
                $batches[] = $batch;
                $this->assertScope($store, $batches[0], $batch);
                if (!isset($batch['warning'])) {
                    continue;
                }
            } catch (Throwable) {
                // A preview can save its journal record before its final read fails.
            }
            return $this->describe($store, 'interrupted', $batches) + [
                'message' => (string) __('Preview stopped. Check batch history for saved previews before retrying.')
            ];
        }
        return $this->describe($store, 'preview', $batches);
    }

    public function show(string $store, string $ids): array
    {
        return $this->describe($store, 'reviewed', $this->load($store, $ids));
    }

    public function change(string $store, string $ids, string $confirm, string $actor, bool $undo): array
    {
        $action = $undo ? 'undo' : 'apply';
        $batches = $this->load($store, $ids);
        $plan = $this->plan($batches, $undo);
        if ($plan['blocker'] !== null) {
            throw new DomainException($plan['blocker']);
        }
        if (!hash_equals($this->digest($store, $action, $batches), $confirm)) {
            throw new DomainException((string) __(
                'The series or its confirmation changed. Review the ordered batches again.'
            ));
        }

        $remaining = $plan['eligible'];
        $committed = [];
        $uncertain = [];
        $message = null;
        foreach ($plan['eligible'] as $index) {
            array_shift($remaining);
            $batchId = $batches[$index]['batch_id'];
            $batchConfirm = $batches[$index]['confirm'];
            try {
                $result = $undo
                    ? $this->batch->undo($store, $batchId, $batchConfirm, $actor)
                    : $this->batch->apply($store, $batchId, $batchConfirm, $actor);
            } catch (Throwable) {
                $uncertain[] = $batchId;
                $message = (string) __('The series stopped while changing batch #%1.', $batchId);
                break;
            }
            $batches[$index] = $result;
            $committed[] = $batchId;
            if (isset($result['warning'])) {
                $message = (string) __(
                    'Batch #%1 committed with a cache warning. Refresh the affected page cache and verify the URLs.',
                    $batchId
                );
                break;
            }
        }

        $status = $message === null ? ($undo ? 'reverted' : 'applied') : 'interrupted';
        $report = $this->describe($store, $status, $batches) + [
            'committed_batch_ids' => $committed,
            'remaining_batch_ids' => array_map(static fn(int $index): int => $batches[$index]['batch_id'], $remaining),
            'uncertain_batch_ids' => $uncertain,
            'skipped_batch_ids' => $plan['skipped']
        ];
        if ($message !== null) {
            $report['message'] = $message;
            $report['recovery'] = (string) __(
                'Check affected batches with kramkit:rewrite:batch show --store=STORE --batch=ID. Review the next series before approving it.'
            );
        }
        return $report;
    }

    private function load(string $store, string $ids): array
    {
        $parts = explode(',', $ids, BatchSelection::SERIES_BATCH_LIMIT + 1);
        if (strlen($ids) > 256 || count($parts) > BatchSelection::SERIES_BATCH_LIMIT) {
            throw new InvalidArgumentException((string) __(
                'Choose up to %1 saved batch IDs.',
                BatchSelection::SERIES_BATCH_LIMIT
            ));
        }
        $ordered = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $part) || (int) $part > 4294967295 || isset($ordered[$part])) {
                throw new InvalidArgumentException((string) __('Use distinct positive batch IDs separated by commas.'));
            }
            $ordered[$part] = (int) $part;
        }
        $batches = [];
        foreach ($ordered as $batchId) {
            try {
                $batch = $this->batch->get($store, $batchId);
            } catch (DomainException|InvalidArgumentException) {
                throw new DomainException((string) __('Batch #%1 could not be reviewed in this store view.', $batchId));
            }
            $this->assertScope($store, $batches[0] ?? $batch, $batch);
            $batches[] = $batch;
        }
        return $batches;
    }

    private function assertScope(string $store, array $first, array $batch): void
    {
        if ($batch['store'] !== $store || count($batch['items']) > BatchSelection::LIMIT) {
            throw new DomainException((string) __('A batch is outside the store view or the batch size limit.'));
        }
        foreach (['store_id', 'website_id', 'group_id', 'root_category_id'] as $field) {
            if ($batch[$field] !== $first[$field]) {
                throw new DomainException((string) __('The saved batches have different store scopes.'));
            }
        }
    }

    private function plan(array $batches, bool $undo): array
    {
        $eligible = [];
        $skipped = [];
        $paths = [];
        $blocker = null;
        $now = gmdate('Y-m-d H:i:s');
        foreach ($undo ? array_reverse($batches, true) : $batches as $index => $batch) {
            $id = $batch['batch_id'];
            $readyStatus = $undo && $batch['state'] === 'applied' ? 'inserted' : 'ready';
            $items = array_filter($batch['items'], static fn(array $item): bool => $item['status'] === $readyStatus);
            if ($undo && $batch['state'] === 'preview' && !$items) {
                $skipped[] = $id;
                continue;
            }
            if ($batch['state'] !== ($undo ? 'applied' : 'preview')) {
                $blocker = (string) __('Batch #%1 is in the wrong state for this action.', $id);
                break;
            }
            if (!$undo && $batch['expires_at'] <= $now) {
                $blocker = (string) __('The approval window expired for batch #%1. Create a new preview.', $id);
                break;
            }
            if (!$items) {
                $skipped[] = $id;
                continue;
            }
            $eligible[] = $index;
            foreach ($items as $item) {
                $path = $item['request_path'];
                if (isset($paths[$path]) && $paths[$path] !== $id) {
                    $blocker = (string) __(
                        'Batches #%1 and #%2 contain conflicting changes for the same path.',
                        $paths[$path],
                        $id
                    );
                    break 2;
                }
                $paths[$path] = $id;
            }
        }
        if ($blocker === null && !$undo && count($eligible) > 1) {
            try {
                $conflict = $this->seriesPaths->conflict($paths);
                if ($conflict) {
                    $blocker = (string) __(
                        'Batches #%1 and #%2 contain conflicting changes for the same path.',
                        ...$conflict
                    );
                }
            } catch (Throwable) {
                $blocker = (string) __('Cannot compare the saved paths in this database. Review each batch separately.');
            }
        }
        return [
            'eligible' => $eligible,
            'skipped' => $skipped,
            'blocker' => $blocker ?? ($eligible ? null : (string) __('The series contains no eligible changes.'))
        ];
    }

    private function digest(string $store, string $action, array $batches): string
    {
        return hash('sha256', json_encode([
            'kramkit:rewrite:series', $store, $action,
            array_map(static fn(array $batch): array => [$batch['batch_id'], $batch['confirm']], $batches)
        ], JSON_THROW_ON_ERROR));
    }

    private function describe(string $store, string $status, array $batches): array
    {
        $counts = [];
        foreach ($batches as &$batch) {
            unset($batch['warning']);
            $batch['counts'] = array_count_values(array_column($batch['items'], 'status'));
            foreach ($batch['counts'] as $itemStatus => $count) {
                $counts[$itemStatus] = ($counts[$itemStatus] ?? 0) + $count;
            }
        }
        unset($batch);

        $confirm = ['apply' => null, 'undo' => null];
        $blockers = [];
        if ($status !== 'interrupted') {
            foreach (['apply' => false, 'undo' => true] as $action => $undo) {
                $blocker = $this->plan($batches, $undo)['blocker'];
                if ($blocker === null) {
                    $confirm[$action] = $this->digest($store, $action, $batches);
                } else {
                    $blockers[$action] = $blocker;
                }
            }
        }
        return [
            'status' => $status,
            'store' => $store,
            'batch_ids' => array_column($batches, 'batch_id'),
            'batches' => $batches,
            'counts' => $counts,
            'confirm' => $confirm,
            'approval_blockers' => $blockers
        ];
    }
}
