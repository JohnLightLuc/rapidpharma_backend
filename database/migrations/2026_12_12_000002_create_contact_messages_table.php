<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Messages du formulaire de contact de la landing page : visiteurs sans compte. */
    public function up(): void
    {
        Schema::create('contact_messages', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 16)->unique(); // CT-2612-04821
            $table->string('name', 120);
            $table->string('contact', 120); // téléphone ou e-mail
            $table->enum('profile', ['patient', 'pharmacie', 'partenaire', 'autre'])->nullable();
            $table->text('message');
            $table->enum('status', ['new', 'in_progress', 'done'])->default('new');
            $table->foreignId('assigned_to')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('note')->nullable(); // interne, jamais envoyée au visiteur
            $table->dateTime('handled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'assigned_to']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_messages');
    }
};
