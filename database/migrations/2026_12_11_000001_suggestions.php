<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sugerencias de mejora del panel: se escriben desde cualquier sección y le llegan a Claude por GitHub. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('suggestions')) {
            return;
        }
        Schema::create('suggestions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable();
            $t->string('section', 120);
            $t->string('url', 500)->nullable();
            $t->text('body');
            $t->string('status', 20)->default('nueva'); // nueva · en_curso · pregunta · hecha · descartada
            $t->text('reply')->nullable();
            $t->unsignedInteger('gh_issue')->nullable()->index();
            $t->unsignedInteger('gh_comments')->default(0);
            $t->timestamp('replied_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suggestions');
    }
};
