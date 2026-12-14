<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A supplier payment can name the ledger it was paid from (a second bank account such as
 * Prime Bank USD, or a loan when a lender paid the supplier for us). Empty = the account
 * mapped to its payment method, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('supplier_payments', 'paid_from_account_id')) {
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->uuid('paid_from_account_id')->nullable()->after('payment_method');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('supplier_payments', 'paid_from_account_id')) {
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->dropColumn('paid_from_account_id');
            });
        }
    }
};
