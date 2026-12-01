<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Recipes;

use Brewless\Laravel\Facades\Edge;

/**
 * The observer of the Eloquent recipe in the documentation (running/edge-publishing):
 * the code shown there, in the namespace of these tests. Keep the two the same.
 */
class PublishPostToEdge
{
    public function saved(Post $post): void
    {
        // A draft that was a draft before is on no page: nothing at the edge changed.
        if (! $post->published && ! $post->getOriginal('published')) {
            return;
        }

        $paths = [route('posts.show', $post, false), route('posts.index', absolute: false), '/sitemap.xml'];

        // A new slug leaves the old address behind: publish it too, so the edge lets it go.
        if ($post->wasChanged('slug')) {
            $paths[] = route('posts.show', $post->getOriginal('slug'), false);
        }

        Edge::publish($paths, 'post.saved');
    }

    public function deleted(Post $post): void
    {
        if ($post->getOriginal('published')) {
            Edge::publish([route('posts.show', $post, false), route('posts.index', absolute: false), '/sitemap.xml'], 'post.deleted');
        }
    }
}
