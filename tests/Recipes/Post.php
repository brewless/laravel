<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Recipes;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

/**
 * The model of the Eloquent recipe in the documentation (running/edge-publishing):
 * the code shown there, in the namespace of these tests.
 */
#[ObservedBy(PublishPostToEdge::class)]
class Post extends Model
{
    protected $guarded = [];

    protected $casts = ['published' => 'boolean'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
