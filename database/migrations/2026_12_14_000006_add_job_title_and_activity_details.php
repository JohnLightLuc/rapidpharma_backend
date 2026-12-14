<?php

use App\Models\PharmacyActivity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Espace pharmacie : intitulé de poste des membres, catégorie et détail des lignes du journal.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pharmacy_users', function (Blueprint $table) {
            $table->string('job_title', 60)->nullable()->after('role'); // « Préparateur en pharmacie »… ; le rôle reste titulaire ou assistant
        });

        Schema::table('pharmacy_activity', function (Blueprint $table) {
            $table->string('category', 20)->default('officine')->after('action');
            $table->string('details', 255)->nullable()->after('target');
            $table->index(['pharmacy_id', 'category', 'created_at']);
        });

        foreach (PharmacyActivity::CATEGORIES as $action => $category) {
            DB::table('pharmacy_activity')->where('action', $action)->update(['category' => $category]);
        }
    }

    public function down(): void
    {
        Schema::table('pharmacy_activity', function (Blueprint $table) {
            $table->dropIndex(['pharmacy_id', 'category', 'created_at']);
            $table->dropColumn(['category', 'details']);
        });

        Schema::table('pharmacy_users', function (Blueprint $table) {
            $table->dropColumn('job_title');
        });
    }
};
