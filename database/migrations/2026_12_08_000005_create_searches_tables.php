<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Suggestions de la recherche « par nom ».
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique(); // Amoxicilline 500 mg
            $table->string('form', 40)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('search_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 7)->unique(); // K7P 42Q
            $table->foreignId('pharmacy_id')->constrained();
            $table->enum('channel', ['comptoir', 'notification']);
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('issued_at');
            $table->dateTime('expires_at'); // issued_at + 24 h
            $table->dateTime('used_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('pharmacy_users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('searches', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 20)->unique(); // RQ-26111-4796
            $table->foreignId('client_id')->constrained();
            $table->foreignId('search_code_id')->constrained();
            $table->enum('mode', ['ordonnance', 'photo', 'liste']);
            $table->json('products')->nullable();
            $table->string('media_path')->nullable();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->decimal('radius_km', 4, 1)->default(3);
            $table->boolean('with_coverage')->default(false);
            $table->foreignId('organisme_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('cost')->default(0);
            $table->enum('status', ['diffusing', 'answered', 'reserved', 'stopped', 'no_answer', 'recredited'])->default('diffusing');
            $table->string('zone_label')->nullable(); // « Domicile · Yopougon », figé à l'envoi
            $table->enum('coverage_kind', ['assurance', 'bon'])->nullable();
            $table->string('voucher_number', 60)->nullable();
            $table->date('voucher_expires_on')->nullable();
            $table->string('voucher_path')->nullable();
            $table->dateTime('closes_at')->nullable(); // fin du délai de réponse
            $table->dateTime('ended_at')->nullable();
            $table->enum('stop_reason', ['satisfait', 'non_satisfait', 'erreur'])->nullable();
            $table->boolean('products_found')->nullable(); // « Avez-vous trouvé vos produits ? »
            $table->dateTime('media_purged_at')->nullable(); // ordonnance et bon supprimés après la recherche
            $table->timestamps();
            $table->index(['status', 'closes_at']);
        });

        // Une ligne par pharmacie sollicitée.
        Schema::create('search_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('search_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pharmacy_id')->constrained();
            $table->decimal('distance_km', 4, 1);
            $table->enum('state', ['new', 'seen', 'answered', 'ignored', 'expired'])->default('new');
            $table->foreignId('handled_by')->nullable()->constrained('pharmacy_users')->nullOnDelete();
            $table->dateTime('seen_at')->nullable();
            $table->timestamps();
            $table->unique(['search_id', 'pharmacy_id']);
            $table->index(['pharmacy_id', 'state']);
        });

        Schema::create('search_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('search_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pharmacy_id')->constrained();
            $table->enum('kind', ['all', 'partial', 'none']);
            $table->json('lines'); // [{n, q, unit_price, equivalent}]
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('answer_seconds');
            $table->foreignId('pharmacy_user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['search_id', 'pharmacy_id']); // une seule réponse par pharmacie
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_responses');
        Schema::dropIfExists('search_dispatches');
        Schema::dropIfExists('searches');
        Schema::dropIfExists('search_codes');
        Schema::dropIfExists('products');
    }
};
