<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lots', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->foreignId('item_id')->constrained()->cascadeOnDelete();
            $t->decimal('qty', 14, 3)->default(0);
            $t->string('unit', 16)->nullable();
            $t->date('date');
            $t->string('source')->nullable(); // ex: purchasing
            $t->unsignedBigInteger('source_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lots');
    }
};
