<?php

namespace App\Services\Enps;

use App\Models\ApplicationSetting;
use App\Models\Playlist;
use Carbon\CarbonImmutable;

class EnpsScheduledPlaylistSettings
{
    public const IMPORT_KEY = 'enps.scheduled-playlist-import';

    public const WEEKDAY_KEY = 'enps.weekday-playlists';

    public const STATE_KEY = 'enps.scheduled-playlist-sync-state';

    public const RECOVERY_KEY = 'enps.deleted-playlist-recovery';

    public const WEEKDAYS = [1, 2, 3, 4, 5, 6, 7];

    public function importSettings(): array
    {
        $stored = $this->decoded(self::IMPORT_KEY);

        return [
            'titles' => $this->normalizeTitles($stored['titles'] ?? []),
            'runAt' => $this->validTime($stored['runAt'] ?? null) ?? '04:00',
        ];
    }

    public function weekdayLineups(): array
    {
        $stored = $this->decoded(self::WEEKDAY_KEY);
        $lineups = [];
        foreach (self::WEEKDAYS as $day) {
            $lineups[(string) $day] = $this->normalizeTitles($stored[(string) $day] ?? []);
        }

        return $lineups;
    }

    public function syncStatus(): array
    {
        $state = $this->decoded(self::STATE_KEY);

        return [
            'status' => is_string($state['status'] ?? null) ? $state['status'] : null,
            'lastAttemptAt' => is_string($state['lastAttemptAt'] ?? null) ? $state['lastAttemptAt'] : null,
            'lastSuccessAt' => is_string($state['lastSuccessAt'] ?? null) ? $state['lastSuccessAt'] : null,
            'message' => is_string($state['message'] ?? null) ? $state['message'] : null,
        ];
    }

    public function markDeletedPlaylist(Playlist $playlist): void
    {
        if ($playlist->source_type !== 'enps'
            || blank($playlist->source_enps_database)
            || blank($playlist->source_enps_path)
            || blank($playlist->source_enps_guid)) {
            return;
        }

        $identityHash = $this->identityHash($playlist->source_enps_database, $playlist->source_enps_path, $playlist->source_enps_guid);
        $workAt = $playlist->source_enps_work_at;
        $title = preg_replace('/\s+\[\d{2}\.\d{2}\.\d{4},\s*\d{2}:\d{2}\]\s*$/u', '', $playlist->title) ?? $playlist->title;
        $recoveries = array_values(array_filter($this->decoded(self::RECOVERY_KEY), function ($entry) {
            return is_array($entry) && is_string($entry['deletedAt'] ?? null)
                && CarbonImmutable::parse($entry['deletedAt'])->greaterThan(now()->subDays(30));
        }));
        $recoveries = array_values(array_filter($recoveries, fn ($entry) => ($entry['identityHash'] ?? null) !== $identityHash));
        $recoveries[] = [
            'identityHash' => $identityHash,
            'title' => trim($title),
            'workAt' => is_string($workAt) ? $workAt : null,
            'deletedAt' => now()->toIso8601String(),
        ];
        $this->store(self::RECOVERY_KEY, $recoveries);
    }

    public function recoverableTitlesForDate(array $configuredTitles, CarbonImmutable $date): array
    {
        $configured = array_fill_keys(array_map($this->normalizedTitle(...), $configuredTitles), true);
        $recoverable = [];
        foreach ($this->decoded(self::RECOVERY_KEY) as $entry) {
            if (! is_array($entry) || ! is_string($entry['title'] ?? null) || ! isset($configured[$this->normalizedTitle($entry['title'])])) {
                continue;
            }
            $workAt = $entry['workAt'] ?? null;
            if (! is_string($workAt)) {
                continue;
            }
            try {
                $workDate = CarbonImmutable::createFromFormat('!d.m.Y, H:i', $workAt, $date->getTimezone());
            } catch (\Throwable) {
                continue;
            }
            if ($workDate !== false && $workDate->toDateString() === $date->toDateString()) {
                $recoverable[$this->normalizedTitle($entry['title'])] = true;
            }
        }

        return array_keys($recoverable);
    }

    public function clearDeletedPlaylistRecovery(string $database, string $path, string $guid): void
    {
        $identityHash = $this->identityHash($database, $path, $guid);
        $recoveries = array_values(array_filter(
            $this->decoded(self::RECOVERY_KEY),
            fn ($entry) => ! is_array($entry) || ($entry['identityHash'] ?? null) !== $identityHash,
        ));
        $this->store(self::RECOVERY_KEY, $recoveries);
    }

    public function saveImportSettings(array $titles, string $runAt): array
    {
        $settings = ['titles' => $this->normalizeTitles($titles), 'runAt' => $this->validTime($runAt) ?? '04:00'];
        $this->store(self::IMPORT_KEY, $settings);
        $allowed = array_fill_keys(array_map($this->normalizedTitle(...), $settings['titles']), true);
        $lineups = $this->weekdayLineups();
        foreach ($lineups as $day => $titlesForDay) {
            $lineups[$day] = array_values(array_filter($titlesForDay, fn (string $title) => isset($allowed[$this->normalizedTitle($title)])));
        }
        $this->store(self::WEEKDAY_KEY, $lineups);
        $state = $this->decoded(self::STATE_KEY);
        unset($state['completedForDate'], $state['retryAfter']);
        $this->store(self::STATE_KEY, $state);

        return $settings;
    }

    public function saveWeekdayLineups(array $lineups): array
    {
        $normalized = [];
        foreach (self::WEEKDAYS as $day) {
            $normalized[(string) $day] = $this->normalizeTitles($lineups[(string) $day] ?? []);
        }
        $this->store(self::WEEKDAY_KEY, $normalized);

        return $normalized;
    }

    public function saveSyncState(array $state): void
    {
        $this->store(self::STATE_KEY, $state);
    }

    public function normalizedTitle(string $title): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($title)), 'UTF-8');
    }

    private function decoded(string $key): array
    {
        $value = ApplicationSetting::query()->where('key', $key)->value('value');
        if (! is_string($value)) {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function store(string $key, array $value): void
    {
        ApplicationSetting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }

    private function identityHash(string $database, string $path, string $guid): string
    {
        return hash('sha256', json_encode([$database, $path, $guid], JSON_THROW_ON_ERROR));
    }

    private function normalizeTitles(mixed $titles): array
    {
        if (! is_array($titles)) {
            return [];
        }

        return collect($titles)
            ->filter(fn ($title) => is_string($title))
            ->map(fn (string $title) => trim((string) preg_replace('/\s+/u', ' ', $title)))
            ->filter()
            ->unique(fn (string $title) => $this->normalizedTitle($title))
            ->values()
            ->all();
    }

    private function validTime(mixed $time): ?string
    {
        return is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : null;
    }
}
