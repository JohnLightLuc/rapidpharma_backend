<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_devices', function (Blueprint $table) {
            $table->id();
            $table->morphs('owner'); // client | pharmacy_user
            // La déconnexion supprime le jeton d'API, donc l'appareil ne reçoit plus rien.
            $table->foreignId('personal_access_token_id')->nullable()->constrained()->cascadeOnDelete();
            $table->enum('platform', ['ios', 'android']);
            $table->string('token', 512)->unique();
            $table->dateTime('last_seen_at')->nullable();
            $table->timestamps();
        });

        // Format standard de Laravel ; `type` porte un nom court (search.answered, reservation.new…).
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->json('data');
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('push_devices');
    }
};
