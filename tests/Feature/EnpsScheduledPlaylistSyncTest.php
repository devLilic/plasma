<?php

namespace Tests\Feature;

use App\Models\ApplicationSetting;
use App\Models\Playlist;
use App\Services\Enps\EnpsScheduledPlaylistSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EnpsScheduledPlaylistSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-14 05:00:00', 'Europe/Chisinau'));
        config([
            'services.enps.url' => 'http://enps.test/web/',
            'services.enps.username' => 'test-user',
            'services.enps.password' => 'private-password',
            'services.enps.domain' => '',
            'services.enps.timezone' => 'Europe/Chisinau',
            'services.enps.scheduled_max_playlists_per_run' => 1,
            'services.enps.scheduled_request_delay_ms' => 0,
        ]);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_scheduled_sync_waits_until_configured_local_time(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-14 03:59:00', 'Europe/Chisinau'));
        app(EnpsScheduledPlaylistSettings::class)->saveImportSettings(['Jurnal'], '04:00');
        Http::fake();

        $this->artisan('enps:sync-scheduled-playlists')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('[]', ApplicationSetting::query()->where('key', EnpsScheduledPlaylistSettings::STATE_KEY)->value('value') ?? '[]');
    }

    public function test_scheduled_sync_imports_missing_editions_in_limited_sequential_batches_and_is_idempotent(): void
    {
        app(EnpsScheduledPlaylistSettings::class)->saveImportSettings(['Jurnal'], '04:00');
        Http::fake(fn (Request $request) => $this->enpsResponse($request));

        $this->artisan('enps:sync-scheduled-playlists')->assertSuccessful();
        $this->assertDatabaseCount('playlists', 1);
        $this->assertSame('pending', app(EnpsScheduledPlaylistSettings::class)->syncStatus()['status']);

        CarbonImmutable::setTestNow(CarbonImmutable::now('Europe/Chisinau')->addMinutes(5));
        $this->artisan('enps:sync-scheduled-playlists')->assertSuccessful();
        $this->assertDatabaseCount('playlists', 2);
        $this->assertSame('completed', app(EnpsScheduledPlaylistSettings::class)->syncStatus()['status']);

        $requestsBeforeRepeat = Http::recorded()->count();
        $this->artisan('enps:sync-scheduled-playlists')->assertSuccessful();
        $this->assertSame($requestsBeforeRepeat, Http::recorded()->count(), 'A completed day must not reconnect to ENPS again.');
        $this->assertSame(2, Playlist::query()->where('source_type', 'enps')->count());
        $this->assertSame(2, Playlist::query()->where('source_type', 'enps')->whereNotNull('source_enps_snapshot_path')->count());
    }

    public function test_failed_sync_waits_before_retry_and_records_only_safe_status(): void
    {
        app(EnpsScheduledPlaylistSettings::class)->saveImportSettings(['Jurnal'], '04:00');
        Http::fake(function (Request $request) {
            if ($request->url() === 'http://enps.test/web/') {
                return Http::response('<script>var serverConfig={"serviceAddress":"http://enps.test/json"};</script>');
            }
            if (str_ends_with($request->url(), '/api/IsAlive')) {
                return Http::response(['status' => true]);
            }
            if (str_ends_with($request->url(), '/api/Logon')) {
                return Http::response(['private' => 'credentials'], 401);
            }

            return Http::response([], 404);
        });

        $this->artisan('enps:sync-scheduled-playlists')->assertExitCode(1);
        $status = app(EnpsScheduledPlaylistSettings::class)->syncStatus();
        $this->assertSame('failed', $status['status']);
        $this->assertStringNotContainsString('credentials', $status['message']);

        $requestsBeforeRetry = Http::recorded()->count();
        $this->artisan('enps:sync-scheduled-playlists')->assertSuccessful();
        $this->assertSame($requestsBeforeRetry, Http::recorded()->count());
    }

    private function enpsResponse(Request $request)
    {
        if ($request->url() === 'http://enps.test/web/') {
            return Http::response('<script>var serverConfig={"serviceAddress":"http://enps.test/json"};</script>');
        }
        if (str_ends_with($request->url(), '/api/IsAlive')) {
            return Http::response(['status' => true]);
        }
        if (str_ends_with($request->url(), '/api/Logon')) {
            return Http::response(['UserID' => 'TEST', 'HomeDatabase' => 'NEWS', 'HomeProgram' => 'NEWS'], 200, ['X-ENPS-TOKEN' => 'private-session-token']);
        }
        if (str_ends_with($request->url(), '/api/Ping')) {
            return Http::response(['status' => true]);
        }
        if (parse_url($request->url(), PHP_URL_PATH) === '/json/api/GlobalTables') {
            return Http::response([]);
        }
        if (str_ends_with($request->url(), '/api/Lists')) {
            return Http::response(['Records' => [
                $this->catalogRecord('edition-1', 'P_NEWS\\W\\Jurnal1', '13:00'),
                $this->catalogRecord('edition-2', 'P_NEWS\\W\\Jurnal2', '19:00'),
            ]]);
        }
        if (str_contains($request->url(), '/api/RundownContent?')) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(['CollectionScripts' => [[
                'ScriptOrder' => 1,
                'RecordPointer' => ['ListData' => [
                    'Title' => 'MD MATERIAL-BETA',
                    'Guid' => 'story-'.$query['guid'],
                    'Path' => $query['path'].'\\BETA',
                    'BeginText' => 'BETA: Text de probă.',
                ]],
            ]]]);
        }
        if (str_contains($request->url(), '/api/BasicContent?')) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(['ListData' => ['Guid' => $query['guid']], 'ObjectProperties' => []]);
        }

        return Http::response([], 404);
    }

    private function catalogRecord(string $guid, string $path, string $time): array
    {
        return ['ListData' => [
            'Title' => 'Jurnal',
            'Guid' => $guid,
            'Path' => $path,
            'Type' => 2,
            'WorkDate' => '2026-11-14',
            'WorkTime' => $time,
        ]];
    }
}
