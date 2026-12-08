<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 16)->unique(); // TK-2611-031
            $table->enum('origin', ['client', 'pharmacy']);
            $table->unsignedBigInteger('requester_id');
            $table->string('subject');
            $table->enum('category', ['recredit', 'signalement', 'paiement', 'technique', 'box', 'autre']);
            $table->enum('priority', ['haute', 'normale', 'basse'])->default('normale');
            $table->enum('status', ['new', 'in_progress', 'waiting', 'solved', 'closed'])->default('new');
            $table->foreignId('assigned_to')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('linked_ref')->nullable();
            $table->string('close_reason')->nullable();
            $table->dateTime('first_response_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'assigned_to']);
        });

        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->enum('kind', ['requester', 'admin', 'note', 'system']);
            $table->foreignId('admin_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('tickets');
    }
};
