<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('projects')) {
            return;
        }

        try {
            Schema::table('projects', function (Blueprint $table) {
                $table->index(['user_id', 'updated_at'], 'projects_user_updated_idx');
            });
        } catch (\Throwable $e) {
            // Abaikan jika indeks sudah terpasang pada database
        }

        try {
            $driver = DB::getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement('ALTER TABLE projects MODIFY judul TEXT NOT NULL');
            }
        } catch (\Throwable $e) {
            // Aman untuk SQLite / PostgreSQL di mana VARCHAR tidak memotong >255 karakter secara ketat
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('projects')) {
            return;
        }

        try {
            Schema::table('projects', function (Blueprint $table) {
                $table->dropIndex('projects_user_updated_idx');
            });
        } catch (\Throwable $e) {
        }
    }
};
