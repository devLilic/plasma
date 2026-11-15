<?php

namespace App\Services\Enps;

use App\Http\Resources\ArticleResource;
use App\Models\Playlist;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class EnpsOnAirPlaylistProvider
{
    public function __construct(
        private readonly EnpsScheduledPlaylistSettings $settings,
        private readonly EnpsPlaylistImportService $importer,
    ) {}

    /** @return array{playlistId:string,playlistTitle:string,updatedAt:string,groups:array<int,array{id:string,technicalTitle:string,items:array}>} */
    public function currentSnapshot(string $sourceTitle): array
    {
        $configured = $this->settings->importSettings()['titles'];
        if (! in_array($this->settings->normalizedTitle($sourceTitle), array_map($this->settings->normalizedTitle(...), $configured), true)) {
            throw new EnpsWebException('invalid_request', 'Titlul ENPS nu este configurat pentru import.', 422);
        }

        $timezone = (string) config('services.enps.timezone', 'Europe/Chisinau');
        $today = CarbonImmutable::now($timezone);
        $isScheduledToday = in_array(
            $this->settings->normalizedTitle($sourceTitle),
            array_map($this->settings->normalizedTitle(...), $this->settings->weekdayLineups()[(string) $today->isoWeekday()] ?? []),
            true,
        );

        $latest = $this->localEditions($sourceTitle)->first();
        if (! $isScheduledToday) {
            if (! $latest) throw new EnpsWebException('invalid_request', 'Nu există nicio ediție importată pentru acest titlu ENPS.', 404);
            return $this->snapshot($latest);
        }

        $todayEdition = $this->localEditions($sourceTitle)->first(fn (Playlist $playlist) => str_starts_with((string) $playlist->source_enps_work_at, $today->format('d.m.Y').','));
        if ($todayEdition?->source_enps_last_accessed_at?->greaterThan($today->subMinutes(5))) {
            return $this->snapshot($todayEdition);
        }

        $delay = max(250, min(5000, (int) config('services.enps.scheduled_request_delay_ms', 750)));
        $client = new EnpsWebClient(null, null, $delay);
        $connection = $client->connect();
        $selected = collect($connection['playlists'] ?? [])->first(function ($item) use ($sourceTitle, $today, $timezone) {
            if (! is_array($item) || ! is_string($item['title'] ?? null) || ! is_string($item['workAt'] ?? null)) return false;
            if ($this->settings->normalizedTitle($item['title']) !== $this->settings->normalizedTitle($sourceTitle)) return false;
            try { $workAt = CarbonImmutable::createFromFormat('!d.m.Y, H:i', trim($item['workAt']), $timezone); }
            catch (\Throwable) { return false; }
            return $workAt !== false && $workAt->toDateString() === $today->toDateString();
        });

        if (! is_array($selected) || blank($selected['path'] ?? null) || blank($selected['guid'] ?? null)) {
            if ($todayEdition) return $this->snapshot($todayEdition);
            if ($latest) return $this->snapshot($latest);
            throw new EnpsWebException('invalid_request', 'Ediția ENPS de astăzi nu este disponibilă în catalog.', 404);
        }

        $tokens = $connection['tokens'];
        $database = (string) $connection['homeDatabase'];
        $existing = $this->importer->existing($database, (string) $selected['path'], (string) $selected['guid']);
        if ($existing) {
            $playlist = $this->importer->refreshExisting($client, $database, $existing, $tokens);
        } else {
            $playlist = $this->importWithReconnect($client, $database, $selected, $tokens);
        }

        return $this->snapshot($playlist);
    }

    private function importWithReconnect(EnpsWebClient &$client, string $database, array $selected, array &$tokens): Playlist
    {
        for ($attempt = 0; $attempt <= 2; $attempt++) {
            try {
                return $this->importer->import($client, $database, $selected, $tokens)['playlist'];
            } catch (EnpsWebException $exception) {
                if ($exception->kind !== 'expired') throw $exception;
                if ($attempt >= 2) throw new EnpsWebException('reconnect_failed', 'Reconectarea automată la ENPS a eșuat după 2 încercări.', 503);
                $client = new EnpsWebClient(null, null, max(250, min(5000, (int) config('services.enps.scheduled_request_delay_ms', 750))));
                $connection = $client->connect();
                $tokens = $connection['tokens'];
                $database = (string) $connection['homeDatabase'];
            }
        }

        throw new EnpsWebException('unavailable', 'Playlistul ENPS nu a putut fi importat.', 503);
    }

    /** @return Collection<int,Playlist> */
    private function localEditions(string $sourceTitle): Collection
    {
        return Playlist::query()->where('source_type', 'enps')->whereNotNull('source_enps_work_at')->get()
            ->filter(fn (Playlist $playlist) => $this->settings->normalizedTitle($this->baseTitle($playlist->title)) === $this->settings->normalizedTitle($sourceTitle))
            ->sortByDesc(function (Playlist $playlist) {
                try { return CarbonImmutable::createFromFormat('!d.m.Y, H:i', (string) $playlist->source_enps_work_at)->timestamp; }
                catch (\Throwable) { return $playlist->id; }
            })->values();
    }

    private function baseTitle(string $title): string
    {
        return trim((string) preg_replace('/\s+\[\d{2}\.\d{2}\.\d{4},\s*\d{2}:\d{2}\]\s*$/u', '', $title));
    }

    private function snapshot(Playlist $playlist): array
    {
        $groups = [];
        foreach ($playlist->articles()->orderBy('playlist_order')->get() as $article) {
            $data = (new ArticleResource($article))->resolve();
            $objects = is_array($data['mos_objects'] ?? null) ? array_values($data['mos_objects']) : [];
            $savedOrder = is_array($data['mos_sequence_order'] ?? null) ? $data['mos_sequence_order'] : [];
            $rank = array_flip($savedOrder);
            $occurrences = [];
            foreach ($objects as $index => &$object) {
                if (! is_array($object)) continue;
                $key = is_string($object['objectKey'] ?? null) && $object['objectKey'] !== '' ? $object['objectKey'] : (string) ($object['commandId'] ?? $index);
                $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
                $orderKey = 'mos:'.rawurlencode($key).':'.$occurrences[$key];
                $object['_plasmaOrder'] = $rank[$orderKey] ?? PHP_INT_MAX;
            }
            unset($object);
            usort($objects, fn ($left, $right) => ($left['_plasmaOrder'] ?? PHP_INT_MAX) <=> ($right['_plasmaOrder'] ?? PHP_INT_MAX));

            $items = [];
            $itemOccurrences = [];
            foreach ($objects as $object) {
                if (! is_array($object) || ! is_string($object['slug'] ?? null) || trim($object['slug']) === '') continue;
                $key = is_string($object['objectKey'] ?? null) && $object['objectKey'] !== '' ? $object['objectKey'] : (string) ($object['commandId'] ?? count($items));
                $itemOccurrences[$key] = ($itemOccurrences[$key] ?? 0) + 1;
                $fields = [];
                foreach (is_array($object['editableObjects'] ?? null) ? $object['editableObjects'] : [] as $field) {
                    if (is_array($field) && is_string($field['name'] ?? null) && is_string($field['value'] ?? null)) $fields[$field['name']] = $field['value'];
                }
                $items[] = ['id' => $key.'-'.$itemOccurrences[$key], 'template' => $object['slug'], 'values' => $fields, 'order' => count($items)];
            }
            $groups[] = [
                'id' => (string) $article->id,
                'technicalTitle' => (string) ($data['technical_title'] ?: $data['subtitle'] ?: $data['title']),
                'items' => $items,
            ];
        }

        return [
            'playlistId' => (string) $playlist->id,
            'playlistTitle' => (string) $playlist->title,
            'updatedAt' => ($playlist->source_enps_last_accessed_at ?? $playlist->updated_at ?? now())->toIso8601String(),
            'groups' => $groups,
        ];
    }
}
