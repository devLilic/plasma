<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\Images\ImageQualitySettings;
use App\Services\Images\ImageStorage;
use App\Services\LBPortal\LBPortalConnectionSettings;
use App\Services\Articles\NameGraphicTemplates;
use App\Services\Enps\EnpsScheduledPlaylistSettings;
use App\Services\Playlists\PlaylistTitleExclusions;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(
        Request $request,
        ImageStorage $imageStorage,
        ImageQualitySettings $imageQualitySettings,
        PlaylistTitleExclusions $titleExclusions,
        LBPortalConnectionSettings $lbPortalSettings,
        NameGraphicTemplates $nameGraphicTemplates,
        EnpsScheduledPlaylistSettings $enpsScheduledPlaylists,
    ): Response {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            'imageStoragePath' => $imageStorage->root(),
            'imageMinimumDimensions' => $imageQualitySettings->dimensions(),
            'playlistTitleExclusions' => $titleExclusions->terms(),
            'lbPortalSettings' => $lbPortalSettings->publicSettings(),
            'nameGraphicTemplates' => $nameGraphicTemplates->templates(),
            'enpsScheduledImportSettings' => $enpsScheduledPlaylists->importSettings(),
            'enpsWeekdayLineups' => $enpsScheduledPlaylists->weekdayLineups(),
            'enpsSyncStatus' => $enpsScheduledPlaylists->syncStatus(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
