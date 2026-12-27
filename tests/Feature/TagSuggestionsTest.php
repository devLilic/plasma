<?php

namespace Tests\Feature;

use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TagSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_suggestions_use_existing_tags_and_prioritize_exact_then_prefix_matches(): void
    {
        Tag::create(['title' => 'curs valutar']);
        Tag::create(['title' => 'urs polar']);
        Tag::create(['title' => 'urs']);
        Tag::create(['title' => 'nistru']);
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/tags?query=urs')->assertOk();
        $this->assertSame(['urs', 'urs polar', 'curs valutar'], array_column($response->json(), 'title'));
        $this->getJson('/api/v1/tags?query=nis')->assertOk()->assertJsonPath('0.title', 'nistru');
        $this->getJson('/api/v1/tags?query=missing')->assertOk()->assertExactJson([]);
    }

    public function test_like_wildcards_are_treated_as_literal_characters(): void
    {
        Tag::create(['title' => '100%']);
        Tag::create(['title' => '100 oameni']);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/tags?query=100%25')->assertOk()->assertJsonCount(1)->assertJsonPath('0.title', '100%');
    }
}
