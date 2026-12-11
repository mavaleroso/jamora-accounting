<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_rosters', function (Blueprint $table) {
            if (! Schema::hasColumn('shift_rosters', 'break_start')) {
                $table->time('break_start')->nullable()->after('break_minutes');
            }
            if (! Schema::hasColumn('shift_rosters', 'duty_tag')) {
                $table->string('duty_tag', 60)->nullable()->after('is_rest_day');
            }
        });
    }

    public function down(): void
    {
        Schema::table('shift_rosters', function (Blueprint $table) {
            if (Schema::hasColumn('shift_rosters', 'duty_tag')) {
                $table->dropColumn('duty_tag');
            }
            if (Schema::hasColumn('shift_rosters', 'break_start')) {
                $table->dropColumn('break_start');
            }
        });
    }
};
