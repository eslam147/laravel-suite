<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suite_treasuries', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->enum('type', ['cashbox', 'bank'])->default('cashbox');
            $table->foreignId('account_id')->constrained('suite_accounts')->restrictOnDelete();
            $table->decimal('current_balance', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('suite_treasury_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('treasury_id')->constrained('suite_treasuries')->cascadeOnDelete();
            $table->enum('type', ['in', 'out', 'transfer']);
            $table->decimal('amount', 15, 2);
            $table->date('transaction_date');
            $table->string('description');
            $table->nullableMorphs('reference');
            $table->foreignId('journal_entry_id')->nullable()->constrained('suite_journal_entries')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('suite_warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('location')->nullable();
            $table->foreignId('account_id')->constrained('suite_accounts')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('suite_inventory_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('suite_warehouses')->cascadeOnDelete();
            $table->string('sku');
            $table->string('name');
            $table->decimal('quantity', 15, 2)->default(0);
            $table->decimal('damaged_quantity', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->timestamps();

            $table->unique(['warehouse_id', 'sku']);
        });

        Schema::create('suite_inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('suite_inventory_items')->cascadeOnDelete();
            $table->enum('type', ['in', 'out', 'damage', 'adjustment']);
            $table->decimal('quantity', 15, 2);
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->date('movement_date');
            $table->string('reason')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('suite_journal_entries')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('suite_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('suite_accounts')->cascadeOnDelete();
            $table->string('name');
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('allocated_amount', 15, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suite_budgets');
        Schema::dropIfExists('suite_inventory_movements');
        Schema::dropIfExists('suite_inventory_items');
        Schema::dropIfExists('suite_warehouses');
        Schema::dropIfExists('suite_treasury_transactions');
        Schema::dropIfExists('suite_treasuries');
    }
};
