<?php

namespace Tests\Feature;

use App\Models\Playlist;
use App\Models\User;
use App\Services\Enps\EnpsScheduledPlaylistSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EnpsScheduledPlaylistSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_scheduled_import_and_weekday_lineups_are_saved_and_validated(): void
    {
        $this->patch(route('profile.enps-scheduled-import.update'), [
            'titles' => ['Telejurnal 1300', 'Sport', ' Telejurnal   1300 '],
            'runAt' => '06:15',
        ])->assertRedirect();

        $this->patch(route('profile.enps-weekday-lineup.update'), ['weekdays' => [
            '1' => ['Telejurnal 1300', 'Sport'], '2' => ['Telejurnal 1300', 'Sport'],
            '3' => ['Telejurnal 1300', 'Sport'], '4' => ['Telejurnal 1300', 'Sport'],
            '5' => ['Telejurnal 1300', 'Sport'], '6' => ['Sport'], '7' => ['Sport'],
        ]])->assertRedirect();

        $settings = app(EnpsScheduledPlaylistSettings::class);
        $this->assertSame(['Telejurnal 1300', 'Sport'], $settings->importSettings()['titles']);
        $this->assertSame('06:15', $settings->importSettings()['runAt']);
        $this->assertSame(['Telejurnal 1300', 'Sport'], $settings->weekdayLineups()['5']);

        $this->patch(route('profile.enps-scheduled-import.update'), ['titles' => ['Sport'], 'runAt' => '06:15'])->assertRedirect();
        $this->assertSame(['Sport'], $settings->weekdayLineups()['5'], 'Removing an import title also removes it from all day lineups.');

        $this->patch(route('profile.enps-scheduled-import.update'), ['titles' => [], 'runAt' => '26:90'])->assertSessionHasErrors(['runAt']);
    }

    public function test_homepage_lists_only_configured_editions_for_today_without_contacting_enps(): void
    {
        config(['services.enps.timezone' => 'Europe/Chisinau']);
        $now = now('Europe/Chisinau');
        $today = $now->format('d.m.Y');
        $tomorrow = $now->copy()->addDay()->format('d.m.Y');
        $lineup = array_fill_keys(array_map('strval', EnpsScheduledPlaylistSettings::WEEKDAYS), []);
        $lineup[(string) $now->isoWeekday()] = ['Telejurnal 1300', 'Sport'];
        app(EnpsScheduledPlaylistSettings::class)->saveImportSettings(['Telejurnal 1300', 'Sport'], '06:15');
        app(EnpsScheduledPlaylistSettings::class)->saveWeekdayLineups($lineup);
        $todayJurnal = Playlist::create(['title' => "Telejurnal 1300 [{$today}, 13:00]", 'source_type' => 'enps', 'source_enps_work_at' => "{$today}, 13:00"]);
        Playlist::create(['title' => "Sport [{$tomorrow}, 19:00]", 'source_type' => 'enps', 'source_enps_work_at' => "{$tomorrow}, 19:00"]);
        Playlist::create(['title' => "Telejurnal 1900 [{$today}, 19:00]", 'source_type' => 'enps', 'source_enps_work_at' => "{$today}, 19:00"]);
        Http::preventStrayRequests();

        $this->get('/playlists')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Playlist/PlaylistPage')
            ->where('todayEnpsEditions.0.title', 'Telejurnal 1300')
            ->where('todayEnpsEditions.0.recoverable', false)
            ->where('todayEnpsEditions.0.playlists.0.id', $todayJurnal->id)
            ->where('todayEnpsEditions.1.title', 'Sport')
            ->has('todayEnpsEditions.1.playlists', 0));

        Http::assertNothingSent();
    }

    public function test_today_offers_reimport_only_after_a_configured_enps_edition_was_deleted(): void
    {
        config(['services.enps.timezone' => 'Europe/Chisinau']);
        $today = now('Europe/Chisinau');
        $date = $today->format('d.m.Y');
        $title = 'Telejurnal weekend TVRM 1900';
        $lineup = array_fill_keys(array_map('strval', EnpsScheduledPlaylistSettings::WEEKDAYS), []);
        $lineup[(string) $today->isoWeekday()] = [$title];
        app(EnpsScheduledPlaylistSettings::class)->saveImportSettings([$title], '06:15');
        app(EnpsScheduledPlaylistSettings::class)->saveWeekdayLineups($lineup);

        $this->get('/playlists')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('todayEnpsEditions.0.recoverable', false)
            ->has('todayEnpsEditions.0.playlists', 0));

        $playlist = Playlist::create([
            'title' => "{$title} [{$date}, 19:00]",
            'source_type' => 'enps',
            'source_enps_database' => 'NEWS',
            'source_enps_path' => 'P_NEWS\\W\\weekend',
            'source_enps_guid' => 'weekend-guid',
            'source_enps_work_at' => "{$date}, 19:00",
        ]);
        $this->delete(route('playlists.destroy', $playlist))->assertRedirect(route('playlists.index'));
        $this->get('/playlists')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('todayEnpsEditions.0.recoverable', true)
            ->has('todayEnpsEditions.0.playlists', 0));

        app(EnpsScheduledPlaylistSettings::class)->clearDeletedPlaylistRecovery('NEWS', 'P_NEWS\\W\\weekend', 'weekend-guid');
        $this->get('/playlists')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('todayEnpsEditions.0.recoverable', false));
    }
}
