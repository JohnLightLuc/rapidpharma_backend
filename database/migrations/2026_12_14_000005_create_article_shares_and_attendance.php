<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Partages d'articles par canal ; rendez-vous honorés ou manqués, selon le patient. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('article_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('channel', ['whatsapp', 'facebook', 'sms', 'copy', 'other'])->default('other');
            $table->dateTime('created_at');
            $table->index(['article_id', 'channel']);
            $table->index('created_at');
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->boolean('attended')->nullable(); // null : le patient n'a rien indiqué
        });
    }

    public function down(): void
    {
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn('attended'));
        Schema::dropIfExists('article_shares');
    }
};
