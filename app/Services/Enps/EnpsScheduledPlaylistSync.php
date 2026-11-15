<?php

namespace App\Services\Enps;

use App\Services\Playlists\PlaylistTitleExclusions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class EnpsScheduledPlaylistSync
{
    public function __construct(
        private readonly EnpsScheduledPlaylistSettings $settings,
        private readonly EnpsPlaylistImportService $importer,
    ) {}

    public function runIfDue(): array
    {
        $importSettings = $this->settings->importSettings();
        if ($importSettings['titles'] === []) {
            return ['status' => 'disabled', 'message' => 'Adaugă titlurile ENPS în Setări pentru a activa importul programat.'];
        }

        $timezone = (string) config('services.enps.timezone', 'Europe/Chisinau');
        $now = CarbonImmutable::now($timezone);
        if ($now->format('H:i') < $importSettings['runAt']) {
            return ['status' => 'waiting', 'message' => 'Ora verificării programate nu a sosit încă.'];
        }

        $state = $this->settings->syncStatus();
        $storedState = $this->storedState();
        $today = $now->toDateString();
        if (($storedState['completedForDate'] ?? null) === $today) {
            return ['status' => 'completed', 'message' => 'Sincronizarea de astăzi este deja finalizată.'];
        }
        if (is_string($storedState['retryAfter'] ?? null) && CarbonImmutable::parse($storedState['retryAfter'], $timezone)->isFuture()) {
            return ['status' => 'retry_wait', 'message' => 'Următoarea încercare este programată după o pauză de protecție pentru ENPS.'];
        }

        $lock = Cache::lock('enps-scheduled-playlist-sync', 3600);
        if (! $lock->get()) {
            return ['status' => 'locked', 'message' => 'O altă verificare ENPS este deja în desfășurare.'];
        }

        try {
            $previousSuccess = $state['lastSuccessAt'];
            $state = [
                ...$state,
                'status' => 'running',
                'lastAttemptAt' => $now->toIso8601String(),
                'message' => 'Se verifică edițiile noi din ENPS.',
            ];
            $this->settings->saveSyncState($state + ['completedForDate' => $storedState['completedForDate'] ?? null]);

            $delay = max(250, min(5000, (int) config('services.enps.scheduled_request_delay_ms', 750)));
            $client = new EnpsWebClient(null, null, $delay);
            $connection = $client->connect();
            $titles = array_fill_keys(array_map($this->settings->normalizedTitle(...), $importSettings['titles']), true);
            $candidates = collect($connection['playlists'] ?? [])
                ->filter(function ($item) use ($titles, $now, $timezone) {
                    if (! is_array($item) || ! is_string($item['title'] ?? null)
                        || ! isset($titles[$this->settings->normalizedTitle($item['title'])])
                        || blank($item['path'] ?? null) || blank($item['guid'] ?? null)) {
                        return false;
                    }

                    return $this->isTodayOrFuture($item['workAt'] ?? null, $now, $timezone);
                })
                ->unique(fn ($item) => implode('|', [$connection['homeDatabase'], $item['path'], $item['guid']]))
                ->values();

            $missing = $candidates->filter(fn ($item) => $this->importer->existing(
                $connection['homeDatabase'],
                (string) $item['path'],
                (string) $item['guid'],
            ) === null)->values();

            $limit = max(1, min(5, (int) config('services.enps.scheduled_max_playlists_per_run', 2)));
            $batch = $missing->take($limit);
            $imported = 0;
            foreach ($batch as $item) {
                $result = $this->importWithSessionRetries($client, $connection, $item, $delay);
                if (! $result['duplicate']) {
                    $imported++;
                }
            }

            $remaining = $candidates->filter(fn ($item) => $this->importer->existing(
                $connection['homeDatabase'],
                (string) $item['path'],
                (string) $item['guid'],
            ) === null)->count();
            if ($remaining > 0) {
                $message = "Au fost importate {$imported} ediții; {$remaining} vor fi procesate în următoarea tură.";
                $this->settings->saveSyncState([
                    'status' => 'pending',
                    'lastAttemptAt' => $now->toIso8601String(),
                    'lastSuccessAt' => $previousSuccess,
                    'completedForDate' => null,
                    'retryAfter' => $now->addMinutes(max(1, min(60, (int) config('services.enps.scheduled_batch_interval_minutes', 5))))->toIso8601String(),
                    'message' => $message,
                ]);

                return ['status' => 'pending', 'message' => $message, 'imported' => $imported, 'remaining' => $remaining];
            }

            $message = $imported > 0
                ? "Au fost importate {$imported} ediții ENPS noi."
                : 'Nu există ediții ENPS noi pentru denumirile selectate.';
            $this->settings->saveSyncState([
                'status' => 'completed',
                'lastAttemptAt' => $now->toIso8601String(),
                'lastSuccessAt' => $now->toIso8601String(),
                'completedForDate' => $today,
                'retryAfter' => null,
                'message' => $message,
            ]);

            return ['status' => 'completed', 'message' => $message, 'imported' => $imported, 'remaining' => 0];
        } catch (Throwable $exception) {
            $retryMinutes = max(5, min(240, (int) config('services.enps.scheduled_retry_delay_minutes', 15)));
            $safeMessage = $exception instanceof EnpsWebException
                ? $exception->getMessage()
                : 'Sincronizarea ENPS a eșuat. Verifică disponibilitatea ENPS și configurarea serverului.';
            $previousSuccess = $state['lastSuccessAt'] ?? null;
            $this->settings->saveSyncState([
                'status' => 'failed',
                'lastAttemptAt' => $now->toIso8601String(),
                'lastSuccessAt' => $previousSuccess,
                'completedForDate' => null,
                'retryAfter' => $now->addMinutes($retryMinutes)->toIso8601String(),
                'message' => $safeMessage,
            ]);
            Log::warning('Sincronizarea programată ENPS a eșuat.', ['exception_type' => get_class($exception)]);

            return ['status' => 'failed', 'message' => $safeMessage];
        } finally {
            $lock->release();
        }
    }

    private function storedState(): array
    {
        $value = \App\Models\ApplicationSetting::query()->where('key', EnpsScheduledPlaylistSettings::STATE_KEY)->value('value');
        $state = is_string($value) ? json_decode($value, true) : null;

        return is_array($state) ? $state : [];
    }

    private function importWithSessionRetries(EnpsWebClient &$client, array &$connection, array $item, int $delay): array
    {
        for ($attempt = 0; $attempt <= 2; $attempt++) {
            if ($attempt > 0) {
                try {
                    $client = new EnpsWebClient(null, null, $delay);
                    $connection = $client->connect();
                } catch (EnpsWebException $exception) {
                    if (! in_array($exception->kind, ['expired', 'unavailable', 'timeout'], true)) {
                        throw $exception;
                    }
                    if ($attempt >= 2) {
                        throw $this->manualReconnectFailure();
                    }

                    continue;
                }
                $refreshedItem = collect($connection['playlists'] ?? [])->first(fn ($candidate) =>
                    ($candidate['guid'] ?? null) === ($item['guid'] ?? null)
                    && ($candidate['path'] ?? null) === ($item['path'] ?? null)
                );
                if (! is_array($refreshedItem)) {
                    throw new EnpsWebException('invalid_request', 'Ediția selectată nu mai este disponibilă în catalogul ENPS.');
                }
                $item = $refreshedItem;
            }

            $tokens = $connection['tokens'];
            try {
                $result = $this->importer->import(
                    $client,
                    $connection['homeDatabase'],
                    $item,
                    $tokens,
                    copy: false,
                );
                $connection['tokens'] = $tokens;

                return $result;
            } catch (EnpsWebException $exception) {
                if ($exception->kind !== 'expired') {
                    throw $exception;
                }
                if ($attempt >= 2) {
                    throw $this->manualReconnectFailure();
                }
            }
        }

        throw $this->manualReconnectFailure();
    }

    private function manualReconnectFailure(): EnpsWebException
    {
        return new EnpsWebException(
            'reconnect_failed',
            'Reconectarea automată la ENPS a eșuat după 2 încercări. Reîmprospătează manual conexiunea și încearcă din nou.',
            503,
        );
    }

    private function isTodayOrFuture(mixed $workAt, CarbonImmutable $now, string $timezone): bool
    {
        if (! is_string($workAt) || trim($workAt) === '') {
            return false;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!d.m.Y, H:i', trim($workAt), $timezone);

            return $date !== false && $date->toDateString() >= $now->toDateString();
        } catch (Throwable) {
            return false;
        }
    }
}
