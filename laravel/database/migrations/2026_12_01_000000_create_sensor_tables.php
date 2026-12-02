<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lecturas_sensor', function (Blueprint $t) {
            $t->id();
            $t->string('sensor', 32);
            $t->decimal('temperatura', 5, 1);
            $t->unsignedSmallInteger('humo');
            $t->unsignedSmallInteger('co');
            $t->unsignedTinyInteger('bateria');
            $t->timestamp('created_at');
            $t->index(['sensor', 'created_at']);
        });
        Schema::create('alertas_sensor', function (Blueprint $t) {
            $t->id();
            $t->string('sensor', 32);
            $t->unsignedInteger('evento');
            $t->string('variable', 8);
            $t->integer('valor');
            $t->integer('umbral');
            $t->string('nivel', 8);
            $t->timestamp('created_at');
            $t->unique(['sensor', 'evento']);        // una alerta repetida no se guarda dos veces
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alertas_sensor');
        Schema::dropIfExists('lecturas_sensor');
    }
};
