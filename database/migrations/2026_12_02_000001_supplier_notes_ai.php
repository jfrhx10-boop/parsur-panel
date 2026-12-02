<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lectura de albaranes/facturas de proveedor con IA:
 * - supplier_notes.ai: lo que devolvió la IA (cabecera, totales, dirección de envío, avisos) y su estado.
 * - supplier_refs: referencias de cada proveedor aprendidas al corregir (su referencia → nuestro artículo).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('supplier_notes', 'ai')) {
            Schema::table('supplier_notes', function (Blueprint $t) {
                $t->longText('ai')->nullable();
            });
        }
        if (! Schema::hasTable('supplier_refs')) {
            Schema::create('supplier_refs', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('codpro')->index();
                $t->string('norm', 80);
                $t->string('ref', 80);
                $t->string('codart', 60);
                $t->unsignedInteger('hits')->default(1);
                $t->timestamps();
                $t->unique(['codpro', 'norm']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_refs');
        if (Schema::hasColumn('supplier_notes', 'ai')) {
            Schema::table('supplier_notes', fn (Blueprint $t) => $t->dropColumn('ai'));
        }
    }
};
