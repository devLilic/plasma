<?php

namespace Tests\Feature;

use App\Models\ApplicationSetting;
use App\Services\Enps\EnpsOnAirPlaylistProvider;
use App\Services\LBPortal\LBPortalConnectionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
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
            ->assertHeader('Cache-Control', 'private, no-store')
            ->assertJsonPath('snapshot.playlistId', 'local-playlist-id')
            ->assertJsonPath('snapshot.groups.0.technicalTitle', 'MD SPORT');
    }

    public function test_provider_rejects_titles_that_are_not_configured_for_enps_import(): void
    {
        $settings = app(\App\Services\Enps\EnpsScheduledPlaylistSettings::class);
        $settings->saveImportSettings(['titles' => ['SPORT 19:42-19:52'], 'runAt' => '06:00']);
        $this->withToken($this->accessKey)
            ->postJson('/api/lb-portal/onair/playlist', ['sourceTitle' => 'Conserve'])
            ->assertUnprocessable();
    }
}
