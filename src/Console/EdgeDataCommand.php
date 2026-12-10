<?php

declare(strict_types=1);

namespace Brewless\Laravel\Console;

use Brewless\Laravel\Edge\EdgeClient;
use Brewless\Laravel\Edge\EdgeData;
use Brewless\Laravel\Edge\EdgeException;
use Brewless\Laravel\Edge\EdgeSql;
use Brewless\Laravel\Edge\PublishesToEdge;
use Brewless\Laravel\Edge\SyncEdgeData;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * Compares the database at the edge with the models that publish to it
 * (`brewless.edge_data.models`) and puts right what differs: a row that is
 * missing or other than the model says is put again, a row the application
 * no longer has is taken away. Run it daily from the schedule, and after a
 * restore of the application's database:
 *
 *     Schedule::command('brewless:edge-data')->daily();
 *
 * `--rebuild` puts every row again, also the ones that are the same: for
 * when the database at the edge is new, or its rows may be damaged. bunny.net keeps no backup of it; the
 * application's own database is where the rows come from.
 *
 * It reads every row at the edge, which bunny.net counts as reads. The
 * differences go through the outbox, as any change does.
 */
final class EdgeDataCommand extends Command
{
    /** Rows read from the edge per request. */
    public const int PAGE = 500;

    protected $signature = 'brewless:edge-data
        {--rebuild : Put every row again without comparing}';

    protected $description = 'Compare the database at the edge with the application, and put right what differs';

    public function handle(EdgeData $data, EdgeClient $client, EdgeSql $sql): int
    {
        /** @var list<class-string<Model>> $models */
        $models = array_values(array_filter((array) config('brewless.edge_data.models', []), is_string(...)));

        if ($models === []) {
            $this->components->warn('No models publish to the edge: list them under brewless.edge_data.models.');

            return self::SUCCESS;
        }

        if (! $data->configured()) {
            $this->components->warn('Nothing was compared: this environment has no edge key (BREWLESS_EDGE_KEY). Set `edge: { publish: true, data: … }` for it in brewless.yml and deploy.');

            return self::SUCCESS;
        }

        $rebuild = $this->option('rebuild') === true;

        try {
            $access = $client->dataToken();
        } catch (EdgeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $connections = [];

        foreach ($models as $class) {
            if (! is_subclass_of($class, Model::class) || ! in_array(PublishesToEdge::class, class_uses_recursive($class), true)) {
                $this->components->error($class.' is not a model that uses PublishesToEdge.');

                return self::FAILURE;
            }

            /** @var Model&object{edgeCollection: callable} $model */
            $model = new $class;
            $collection = $model->edgeCollection();
            $connection = $model->getConnectionName();
            $connections[$connection ?? ''] = $connection;

            try {
                $edge = $this->edgeRows($sql, $access, $collection);
                [$rows, $put, $forgotten] = $this->compare($data, $class, $collection, $edge, $rebuild, $connection);
            } catch (EdgeException $exception) {
                $this->components->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->components->twoColumnDetail($collection, $rows.' rows, '.$put.' put, '.$forgotten.' taken away');
        }

        foreach ($connections as $connection) {
            dispatch(new SyncEdgeData($connection));
        }

        return self::SUCCESS;
    }

    /**
     * Every row at the edge, by key, as decoded JSON. A collection without a table yet has none.
     *
     * @param  array{url: string, token: string, expires_at: string}  $access
     * @return array<string, mixed>
     *
     * @throws EdgeException
     */
    private function edgeRows(EdgeSql $sql, array $access, string $collection): array
    {
        $rows = [];
        $after = '';

        do {
            [$answer] = $sql->execute($access['url'], $access['token'], [[
                'sql' => 'SELECT key, data FROM edge_'.$collection.' WHERE key > ? ORDER BY key LIMIT ?',
                'args' => [$after, self::PAGE],
            ]]);

            if (! $answer['ok']) {
                if (str_contains((string) $answer['error'], 'no such table')) {
                    return [];
                }

                throw EdgeException::edgeDatabase((string) $answer['error']);
            }

            foreach ($answer['rows'] as [$key, $json]) {
                $rows[(string) $key] = json_decode((string) $json, true);
                $after = (string) $key;
            }
        } while (count($answer['rows']) === self::PAGE);

        return $rows;
    }

    /**
     * Stages in the outbox what differs, and gives the number of public rows, rows put and rows taken away.
     *
     * @param  class-string<Model>  $class
     * @param  array<string, mixed>  $edge
     * @return array{int, int, int}
     *
     * @throws EdgeException
     */
    private function compare(EdgeData $data, string $class, string $collection, array $edge, bool $rebuild, ?string $connection): array
    {
        $rows = 0;
        $put = 0;

        foreach ($class::query()->lazyById(self::PAGE) as $model) {
            /** @var Model&object{toEdge: callable, edgeKey: callable} $model */
            $fields = $model->toEdge();
            $key = $model->edgeKey();

            if ($fields === null) {
                continue;
            }

            $rows++;
            $json = EdgeData::row($collection, $key, $fields);

            if ($rebuild || ! array_key_exists($key, $edge) || $edge[$key] !== json_decode($json, true)) {
                $data->stage($collection, $key, $json, $connection);
                $put++;
            }

            unset($edge[$key]);
        }

        foreach (array_keys($edge) as $key) {
            $data->stage($collection, (string) $key, null, $connection);
        }

        return [$rows, $put, count($edge)];
    }
}
