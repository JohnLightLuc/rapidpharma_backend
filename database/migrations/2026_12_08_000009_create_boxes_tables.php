<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_boxes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique(); // BX-0102
            $table->foreignId('pharmacy_id')->unique()->constrained();
            $table->string('qr_payload')->unique(); // RAPIDPHARMA-BOX-BX-0102
            $table->unsignedSmallInteger('capacity')->default(40);
            $table->unsignedSmallInteger('fill')->default(0);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->string('photo_path')->nullable();
            $table->text('description');
            $table->dateTime('installed_at');
            $table->dateTime('last_collected_at')->nullable();
            $table->timestamps();
        });

        Schema::create('box_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_box_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained();
            $table->dateTime('scanned_at');
            $table->timestamps();
        });

        Schema::create('box_deposit_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('box_deposit_id')->constrained()->cascadeOnDelete();
            $table->string('product');
            $table->string('quantity');
            $table->enum('state', ['expired', 'soon']);
            $table->date('expiry_date')->nullable();
        });

        Schema::create('box_collections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_box_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('items');
            $table->string('collected_by_type'); // pharmacy_user | admin
            $table->unsignedBigInteger('collected_by_id');
            $table->dateTime('collected_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('box_collections');
        Schema::dropIfExists('box_deposit_items');
        Schema::dropIfExists('box_deposits');
        Schema::dropIfExists('collection_boxes');
    }
};
