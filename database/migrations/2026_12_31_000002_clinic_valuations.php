<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_inbox', function (Blueprint $table) {
            $table->string('wholesale_reference', 80)->nullable()->unique();
            $table->boolean('input_vat')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clinic_inbox', function (Blueprint $table) {
            $table->dropUnique(['wholesale_reference']);
            $table->dropColumn(['wholesale_reference', 'input_vat']);
        });
    }
};
