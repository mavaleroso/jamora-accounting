<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('optical_order_id')->nullable()->after('source_id')->index();
            $table->string('optical_sync_status', 30)->nullable()->after('optical_order_id');
            $table->string('optical_sync_note', 500)->nullable()->after('optical_sync_status');
        });

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->string('optical_item_ref', 160)->nullable()->after('inventory_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropColumn('optical_item_ref');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['optical_order_id', 'optical_sync_status', 'optical_sync_note']);
        });
    }
};
