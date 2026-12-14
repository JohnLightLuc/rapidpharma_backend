<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Frais réels prélevés par l'opérateur sur chaque paiement, et virements de RapidPharma vers son compte. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('fee')->nullable(); // FCFA, donné par l'opérateur ; null : estimé par taux
        });

        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 20)->unique(); // VIR-2612-0001
            $table->unsignedInteger('amount'); // FCFA
            $table->enum('status', ['requested', 'paid', 'cancelled'])->default('requested');
            $table->string('note', 300)->nullable();
            $table->string('bank_reference', 80)->nullable(); // référence du virement, saisie quand il est exécuté
            $table->foreignId('requested_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payouts');
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('fee'));
    }
};
