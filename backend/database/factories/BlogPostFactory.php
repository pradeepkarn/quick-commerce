<?php

namespace Database\Factories;

use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BlogPost>
 */
class BlogPostFactory extends Factory
{
    protected $model = BlogPost::class;

    public function definition(): array
    {
        $title = rtrim($this->faker->sentence(6), '.');

        return [
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(5)),
            'excerpt' => $this->faker->sentence(14),
            'body' => '## '.$this->faker->sentence(4)."\n\n".$this->faker->paragraph(5)."\n\n".$this->faker->paragraph(5),
            'status' => BlogPostStatus::Draft,
            'published_at' => null,
        ];
    }

    public function published(?string $at = null): static
    {
        return $this->state(fn () => [
            'status' => BlogPostStatus::Published,
            'published_at' => $at ? now()->parse($at) : now()->subDay(),
        ]);
    }

    public function scheduled(): static
    {
        return $this->state(fn () => [
            'status' => BlogPostStatus::Published,
            'published_at' => now()->addDays(3),
        ]);
    }
}
