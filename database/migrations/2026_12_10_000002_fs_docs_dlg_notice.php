<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Marca de «ya avisado al taller DLG» para cada albarán suyo (pedido listo para recoger). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fs_docs', 'dlg_notified_at')) {
            Schema::table('fs_docs', fn (Blueprint $t) => $t->timestamp('dlg_notified_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fs_docs', 'dlg_notified_at')) {
            Schema::table('fs_docs', fn (Blueprint $t) => $t->dropColumn('dlg_notified_at'));
        }
    }
};
