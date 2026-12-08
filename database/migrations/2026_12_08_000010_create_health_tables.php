<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('form', 40); // comprimé, sirop…
            $table->string('dosage', 20)->nullable();
            $table->string('dosage_unit', 20)->nullable();
            $table->string('photo_path')->nullable();
            $table->enum('frequency', ['daily', 'weekdays', 'interval', 'as_needed']);
            $table->json('weekdays')->nullable(); // [1..7], lundi = 1
            $table->unsignedSmallInteger('interval_days')->nullable();
            $table->json('times'); // ["08:00", "20:00"]
            $table->unsignedSmallInteger('dose')->default(1);
            $table->unsignedSmallInteger('stock')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable(); // null = en continu
            $table->timestamps();
            $table->index(['starts_on', 'ends_on']);
        });

        // Seules les prises traitées sont stockées ; les prises à venir se calculent depuis le rappel.
        Schema::create('medication_intakes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medication_id')->constrained()->cascadeOnDelete();
            $table->dateTime('scheduled_at');
            $table->enum('status', ['taken', 'skipped']);
            $table->timestamps();
            $table->unique(['medication_id', 'scheduled_at']);
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['consultation', 'retrait_examen', 'vaccination']);
            $table->string('reason');
            $table->string('facility')->nullable();
            $table->string('doctor')->nullable();
            $table->string('location')->nullable();
            $table->string('contact')->nullable();
            $table->dateTime('scheduled_at');
            $table->dateTime('remind_at')->nullable(); // null = aucun rappel
            $table->dateTime('reminded_at')->nullable();
            $table->dateTime('cancelled_at')->nullable(); // « à venir » et « passé » se déduisent de scheduled_at
            $table->timestamps();
            $table->index(['client_id', 'scheduled_at']);
            $table->index(['reminded_at', 'remind_at']);
        });

        Schema::create('cabinet_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('form', 40);
            $table->string('dosage', 20)->nullable();
            $table->string('dosage_unit', 20)->nullable();
            $table->string('photo_path')->nullable();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->date('expires_on')->nullable(); // dernier jour du mois imprimé sur la boîte
            $table->date('alert_on')->nullable(); // null = pas d'alerte
            $table->dateTime('alerted_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'expires_on']);
            $table->index(['alerted_at', 'alert_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cabinet_items');
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('medication_intakes');
        Schema::dropIfExists('medications');
    }
};
