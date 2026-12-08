<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('momo_payment_submissions', function (Blueprint $table) {
            $table->string('momo_transaction_id', 64)->nullable()->after('amount');
            $table->unique('momo_transaction_id');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE momo_payment_submissions MODIFY receipt_path VARCHAR(255) NULL');
        }
    }

    public function down(): void
    {
        Schema::table('momo_payment_submissions', function (Blueprint $table) {
            $table->dropUnique(['momo_transaction_id']);
            $table->dropColumn('momo_transaction_id');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE momo_payment_submissions MODIFY receipt_path VARCHAR(255) NOT NULL');
        }
    }
};