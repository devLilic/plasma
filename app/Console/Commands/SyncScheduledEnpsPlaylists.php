<?php

namespace App\Console\Commands;

use App\Services\Enps\EnpsScheduledPlaylistSync;
use Illuminate\Console\Command;

class SyncScheduledEnpsPlaylists extends Command
{
    protected $signature = 'enps:sync-scheduled-playlists';

    protected $description = 'Verifică și importă controlat edițiile ENPS noi după programul salvat';

    public function handle(EnpsScheduledPlaylistSync $sync): int
    {
        $result = $sync->runIfDue();
        $this->line($result['message'] ?? 'Verificarea ENPS s-a încheiat.');

        return ($result['status'] ?? null) === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
