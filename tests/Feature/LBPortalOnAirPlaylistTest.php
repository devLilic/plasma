<?php

namespace Tests\Feature;

use App\Models\ApplicationSetting;
use App\Models\Article;
use App\Models\Playlist;
use App\Services\Enps\EnpsOnAirPlaylistProvider;
use App\Services\Enps\EnpsPlaylistImportService;
use App\Services\LBPortal\LBPortalConnectionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Request;
use Mockery;
use Tests\TestCase;

class LBPortalOnAirPlaylistTest extends TestCase
{
    use RefreshDatabase;

    private string $accessKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accessKey = str_repeat('a', 64);
        ApplicationSetting::query()->create([
            'key' => LBPortalConnectionSettings::KEY,
            'value' => json_encode(['host' => '127.0.0.1', 'port' => 47835, 'encryptedAccessKey' => Crypt::encryptString($this->accessKey)], JSON_THROW_ON_ERROR),
        ]);
    }

    public function test_playlist_snapshot_requires_the_configured_bearer_key(): void
    {
        $provider = Mockery::mock(EnpsOnAirPlaylistProvider::class);
        $provider->shouldNotReceive('currentSnapshot');
        $this->app->instance(EnpsOnAirPlaylistProvider::class, $provider);

        $this->postJson('/api/lb-portal/onair/playlist', ['sourceTitle' => 'Sport'])
            ->assertUnauthorized();
    }

    public function test_authorized_portal_receives_the_snapshot_by_configured_source_title(): void
    {
        $snapshot = [
            'playlistId' => 'local-playlist-id',
            'playlistTitle' => 'SPORT 19:42-19:52 [15.11.2026, 19:42]',
            'updatedAt' => '2026-11-15T17:00:00+00:00',
            'groups' => [['id' => 'beta-1', 'technicalTitle' => 'MD SPORT', 'items' => []]],
        ];
        $provider = Mockery::mock(EnpsOnAirPlaylistProvider::class);
        $provider->shouldReceive('currentSnapshot')->once()->with('SPORT 19:42-19:52')->andReturn($snapshot);
        $this->app->instance(EnpsOnAirPlaylistProvider::class, $provider);

        $this->withToken($this->accessKey)
            ->postJson('/api/lb-portal/onair/playlist', ['sourceTitle' => ' SPORT 19:42-19:52 '])
            ->assertOk()
            ->assertJsonPath('snapshot.playlistId', 'local-playlist-id')
            ->assertJsonPath('snapshot.groups.0.technicalTitle', 'MD SPORT');
    }

    public function test_catalog_action_returns_editions_without_requesting_a_snapshot(): void
    {
        $provider = Mockery::mock(EnpsOnAirPlaylistProvider::class);
        $provider->shouldReceive('catalog')->once()->with('2026-11-15', ['Sport'])->andReturn([
            ['sourceTitle' => 'Sport', 'date' => '2026-11-15', 'scheduled' => true],
        ]);
        $provider->shouldNotReceive('currentSnapshot');
        $this->app->instance(EnpsOnAirPlaylistProvider::class, $provider);

        $this->withToken($this->accessKey)->postJson('/api/lb-portal/onair/playlist', [
            'action' => 'catalog', 'date' => '2026-11-15', 'titles' => ['Sport'],
        ])->assertOk()->assertJsonPath('editions.0.sourceTitle', 'Sport')
            ->assertJsonMissingPath('snapshot');
    }

    public function test_catalog_range_returns_local_remote_and_upcoming_scheduled_editions(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Chisinau'));
        config(['services.enps.url' => 'http://enps.test/web/', 'services.enps.username' => 'test', 'services.enps.password' => 'private-password', 'services.enps.domain' => '', 'services.enps.timezone' => 'Europe/Chisinau']);
        $title = 'TELEJURNAL 1900';
        app(\App\Services\Enps\EnpsScheduledPlaylistSettings::class)->saveImportSettings([$title], '06:00');
        app(\App\Services\Enps\EnpsScheduledPlaylistSettings::class)->saveWeekdayLineups([2 => [$title]]);
        Playlist::create([
            'title' => $title.' [13.12.2026, 19:00]', 'source_type' => 'enps', 'source_enps_database' => 'NEWS',
            'source_enps_path' => 'P_NEWS\\W\\local', 'source_enps_guid' => 'local-guid', 'source_enps_work_at' => '13.12.2026, 19:00',
        ]);
        $lists = ['Records' => [
            ['ListData' => ['Title' => $title, 'Guid' => 'yesterday-guid', 'Path' => 'P_NEWS\\W\\yesterday', 'Type' => 2, 'WorkDate' => '2026-12-14', 'WorkTime' => '20:00']],
            ['ListData' => ['Title' => $title, 'Guid' => 'tomorrow-guid', 'Path' => 'P_NEWS\\W\\tomorrow', 'Type' => 2, 'WorkDate' => '2026-12-16', 'WorkTime' => '20:00']],
        ]];
        Http::fake(function (Request $request) use ($lists) {
            if ($request->url() === 'http://enps.test/web/') return Http::response('<script>var serverConfig={"serviceAddress":"http://enps.test/json"};</script>');
            if (str_ends_with($request->url(), '/api/IsAlive') || str_ends_with($request->url(), '/api/Ping')) return Http::response(['status' => true]);
            if (str_ends_with($request->url(), '/api/Logon')) return Http::response(['UserID' => 'TEST', 'HomeDatabase' => 'NEWS', 'HomeProgram' => 'NEWS'], 200, ['X-ENPS-TOKEN' => 'fake-token']);
            if (str_contains($request->url(), '/api/GlobalTables')) return Http::response([]);
            if (str_ends_with($request->url(), '/api/Lists')) return Http::response($lists);
            return Http::response([], 404);
        });

        $response = $this->withToken($this->accessKey)->postJson('/api/lb-portal/onair/playlist', [
            'action' => 'catalog-range', 'from' => '2026-12-12', 'to' => '2026-12-16', 'titles' => [$title],
        ])->assertOk();

        $editions = $response->json('editions');
        $this->assertSame(['2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16'], array_values(array_unique(array_column($editions, 'date'))));
        $this->assertTrue(collect($editions)->contains(fn (array $edition) => $edition['date'] === '2026-12-13' && isset($edition['playlistId'])));
        $this->assertTrue(collect($editions)->contains(fn (array $edition) => $edition['date'] === '2026-12-14' && isset($edition['selectionId'])));
        $this->assertTrue(collect($editions)->contains(fn (array $edition) => $edition['date'] === '2026-12-15' && $edition['scheduled'] === true && ! isset($edition['playlistId']) && ! isset($edition['selectionId'])));
        $this->assertTrue(collect($editions)->contains(fn (array $edition) => $edition['date'] === '2026-12-16' && isset($edition['selectionId'])));
        $this->assertStringNotContainsString('yesterday-guid', $response->content());
        $this->assertStringNotContainsString('tomorrow-guid', $response->content());
    }

    public function test_explicit_snapshot_selection_uses_the_selected_edition(): void
    {
        $snapshot = ['playlistId' => '5', 'sourceTitle' => 'Sport', 'date' => '2026-11-15', 'workAt' => '2026-11-15T19:42:00+02:00', 'groups' => []];
        $provider = Mockery::mock(EnpsOnAirPlaylistProvider::class);
        $provider->shouldReceive('selectedSnapshot')->once()->with('Sport', '2026-11-15', '5', null)->andReturn($snapshot);
        $this->app->instance(EnpsOnAirPlaylistProvider::class, $provider);
        $this->withToken($this->accessKey)->postJson('/api/lb-portal/onair/playlist', [
            'sourceTitle' => 'Sport', 'date' => '2026-11-15', 'playlistId' => '5',
        ])->assertOk()->assertJsonPath('snapshot.playlistId', '5')->assertJsonPath('snapshot.date', '2026-11-15');
    }

    public function test_catalog_and_selection_never_substitute_a_different_edition(): void
    {
        $settings = app(\App\Services\Enps\EnpsScheduledPlaylistSettings::class);
        $titles = ['TELEJURNAL 1300', 'TELEJURNAL 1900'];
        $settings->saveImportSettings($titles, '06:00');
        $settings->saveWeekdayLineups([2 => $titles]);
        $create = fn (string $name, string $at) => Playlist::create([
            'title' => "$name [$at]", 'source_type' => 'enps', 'source_enps_work_at' => $at,
            'source_enps_last_accessed_at' => now(),
        ]);
        $early = $create($titles[0], '15.12.2026, 13:00');
        $late = $create($titles[1], '15.12.2026, 19:00');
        $yesterday = $create($titles[1], '14.12.2026, 19:00');
        $post = fn (array $body) => $this->withToken($this->accessKey)->postJson('/api/lb-portal/onair/playlist', $body);
        $request = ['sourceTitle' => $titles[0], 'date' => '2026-12-15'];
        $post(['action' => 'catalog', 'titles' => $titles, 'date' => $request['date']])
            ->assertOk()->assertJsonCount(2, 'editions')->assertJsonPath('editions.0.scheduled', true);
        $post(['sourceTitle' => $titles[1], 'date' => '2026-12-14', 'playlistId' => (string) $yesterday->id])->assertOk()
            ->assertJsonPath('snapshot.playlistId', (string) $yesterday->id)
            ->assertJsonPath('snapshot.date', '2026-12-14');
        $post($request + ['playlistId' => (string) $late->id])->assertNotFound();
        $post(['sourceTitle' => $titles[0], 'playlistId' => (string) $early->id])->assertUnprocessable();
        $post(['sourceTitle' => $titles[0], 'date' => '2026-12-14', 'playlistId' => (string) $early->id])->assertNotFound();
        $create($titles[0], '15.12.2026, 13:00');
        $post($request)->assertConflict();
        $post($request + ['playlistId' => (string) $early->id])->assertOk()
            ->assertJsonPath('snapshot.playlistId', (string) $early->id)
            ->assertJsonPath('snapshot.date', '2026-12-15');
    }

    public function test_operator_can_select_and_load_an_exact_historical_enps_playlist_after_confirmation(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Chisinau'));
        config(['services.enps.url' => 'http://enps.test/web/', 'services.enps.username' => 'test', 'services.enps.password' => 'private-password', 'services.enps.domain' => '', 'services.enps.timezone' => 'Europe/Chisinau']);
        $title = 'TELEJURNAL 1900';
        app(\App\Services\Enps\EnpsScheduledPlaylistSettings::class)->saveImportSettings([$title], '06:00');
        $lists = ['Records' => [
            ['ListData' => ['Title' => $title, 'Guid' => 'yesterday-guid-1900', 'Path' => 'P_NEWS\\W\\tj-1900', 'Type' => 2, 'WorkDate' => '2026-12-14', 'WorkTime' => '19:00']],
            ['ListData' => ['Title' => $title, 'Guid' => 'yesterday-guid-2000', 'Path' => 'P_NEWS\\W\\tj-2000', 'Type' => 2, 'WorkDate' => '2026-12-14', 'WorkTime' => '20:00']],
        ]];
        Http::fake(function (Request $request) use ($lists) {
            if ($request->url() === 'http://enps.test/web/') return Http::response('<script>var serverConfig={"serviceAddress":"http://enps.test/json"};</script>');
            if (str_ends_with($request->url(), '/api/IsAlive') || str_ends_with($request->url(), '/api/Ping')) return Http::response(['status' => true]);
            if (str_ends_with($request->url(), '/api/Logon')) return Http::response(['UserID' => 'TEST', 'HomeDatabase' => 'NEWS', 'HomeProgram' => 'NEWS'], 200, ['X-ENPS-TOKEN' => 'fake-token']);
            if (str_contains($request->url(), '/api/GlobalTables')) return Http::response([]);
            if (str_ends_with($request->url(), '/api/Lists')) return Http::response($lists);
            return Http::response([], 404);
        });

        $catalog = $this->withToken($this->accessKey)->postJson('/api/lb-portal/onair/playlist', [
            'action' => 'catalog', 'date' => '2026-12-14', 'titles' => [$title],
        ])->assertOk()->assertJsonCount(2, 'editions')->assertJsonMissingPath('editions.0.playlistId');
        $editions = $catalog->json('editions');
        $this->assertNotSame($editions[0]['selectionId'], $editions[1]['selectionId']);
        $this->assertStringNotContainsString('yesterday-guid', $catalog->content());
        $this->assertStringNotContainsString('P_NEWS', $catalog->content());

        $chosen = $editions[1];
        $playlist = Playlist::create([
            'title' => $title.' [14.12.2026, 20:00]', 'source_type' => 'enps', 'source_enps_database' => 'NEWS',
            'source_enps_path' => 'P_NEWS\\W\\tj-2000', 'source_enps_guid' => 'yesterday-guid-2000', 'source_enps_work_at' => '14.12.2026, 20:00',
        ]);
        Article::create([
            'playlist_id' => $playlist->id, 'title' => 'Story fără câmpuri', 'subtitle' => 'STORY', 'technical_title' => 'MD STORY',
            'article_type' => 'BETA', 'playlist_order' => 1, 'mos_objects' => [['slug' => '11_Vox', 'editableObjects' => []]],
        ]);
        $importer = Mockery::mock(EnpsPlaylistImportService::class);
        // The exact selected edition is already local, so no second import is needed.
        $importer->shouldNotReceive('existing');
        $importer->shouldNotReceive('import');
        $this->app->instance(EnpsPlaylistImportService::class, $importer);

        $snapshotResponse = $this->withToken($this->accessKey)->postJson('/api/lb-portal/onair/playlist', [
            'sourceTitle' => $title, 'date' => '2026-12-14', 'selectionId' => $chosen['selectionId'],
        ])->assertOk()->assertJsonPath('snapshot.sourceTitle', $title)->assertJsonPath('snapshot.date', '2026-12-14')
            ->assertJsonPath('snapshot.selectionId', $chosen['selectionId'])->assertJsonPath('snapshot.playlistTitle', $playlist->title);
        // A VOX template without a located text marker is not playable graphics.
        $snapshotResponse->assertJsonPath('snapshot.groups.0.items', []);
    }

    public function test_provider_rejects_titles_that_are_not_configured_for_enps_import(): void
    {
        $settings = app(\App\Services\Enps\EnpsScheduledPlaylistSettings::class);
        $settings->saveImportSettings(['SPORT 19:42-19:52'], '06:00');
        $this->withToken($this->accessKey)
            ->postJson('/api/lb-portal/onair/playlist', ['sourceTitle' => 'Conserve'])
            ->assertUnprocessable();
    }
}
