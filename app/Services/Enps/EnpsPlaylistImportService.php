<?php

namespace App\Services\Enps;

use App\Models\Playlist;
use App\Services\Images\ImageMatcher;
use App\Services\Playlists\EnpsPlaylistAdapter;
use App\Services\Playlists\EnpsPlaylistItems;
use App\Services\Playlists\PlaylistImporter;
use App\Services\Playlists\PlaylistSourceStorage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class EnpsPlaylistImportService
{
    public function __construct(
        private readonly PlaylistSourceStorage $storage,
        private readonly EnpsPlaylistAdapter $adapter,
        private readonly PlaylistImporter $importer,
        private readonly ImageMatcher $images,
        private readonly EnpsScheduledPlaylistSettings $settings,
    ) {}

    /**
     * Import one ENPS edition, preserving the same source identity and persistence contract
     * for both the manual browser flow and the scheduled backend flow.
     *
     * @param  array<string, mixed>  $selected
     * @param  array<string, mixed>  $tokens
     * @return array{playlist: Playlist, duplicate: bool}
     */
    public function import(
        EnpsWebClient $client,
        string $database,
        array $selected,
        array &$tokens,
        bool $copy = false,
        ?string $requestKey = null,
    ): array {
        $path = is_string($selected['path'] ?? null) ? $selected['path'] : '';
        $guid = is_string($selected['guid'] ?? null) ? $selected['guid'] : '';
        $identity = [$database, $path, $guid];
        $lockKey = 'enps-import:'.hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));

        return Cache::lock($lockKey, 3600)->block(5, function () use ($client, $database, $selected, &$tokens, $identity, $copy, $requestKey) {
            if ($requestKey && ($completed = Playlist::query()->where('source_import_key', $requestKey)->first())) {
                return ['playlist' => $completed, 'duplicate' => false];
            }

            if (! $copy && ($existing = $this->existing(...$identity))) {
                return ['playlist' => $existing, 'duplicate' => true];
            }

            $payload = $client->rundownWithBasicContent($tokens, $database, $selected);
            $articles = $this->adapter->articles($payload);
            $previous = $this->importer->previousArticles();
            $snapshotPath = $this->storage->storeEnpsSnapshot($payload);

            try {
                $playlist = DB::transaction(function () use ($selected, $identity, $snapshotPath, $requestKey, $articles, $previous, $payload) {
                    $title = (string) ($selected['title'] ?? 'Playlist ENPS');
                    $workAt = $selected['workAt'] ?? null;
                    $playlist = Playlist::create([
                        'title' => mb_substr($title.(! empty($workAt) ? ' ['.$workAt.']' : ''), 0, 255),
                        'source_type' => 'enps',
                        'source_enps_database' => $identity[0],
                        'source_enps_path' => $identity[1],
                        'source_enps_guid' => $identity[2],
                        'source_enps_work_at' => $workAt,
                        'source_enps_last_accessed_at' => now(),
                        'source_enps_snapshot_path' => $snapshotPath,
                        'source_import_key' => $requestKey,
                    ]);
                    $this->importer->synchronizeArticles($playlist, $articles, $previous, $this->images);
                    app(EnpsPlaylistItems::class)->synchronize($playlist, $payload);

                    return $playlist;
                });
            } catch (Throwable $exception) {
                $this->storage->deletePath($snapshotPath);
                throw $exception;
            }
            $this->settings->clearDeletedPlaylistRecovery($identity[0], $identity[1], $identity[2]);

            return ['playlist' => $playlist, 'duplicate' => false];
        });
    }

    public function existing(string $database, string $path, string $guid): ?Playlist
    {
        return Playlist::query()
            ->where('source_type', 'enps')
            ->where('source_enps_database', $database)
            ->where('source_enps_path', $path)
            ->where('source_enps_guid', $guid)
            ->latest('id')
            ->first();
    }

    /** Refresh one existing ENPS edition from a headless server-to-server operation. */
    public function refreshExisting(EnpsWebClient &$client, string $database, Playlist $playlist, array &$tokens): Playlist
    {
        $lock = Cache::lock('enps-refresh-playlist:'.$playlist->id, 900);
        if (! $lock->get()) throw new EnpsWebException('unavailable', 'Playlistul se actualizează deja. Încearcă din nou peste câteva secunde.', 409);

        try {
            $fresh = $playlist->fresh();
            if (! $fresh) throw new EnpsWebException('invalid_request', 'Playlistul selectat nu mai există.', 404);
            if ($fresh->source_enps_last_accessed_at?->greaterThan(now()->subMinutes(5))) return $fresh;
            $payload = null;
            for ($attempt = 0; $attempt <= 2; $attempt++) {
                try {
                    $payload = $client->rundownWithBasicContent($tokens, $database, [
                        'path' => (string) $fresh->source_enps_path,
                        'guid' => (string) $fresh->source_enps_guid,
                    ]);
                    break;
                } catch (EnpsWebException $exception) {
                    if ($exception->kind !== 'expired') throw $exception;
                    if ($attempt >= 2) {
                        throw new EnpsWebException('reconnect_failed', 'Reconectarea automată la ENPS a eșuat după 2 încercări.', 503);
                    }
                    $client = new EnpsWebClient(null, null, max(250, min(5000, (int) config('services.enps.scheduled_request_delay_ms', 750))));
                    $connection = $client->connect();
                    $tokens = $connection['tokens'];
                }
            }
            if (! is_array($payload)) throw new EnpsWebException('unavailable', 'Playlistul ENPS nu a putut fi actualizat.', 503);

            $articles = $this->adapter->articles($payload);
            $newSnapshotPath = $this->storage->storeEnpsSnapshot($payload);
            $previousSnapshotPath = $fresh->source_enps_snapshot_path;
            $existingArticles = $fresh->articles()->get();
            try {
                DB::transaction(function () use ($fresh, $articles, $existingArticles, $newSnapshotPath, $payload) {
                    $this->importer->synchronizeArticles($fresh, $articles, $existingArticles, $this->images, removeMissing: true);
                    app(EnpsPlaylistItems::class)->synchronize($fresh, $payload);
                    $fresh->update(['source_enps_snapshot_path' => $newSnapshotPath, 'source_enps_last_accessed_at' => now()]);
                });
            } catch (Throwable $exception) {
                $this->storage->deletePath($newSnapshotPath);
                throw $exception;
            }
            if ($previousSnapshotPath && $previousSnapshotPath !== $newSnapshotPath) $this->storage->deletePath($previousSnapshotPath);
            return $fresh->fresh() ?? $fresh;
        } catch (Throwable $exception) {
            if (! $exception instanceof EnpsWebException) {
                Log::warning('Refresh ENPS din LB-Portal a eșuat.', ['playlist_id' => $playlist->id, 'exception_type' => get_class($exception)]);
            }
            throw $exception;
        } finally {
            $lock->release();
        }
    }
}
