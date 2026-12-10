<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'account_types',
        'journals',
        'cost_centers',
        'positions',
        'shift_templates',
        'tax_codes',
        'partners',
        'vendors',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'updated_by')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                });

                if (Schema::hasColumn($tableName, 'created_by')) {
                    DB::table($tableName)
                        ->whereNull('updated_by')
                        ->whereNotNull('created_by')
                        ->update(['updated_by' => DB::raw('created_by')]);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'updated_by')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropConstrainedForeignId('updated_by');
                });
            }
        }
    }
};
