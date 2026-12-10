<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Illuminate\Database\Eloquent\Model;

/**
 * An Eloquent model whose public rows the edge answers from the database at
 * the edge (`edge.data` and `edge.routes`): every save puts the row there,
 * and a delete, or toEdge() giving null (a draft, an unpublished event),
 * takes it away. Written to the outbox on the model's own connection, so a
 * save that rolls back is never sent.
 *
 *     final class Event extends Model
 *     {
 *         use PublishesToEdge;
 *
 *         public function edgeCollection(): string { return 'events'; }
 *
 *         public function toEdge(): ?array
 *         {
 *             return $this->published_at === null ? null : $this->only('slug', 'title', 'starts_at', 'body');
 *         }
 *     }
 *
 * Name toEdge()'s fields one by one: everybody can read them. List the model
 * under `brewless.edge_data.models` so `brewless:edge-data` can compare and
 * rebuild its collection.
 *
 * @phpstan-require-extends Model
 */
trait PublishesToEdge
{
    public static function bootPublishesToEdge(): void
    {
        static::saved(static function (self $model): void {
            $model->publishToEdge();
        });
        static::deleted(static function (self $model): void {
            resolve(EdgeApi::class)->forgetData($model->edgeCollection(), $model->edgeKey(), $model->getConnectionName());
        });
    }

    /** The collection of `edge.routes` the rows of this model are in. */
    abstract public function edgeCollection(): string;

    /**
     * The fields the edge answers for this row, or null when it is not public (anymore).
     *
     * @return array<string, mixed>|null
     */
    abstract public function toEdge(): ?array;

    /** The key of the row at the edge: the primary key, which, unlike a slug, never changes. */
    public function edgeKey(): string
    {
        return (string) $this->getKey();
    }

    /** Put this row at the edge now, or take it away when toEdge() gives null. Gives whether it is put. */
    public function publishToEdge(): bool
    {
        $fields = $this->toEdge();
        $edge = resolve(EdgeApi::class);

        if ($fields === null) {
            $edge->forgetData($this->edgeCollection(), $this->edgeKey(), $this->getConnectionName());

            return false;
        }

        $edge->putData($this->edgeCollection(), $this->edgeKey(), $fields, $this->getConnectionName());

        return true;
    }
}
