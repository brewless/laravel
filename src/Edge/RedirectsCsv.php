<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

/**
 * Reads redirects from a CSV file in the repository, such as `redirects.csv`,
 * so they can be kept next to the code and sent from a release command:
 * `from,to` or `from,to,status` on each line. A first line that starts with
 * `from` is taken as a heading, blank lines and lines starting with `#` are
 * skipped, and a missing status is a 301. A line that is not a redirect stops
 * the whole file, naming the line: half a set of redirects would replace the
 * whole set at the edge.
 */
final class RedirectsCsv
{
    /**
     * @return list<array{from: string, to: string, status: int}>
     *
     * @throws EdgeException
     */
    public static function read(string $file): array
    {
        $handle = is_file($file) && is_readable($file) ? fopen($file, 'rb') : false;

        if ($handle === false) {
            throw EdgeException::unreadableFile($file);
        }

        $rules = [];
        $line = 0;

        try {
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $line++;
                $cells = array_map(static fn (?string $cell): string => trim((string) $cell), $row);

                if ($line === 1) {
                    $cells[0] = preg_replace('/^\x{FEFF}/u', '', $cells[0]) ?? $cells[0];

                    if (strtolower($cells[0]) === 'from') {
                        continue;
                    }
                }

                if (implode('', $cells) === '' || str_starts_with($cells[0], '#')) {
                    continue;
                }

                if (count($rules) >= EdgeClient::MAX_REDIRECTS) {
                    throw EdgeException::tooManyRedirects(count($rules) + 1);
                }

                $status = ($cells[2] ?? '') === '' ? 301 : $cells[2];
                $rules[] = Edge::rule($cells[0], $cells[1] ?? null, $status, 'on line '.$line.' of '.basename($file));
            }
        } finally {
            fclose($handle);
        }

        return $rules;
    }
}
