<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KYC : cinq pièces (pièce d'identité et RCCM en plus), un motif par pièce refusée ou demandée,
 * le RCCM déclaré, et la liste officielle des officines pour le rapprochement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pharmacy_documents', function (Blueprint $table) {
            $table->enum('type', ['identite', 'carte_ordre', 'autorisation', 'rccm', 'facade'])->change();
            $table->string('path')->nullable()->change(); // null : pièce demandée, pas encore envoyée
            $table->string('note', 300)->nullable(); // motif montré au titulaire
        });

        Schema::table('pharmacies', function (Blueprint $table) {
            $table->string('rccm', 40)->nullable();
        });

        Schema::create('official_pharmacies', function (Blueprint $table) {
            $table->id();
            $table->string('agrement', 60)->unique(); // numéro d'autorisation d'ouverture
            $table->string('name', 160);
            $table->string('commune', 80)->nullable();
            $table->string('quartier', 120)->nullable();
            $table->string('titulaire', 120)->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('official_pharmacies');
        Schema::table('pharmacies', fn (Blueprint $table) => $table->dropColumn('rccm'));
        Schema::table('pharmacy_documents', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
