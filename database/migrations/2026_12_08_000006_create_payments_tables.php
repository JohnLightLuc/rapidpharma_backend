<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 20)->unique();
            $table->foreignId('client_id')->constrained();
            $table->enum('purpose', ['recharge', 'subscription', 'reservation_fee']);
            $table->enum('method', ['orange_money', 'mtn_momo', 'moov_money', 'wave', 'wallet']);
            $table->unsignedInteger('amount');
            $table->string('provider_ref')->nullable();
            $table->enum('status', ['pending', 'success', 'failed', 'refunded'])->default('pending');
            $table->string('phone')->nullable();
            $table->enum('plan', ['mensuel', 'trimestriel', 'annuel'])->nullable(); // purpose = subscription
            $table->foreignId('search_response_id')->nullable()->constrained()->nullOnDelete(); // purpose = reservation_fee
            $table->string('failure_reason')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['method', 'provider_ref']); // une confirmation d'opérateur n'est traitée qu'une fois
        });

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained();
            $table->enum('type', ['recharge', 'search', 'recredit', 'subscription', 'reservation_fee']);
            $table->integer('amount');
            $table->string('reference')->nullable();
            $table->foreignId('admin_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->enum('plan', ['mensuel', 'trimestriel', 'annuel']);
            $table->unsignedInteger('price');
            $table->date('starts_at');
            $table->date('ends_at');
            $table->enum('status', ['active', 'expired', 'cancelled'])->default('active');
            $table->foreignId('payment_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('payments');
    }
};
