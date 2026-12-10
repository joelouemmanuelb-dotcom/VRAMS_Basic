<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_session_id')
                ->constrained('attendance_sessions')
                ->cascadeOnDelete();
            $table->foreignId('member_id')
                ->constrained('members')
                ->cascadeOnDelete();
            $table->enum('attendance_status', ['present', 'absent'])->nullable();
            $table->unsignedBigInteger('attendance_record_version');
            $table->timestamps();

            $table->index(['attendance_session_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_changes');
    }
};
