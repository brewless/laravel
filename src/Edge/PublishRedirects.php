<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use JsonException;
use Psr\Log\LoggerInterface;

/**
 * Replaces the redirects at the edge, from the queue, after the transaction
 * that changed them committed. Tried again and refused the same way as
 * PublishToEdge.
 *
 * The rules travel compressed: 10,000 of them as plain JSON are some 600 KB,
 * and a message at Scaleway Queues (SQS) holds at most 256 KB. Redirects
 * repeat themselves a lot, so compressed they fit.
 */
final class PublishRedirects implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** The rules as JSON, deflated and base64-encoded. */
    private readonly string $packed;

    /**
     * @param  list<array{from: string, to: string, status: int}>  $rules  already checked (Edge::rules())
     *
     * @throws JsonException
     */
    public function __construct(array $rules)
    {
        $this->packed = base64_encode((string) gzdeflate(json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 9));
        $this->afterCommit();
    }

    /**
     * The rules this job sends.
     *
     * @return list<array{from: string, to: string, status: int}>
     */
    public function rules(): array
    {
        $json = gzinflate((string) base64_decode($this->packed, true));
        /** @var list<array{from: string, to: string, status: int}> $rules */
        $rules = $json === false ? [] : (array) json_decode($json, true);

        return $rules;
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
        $rules = $this->rules();

        try {
            $client->redirects($rules);
        } catch (EdgeUnreachable $exception) {
            if ($this->attempts() >= $this->tries) {
                throw $exception;
            }

            $backoff = $this->backoff();
            $this->release($backoff[$this->attempts() - 1] ?? end($backoff));
        } catch (EdgeUnavailable $exception) {
            if ($exception->switchedOff) {
                $this->refused($exception, $log, count($rules));
            }
        } catch (EdgeException $exception) {
            $this->refused($exception, $log, count($rules));
        }
    }

    private function refused(EdgeException $exception, LoggerInterface $log, int $count): void
    {
        $log->warning($exception->getMessage(), ['redirects' => $count]);

        $this->fail($exception);
    }
}
