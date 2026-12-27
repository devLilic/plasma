<?php

namespace App\Services\Enps;

use App\Http\Resources\ArticleResource;
use App\Services\Articles\PlasmaOnAirMosSequence;
use App\Models\Playlist;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class EnpsOnAirPlaylistProvider
{
    public function __construct(
        private readonly EnpsScheduledPlaylistSettings $settings,
        private readonly EnpsPlaylistImportService $importer,
    ) {}

    /** @return array<int,array<string,mixed>> */
    public function catalog(string $date, array $requestedTitles = []): array
    {
        $configured = $this->settings->importSettings()['titles'];
        $titles = $requestedTitles === [] ? $configured : array_values(array_filter($configured, fn ($title) => in_array($this->settings->normalizedTitle($title), array_map($this->settings->normalizedTitle(...), $requestedTitles), true)));
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, (string) config('services.enps.timezone', 'Europe/Chisinau'));
        $scheduledTitles = array_map($this->settings->normalizedTitle(...), $this->settings->weekdayLineups()[(string) $day->isoWeekday()] ?? []);
        $local = $this->localEditionsForDate($day);
        $localByTitle = $local->groupBy(fn (Playlist $playlist) => $this->settings->normalizedTitle($this->baseTitle($playlist->title)));
        $remote = [];
        $now = CarbonImmutable::now($day->getTimezone());
        if ($day->lessThan($now->startOfDay()) && $titles !== []) {
            try {
                $client = new EnpsWebClient(null, null, max(250, min(5000, (int) config('services.enps.scheduled_request_delay_ms', 750))));
                $connection = $client->connect();
                $allowed = array_fill_keys(array_map($this->settings->normalizedTitle(...), $titles), true);
                foreach ($connection['playlists'] ?? [] as $item) {
                    if (!is_array($item) || !is_string($item['title'] ?? null) || !is_string($item['workAt'] ?? null)
                        || blank($item['path'] ?? null) || blank($item['guid'] ?? null)
                        || !isset($allowed[$this->settings->normalizedTitle($item['title'])])) continue;
                    try { $workAt = CarbonImmutable::createFromFormat('!d.m.Y, H:i', trim($item['workAt']), $day->getTimezone()); }
                    catch (\Throwable) { continue; }
                    if ($workAt === false || $workAt->toDateString() !== $date) continue;
                    $identity = $this->selectionId((string) $connection['homeDatabase'], $item);
                    $matchingLocal = $local->first(fn (Playlist $playlist) => (string) $playlist->source_enps_database === (string) $connection['homeDatabase']
                        && (string) $playlist->source_enps_path === (string) $item['path']
                        && (string) $playlist->source_enps_guid === (string) $item['guid']);
                    $remote[] = ['sourceTitle' => $item['title'], 'date' => $date, 'scheduled' => in_array($this->settings->normalizedTitle($item['title']), $scheduledTitles, true),
                        ...($matchingLocal ? ['playlistId' => (string) $matchingLocal->id] : ['selectionId' => $identity]),
                        'workAt' => $workAt->toIso8601String(), 'playlistTitle' => (string) ($item['title']),
                        ...($matchingLocal ? ['updatedAt' => ($matchingLocal->source_enps_last_accessed_at ?? $matchingLocal->updated_at)->toIso8601String()] : [])];
                }
            } catch (EnpsWebException $exception) {
                if ($local->isEmpty()) throw $exception;
            }
        }
        $representedLocalIds = array_fill_keys(array_column($remote, 'playlistId'), true);
        $editions = [];
        foreach ($titles as $title) {
            $matches = $localByTitle->get($this->settings->normalizedTitle($title), collect())
                ->reject(fn (Playlist $playlist) => isset($representedLocalIds[(string) $playlist->id]));
            $scheduled = in_array($this->settings->normalizedTitle($title), $scheduledTitles, true);
            $remoteMatches = collect($remote)->filter(fn (array $edition) => $this->settings->normalizedTitle($edition['sourceTitle']) === $this->settings->normalizedTitle($title));
            if ($matches->isEmpty() && $remoteMatches->isEmpty()) {
                $editions[] = ['sourceTitle' => $title, 'date' => $date, 'scheduled' => $scheduled];
                continue;
            }
            foreach ($matches as $playlist) {
                $workAt = CarbonImmutable::createFromFormat('!d.m.Y, H:i', (string) $playlist->source_enps_work_at, $day->getTimezone());
                $editions[] = ['sourceTitle' => $title, 'date' => $date, 'scheduled' => $scheduled, 'playlistId' => (string) $playlist->id,
                    'workAt' => $workAt->toIso8601String(), 'playlistTitle' => (string) $playlist->title,
                    'updatedAt' => ($playlist->source_enps_last_accessed_at ?? $playlist->updated_at)->toIso8601String()];
            }
            array_push($editions, ...$remoteMatches->all());
        }
        return $editions;
    }

    /** @return array<int,array<string,mixed>> */
    public function catalogRange(string $fromDate, string $toDate, array $requestedTitles = []): array
    {
        $timezone = (string) config('services.enps.timezone', 'Europe/Chisinau');
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $fromDate, $timezone);
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $toDate, $timezone);
        if ($to->lessThan($from) || $from->diffInDays($to) > 4) {
            throw new EnpsWebException('invalid_request', 'Intervalul catalogului trebuie să conțină cel mult cinci zile consecutive.', 422);
        }

        $configured = $this->settings->importSettings()['titles'];
        $requested = array_map($this->settings->normalizedTitle(...), $requestedTitles);
        $titles = $requestedTitles === [] ? $configured : array_values(array_filter($configured, fn ($title) => in_array($this->settings->normalizedTitle($title), $requested, true)));
        if ($titles === []) return [];

        $days = [];
        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) $days[$day->toDateString()] = $day;
        $localByDate = [];
        foreach ($days as $date => $day) $localByDate[$date] = $this->localEditionsForDate($day);

        $remoteByDate = array_fill_keys(array_keys($days), []);
        $today = CarbonImmutable::now($timezone)->toDateString();
        if (array_diff(array_keys($days), [$today]) !== []) {
            try {
                $client = new EnpsWebClient(null, null, max(250, min(5000, (int) config('services.enps.scheduled_request_delay_ms', 750))));
                $connection = $client->connect();
                $allowed = array_fill_keys(array_map($this->settings->normalizedTitle(...), $titles), true);
                foreach ($connection['playlists'] ?? [] as $item) {
                    if (!is_array($item) || !is_string($item['title'] ?? null) || !is_string($item['workAt'] ?? null)
                        || blank($item['path'] ?? null) || blank($item['guid'] ?? null)
                        || !isset($allowed[$this->settings->normalizedTitle($item['title'])])) continue;
                    try { $workAt = CarbonImmutable::createFromFormat('!d.m.Y, H:i', trim($item['workAt']), $timezone); }
                    catch (\Throwable) { continue; }
                    if ($workAt === false) continue;
                    $date = $workAt?->toDateString();
                    if ($date === null || !isset($days[$date])) continue;
                    $dayLineup = array_map($this->settings->normalizedTitle(...), $this->settings->weekdayLineups()[(string) $days[$date]->isoWeekday()] ?? []);
                    $matchingLocal = $localByDate[$date]->first(fn (Playlist $playlist) => (string) $playlist->source_enps_database === (string) $connection['homeDatabase']
                        && (string) $playlist->source_enps_path === (string) $item['path']
                        && (string) $playlist->source_enps_guid === (string) $item['guid']);
                    $remoteByDate[$date][] = ['sourceTitle' => $item['title'], 'date' => $date, 'scheduled' => in_array($this->settings->normalizedTitle($item['title']), $dayLineup, true),
                        ...($matchingLocal ? ['playlistId' => (string) $matchingLocal->id] : ['selectionId' => $this->selectionId((string) $connection['homeDatabase'], $item)]),
                        'workAt' => $workAt->toIso8601String(), 'playlistTitle' => (string) $item['title'],
                        ...($matchingLocal ? ['updatedAt' => ($matchingLocal->source_enps_last_accessed_at ?? $matchingLocal->updated_at)->toIso8601String()] : [])];
                }
            } catch (EnpsWebException $exception) {
                $hasLocal = collect($localByDate)->contains(fn ($editions) => $editions->isNotEmpty());
                if (! $hasLocal) throw $exception;
            }
        }

        $editions = [];
        foreach ($days as $date => $day) {
            $remoteRows = collect($remoteByDate[$date]);
            $represented = array_fill_keys(array_column($remoteByDate[$date], 'playlistId'), true);
            foreach ($titles as $title) {
                $local = $localByDate[$date]
                    ->filter(fn (Playlist $playlist) => $this->settings->normalizedTitle($this->baseTitle($playlist->title)) === $this->settings->normalizedTitle($title))
                    ->reject(fn (Playlist $playlist) => isset($represented[(string) $playlist->id]));
                $remote = $remoteRows->filter(fn (array $edition) => $this->settings->normalizedTitle($edition['sourceTitle']) === $this->settings->normalizedTitle($title));
                foreach ($local as $playlist) {
                    $workAt = CarbonImmutable::createFromFormat('!d.m.Y, H:i', (string) $playlist->source_enps_work_at, $timezone);
                    $editions[] = ['sourceTitle' => $title, 'date' => $date, 'scheduled' => in_array($this->settings->normalizedTitle($title), array_map($this->settings->normalizedTitle(...), $this->settings->weekdayLineups()[(string) $day->isoWeekday()] ?? []), true),
                        'playlistId' => (string) $playlist->id, 'workAt' => $workAt->toIso8601String(), 'playlistTitle' => (string) $playlist->title,
                        'updatedAt' => ($playlist->source_enps_last_accessed_at ?? $playlist->updated_at)->toIso8601String()];
                }
                array_push($editions, ...$remote->all());
                $scheduled = in_array($this->settings->normalizedTitle($title), array_map($this->settings->normalizedTitle(...), $this->settings->weekdayLineups()[(string) $day->isoWeekday()] ?? []), true);
                if ($scheduled && $date >= $today && $local->isEmpty() && $remote->isEmpty()) $editions[] = ['sourceTitle' => $title, 'date' => $date, 'scheduled' => true];
            }
        }

        usort($editions, fn (array $left, array $right) => strcmp($left['date'], $right['date'])
            ?: ((isset($left['workAt']) ? CarbonImmutable::parse($left['workAt'])->getTimestamp() : PHP_INT_MAX)
                <=> (isset($right['workAt']) ? CarbonImmutable::parse($right['workAt'])->getTimestamp() : PHP_INT_MAX))
            ?: strcmp($left['sourceTitle'], $right['sourceTitle']));
        return $editions;
    }

    public function selectedSnapshot(string $sourceTitle, string $date, ?string $playlistId = null, ?string $selectionId = null): array
    {
        $this->assertConfigured($sourceTitle);
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, (string) config('services.enps.timezone', 'Europe/Chisinau'));
        $matches = $this->localEditionsForDate($day)->filter(function (Playlist $playlist) use ($sourceTitle, $playlistId, $selectionId) {
            if ($this->settings->normalizedTitle($this->baseTitle($playlist->title)) !== $this->settings->normalizedTitle($sourceTitle)) return false;
            if ($selectionId !== null) return hash_equals($selectionId, $this->selectionId((string) $playlist->source_enps_database, ['path' => $playlist->source_enps_path, 'guid' => $playlist->source_enps_guid]));
            return $playlistId === null || (string) $playlist->id === $playlistId;
        })->values();
        if ($matches->count() > 1) throw new EnpsWebException('invalid_request', 'Ediția selectată este ambiguă.', 409);
        if ($matches->count() === 1) {
            $playlist = $matches->first();
            $this->assertPlaylistEdition($playlist, $sourceTitle, $day);
            $scheduled = in_array($this->settings->normalizedTitle($sourceTitle), array_map($this->settings->normalizedTitle(...), $this->settings->weekdayLineups()[(string) $day->isoWeekday()] ?? []), true);
            $now = CarbonImmutable::now($day->getTimezone());
            if ($scheduled && $day->toDateString() === $now->toDateString()
                && (! $playlist->source_enps_last_accessed_at || $playlist->source_enps_last_accessed_at->lessThanOrEqualTo($now->subMinutes(5)))) {
                $playlist = $this->refreshExactEdition($playlist, $sourceTitle, $day);
            }
            $this->assertPlaylistEdition($playlist, $sourceTitle, $day);
            $snapshot = $this->snapshot($playlist);
            $snapshot['sourceTitle'] = $sourceTitle;
            $snapshot['date'] = $date;
            $snapshot['workAt'] = CarbonImmutable::createFromFormat('!d.m.Y, H:i', (string) $playlist->source_enps_work_at, $day->getTimezone())->toIso8601String();
            if ($selectionId !== null) $snapshot['selectionId'] = $selectionId;
            return $snapshot;
        }
        if ($playlistId !== null && $selectionId === null || $date !== CarbonImmutable::now($day->getTimezone())->toDateString() && $selectionId === null) throw new EnpsWebException('invalid_request', 'Ediția ENPS selectată nu există.', 404);
        $client = new EnpsWebClient(null, null, max(250, min(5000, (int) config('services.enps.scheduled_request_delay_ms', 750))));
        $connection = $client->connect();
        $found = collect($connection['playlists'] ?? [])->filter(function ($item) use ($sourceTitle, $day, $selectionId, $connection) {
            if (! is_array($item) || ! is_string($item['title'] ?? null) || ! is_string($item['workAt'] ?? null)) return false;
            if ($this->settings->normalizedTitle($item['title']) !== $this->settings->normalizedTitle($sourceTitle)) return false;
            if (blank($item['path'] ?? null) || blank($item['guid'] ?? null)) return false;
            if ($selectionId !== null && !hash_equals($selectionId, $this->selectionId((string) $connection['homeDatabase'], $item))) return false;
            try { return CarbonImmutable::createFromFormat('!d.m.Y, H:i', trim($item['workAt']), $day->getTimezone())->toDateString() === $day->toDateString(); }
            catch (\Throwable) { return false; }
        })->values();
        if ($found->count() > 1) throw new EnpsWebException('invalid_request', 'Ediția ENPS selectată este ambiguă.', 409);
        $selected = $found->first();
        if (! is_array($selected) || blank($selected['path'] ?? null) || blank($selected['guid'] ?? null)) throw new EnpsWebException('invalid_request', 'Ediția ENPS selectată nu există.', 404);
        $database = (string) $connection['homeDatabase'];
        $tokens = $connection['tokens'];
        $existing = $this->importer->existing($database, (string) $selected['path'], (string) $selected['guid']);
        $playlist = $existing
            ? $this->importer->refreshExisting($client, $database, $existing, $tokens)
            : $this->importWithReconnect($client, $database, $selected, $tokens);
        $snapshot = $this->snapshot($playlist);
        $this->assertPlaylistEdition($playlist, $sourceTitle, $day);
        $snapshot['sourceTitle'] = $sourceTitle;
        $snapshot['date'] = $date;
        $snapshot['workAt'] = CarbonImmutable::createFromFormat('!d.m.Y, H:i', trim($selected['workAt']), $day->getTimezone())->toIso8601String();
        if ($selectionId !== null) $snapshot['selectionId'] = $selectionId;
        return $snapshot;
    }

    private function selectionId(string $database, array $item): string
    {
        return hash('sha256', json_encode([$database, (string) ($item['path'] ?? ''), (string) ($item['guid'] ?? '')], JSON_THROW_ON_ERROR));
    }

    private function assertConfigured(string $sourceTitle): void
    {
        $configured = $this->settings->importSettings()['titles'];
        if (! in_array($this->settings->normalizedTitle($sourceTitle), array_map($this->settings->normalizedTitle(...), $configured), true)) {
            throw new EnpsWebException('invalid_request', 'Titlul ENPS nu este configurat pentru import.', 422);
        }
    }

    /** @return array{playlistId:string,playlistTitle:string,updatedAt:string,groups:array<int,array{id:string,technicalTitle:string,items:array}>} */
    public function currentSnapshot(string $sourceTitle): array
    {
        $this->assertConfigured($sourceTitle);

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

    /** @return Collection<int,Playlist> */
    private function localEditionsForDate(CarbonImmutable $day): Collection
    {
        $prefix = $day->format('d.m.Y').',';
        return Playlist::query()->where('source_type', 'enps')->where('source_enps_work_at', 'like', $prefix.'%')->get()
            ->filter(function (Playlist $playlist) use ($day) {
                try { return CarbonImmutable::createFromFormat('!d.m.Y, H:i', (string) $playlist->source_enps_work_at, $day->getTimezone())->toDateString() === $day->toDateString(); }
                catch (\Throwable) { return false; }
            })->sortBy(fn (Playlist $playlist) => (string) $playlist->source_enps_work_at)->values();
    }

    private function assertPlaylistEdition(Playlist $playlist, string $sourceTitle, CarbonImmutable $day): void
    {
        if ($playlist->source_type !== 'enps'
            || $this->settings->normalizedTitle($this->baseTitle($playlist->title)) !== $this->settings->normalizedTitle($sourceTitle)) {
            throw new EnpsWebException('invalid_response', 'Playlistul importat nu corespunde titlului selectat.', 409);
        }
        try { $actualDate = CarbonImmutable::createFromFormat('!d.m.Y, H:i', (string) $playlist->source_enps_work_at, $day->getTimezone())->toDateString(); }
        catch (\Throwable) { $actualDate = null; }
        if ($actualDate !== $day->toDateString()) throw new EnpsWebException('invalid_response', 'Playlistul importat nu corespunde datei selectate.', 409);
    }

    private function refreshExactEdition(Playlist $local, string $sourceTitle, CarbonImmutable $day): Playlist
    {
        if (blank($local->source_enps_database) || blank($local->source_enps_path) || blank($local->source_enps_guid)) {
            throw new EnpsWebException('invalid_response', 'Identitatea ediției ENPS nu este disponibilă.', 409);
        }
        $client = new EnpsWebClient(null, null, max(250, min(5000, (int) config('services.enps.scheduled_request_delay_ms', 750))));
        $connection = $client->connect();
        if ((string) ($connection['homeDatabase'] ?? '') !== (string) $local->source_enps_database) {
            throw new EnpsWebException('invalid_request', 'Identitatea bazei ENPS nu mai corespunde ediției selectate.', 409);
        }
        $sameIdentity = collect($connection['playlists'] ?? [])->filter(function ($item) use ($local, $sourceTitle, $day) {
            if (! is_array($item) || ! is_string($item['title'] ?? null) || ! is_string($item['workAt'] ?? null)) return false;
            if ($this->settings->normalizedTitle($item['title']) !== $this->settings->normalizedTitle($sourceTitle)
                || (string) ($item['path'] ?? '') !== (string) $local->source_enps_path
                || (string) ($item['guid'] ?? '') !== (string) $local->source_enps_guid) return false;
            try { return CarbonImmutable::createFromFormat('!d.m.Y, H:i', trim($item['workAt']), $day->getTimezone())->toDateString() === $day->toDateString(); }
            catch (\Throwable) { return false; }
        })->values();
        if ($sameIdentity->count() !== 1) throw new EnpsWebException('invalid_request', 'Ediția ENPS exactă nu mai este disponibilă.', $sameIdentity->count() > 1 ? 409 : 404);
        $tokens = $connection['tokens'];
        return $this->importer->refreshExisting($client, (string) $connection['homeDatabase'], $local, $tokens);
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
            $items = app(PlasmaOnAirMosSequence::class)->items($data);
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
