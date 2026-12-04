<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('members', function (Blueprint $table) {
                $table->string('member_type', 255)->default('athlete')->change();
            });
            return;
        }

        DB::statement("ALTER TABLE members MODIFY member_type VARCHAR(255) NOT NULL");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('members', function (Blueprint $table) {
                $table->string('member_type', 255)->default('athlete')->change();
            });
            return;
        }

        DB::statement("ALTER TABLE members MODIFY member_type ENUM('board', 'athlete') NOT NULL");
    }
};
