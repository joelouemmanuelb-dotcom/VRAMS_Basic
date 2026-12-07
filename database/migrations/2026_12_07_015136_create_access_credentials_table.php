<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('role')->unique();
            $table->string('password_hash');
            $table->timestamps();
        });

        $credentials = [
            'admin' => config('access.admin_code_hash'),
            'staff' => config('access.staff_code_hash'),
        ];

        foreach ($credentials as $role => $hash) {
            if (is_string($hash) && $hash !== '') {
                DB::table('access_credentials')->insert([
                    'role' => $role,
                    'password_hash' => $hash,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('access_credentials');
    }
};
