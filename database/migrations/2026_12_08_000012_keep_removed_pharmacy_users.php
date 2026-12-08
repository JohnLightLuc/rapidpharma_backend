<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Un membre retiré garde son nom dans l'historique ; son numéro est libéré pour une autre pharmacie. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pharmacy_users', function (Blueprint $table) {
            $table->string('phone')->nullable()->change();
            $table->softDeletes();
        });
    }

    /** `phone` reste facultatif : les membres retirés n'en ont plus. */
    public function down(): void
    {
        Schema::table('pharmacy_users', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
