<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dir_patologias', function ($table) {
            $table->id();
            $table->string('patologia');
            $table->boolean('active')->default(true);
        });

        $patologias = [
            ["patologia" => "ASMA", "active" => "1"],
            ["patologia" => "DIABETES", "active" => "1"],
            ["patologia" => "HIMPERTENSION", "active" => "1"],
            ["patologia" => "ALERGIAS", "active" => "1"],
            ["patologia" => "OTROS", "active" => "1"]
        ];

        DB::table('dir_patologias')->insert($patologias);

        Schema::create('dir_parentescos', function ($table) {
            $table->id();
            $table->string('parentesco');
            $table->boolean('active')->default(true);
        });

        $parentescos = [
            ["parentesco" => "Mamá", "active" => "1"],
            ["parentesco" => "Papá", "active" => "1"],
            ["parentesco" => "Hermano/a", "active" => "1"],
            ["parentesco" => "Pareja / Cónyuge", "active" => "1"],
            ["parentesco" => "Tío/a", "active" => "1"],
            ["parentesco" => "Abuelo/a", "active" => "1"],
            ["parentesco" => "Primo/a", "active" => "1"],
            ["parentesco" => "Amigo/a", "active" => "1"],
            ["parentesco" => "Otro", "active" => "1"]
        ];

        DB::table('dir_parentescos')->insert($parentescos);

        Schema::table('dir_personal', function ($table) {
            $table->string('contacto1_personal')->after('zona_transporte_id')->nullable();
            $table->string('contacto1_parentesco')->after('contacto1_personal')->nullable();
            $table->string('contacto1_telefono')->after('contacto1_parentesco')->nullable();
            $table->string('contacto2_personal')->after('contacto1_telefono')->nullable();
            $table->string('contacto2_parentesco')->after('contacto2_personal')->nullable();
            $table->string('contacto2_telefono')->after('contacto2_parentesco')->nullable();
            $table->string('contacto3_personal')->after('contacto2_telefono')->nullable();
            $table->string('contacto3_parentesco')->after('contacto3_personal')->nullable();
            $table->string('contacto3_telefono')->after('contacto3_parentesco')->nullable();
            $table->json('patologias')->after('contacto3_telefono')->nullable();
        });

        Schema::table('dir_historico_personal', function ($table) {
            $table->string('contacto1_personal')->after('zona_transporte_id')->nullable();
            $table->string('contacto1_parentesco')->after('contacto1_personal')->nullable();
            $table->string('contacto1_telefono')->after('contacto1_parentesco')->nullable();
            $table->string('contacto2_personal')->after('contacto1_telefono')->nullable();
            $table->string('contacto2_parentesco')->after('contacto2_personal')->nullable();
            $table->string('contacto2_telefono')->after('contacto2_parentesco')->nullable();
            $table->string('contacto3_personal')->after('contacto2_telefono')->nullable();
            $table->string('contacto3_parentesco')->after('contacto3_personal')->nullable();
            $table->string('contacto3_telefono')->after('contacto3_parentesco')->nullable();
            $table->json('patologias')->after('contacto3_telefono')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dir_patologias');
        Schema::dropIfExists('dir_parentescos');

        Schema::table('dir_personal', function ($table) {
            $table->dropColumn('contacto1_personal');
            $table->dropColumn('contacto1_parentesco');
            $table->dropColumn('contacto1_telefono');
            $table->dropColumn('contacto2_personal');
            $table->dropColumn('contacto2_parentesco');
            $table->dropColumn('contacto2_telefono');
            $table->dropColumn('contacto3_personal');
            $table->dropColumn('contacto3_parentesco');
            $table->dropColumn('contacto3_telefono');
            $table->dropColumn('patologias');
        });

        Schema::table('dir_historico_personal', function ($table) {
            $table->dropColumn('contacto1_personal');
            $table->dropColumn('contacto1_parentesco');
            $table->dropColumn('contacto1_telefono');
            $table->dropColumn('contacto2_personal');
            $table->dropColumn('contacto2_parentesco');
            $table->dropColumn('contacto2_telefono');
            $table->dropColumn('contacto3_personal');
            $table->dropColumn('contacto3_parentesco');
            $table->dropColumn('contacto3_telefono');
            $table->dropColumn('patologias');
        });
    }
};
