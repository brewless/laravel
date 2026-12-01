<?php

declare(strict_types=1);

use Brewless\Laravel\Facades\Edge;
use Brewless\Laravel\Tests\Recipes\Post;
use Brewless\Laravel\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/*
 * The Eloquent recipe of the documentation (running/edge-publishing), run as
 * it is shown there: tests/Recipes holds its model and observer.
 */

uses(TestCase::class);

beforeEach(function (): void {
    Schema::create('posts', function (Blueprint $table): void {
        $table->id();
        $table->string('slug')->unique();
        $table->string('title');
        $table->boolean('published')->default(false);
        $table->timestamps();
    });

    Route::get('/blog', fn (): string => 'the list')->name('posts.index');
    Route::get('/blog/{post}', fn (Post $post): string => $post->title)->name('posts.show');
    app('router')->getRoutes()->refreshNameLookups();
});

test('saving a published post publishes its page, the list and the sitemap', function (): void {
    $edge = Edge::fake();

    Post::create(['slug' => 'hello', 'title' => 'Hello', 'published' => true]);

    expect($edge->publishedPaths())->toBe(['/blog/hello', '/blog', '/sitemap.xml']);
    $edge->assertPublished(fn (array $paths, ?string $reason): bool => $reason === 'post.saved');
});

test('a draft publishes nothing, also when it is saved again', function (): void {
    $edge = Edge::fake();

    $post = Post::create(['slug' => 'draft', 'title' => 'Draft']);
    $post->update(['title' => 'Still a draft']);

    $edge->assertNothingPublished();
});

test('publishing a draft publishes it, and taking it back publishes it again so the edge lets it go', function (): void {
    $post = Post::create(['slug' => 'soon', 'title' => 'Soon']);
    $edge = Edge::fake();

    $post->update(['published' => true]);
    $edge->assertPublished(['/blog/soon', '/blog', '/sitemap.xml']);

    $fresh = Edge::fake();
    $post->update(['published' => false]);
    $fresh->assertPublished(['/blog/soon', '/blog', '/sitemap.xml']);
});

test('a new slug publishes the old address too', function (): void {
    $post = Post::create(['slug' => 'old', 'title' => 'Old', 'published' => true]);
    $edge = Edge::fake();

    $post->update(['slug' => 'new']);

    expect($edge->publishedPaths())->toBe(['/blog/new', '/blog', '/sitemap.xml', '/blog/old']);
});

test('deleting a published post publishes its address, and a deleted draft nothing', function (): void {
    $post = Post::create(['slug' => 'bye', 'title' => 'Bye', 'published' => true]);
    $draft = Post::create(['slug' => 'never', 'title' => 'Never']);
    $edge = Edge::fake();

    $draft->delete();
    $edge->assertNothingPublished();

    $post->delete();
    $edge->assertPublished(fn (array $paths, ?string $reason): bool => $paths === ['/blog/bye', '/blog', '/sitemap.xml'] && $reason === 'post.deleted');
});
