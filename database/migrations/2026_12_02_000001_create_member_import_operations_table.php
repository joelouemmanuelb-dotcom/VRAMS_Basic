<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_import_operations', function (Blueprint $table) {
            $table->string('operation_key', 64)->primary();
            $table->string('preview_token', 36);
            $table->string('operation', 24);
            $table->string('member_id')->nullable();
            $table->string('decision', 16)->nullable();
            $table->timestamps();

            $table->index(['preview_token', 'operation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_import_operations');
    }
};
