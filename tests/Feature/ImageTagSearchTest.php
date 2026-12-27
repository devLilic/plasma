<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Image;
use App\Models\Playlist;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ImageTagSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_prioritizes_exact_tags_phrases_and_partial_words(): void
    {
        $bear = $this->imageWithTag('urs');
        $polar = $this->imageWithTag('urs polar');
        $course = $this->imageWithTag('curs valutar');
        $crossing = $this->imageWithTag('treceri pietoni');
        $river = $this->imageWithTag('Nistru');
        Sanctum::actingAs(User::factory()->create());

        $this->assertSame([$bear->id, $polar->id], $this->searchIds('urs'));
        $this->assertSame([$crossing->id], $this->searchIds('trece'));
        $this->assertSame([$river->id], $this->searchIds('nis'));
        $this->assertSame([$course->id], $this->searchIds('curs'));
    }

    public function test_full_phrase_precedes_word_and_partial_matches_even_with_article_ranking(): void
    {
        $phrase = $this->imageWithTag('treceri pietoni');
        $words = $this->imageWithTag('pietoni la treceri');
        $word = $this->imageWithTag('pietoni capitala');
        $this->imageWithTag('pietonilor');
        $playlist = Playlist::create(['title' => 'Jurnal']);
        $article = Article::create([
            'title' => 'pietonilor', 'subtitle' => 'pietonilor', 'article_type' => 'BETA',
            'playlist_id' => $playlist->id, 'playlist_order' => 1,
        ]);
        Sanctum::actingAs(User::factory()->create());

        $this->assertSame([$phrase->id, $words->id, $word->id],
            $this->searchIds('treceri pietoni', $article->id));
    }

    public function test_partial_matches_are_shown_when_no_whole_word_matches_exist(): void
    {
        $prefix = $this->imageWithTag('treceri pietoni');
        $substring = $this->imageWithTag('petreceri');
        Sanctum::actingAs(User::factory()->create());

        $this->assertSame([$prefix->id, $substring->id], $this->searchIds('trece'));
    }

    public function test_exact_tag_precedes_whole_word_even_when_article_favors_longer_tag(): void
    {
        $bear = $this->imageWithTag('urs');
        $polar = $this->imageWithTag('urs polar');
        $this->imageWithTag('curs valutar');
        $playlist = Playlist::create(['title' => 'Jurnal']);
        $article = Article::create([
            'title' => 'urs polar', 'subtitle' => 'urs polar', 'article_type' => 'BETA',
            'playlist_id' => $playlist->id, 'playlist_order' => 1,
        ]);
        Sanctum::actingAs(User::factory()->create());

        $this->assertSame([$bear->id, $polar->id], $this->searchIds('urs', $article->id));
    }

    private function searchIds(string $query, ?int $articleId = null): array
    {
        return array_column($this->getJson('/api/v1/images/search?'.http_build_query([
            'query' => $query, 'article_id' => $articleId,
        ]))->assertOk()->json(), 'id');
    }

    private function imageWithTag(string $title): Image
    {
        $image = Image::create(['url' => uniqid('image_', true).'.jpg']);
        $image->tags()->attach(Tag::create(['title' => $title]));

        return $image;
    }
}
