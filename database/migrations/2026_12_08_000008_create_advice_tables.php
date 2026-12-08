<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_id')->constrained();
            $table->string('author');
            $table->string('title');
            $table->enum('type', ['conseil', 'astuce']);
            $table->longText('body');
            $table->string('cover_path')->nullable();
            $table->unsignedInteger('shares')->default(0);
            $table->unsignedInteger('reports')->default(0);
            $table->enum('status', ['draft', 'review', 'published', 'reported', 'removed'])->default('review');
            $table->foreignId('pharmacy_user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('theme', 40)->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'published_at']);
        });

        Schema::create('article_likes', function (Blueprint $table) {
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->primary(['article_id', 'client_id']);
            $table->dateTime('created_at')->useCurrent();
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_id')->constrained();
            $table->foreignId('client_id')->constrained();
            $table->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('last_message_at')->nullable();
            $table->unsignedSmallInteger('unread_pharmacy')->default(0);
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete(); // discussion née d'un conseil
            $table->string('topic', 60)->nullable(); // motif
            $table->string('product')->nullable();
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('pharmacy_users')->nullOnDelete();
            $table->unsignedSmallInteger('unread_client')->default(0);
            $table->timestamps();
        });

        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->enum('from', ['client', 'pharmacy']);
            $table->foreignId('pharmacy_user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body')->nullable(); // une photo peut être envoyée sans texte
            $table->dateTime('read_at')->nullable();
            $table->string('attachment_path')->nullable();
            $table->enum('attachment_kind', ['photo', 'ordonnance'])->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_messages');
        Schema::dropIfExists('conversations');
        Schema::dropIfExists('article_likes');
        Schema::dropIfExists('articles');
    }
};
