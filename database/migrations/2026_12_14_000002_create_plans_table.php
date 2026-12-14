<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Les formules d'abonnement passent de la configuration à une table : le back office peut en créer.
 * `plan` devient un texte dans les abonnements et les paiements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('key', 30)->unique(); // gardé dans subscriptions.plan et payments.plan
            $table->string('label', 60);
            $table->unsignedInteger('price'); // FCFA
            $table->unsignedTinyInteger('months');
            $table->json('services');
            $table->string('description', 300)->default('');
            $table->boolean('active')->default(true); // suspendue : plus proposée, les abonnés la gardent
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        // Formules de départ, avec ce que le back office avait déjà modifié (settings, clé plans).
        $saved = json_decode((string) DB::table('settings')->where('key', 'plans')->value('value'), true) ?: [];
        $position = 0;
        foreach (config('rapidpharma.plans') as $key => $plan) {
            $s = $saved[$key] ?? [];
            DB::table('plans')->insert([
                'key' => $key,
                'label' => $plan['label'],
                'price' => (int) ($s['price'] ?? $plan['price']),
                'months' => (int) ($s['months'] ?? $plan['months']),
                'services' => json_encode(array_values($s['services'] ?? $plan['services'])),
                'description' => (string) ($s['description'] ?? $plan['description'] ?? ''),
                'active' => (bool) ($s['active'] ?? true),
                'position' => $position++,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('settings')->where('key', 'plans')->delete();

        Schema::table('subscriptions', fn (Blueprint $table) => $table->string('plan', 30)->change());
        Schema::table('payments', fn (Blueprint $table) => $table->string('plan', 30)->nullable()->change());
    }

    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};
