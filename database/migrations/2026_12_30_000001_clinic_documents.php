<?php

use App\Enums\PermissionEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        foreach (PermissionEnum::cases() as $permission) {
            if (str_starts_with($permission->value, 'clinic.')) {
                Permission::findOrCreate($permission->value, 'web');
            }
        }
        Schema::table('invoices', fn (Blueprint $t) => $t->unsignedInteger('clinic_revision')->nullable());
        Schema::create('clinic_reviews', function (Blueprint $t) {
            $t->unsignedBigInteger('order_id')->primary();
            $t->string('status');
            $t->json('payload');
            $t->timestamp('created_at');
        });
        Schema::create('clinic_billing_lock', fn (Blueprint $t) => $t->integer('id')->primary());
        DB::table('clinic_billing_lock')->insert(['id' => 1]);
        Schema::create('clinic_documents', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->string('clinic')->index();
            $t->string('slip');
            $t->unsignedBigInteger('order_id')->unique();
            $t->unsignedInteger('revision')->default(0);
            $t->unsignedInteger('balance_revision')->default(0);
            $t->bigInteger('total_cents')->default(0);
            $t->bigInteger('posted_cents')->default(0);
            $t->bigInteger('settled_cents')->default(0);
            $t->boolean('dirty')->default(false);
            $t->timestamps();
        });
        Schema::create('clinic_inbox', function (Blueprint $t) {
            $t->unsignedBigInteger('cursor')->primary();
            $t->uuid('uuid')->unique();
            $t->uuid('transfer');
            $t->unsignedInteger('revision');
            $t->unique(['transfer', 'revision']);
            $t->json('payload');
            $t->string('status')->default('review');
            $t->unsignedBigInteger('jam_approval')->nullable();
            $t->unsignedBigInteger('clinic_approval')->nullable();
            $t->boolean('dirty')->default(true);
            $t->timestamps();
        });
        Schema::create('clinic_postings', function (Blueprint $t) {
            $t->id();
            $t->string('reference')->unique();
            $t->string('kind');
            $t->string('clinic');
            $t->unsignedBigInteger('jam_entry')->unique();
            $t->unsignedBigInteger('clinic_entry')->unique();
            $t->json('allocations');
            $t->json('banks')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('invoices')->whereNotNull('clinic_revision')->exists() || DB::table('clinic_documents')->exists() || DB::table('clinic_reviews')->exists()) {
            throw new RuntimeException('Preserve transfer history.');
        }
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('clinic_revision'));
        foreach (['clinic_reviews', 'clinic_billing_lock', 'clinic_postings', 'clinic_inbox', 'clinic_documents'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
