<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fs_docs', 'fop')) {
            Schema::table('fs_docs', function (Blueprint $t) {
                $t->string('fop', 4)->nullable()->index(); // forma de pago del documento en FactuSOL (F_FPA)
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fs_docs', 'fop')) {
            Schema::table('fs_docs', fn (Blueprint $t) => $t->dropColumn('fop'));
        }
    }
};
