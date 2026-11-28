<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_product_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->char('country_of_origin', 2)->index();
            $table->string('manufacturer_name', 150);
            $table->string('manufacturer_address', 500);
            $table->string('packer_name', 150)->nullable();
            $table->string('packer_address', 500)->nullable();
            $table->string('importer_name', 150)->nullable();
            $table->string('importer_address', 500)->nullable();
            $table->string('consumer_care', 500);
            $table->string('bis_licence', 60)->nullable();
            $table->timestamp('declared_at');
            $table->timestamps();

            $table->unique(['seller_profile_id', 'product_id']);
        });

        Schema::table('verticals', function (Blueprint $table) {
            $table->boolean('requires_bis')->default(false)->after('return_window_days');
        });
    }

    public function down(): void
    {
        Schema::table('verticals', function (Blueprint $table) {
            $table->dropColumn('requires_bis');
        });

        Schema::dropIfExists('seller_product_declarations');
    }
};
