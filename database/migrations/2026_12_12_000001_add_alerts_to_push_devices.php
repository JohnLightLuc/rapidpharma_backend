<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Son et vibration choisis dans l'application pour cet appareil (réglages de l'app pharmacie). */
    public function up(): void
    {
        Schema::table('push_devices', function (Blueprint $table) {
            $table->boolean('sound')->default(true)->after('platform');
            $table->boolean('vibration')->default(true)->after('sound');
        });
    }

    public function down(): void
    {
        Schema::table('push_devices', function (Blueprint $table) {
            $table->dropColumn(['sound', 'vibration']);
        });
    }
};
