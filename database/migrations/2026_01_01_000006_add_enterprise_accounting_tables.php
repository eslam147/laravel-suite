<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suite_invoices', function (Blueprint $table) {
            $table->enum('invoice_type', ['sale', 'purchase'])
                ->default('sale')
                ->after('invoice_number');
            $table->unsignedBigInteger('created_by')->nullable()->after('notes');
        });

        Schema::table('suite_journal_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable()->after('status');
        });

        Schema::table('suite_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable()->after('journal_entry_id');
        });

        Schema::create('suite_fiscal_periods', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('starts_at');
            $table->date('ends_at');
            $table->boolean('is_closed')->default(false);
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();
        });

        Schema::create('suite_invoice_returns', function (Blueprint $table) {
            $table->id();
            $table->string('return_number')->unique();
            $table->foreignId('invoice_id')->constrained('suite_invoices')->cascadeOnDelete();
            $table->enum('type', ['sale_return', 'purchase_return']);
            $table->decimal('total', 15, 2);
            $table->date('return_date');
            $table->string('reason')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('suite_journal_entries')->nullOnDelete();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suite_invoice_returns');
        Schema::dropIfExists('suite_fiscal_periods');

        Schema::table('suite_payments', function (Blueprint $table) {
            $table->dropColumn('created_by');
        });

        Schema::table('suite_journal_entries', function (Blueprint $table) {
            $table->dropColumn('created_by');
        });

        Schema::table('suite_invoices', function (Blueprint $table) {
            $table->dropColumn(['invoice_type', 'created_by']);
        });
    }
};
