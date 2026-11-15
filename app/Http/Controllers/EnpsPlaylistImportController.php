<?php

namespace App\Http\Controllers;

use App\Models\Playlist;
use App\Services\Enps\EnpsWebClient;
use App\Services\Enps\EnpsWebException;
use App\Services\Enps\EnpsPlaylistImportService;
use App\Services\Enps\EnpsScheduledPlaylistSettings;
use App\Services\Enps\EnpsWebSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class EnpsPlaylistImportController extends Controller
{
    public function catalog(Request $request, EnpsWebSession $session, EnpsScheduledPlaylistSettings $scheduledSettings): JsonResponse
    {
        $request->validate(['refresh' => ['sometimes', 'boolean']]);
        try {
            $connection = $session->connectionFromSession($request);
            if ($connection === null) {
                [$client, $connection] = $this->connectWithRetries();
            } else {
                $client = $session->clientFromSession($request);
                $client->ping($connection['tokens']);
                $connection['playlists'] = $client->refreshPlaylists($connection['tokens'], $connection['homeDatabase'], $connection['homeProgram']);
                $connection['cookies'] = $client->cookies();
                $connection['verifiedAt'] = now()->toIso8601String();
            }
            $session->storeSession($request, $connection);
            $playlists = $this->publicCatalog($connection, $scheduledSettings);

            return response()->json(['playlists' => $playlists, 'user' => $connection['user']]);
        } catch (EnpsWebException $exception) {
            if ($exception->kind === 'expired') {
                $session->clearSession($request);
                try {
                    [$client, $connection] = $this->connectWithRetries();
                    $session->storeSession($request, $connection);
                    $playlists = $this->publicCatalog($connection, $scheduledSettings);

                    return response()->json(['playlists' => $playlists, 'user' => $connection['user']]);
                } catch (EnpsWebException $reconnectException) {
                    $session->clearSession($request);

                    return $this->error($request, $session, $reconnectException);
                }
            }

            return $this->error($request, $session, $exception);
        } catch (Throwable) {
            return response()->json(['error' => ['kind' => 'unavailable', 'message' => 'Nu s-a putut încărca lista ENPS. Încearcă din nou.']], 503);
        }
    }

    public function todayCatalog(Request $request, EnpsWebSession $session, EnpsScheduledPlaylistSettings $scheduledSettings): JsonResponse
    {
        $timezone = (string) config('services.enps.timezone', 'Europe/Chisinau');
        $today = CarbonImmutable::now($timezone);
        $titles = $scheduledSettings->weekdayLineups()[(string) $today->isoWeekday()] ?? [];
        if ($titles === []) {
            return response()->json(['playlists' => []]);
        }

        $normalizedTitles = array_values(array_unique(array_map($scheduledSettings->normalizedTitle(...), $titles)));
        $cacheSuffix = hash('sha256', implode('|', $normalizedTitles));
        $cacheKey = 'enps:today-catalog:'.$request->user()->getAuthIdentifier().':'.$today->toDateString().':'.$cacheSuffix;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json(['playlists' => $this->attachExistingPlaylists($cached['playlists'] ?? [], (string) ($cached['database'] ?? ''))]);
        }

        try {
            return Cache::lock($cacheKey.':lock', 120)->block(20, function () use ($request, $session, $scheduledSettings, $today, $titles, $cacheKey, $timezone) {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    return response()->json(['playlists' => $this->attachExistingPlaylists($cached['playlists'] ?? [], (string) ($cached['database'] ?? ''))]);
                }

                // Reuse the explicit catalog flow. This connects and reads Lists only; it never requests rundown content.
                $catalogResponse = $this->catalog($request, $session, $scheduledSettings);
                $catalogData = $catalogResponse->getData(true);
                if ($catalogResponse->getStatusCode() >= 400) {
                    return response()->json($catalogData, $catalogResponse->getStatusCode());
                }

                $configuredItems = $this->publicCatalogForToday($catalogData['playlists'] ?? [], $titles, $scheduledSettings, $today);
                $connection = $session->connectionFromSession($request);
                $database = is_string($connection['homeDatabase'] ?? null) ? $connection['homeDatabase'] : '';
                $cacheItems = array_map(static function (array $item): array {
                    unset($item['existingPlaylist']);

                    return $item;
                }, $configuredItems);
                $cacheExpiry = $today->endOfDay();
                Cache::put($cacheKey, ['database' => $database, 'playlists' => $cacheItems], $cacheExpiry);

                return response()->json(['playlists' => $this->attachExistingPlaylists($cacheItems, $database)]);
            });
        } catch (Throwable) {
            return response()->json(['error' => ['kind' => 'unavailable', 'message' => 'Lista ENPS se verifică deja sau nu este disponibilă. Reîncarcă pagina peste câteva secunde.']], 503);
        }
    }

    public function import(Request $request, EnpsWebSession $session, EnpsPlaylistImportService $importer): JsonResponse
    {
        $request->validate([
            'guid' => ['required', 'string', 'max:200'],
            'path' => ['required', 'string', 'max:200'],
            'copy' => ['sometimes', 'boolean'],
            'requestId' => ['sometimes', 'uuid'],
        ]);
        $connection = $session->connectionFromSession($request);
        $client = $connection === null ? null : $session->clientFromSession($request);
        $requestKey = $request->filled('requestId') ? hash('sha256', $request->user()->id.'|'.$request->input('requestId')) : null;

        for ($attempt = 0; $attempt <= 2; $attempt++) {
            try {
                if ($connection === null || $client === null) {
                    $client = new EnpsWebClient;
                    $connection = $client->connect();
                }
                $selected = collect($connection['playlists'] ?? [])->first(fn ($item) => ($item['guid'] ?? null) === $request->input('guid') && ($item['path'] ?? null) === $request->input('path'));
                if (! is_array($selected)) {
                    return response()->json(['error' => ['kind' => 'invalid_request', 'message' => 'Playlistul selectat nu mai este disponibil în catalogul ENPS. Reîncarcă lista și încearcă din nou.']], 422);
                }
                $tokens = $connection['tokens'];
                $result = $importer->import(
                    $client,
                    $connection['homeDatabase'],
                    $selected,
                    $tokens,
                    $request->boolean('copy'),
                    $requestKey,
                );
                if ($result['duplicate']) {
                    return response()->json(['duplicate' => $this->publicPlaylist($result['playlist'])], 409);
                }
                $connection['cookies'] = $client->cookies();
                $connection['tokens'] = $tokens;
                $session->storeSession($request, $connection);

                return response()->json(
                    ['playlist' => $this->publicPlaylist($result['playlist'])],
                    $result['playlist']->wasRecentlyCreated ? 201 : 200,
                );
            } catch (EnpsWebException $exception) {
                if ($exception->kind === 'expired' && $attempt < 2) {
                    $session->clearSession($request);
                    $connection = null;
                    $client = null;
                    continue;
                }
                if ($exception->kind === 'expired' && $attempt >= 2) {
                    $session->clearSession($request);

                    return $this->error($request, $session, $this->manualReconnectFailure());
                }

                return $this->error($request, $session, $exception);
            } catch (Throwable) {
                return response()->json(['error' => ['kind' => 'import_failed', 'message' => 'Playlistul nu a putut fi importat. Încearcă din nou.']], 503);
            }
        }

        return $this->error($request, $session, $this->manualReconnectFailure());
    }

    private function existing(string $database, string $path, string $guid): ?Playlist
    {
        return Playlist::where('source_type', 'enps')->where('source_enps_database', $database)
            ->where('source_enps_path', $path)->where('source_enps_guid', $guid)->latest('id')->first();
    }

    private function publicCatalog(array $connection, EnpsScheduledPlaylistSettings $settings): array
    {
        $configuredTitles = array_fill_keys(array_map($settings->normalizedTitle(...), $settings->importSettings()['titles']), true);
        if ($configuredTitles === []) {
            return [];
        }

        $playlists = [];
        foreach ($connection['playlists'] ?? [] as $item) {
            if (! is_array($item) || ! is_string($item['title'] ?? null)
                || ! isset($configuredTitles[$settings->normalizedTitle($item['title'])])) {
                continue;
            }
            $existing = $this->existing($connection['homeDatabase'], $item['path'] ?? '', $item['guid'] ?? '');
            $playlists[] = [...$item, 'existingPlaylist' => $existing ? $this->publicPlaylist($existing) : null];
        }

        return $playlists;
    }

    private function publicCatalogForToday(array $playlists, array $titles, EnpsScheduledPlaylistSettings $settings, CarbonImmutable $today): array
    {
        $expectedTitles = array_fill_keys(array_map($settings->normalizedTitle(...), $titles), true);
        $datePrefix = $today->format('d.m.Y').',';
        $todayPlaylists = array_values(array_filter($playlists, function ($item) use ($expectedTitles, $settings, $datePrefix) {
            if (! is_array($item) || ! is_string($item['title'] ?? null) || ! is_string($item['workAt'] ?? null)) {
                return false;
            }

            return isset($expectedTitles[$settings->normalizedTitle($item['title'])])
                && str_starts_with(str_replace(' ', '', $item['workAt']), str_replace(' ', '', $datePrefix));
        }));

        usort($todayPlaylists, static fn (array $left, array $right) => strcmp((string) ($left['workAt'] ?? ''), (string) ($right['workAt'] ?? '')));

        return $todayPlaylists;
    }

    private function attachExistingPlaylists(array $playlists, string $database): array
    {
        return array_map(function (array $item) use ($database) {
            $existing = $database !== '' && is_string($item['path'] ?? null) && is_string($item['guid'] ?? null)
                ? $this->existing($database, $item['path'], $item['guid'])
                : null;

            return [...$item, 'existingPlaylist' => $existing ? $this->publicPlaylist($existing) : null];
        }, $playlists);
    }

    /** @return array{0: EnpsWebClient, 1: array<string, mixed>} */
    private function connectWithRetries(): array
    {
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $client = new EnpsWebClient;
            try {
                return [$client, $client->connect()];
            } catch (EnpsWebException $exception) {
                if (! in_array($exception->kind, ['expired', 'unavailable', 'timeout'], true)) {
                    throw $exception;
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

    private function publicPlaylist(Playlist $playlist): array
    {
        return ['id' => $playlist->id, 'title' => $playlist->title, 'url' => route('playlists.show', $playlist, false)];
    }

    private function error(Request $request, EnpsWebSession $session, EnpsWebException $exception): JsonResponse
    {
        if (in_array($exception->kind, ['expired', 'credentials', 'configuration'], true)) {
            $session->clearSession($request);
        }

        return response()->json(['error' => ['kind' => $exception->kind, 'message' => $exception->getMessage()]], $exception->status);
    }
}
