<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('counters')) {
            Schema::create('counters', function (Blueprint $t) {
                $t->id();
                $t->string('key')->unique();
                $t->unsignedInteger('seq')->default(0);
                $t->timestamps();
            });
        } else {
            if (!Schema::hasColumn('counters', 'key')) {
                Schema::table('counters', fn(Blueprint $t) =>
                    $t->string('key')->unique()->after('id')
                );
            }
            if (!Schema::hasColumn('counters', 'seq')) {
                Schema::table('counters', fn(Blueprint $t) =>
                    $t->unsignedInteger('seq')->default(0)->after('key')
                );
            }
        }
    }

    public function down(): void
    {
        // biasanya tidak dihapus agar kode lain tetap berfungsi
    }
};
