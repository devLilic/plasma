<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('playlists', function (Blueprint $table) {
            $table->timestamp('source_enps_last_accessed_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('playlists', function (Blueprint $table) {
            $table->dropIndex(['source_enps_last_accessed_at']);
            $table->dropColumn('source_enps_last_accessed_at');
        });
    }
};
