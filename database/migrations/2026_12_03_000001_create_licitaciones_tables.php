<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Órganos de contratación. "clave" es el identificador estable que usamos para deduplicar:
        // ID de plataforma si existe, si no DIR3, NIF o, en último caso, el nombre.
        Schema::create('organos', function (Blueprint $table) {
            $table->id();
            $table->string('clave')->unique();
            $table->string('id_plataforma')->nullable();
            $table->string('dir3')->nullable();
            $table->string('nif')->nullable();
            $table->text('nombre');
            $table->timestamps();
        });

        // Un expediente se identifica por órgano + número + lote ('' si no tiene lotes).
        // Se importa una sola vez para todos los clientes.
        Schema::create('expedientes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organo_id')->constrained('organos');
            $table->string('numero');
            $table->string('lote')->default('');
            $table->string('fuente');
            $table->text('id_original');          // <entry><id> de la PLACSP
            $table->text('enlace')->nullable();   // enlace al anuncio original
            $table->text('titulo');
            $table->text('titulo_lote')->nullable();
            $table->string('estado', 10)->nullable();
            $table->string('cpv', 8)->nullable();  // CPV principal
            $table->jsonb('cpvs')->default('[]');
            $table->date('fecha_primera_publicacion')->nullable();
            $table->timestampTz('fecha_cierre')->nullable();
            // Los tres importes por separado. null = la fuente no lo informa (no es 0).
            $table->decimal('importe_sin_iva', 15, 2)->nullable();
            $table->decimal('importe_con_iva', 15, 2)->nullable();
            $table->decimal('valor_estimado', 15, 2)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('hash', 64);
            $table->timestampTz('actualizado_en_fuente', 6);
            $table->timestampTz('anulado_at', 6)->nullable();
            $table->timestamps();

            $table->unique(['organo_id', 'numero', 'lote']);
            $table->index('id_original');
            $table->index(['estado', 'fecha_cierre']);
            $table->index('importe_sin_iva');
        });

        Schema::create('expediente_versiones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expediente_id')->constrained('expedientes')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('hash', 64);
            $table->jsonb('datos');
            $table->timestampTz('actualizado_en_fuente', 6);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['expediente_id', 'version']);
        });

        // Último avance correcto por fuente: solo se mueve cuando una ejecución termina bien.
        Schema::create('sincronizacion_avances', function (Blueprint $table) {
            $table->id();
            $table->string('fuente')->unique();
            $table->timestampTz('ultimo_avance', 6);
            $table->timestamps();
        });

        // Registro de cada ejecución: permite distinguir "no se pudo consultar" de "no hay licitaciones".
        Schema::create('sincronizaciones', function (Blueprint $table) {
            $table->id();
            $table->string('fuente');
            $table->string('estado', 20); // en_curso | ok | error
            $table->timestampTz('iniciada_at');
            $table->timestampTz('finalizada_at')->nullable();
            $table->timestampTz('desde', 6)->nullable();
            $table->timestampTz('avance', 6)->nullable();
            $table->unsignedInteger('paginas')->default(0);
            $table->unsignedInteger('entradas')->default(0);
            $table->unsignedInteger('nuevos')->default(0);
            $table->unsignedInteger('modificados')->default(0);
            $table->unsignedInteger('sin_cambios')->default(0);
            $table->unsignedInteger('anulados')->default(0);
            $table->unsignedInteger('avisos')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['fuente', 'iniciada_at']);
        });

        // Multi-cliente: filtros y avisos van por cliente, los expedientes son comunes.
        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->string('email');
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('filtros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $table->string('nombre');
            $table->decimal('importe_max_sin_iva', 15, 2)->nullable();
            $table->decimal('importe_min_sin_iva', 15, 2)->nullable();
            $table->jsonb('cpv_prefijos')->default('[]');
            $table->jsonb('palabras_clave')->default('[]');
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // Un aviso por cliente + expediente + evento. La restricción única garantiza
        // que volver a ejecutar el proceso no genere avisos ni correos duplicados.
        Schema::create('avisos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $table->foreignId('expediente_id')->constrained('expedientes')->cascadeOnDelete();
            $table->foreignId('filtro_id')->nullable()->constrained('filtros')->nullOnDelete();
            $table->string('evento'); // "nueva" | "modificada:v{n}"
            $table->unsignedInteger('version');
            $table->timestampTz('enviado_at')->nullable();
            $table->timestamps();

            $table->unique(['cliente_id', 'expediente_id', 'evento']);
        });
    }

    public function down(): void
    {
        foreach (['avisos', 'filtros', 'clientes', 'sincronizaciones', 'sincronizacion_avances', 'expediente_versiones', 'expedientes', 'organos'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
