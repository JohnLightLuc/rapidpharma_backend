<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('search_id')->constrained();
            $table->foreignId('search_response_id')->constrained();
            $table->foreignId('pharmacy_id')->constrained();
            $table->foreignId('client_id')->constrained();
            $table->string('pickup_code', 7)->unique();
            $table->unsignedInteger('fee'); // frais fixe, recrédité au porte-monnaie si la pharmacie refuse
            $table->unsignedInteger('fee_pharmacy');
            $table->unsignedInteger('fee_platform');
            $table->unsignedInteger('total_counter'); // payé au comptoir
            $table->dateTime('paid_at');
            $table->dateTime('expires_at');
            $table->enum('status', ['to_confirm', 'to_pickup', 'picked', 'expired', 'refused'])->default('to_confirm');
            $table->foreignId('payment_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('refused_at')->nullable();
            $table->string('refusal_reason', 200)->nullable();
            $table->dateTime('picked_at')->nullable();
            $table->foreignId('picked_by')->nullable()->constrained('pharmacy_users')->nullOnDelete(); // agent qui remet
            $table->enum('counter_payment', ['especes', 'orange_money', 'wave', 'mtn_momo', 'assurance_complement'])->nullable();
            $table->boolean('prescription_checked')->default(false);
            $table->timestamps();
            $table->index(['pharmacy_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        // Un avis par recherche ; il porte aussi sur la réservation et la pharmacie s'il y en a eu une.
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('search_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('pharmacy_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('rating'); // 1 à 5
            $table->json('tags')->nullable();
            $table->text('comment')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
        Schema::dropIfExists('reservations');
    }
};
