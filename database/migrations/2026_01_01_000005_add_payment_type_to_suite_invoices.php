<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suite_invoices', function (Blueprint $table) {
            $table->enum('payment_type', ['cash', 'credit', 'mixed'])
                ->default('credit')
                ->after('invoice_number');
        });
    }

    public function down(): void
    {
        Schema::table('suite_invoices', function (Blueprint $table) {
            $table->dropColumn('payment_type');
        });
    }
};
