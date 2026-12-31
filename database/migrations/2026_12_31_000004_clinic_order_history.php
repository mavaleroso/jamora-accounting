<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_order_history', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->primary();
            $table->string('clinic', 20);
            $table->string('slip');
            $table->dateTime('ordered_at');
            $table->boolean('released');
            $table->unsignedInteger('units');
            $table->unsignedBigInteger('value_cents')->nullable();
            $table->json('items');
            $table->timestamp('captured_at');
            $table->index(['clinic', 'ordered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_order_history');
    }
};
