<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use DomainException;
use Magento\Framework\App\ResourceConnection;

class SeriesPaths
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Check separate previews against the rewrite column's comparison rules before the first commit.
     * The caller already rejected byte-identical paths. Only database metadata supplies the SQL identifiers.
     *
     * @param array<string|int,int> $paths Request path to batch ID
     * @return int[]|null Two conflicting batch IDs
     */
    public function conflict(array $paths): ?array
    {
        $db = $this->resource->getConnection();
        $column = $db->fetchRow(
            'SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS '
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'request_path'",
            [$this->resource->getTableName('url_rewrite')]
        );
        $charset = $column['CHARACTER_SET_NAME'] ?? '';
        $collation = $column['COLLATION_NAME'] ?? '';
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $charset) || !preg_match('/^[a-zA-Z0-9_]+$/D', $collation)) {
            throw new DomainException((string) __('The rewrite path comparison rules are unavailable.'));
        }

        $rows = json_encode(array_map('strval', array_keys($paths)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $match = $db->fetchRow(
            "SELECT MIN(seq) AS first_pos, MAX(seq) AS last_pos FROM JSON_TABLE(?, '$[*]' COLUMNS("
            . "seq FOR ORDINALITY, route VARCHAR(255) CHARACTER SET $charset COLLATE $collation PATH '$' ERROR ON ERROR"
            . ')) AS candidate GROUP BY route HAVING COUNT(*) > 1 LIMIT 1',
            [$rows]
        );
        if (!$match) {
            return null;
        }
        $owners = array_values($paths);
        return [$owners[$match['first_pos'] - 1], $owners[$match['last_pos'] - 1]];
    }
}
