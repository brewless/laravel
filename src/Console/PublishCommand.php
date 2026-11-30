<?php

declare(strict_types=1);

namespace Brewless\Laravel\Console;

use Brewless\Laravel\Edge\Edge;
use Brewless\Laravel\Edge\EdgeApi;
use Brewless\Laravel\Edge\EdgeClient;
use Brewless\Laravel\Edge\EdgeException;
use Illuminate\Console\Command;

/**
 * Publishes pages to the edge now, and says which operation Brewless made
 * of it: by hand, or as a release command. It waits for Brewless instead of
 * queueing, so it can say what happened.
 *
 * An environment without the edge key is not a failure: the command says so
 * and ends well, so a release command in an environment that does not
 * publish never stops a release. Publishing switched off, a refusal and
 * Brewless out of reach are failures.
 */
final class PublishCommand extends Command
{
    protected $signature = 'brewless:publish
        {paths* : Paths such as /blog/hello, or https:// URLs on the environment\'s own hostnames}
        {--reason= : Why, kept with the operation (at most 100 characters)}';

    protected $description = 'Publish pages to the edge through Brewless';

    public function handle(EdgeApi $edge): int
    {
        try {
            $paths = Edge::paths(array_values(array_filter((array) $this->argument('paths'), is_string(...))));
        } catch (EdgeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($paths === []) {
            $this->components->error('Give at least one path to publish.');

            return self::FAILURE;
        }

        if (! $edge->configured()) {
            $this->components->warn('Nothing was published: this environment has no edge key (BREWLESS_EDGE_KEY). Set `edge: { publish: true }` for it in brewless.yml and deploy.');

            return self::SUCCESS;
        }

        $reason = $this->option('reason');

        try {
            foreach (array_chunk($paths, EdgeClient::MAX_PATHS) as $part) {
                $operation = $edge->publishNow($part, is_string($reason) ? $reason : null);
                $this->components->info('Brewless publishes '.count($part).' '.(count($part) === 1 ? 'path' : 'paths').' to the edge: operation '.$operation.'.');
            }
        } catch (EdgeException $exception) {
            // Switched off for the environment (EdgeUnavailable), refused, or Brewless out of reach.
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
