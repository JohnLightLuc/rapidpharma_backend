<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pharmacies', function (Blueprint $table) {
            $table->id();
            $table->string('code', 12)->unique(); // OFF-0102
            $table->string('name');
            $table->string('agrement')->nullable();
            $table->string('ville')->default('Abidjan');
            $table->string('commune');
            $table->string('quartier')->nullable();
            $table->string('address')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('titulaire');
            $table->string('titulaire_ordre')->nullable();
            $table->enum('status', ['pending', 'more', 'active', 'inactive', 'suspended', 'removed', 'rejected'])->default('pending');
            $table->unsignedSmallInteger('unanswered_streak')->default(0);
            $table->boolean('available')->default(true);
            $table->json('hours')->nullable();
            $table->json('services')->nullable();
            $table->dateTime('validated_at')->nullable();
            $table->string('mobile')->nullable();
            $table->string('landmark')->nullable(); // repères : « face à la station Total »
            $table->text('review_note')->nullable(); // motif du complément demandé ou du refus
            $table->dateTime('terms_accepted_at')->nullable();
            $table->dateTime('organismes_confirmed_at')->nullable();
            $table->dateTime('organismes_updated_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'available']);
            $table->index(['lat', 'lng']);
        });

        Schema::create('pharmacy_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone')->unique();
            $table->string('email')->nullable();
            $table->enum('role', ['titulaire', 'assistant'])->default('assistant');
            $table->json('rights'); // droits d'un assistant
            $table->boolean('active')->default(true);
            $table->dateTime('last_login_at')->nullable();
            $table->string('last_device')->nullable(); // web | mobile
            $table->timestamps();
            $table->index('email');
        });

        Schema::table('pharmacies', function (Blueprint $table) {
            $table->foreignId('organismes_updated_by')->nullable()->constrained('pharmacy_users')->nullOnDelete();
        });

        Schema::create('pharmacy_user_otps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
            $table->dateTime('locked_until')->nullable();
            $table->dateTime('consumed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pharmacy_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['autorisation', 'carte_ordre', 'facade']);
            $table->string('path');
            $table->enum('check', ['pending', 'ok', 'ko'])->default('pending');
            $table->timestamps();
        });

        Schema::create('pharmacy_activity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_id')->constrained();
            $table->foreignId('pharmacy_user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action');
            $table->string('target')->nullable();
            $table->string('device', 10)->default('web');
            $table->dateTime('created_at')->useCurrent();
        });

        Schema::create('organismes', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique(); // toujours en MAJUSCULES
            $table->string('sigle')->nullable();
            $table->enum('type', ['assurance', 'mutuelle', 'gestionnaire', 'bon']);
            $table->enum('status', ['ok', 'new', 'dup', 'merged', 'rejected', 'off'])->default('ok');
            $table->foreignId('merged_into')->nullable()->constrained('organismes')->nullOnDelete();
            $table->string('declared_by_type')->nullable(); // pharmacy | client | admin
            $table->unsignedBigInteger('declared_by_id')->nullable();
            $table->timestamps();
        });

        Schema::create('organisme_pharmacy', function (Blueprint $table) {
            $table->foreignId('organisme_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pharmacy_id')->constrained()->cascadeOnDelete();
            $table->primary(['organisme_id', 'pharmacy_id']);
            $table->timestamps();
        });

        Schema::create('garde_plannings', function (Blueprint $table) {
            $table->id();
            $table->char('month', 7); // 2026-12
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
            $table->unique('month');
        });

        // Une garde datée par pharmacie ; par défaut du samedi 8 h au samedi 8 h.
        Schema::create('garde_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('garde_planning_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pharmacy_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->timestamps();
            $table->unique(['pharmacy_id', 'starts_at']);
            $table->index(['starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::table('pharmacies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('organismes_updated_by');
        });
        Schema::dropIfExists('garde_shifts');
        Schema::dropIfExists('garde_plannings');
        Schema::dropIfExists('organisme_pharmacy');
        Schema::dropIfExists('organismes');
        Schema::dropIfExists('pharmacy_activity');
        Schema::dropIfExists('pharmacy_documents');
        Schema::dropIfExists('pharmacy_user_otps');
        Schema::dropIfExists('pharmacy_users');
        Schema::dropIfExists('pharmacies');
    }
};
