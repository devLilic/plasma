<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ImageResource;
use App\Models\Article;
use App\Models\Image;
use App\Models\Tag;
use App\Services\Images\ExternalImageService;
use App\Services\Images\ImageStorage;
use App\Services\Images\ImageThumbnailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ExternalImagesController extends Controller
{
    public function crop(
        Request $request,
        ExternalImageService $externalImages,
        ImageStorage $storage,
        ImageThumbnailService $thumbnails,
    )
    {
        $validated = $request->validate([
            'data.url' => ['required', 'url:http,https', 'max:2048'],
            'data.section.x' => ['required', 'numeric', 'between:0,100'],
            'data.section.y' => ['required', 'numeric', 'between:0,100'],
            'data.section.width' => ['required', 'numeric', 'gt:0', 'lte:100'],
            'data.section.height' => ['required', 'numeric', 'gt:0', 'lte:100'],
            'data.tags' => ['nullable', 'string', 'max:500'],
            'data.article_id' => ['required', 'integer', 'exists:articles,id'],
        ]);
        $data = $validated['data'];
        $contents = $externalImages->crop($data['url'], $data['section']);
        return $this->saveCrop($data, $contents, $data['url'], $storage, $thumbnails);
    }

    public function cropClipboard(
        Request $request,
        ExternalImageService $externalImages,
        ImageStorage $storage,
        ImageThumbnailService $thumbnails,
    ) {
        $validated = $request->validate([
            'data.image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'data.section.x' => ['required', 'numeric', 'between:0,100'],
            'data.section.y' => ['required', 'numeric', 'between:0,100'],
            'data.section.width' => ['required', 'numeric', 'gt:0', 'lte:100'],
            'data.section.height' => ['required', 'numeric', 'gt:0', 'lte:100'],
            'data.tags' => ['nullable', 'string', 'max:500'],
            'data.article_id' => ['required', 'integer', 'exists:articles,id'],
        ]);
        $data = $validated['data'];
        $contents = $data['image']->getContent();
        $dimensions = @getimagesizefromstring($contents);
        if (! $dimensions || $dimensions[0] * $dimensions[1] > 24_000_000) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'data.image' => 'Imaginea este invalidă sau depășește limita de 24 megapixeli.',
            ]);
        }
        $cropped = $externalImages->cropContents($contents, $data['section'], 'data.image');

        return $this->saveCrop($data, $cropped, null, $storage, $thumbnails);
    }

    private function saveCrop(array $data, string $contents, ?string $sourceUrl, ImageStorage $storage, ImageThumbnailService $thumbnails)
    {
        $filename = Str::uuid().'.jpg';
        $storage->disk()->put($filename, $contents);

        try {
            $thumbnails->generateFromContents($filename, $contents);

            $image = DB::transaction(function () use ($data, $filename, $sourceUrl) {
                $image = Image::create([
                    'url' => $filename,
                    'sourceUrl' => $sourceUrl,
                    'isNew' => true,
                    'last_used_at' => now(),
                ]);
                $this->syncTags($image, $data['tags'] ?? '');
                Article::findOrFail($data['article_id'])->update(['image_id' => $image->id]);

                return $image;
            });
        } catch (\Throwable $exception) {
            $thumbnails->delete($filename);
            $storage->disk()->delete($filename);

            throw $exception;
        }

        return ImageResource::make($image->load('tags'));
    }

    private function syncTags(Image $image, string $input): void
    {
        $tagIds = collect(preg_split('/[,;\r\n]+/', $input) ?: [])
            ->map(fn ($tag) => Str::of($tag)->trim()->lower()->limit(80, '')->toString())
            ->filter()
            ->unique()
            ->map(fn ($title) => Tag::firstOrCreate(['title' => $title])->id)
            ->values();

        $image->tags()->sync($tagIds);
    }
}
