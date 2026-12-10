<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('positions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 120)->unique();
            $table->string('department', 120)->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Seed standard clinic & wholesale positions so the library is immediately usable.
        $now = now();
        $defaults = [
            ['code' => 'POS-001', 'name' => 'Lead Optometrist', 'department' => 'OPERATIONS (GT)'],
            ['code' => 'POS-002', 'name' => 'Consultant Optometrist', 'department' => 'OPERATIONS (GT)'],
            ['code' => 'POS-003', 'name' => 'Optical Technician & Edger', 'department' => 'OPERATIONS (GT)'],
            ['code' => 'POS-004', 'name' => 'Branch Manager', 'department' => 'OPERATIONS (GT)'],
            ['code' => 'POS-005', 'name' => 'Senior Optical Stylist', 'department' => 'OPERATIONS (GT)'],
            ['code' => 'POS-006', 'name' => 'Sales Associate & Dispenser', 'department' => 'OPERATIONS (GT)'],
            ['code' => 'POS-007', 'name' => 'Front Desk Receptionist', 'department' => 'OPERATIONS (GT)'],
            ['code' => 'POS-008', 'name' => 'Finance & Accounting Officer', 'department' => 'HUMAN RESOURCES'],
            ['code' => 'POS-009', 'name' => 'Inventory & Billing Clerk', 'department' => 'WAREHOUSE (GT)'],
        ];

        foreach ($defaults as $row) {
            DB::table('positions')->insert([
                ...$row,
                'description' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('positions');
    }
};
