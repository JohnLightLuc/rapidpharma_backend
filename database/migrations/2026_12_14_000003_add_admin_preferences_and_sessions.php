<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Préférences de notification d'un administrateur, et appareil de chaque connexion (sessions actives). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->json('notification_prefs')->nullable(); // null : réglages par défaut
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', fn (Blueprint $table) => $table->dropColumn(['ip', 'user_agent']));
        Schema::table('admins', fn (Blueprint $table) => $table->dropColumn('notification_prefs'));
    }
};
