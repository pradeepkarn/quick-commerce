<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per import run (dry run, apply or rollback) of one source
        Schema::create('catalog_import_runs', function (Blueprint $table) {
            $table->id();
            $table->string('source', 50);
            $table->string('mode', 20); // dry_run, apply
            $table->string('status', 20); // running, completed, failed, rolled_back
            $table->json('summary')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['source', 'created_at']);
        });

        // What each run did to each source record: the report, and the list a rollback undoes
        Schema::create('catalog_import_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('catalog_import_runs')->cascadeOnDelete();
            $table->string('external_type', 30); // seller, brand, category, product, image
            $table->string('external_id', 100);
            $table->string('action', 20); // created, updated, unchanged, skipped, warning, error
            $table->string('local_type', 60)->nullable();
            $table->unsignedBigInteger('local_id')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();

            $table->index(['run_id', 'action']);
        });

        // Which local record each source record became, so a re-run updates instead of duplicating
        Schema::create('catalog_import_links', function (Blueprint $table) {
            $table->id();
            $table->string('source', 50);
            $table->string('external_type', 30);
            $table->string('external_id', 100);
            $table->string('local_type', 60);
            $table->unsignedBigInteger('local_id');
            $table->foreignId('created_by_run_id')->nullable()->constrained('catalog_import_runs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['source', 'external_type', 'external_id'], 'catalog_import_links_external_unique');
            $table->index(['local_type', 'local_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_import_links');
        Schema::dropIfExists('catalog_import_entries');
        Schema::dropIfExists('catalog_import_runs');
    }
};
