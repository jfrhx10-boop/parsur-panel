<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Permiso del cliente para compartir su flota con su taller DLG (y ver allí sus reparaciones). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'dlg_share_at')) {
            Schema::table('customers', fn (Blueprint $t) => $t->timestamp('dlg_share_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('customers', 'dlg_share_at')) {
            Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('dlg_share_at'));
        }
    }
};
