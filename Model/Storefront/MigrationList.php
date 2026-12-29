<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Storefront;

use InvalidArgumentException;

/** Read a bounded, single-line-per-record migration list from standard input. */
class MigrationList
{
    public const MAX_BYTES = 32768;

    /** @param resource $stream */
    public function read($stream): array
    {
        if (!is_resource($stream) || stream_isatty($stream)) {
            throw new InvalidArgumentException('Pipe a migration CSV into standard input.');
        }
        $raw = stream_get_contents($stream, self::MAX_BYTES + 1);
        if ($raw === false) {
            throw new InvalidArgumentException('Could not read the migration CSV.');
        }
        return $this->parse($raw);
    }

    /** @return array{ids: string, source: array, via: array} */
    public function parse(string $raw): array
    {
        if (strlen($raw) > self::MAX_BYTES || !preg_match('//u', $raw)) {
            throw new InvalidArgumentException('Supply a UTF-8 migration CSV up to 32 KiB.');
        }
        $lines = preg_split('/\r\n|\n/', $raw);
        if (end($lines) === '') {
            array_pop($lines);
        }
        if (array_shift($lines) !== 'id,source,via1,via2' || !$lines || count($lines) > Selection::LIMIT) {
            throw new InvalidArgumentException('Use the exact migration CSV header and 1 to 20 rows.');
        }
        $ids = [];
        $sources = [];
        $via = [];
        // StoreUrl validates decoded relative paths without issuing network requests.
        $paths = new StoreUrl('https://example.org/');
        $field = '(?:[^",\r\n]*|"(?:[^"\r\n]|"")*")';
        foreach ($lines as $line) {
            if (!preg_match('~^' . $field . '(?:,' . $field . '){3}$~D', $line)) {
                throw new InvalidArgumentException('Use four valid CSV fields per migration row.');
            }
            [$id, $source, $via1, $via2] = str_getcsv($line, ',', '"', '');
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int) $id > 4294967295 || isset($ids[$id])) {
                throw new InvalidArgumentException('Use unique positive entity IDs in the migration CSV.');
            }
            if (($source === '' && ($via1 !== '' || $via2 !== '')) || ($via1 === '' && $via2 !== '')) {
                throw new InvalidArgumentException('Supply the source before intermediate paths, in order.');
            }
            $seen = [];
            foreach ([$source, $via1, $via2] as $path) {
                if ($path === '') {
                    continue;
                }
                $paths->url($path);
                if (isset($seen[$path])) {
                    throw new InvalidArgumentException('Use distinct migration paths for each ID.');
                }
                $seen[$path] = true;
            }
            $ids[$id] = true;
            if ($source !== '') {
                $sources[] = $id . '=' . $source;
            }
            foreach ([$via1, $via2] as $path) {
                if ($path !== '') {
                    $via[] = $id . '=' . $path;
                }
            }
        }
        return ['ids' => implode(',', array_keys($ids)), 'source' => $sources, 'via' => $via];
    }
}
