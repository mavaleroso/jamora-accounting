<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aligns payroll schema with actual company payroll sheets:
 *  - Restores employee department for department-grouped payroll sheets.
 *  - Adds is_timekeeping_exempt for owners / executives who do not punch DTR.
 *  - Adds SSS MPF (WISP) employee and employer columns on payslips.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (! Schema::hasColumn('employees', 'department')) {
                $table->string('department', 120)->nullable()->after('position');
            }
            if (! Schema::hasColumn('employees', 'is_timekeeping_exempt')) {
                $table->boolean('is_timekeeping_exempt')->default(false)->after('is_active');
            }
        });

        Schema::table('payslips', function (Blueprint $table) {
            if (! Schema::hasColumn('payslips', 'sss_mpf')) {
                $table->decimal('sss_mpf', 18, 2)->default(0)->after('sss');
            }
            if (! Schema::hasColumn('payslips', 'sss_mpf_er')) {
                $table->decimal('sss_mpf_er', 18, 2)->default(0)->after('sss_er');
            }
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropColumn(['sss_mpf', 'sss_mpf_er']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['department', 'is_timekeeping_exempt']);
        });
    }
};
