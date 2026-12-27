<?php

namespace App\Services\Images;

use App\Models\Image;
use Illuminate\Support\Str;

class ImageTagSearch
{
    /** Lower values have higher priority. Null means no matching tag. */
    public function priority(Image $image, string $query): ?int
    {
        $query = $this->normalize($query);
        if ($query === '') {
            return null;
        }

        $words = explode(' ', $query);
        $best = null;

        foreach ($image->tags as $tag) {
            $title = $this->normalize($tag->title);
            if ($title === '') {
                continue;
            }

            $tagWords = explode(' ', $title);
            $phrase = str_contains(' '.$title.' ', ' '.$query.' ');
            $wholeWords = count(array_intersect($words, $tagWords));
            $prefixWords = collect($words)->filter(fn ($word) => collect($tagWords)
                ->contains(fn ($tagWord) => str_starts_with($tagWord, $word)))->count();
            $partialWords = collect($words)->filter(fn ($word) => str_contains($title, $word))->count();

            $priority = match (true) {
                $title === $query => 0,
                $phrase => 1,
                $wholeWords === count(array_unique($words)) => 2,
                $wholeWords > 0 => 3,
                $prefixWords === count($words) => 4,
                $prefixWords > 0 => 5,
                $partialWords > 0 => 6,
                default => null,
            };

            if ($priority !== null && ($best === null || $priority < $best)) {
                $best = $priority;
            }
        }

        return $best;
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($value))));
    }
}
