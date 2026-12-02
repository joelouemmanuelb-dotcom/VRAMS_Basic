<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_import_operations', function (Blueprint $table) {
            $table->unsignedBigInteger('register_version')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->index(['operation', 'expires_at']);
        });

        Schema::create('member_register_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamps();
        });

        DB::table('member_register_state')->insert([
            'id' => 1,
            'version' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('member_register_state');

        Schema::table('member_import_operations', function (Blueprint $table) {
            $table->dropIndex(['operation', 'expires_at']);
            $table->dropColumn(['register_version', 'expires_at']);
        });
    }
};
