<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TagResource;
use App\Models\Tag;
use Illuminate\Http\Request;

class TagsController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:80'],
        ]);

        $query = trim($validated['query'] ?? '');
        $pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query);

        return TagResource::collection(
            Tag::query()
                ->when($query !== '', fn ($builder) => $builder
                    ->whereRaw("title LIKE ? ESCAPE '!'", ['%'.$pattern.'%'])
                    ->orderByRaw("CASE WHEN LOWER(title) = LOWER(?) THEN 0 WHEN title LIKE ? ESCAPE '!' THEN 1 ELSE 2 END", [$query, $pattern.'%']))
                ->orderBy('title')
                ->limit(10)
                ->get()
        );
    }
}
