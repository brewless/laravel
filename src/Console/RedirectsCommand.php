<?php

declare(strict_types=1);

namespace Brewless\Laravel\Console;

use Brewless\Laravel\Edge\EdgeApi;
use Brewless\Laravel\Edge\EdgeException;
use Brewless\Laravel\Edge\RedirectsCsv;
use Illuminate\Console\Command;

/**
 * Replaces the redirects at the edge with the ones in a CSV file of the
 * repository, or removes them all. Made for a release command, so the
 * redirects go live with the code that needs them:
 *
 *     release: [migrate --force, brewless:redirects --from=redirects.csv]
 *
 * The file is read and checked first, also in an environment without the
 * edge key, so a broken line stops the release in the test environment
 * before it reaches production. Without the key nothing is sent and the
 * command ends well.
 */
final class RedirectsCommand extends Command
{
    protected $signature = 'brewless:redirects
        {--from= : A CSV file of from,to[,status] lines, relative to the application\'s base path}
        {--clear : Remove every redirect at the edge}';

    protected $description = 'Replace the redirects at the edge through Brewless';

    public function handle(EdgeApi $edge): int
    {
        $from = $this->option('from');
        $clear = $this->option('clear') === true;

        if (($from === null || $from === '') === ! $clear) {
            $this->components->error('Give either --from=<file> or --clear.');

            return self::FAILURE;
        }

        try {
            $rules = $clear ? [] : RedirectsCsv::read(str_starts_with((string) $from, '/') ? (string) $from : base_path((string) $from));
        } catch (EdgeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! $edge->configured()) {
            $this->components->warn('No redirects were sent: this environment has no edge key (BREWLESS_EDGE_KEY). Set `edge: { publish: true }` for it in brewless.yml and deploy.');

            return self::SUCCESS;
        }

        try {
            $operation = $edge->redirectsNow($rules);
        } catch (EdgeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(($rules === []
            ? 'Brewless removes every redirect at the edge'
            : 'Brewless replaces the redirects at the edge with '.count($rules).' '.(count($rules) === 1 ? 'rule' : 'rules')).': operation '.$operation.'.');

        return self::SUCCESS;
    }
}
