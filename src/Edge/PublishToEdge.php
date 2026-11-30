<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Psr\Log\LoggerInterface;

/**
 * Sends up to 100 paths to Brewless to publish, from the queue, after the
 * transaction that changed the content committed: a page published before
 * the commit would be fetched with the old content.
 *
 * Brewless away, busy or throttling is tried again later, five times in all
 * over some twenty minutes, so an outage of Brewless never loses a publish
 * and never breaks a save. A refusal (publishing switched off, a path
 * Brewless does not take, a wrong signature) would be the same next time: it
 * is logged as a warning and the job fails without trying again. Neither the
 * key nor the signature is logged.
 */
final class PublishToEdge implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /**
     * @param  list<string>  $paths  1 to 100, already in the shape Brewless takes (Edge::paths())
     */
    public function __construct(public readonly array $paths, public readonly ?string $reason = null)
    {
        $this->afterCommit();
    }

    /**
     * Seconds before each next try.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(EdgeClient $client, LoggerInterface $log): void
    {
        try {
            $client->publish($this->paths, $this->reason);
        } catch (EdgeUnreachable $exception) {
            if ($this->attempts() >= $this->tries) {
                throw $exception;
            }

            $backoff = $this->backoff();
            $this->release($backoff[$this->attempts() - 1] ?? end($backoff));
        } catch (EdgeUnavailable $exception) {
            // The key went away between the save and the job: an environment that no longer publishes.
            if ($exception->switchedOff) {
                $this->refused($exception, $log);
            }
        } catch (EdgeException $exception) {
            $this->refused($exception, $log);
        }
    }

    private function refused(EdgeException $exception, LoggerInterface $log): void
    {
        $log->warning($exception->getMessage(), ['paths' => count($this->paths), 'first_path' => $this->paths[0] ?? null]);

        $this->fail($exception);
    }
}
