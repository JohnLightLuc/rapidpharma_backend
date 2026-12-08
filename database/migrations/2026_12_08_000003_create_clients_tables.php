<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 12)->unique(); // RP-48213
            $table->string('phone')->unique();
            $table->string('nom');
            $table->string('prenoms');
            $table->string('email')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('blood_group', 3)->nullable();
            $table->unsignedInteger('wallet')->default(0);
            $table->enum('status', ['active', 'suspended'])->default('active');
            $table->string('avatar_path')->nullable();
            $table->boolean('notify_searches')->default(true);
            $table->boolean('notify_health')->default(true);
            $table->boolean('notify_subscription')->default(true);
            $table->dateTime('terms_accepted_at')->nullable();
            $table->dateTime('last_login_at')->nullable();
            // Suppression du compte : la ligne est anonymisée, car recherches et paiements y restent rattachés.
            $table->dateTime('anonymized_at')->nullable();
            $table->timestamps();
        });

        // Rattaché au téléphone et non au client : le compte n'existe qu'une fois le profil saisi.
        Schema::create('client_otps', function (Blueprint $table) {
            $table->id();
            $table->string('phone')->index();
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
            $table->dateTime('locked_until')->nullable();
            $table->dateTime('consumed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('client_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['domicile', 'travail', 'autre']);
            $table->string('label')->nullable();
            $table->string('line');
            $table->string('commune');
            $table->string('info')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('client_organisme', function (Blueprint $table) {
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organisme_id')->constrained()->cascadeOnDelete();
            $table->primary(['client_id', 'organisme_id']);
        });

        Schema::create('client_data_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->enum('status', ['pending', 'ready', 'failed'])->default('pending');
            $table->string('path')->nullable();
            $table->dateTime('ready_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_data_exports');
        Schema::dropIfExists('client_organisme');
        Schema::dropIfExists('client_addresses');
        Schema::dropIfExists('client_otps');
        Schema::dropIfExists('clients');
    }
};
