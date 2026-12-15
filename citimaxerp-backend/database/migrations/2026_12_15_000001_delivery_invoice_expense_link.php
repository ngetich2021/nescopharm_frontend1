<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A delivery invoice paid from Petty Cash is paid by an expense (Expenses page, DR Transport / CR Petty
 * Cash). expense_id names that expense; the invoice then posts nothing itself, so the delivery is one
 * Transport cost, not two.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('delivery_invoices', 'expense_id')) {
            Schema::table('delivery_invoices', function (Blueprint $table) {
                $table->uuid('expense_id')->nullable()->after('supplier_payment_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('delivery_invoices', 'expense_id')) {
            Schema::table('delivery_invoices', function (Blueprint $table) {
                $table->dropColumn('expense_id');
            });
        }
    }
};
