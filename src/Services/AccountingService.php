<?php

namespace LaravelSuite\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LaravelSuite\Models\Account;
use LaravelSuite\Models\Budget;
use LaravelSuite\Models\FiscalPeriod;
use LaravelSuite\Models\InventoryItem;
use LaravelSuite\Models\InventoryMovement;
use LaravelSuite\Models\Invoice;
use LaravelSuite\Models\InvoiceReturn;
use LaravelSuite\Models\JournalEntry;
use LaravelSuite\Models\Payment;
use LaravelSuite\Models\Treasury;
use LaravelSuite\Models\TreasuryTransaction;
use LaravelSuite\Models\Warehouse;

/**
 * خدمة المحاسبة الشاملة بنظام القيد المزدوج (Double-Entry Accounting Service).
 *
 * توفر إدارة كاملة لـ:
 * - شجرة الحسابات والقيود اليومية وعكس القيود
 * - الفواتير والتحصيلات والمصروفات
 * - الخزائن والبنوك والتحويلات بينها
 * - المخازن وحركة الصرف والتوريد والمخزون التالف
 * - كشوف الحسابات، ميزان المراجعة، قائمة الدخل، الميزانية العمومية، والميزانيات التقديرية
 * - إقفال الفترات المالية
 */
class AccountingService
{
    /**
     * تهيئة شجرة الحسابات الافتراضية (تُنفّذ بأمان دون تكرار).
     *
     * @return array<string, Account> مصفوفة الحسابات مفهرسة برمز الحساب
     */
    public function seedDefaultChartOfAccounts(): array
    {
        $defaults = [
            ['code' => '1000', 'name' => 'النقدية والبنوك', 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => '1100', 'name' => 'العملاء والذمم المدينة', 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => '1200', 'name' => 'المخزون السلعي', 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => '2000', 'name' => 'الموردون والذمم الدائنة', 'type' => 'liability', 'normal_balance' => 'credit'],
            ['code' => '2100', 'name' => 'ضريبة القيمة المضافة المستحقة', 'type' => 'liability', 'normal_balance' => 'credit'],
            ['code' => '3000', 'name' => 'رأس المال والأرباح المحتجزة', 'type' => 'equity', 'normal_balance' => 'credit'],
            ['code' => '4000', 'name' => 'الإيرادات', 'type' => 'revenue', 'normal_balance' => 'credit'],
            ['code' => '4100', 'name' => 'مردودات المبيعات', 'type' => 'revenue', 'normal_balance' => 'debit'],
            ['code' => '5000', 'name' => 'المصروفات التشغيلية', 'type' => 'expense', 'normal_balance' => 'debit'],
            ['code' => '5100', 'name' => 'خسائر المخزون التالف', 'type' => 'expense', 'normal_balance' => 'debit'],
            ['code' => '5200', 'name' => 'تكلفة البضاعة المباعة', 'type' => 'expense', 'normal_balance' => 'debit'],
        ];

        $accounts = [];
        foreach ($defaults as $item) {
            $accounts[$item['code']] = Account::query()->updateOrCreate(
                ['code' => $item['code']],
                $item,
            );
        }

        return $accounts;
    }

    /**
     * إنشاء حساب جديد في شجرة الحسابات.
     *
     * @param  array{code: string, name: string, type: string, normal_balance?: string, parent_id?: int|null, is_active?: bool}  $data
     */
    public function createAccount(array $data): Account
    {
        return Account::query()->create([
            'code' => $data['code'],
            'name' => $data['name'],
            'type' => $data['type'],
            'normal_balance' => $data['normal_balance'] ?? $this->defaultNormalBalance($data['type']),
            'parent_id' => $data['parent_id'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /**
     * تسجيل قيد يومية متوازن (مجموع المدين = مجموع الدائن > 0).
     *
     * @param  array{
     *     entry_number?: string,
     *     entry_date?: string,
     *     description: string,
     *     status?: string,
     *     reference_type?: string|null,
     *     reference_id?: int|null,
     *     lines: list<array{account_id: int, debit?: float|int, credit?: float|int, memo?: string|null}>
     * }  $data
     *
     * @throws InvalidArgumentException إذا كان عدد السطور أقل من 2 أو القيد غير متوازن
     */
    public function recordJournalEntry(array $data): JournalEntry
    {
        $lines = $data['lines'] ?? [];
        if (count($lines) < 2) {
            throw new InvalidArgumentException('يجب أن يحتوي القيد المحاسبي على سطرين على الأقل (مدين ودائن).');
        }

        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($lines as $line) {
            $totalDebit += (float) ($line['debit'] ?? 0);
            $totalCredit += (float) ($line['credit'] ?? 0);
        }

        if ($totalDebit <= 0 || abs($totalDebit - $totalCredit) > 0.009) {
            throw new InvalidArgumentException('يجب أن يتساوى إجمالي المدين مع إجمالي الدائن وأن يكون أكبر من الصفر.');
        }

        $entryDate = $data['entry_date'] ?? now()->toDateString();
        $isClosedPeriod = FiscalPeriod::query()
            ->where('is_closed', true)
            ->whereDate('starts_at', '<=', $entryDate)
            ->whereDate('ends_at', '>=', $entryDate)
            ->exists();

        if ($isClosedPeriod && empty($data['allow_closed_period'])) {
            throw new InvalidArgumentException('لا يمكن تسجيل أو تعديل قيود في فترة مالية مقفلة.');
        }

        return DB::transaction(function () use ($data, $lines, $entryDate): JournalEntry {
            $entry = JournalEntry::query()->create([
                'entry_number' => $data['entry_number'] ?? 'JE-'.Str::upper(Str::random(8)),
                'entry_date' => $entryDate,
                'reference_type' => $data['reference_type'] ?? null,
                'reference_id' => $data['reference_id'] ?? null,
                'description' => $data['description'],
                'status' => $data['status'] ?? 'posted',
                'created_by' => $data['created_by'] ?? auth()->id(),
            ]);

            foreach ($lines as $line) {
                $entry->lines()->create([
                    'account_id' => $line['account_id'],
                    'debit' => (float) ($line['debit'] ?? 0),
                    'credit' => (float) ($line['credit'] ?? 0),
                    'memo' => $line['memo'] ?? null,
                ]);
            }

            return $entry->load('lines.account');
        });
    }

    /**
     * إلغاء قيد يومية مرحّل (تغيير حالته إلى void لاستبعاده من الأرصدة والتقارير مع بقائه في سجل المراجعة).
     *
     * @throws InvalidArgumentException إذا كان القيد ملغى مسبقاً
     */
    public function voidJournalEntry(JournalEntry $entry, string $reason = 'إلغاء قيد'): JournalEntry
    {
        if ($entry->status === 'void') {
            throw new InvalidArgumentException('هذا القيد ملغى بالفعل.');
        }

        $entry->update([
            'status' => 'void',
            'description' => "{$entry->description} (ملغى: {$reason})",
        ]);

        return $entry->fresh('lines.account');
    }

    /**
     * إنشاء فاتورة بأنواعها الثلاثة:
     * - 'credit' (آجل): كامل المبلغ على حساب العملاء
     * - 'cash' (كاش): تحصيل كامل المبلغ نقداً فوراً
     * - 'mixed' (متنوع / دفع جزئي): تحصيل جزء نقداً والباقي آجل
     *
     * @throws InvalidArgumentException إذا كانت الفاتورة بدون بنود أو مبلغ الدفع الجزئي غير صالح
     */
    public function createInvoice(array $data): Invoice
    {
        $items = $data['items'] ?? [];
        if (count($items) === 0) {
            throw new InvalidArgumentException('يجب أن تحتوي الفاتورة على بند واحد على الأقل.');
        }

        $paymentType = $data['payment_type'] ?? 'credit';
        if (! in_array($paymentType, ['cash', 'credit', 'mixed'], true)) {
            throw new InvalidArgumentException('نوع الفاتورة يجب أن يكون cash أو credit أو mixed.');
        }

        return DB::transaction(function () use ($data, $items, $paymentType): Invoice {
            $subtotal = 0.0;
            $preparedItems = [];

            foreach ($items as $item) {
                $qty = (float) ($item['quantity'] ?? 1);
                $price = (float) ($item['unit_price'] ?? 0);
                $lineTotal = round($qty * $price, 2);
                $subtotal += $lineTotal;

                $preparedItems[] = [
                    'description' => $item['description'],
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'total' => $lineTotal,
                ];
            }

            $tax = (float) ($data['tax_amount'] ?? 0);
            $discount = (float) ($data['discount_amount'] ?? 0);
            $total = max(0.0, round($subtotal + $tax - $discount, 2));

            $initialPaid = (float) ($data['paid_amount'] ?? 0);
            if ($paymentType === 'mixed' && ($initialPaid <= 0 || $initialPaid >= $total)) {
                throw new InvalidArgumentException('في الفاتورة المتنوعة يجب أن يكون المبلغ المدفوع أكبر من 0 وأقل من الإجمالي.');
            }

            $billable = $data['billable'] ?? null;

            $invoiceType = $data['invoice_type'] ?? 'sale';

            $invoice = Invoice::query()->create([
                'invoice_number' => $data['invoice_number'] ?? ($invoiceType === 'purchase' ? 'BILL-' : 'INV-').Str::upper(Str::random(8)),
                'invoice_type' => $invoiceType,
                'payment_type' => $paymentType,
                'billable_type' => $billable ? $billable->getMorphClass() : ($data['billable_type'] ?? null),
                'billable_id' => $billable ? $billable->getKey() : ($data['billable_id'] ?? null),
                'issue_date' => $data['issue_date'] ?? now()->toDateString(),
                'due_date' => $data['due_date'] ?? null,
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'discount_amount' => $discount,
                'total' => $total,
                'paid_amount' => 0,
                'status' => $data['status'] ?? 'issued',
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            foreach ($preparedItems as $item) {
                $invoice->items()->create($item);
            }

            $this->postInvoiceJournalEntry($invoice);

            if ($paymentType === 'cash' && $total > 0) {
                $this->recordPayment($invoice, $total, [
                    'payment_date' => $invoice->issue_date->toDateString(),
                    'method' => 'cash',
                ]);
            } elseif ($paymentType === 'mixed' && $initialPaid > 0) {
                $this->recordPayment($invoice, $initialPaid, [
                    'payment_date' => $invoice->issue_date->toDateString(),
                    'method' => 'cash',
                ]);
            }

            return $invoice->fresh('items');
        });
    }

    /**
     * تعديل فاتورة قائمة وإعادة احتساب بنودها وقيدها المحاسبي.
     *
     * @throws InvalidArgumentException إذا كانت البنود فارغة أو كان المدفوع مسبقاً أكبر من الإجمالي الجديد
     */
    public function updateInvoice(Invoice $invoice, array $data): Invoice
    {
        $items = $data['items'] ?? [];
        if (count($items) === 0) {
            throw new InvalidArgumentException('يجب أن تحتوي الفاتورة على بند واحد على الأقل.');
        }

        return DB::transaction(function () use ($invoice, $data, $items): Invoice {
            $subtotal = 0.0;
            $preparedItems = [];

            foreach ($items as $item) {
                $qty = (float) ($item['quantity'] ?? 1);
                $price = (float) ($item['unit_price'] ?? 0);
                $lineTotal = round($qty * $price, 2);
                $subtotal += $lineTotal;

                $preparedItems[] = [
                    'description' => $item['description'],
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'total' => $lineTotal,
                ];
            }

            $tax = (float) ($data['tax_amount'] ?? $invoice->tax_amount);
            $discount = (float) ($data['discount_amount'] ?? $invoice->discount_amount);
            $total = max(0.0, round($subtotal + $tax - $discount, 2));

            $paidAmount = (float) $invoice->paid_amount;
            if ($paidAmount > $total) {
                throw new InvalidArgumentException('لا يمكن أن يكون إجمالي الفاتورة أقل من المبلغ المدفوع مسبقاً.');
            }

            // عكس قيد الاستحقاق السابق قبل تسجيل القيد المعدل
            JournalEntry::query()
                ->where('reference_type', $invoice->getMorphClass())
                ->where('reference_id', $invoice->getKey())
                ->where('status', 'posted')
                ->where('description', 'like', 'فاتورة رقم %')
                ->get()
                ->each(fn (JournalEntry $entry) => $this->voidJournalEntry($entry, 'تعديل الفاتورة'));

            $invoice->items()->delete();
            foreach ($preparedItems as $item) {
                $invoice->items()->create($item);
            }

            $newStatus = $paidAmount >= $total && $total > 0
                ? 'paid'
                : ($paidAmount > 0 ? 'partial' : 'issued');

            $invoice->update([
                'payment_type' => $data['payment_type'] ?? $invoice->payment_type,
                'due_date' => $data['due_date'] ?? $invoice->due_date,
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'discount_amount' => $discount,
                'total' => $total,
                'status' => $newStatus,
                'notes' => $data['notes'] ?? $invoice->notes,
            ]);

            $this->postInvoiceJournalEntry($invoice->fresh());

            return $invoice->fresh('items');
        });
    }

    /**
     * حذف فاتورة مع عكس جميع القيود المحاسبية المرتبطة بها للحفاظ على توازن الدفاتر.
     */
    public function deleteInvoice(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice): void {
            JournalEntry::query()
                ->where('reference_type', $invoice->getMorphClass())
                ->where('reference_id', $invoice->getKey())
                ->where('status', 'posted')
                ->get()
                ->each(fn (JournalEntry $entry) => $this->voidJournalEntry($entry, "حذف الفاتورة {$invoice->invoice_number}"));

            $invoice->payments()->delete();
            $invoice->items()->delete();
            $invoice->delete();
        });
    }

    /**
     * تسجيل دفعة تحصيل على فاتورة وترحيل قيد النقدية/العملاء تلقائياً.
     *
     * @throws InvalidArgumentException إذا كان مبلغ السداد أقل من أو يساوي صفر
     */
    public function recordPayment(Invoice $invoice, float $amount, array $options = []): Payment
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('يجب أن يكون مبلغ الدفع أكبر من الصفر.');
        }

        return DB::transaction(function () use ($invoice, $amount, $options): Payment {
            $journalEntry = $this->postPaymentJournalEntry($invoice, $amount, $options);

            $payment = Payment::query()->create([
                'payment_number' => $options['payment_number'] ?? 'PAY-'.Str::upper(Str::random(8)),
                'invoice_id' => $invoice->id,
                'amount' => $amount,
                'payment_date' => $options['payment_date'] ?? now()->toDateString(),
                'method' => $options['method'] ?? 'cash',
                'reference' => $options['reference'] ?? null,
                'journal_entry_id' => $journalEntry?->id,
                'created_by' => auth()->id(),
            ]);

            $newPaid = round((float) $invoice->paid_amount + $amount, 2);
            $newStatus = $newPaid >= (float) $invoice->total ? 'paid' : 'partial';

            $invoice->update([
                'paid_amount' => $newPaid,
                'status' => $newStatus,
            ]);

            return $payment;
        });
    }

    /**
     * إنشاء فاتورة مشتريات للموردين (آجل / كاش / متنوع) مع فصل الضريبة وترحيل القيد.
     */
    public function createPurchaseBill(array $data): Invoice
    {
        return $this->createInvoice([
            ...$data,
            'invoice_type' => 'purchase',
        ]);
    }

    /**
     * سداد دفعة إجمالية أو جزئية لعميل أو مورد وتوزيعها تلقائياً على الفواتير المستحقة (الأقدم أولاً).
     *
     * @param  string  $invoiceType  'sale' لتحصيل من عميل، 'purchase' لسداد لمورد
     * @return list<Payment>
     */
    public function settlePartyPayments(
        Model $party,
        string $invoiceType,
        float $amount,
        array $options = [],
    ): array {
        if ($amount <= 0) {
            throw new InvalidArgumentException('يجب أن يكون مبلغ السداد أكبر من الصفر.');
        }

        return DB::transaction(function () use ($party, $invoiceType, $amount, $options): array {
            $openInvoices = Invoice::query()
                ->where('invoice_type', $invoiceType)
                ->where('billable_type', $party->getMorphClass())
                ->where('billable_id', $party->getKey())
                ->whereIn('status', ['issued', 'partial', 'overdue'])
                ->orderBy('issue_date')
                ->orderBy('id')
                ->get();

            $remainingToApply = $amount;
            $payments = [];

            foreach ($openInvoices as $invoice) {
                if ($remainingToApply <= 0) {
                    break;
                }

                $due = $invoice->remainingBalance();
                if ($due <= 0) {
                    continue;
                }

                $payNow = min($due, $remainingToApply);
                $payments[] = $this->recordPayment($invoice, $payNow, $options);
                $remainingToApply = round($remainingToApply - $payNow, 2);
            }

            return $payments;
        });
    }

    /**
     * تسجيل مرتجع مبيعات أو مشتريات (إشعار دائن/مدين) مع إرجاع الكمية للمخزن اختيارياً.
     */
    public function recordInvoiceReturn(
        Invoice $invoice,
        float $amount,
        string $reason = 'مرتجع فاتورة',
        ?InventoryItem $item = null,
        float $returnQuantity = 0,
    ): InvoiceReturn {
        if ($amount <= 0 || $amount > (float) $invoice->total) {
            throw new InvalidArgumentException('قيمة المرتجع غير صالحة.');
        }

        return DB::transaction(function () use ($invoice, $amount, $reason, $item, $returnQuantity): InvoiceReturn {
            $isSale = $invoice->invoice_type === 'sale';
            $returnType = $isSale ? 'sale_return' : 'purchase_return';

            if ($isSale) {
                $debitAcc = Account::query()->where('code', '4100')->first()
                    ?? Account::query()->where('code', '4000')->firstOrFail();
                $creditAcc = Account::query()->where('code', '1100')->firstOrFail();
            } else {
                $debitAcc = Account::query()->where('code', '2000')->firstOrFail();
                $creditAcc = Account::query()->where('code', '1200')->first()
                    ?? Account::query()->where('code', '5000')->firstOrFail();
            }

            $entry = $this->recordJournalEntry([
                'description' => "مرتجع {$invoice->invoice_number}: {$reason}",
                'reference_type' => $invoice->getMorphClass(),
                'reference_id' => $invoice->getKey(),
                'lines' => [
                    ['account_id' => $debitAcc->id, 'debit' => $amount, 'credit' => 0],
                    ['account_id' => $creditAcc->id, 'debit' => 0, 'credit' => $amount],
                ],
            ]);

            if ($item && $returnQuantity > 0) {
                $delta = $isSale ? $returnQuantity : -$returnQuantity;
                $item->update([
                    'quantity' => max(0.0, round((float) $item->quantity + $delta, 2)),
                ]);
            }

            return InvoiceReturn::query()->create([
                'return_number' => 'RET-'.Str::upper(Str::random(8)),
                'invoice_id' => $invoice->id,
                'type' => $returnType,
                'total' => $amount,
                'return_date' => now()->toDateString(),
                'reason' => $reason,
                'journal_entry_id' => $entry->id,
                'created_by' => auth()->id(),
            ]);
        });
    }

    /**
     * تسجيل أرصدة أول المدة للحسابات (تتوازن تلقائياً مع حساب رأس المال 3000).
     *
     * @param  list<array{account_id: int, balance: float}>  $entries
     */
    public function recordOpeningBalances(array $entries, ?string $date = null): JournalEntry
    {
        $equity = Account::query()->where('code', '3000')->firstOrFail();
        $lines = [];
        $netEquityOffset = 0.0;

        foreach ($entries as $row) {
            $acc = Account::query()->findOrFail($row['account_id']);
            $bal = (float) $row['balance'];
            if ($bal == 0.0) {
                continue;
            }

            if ($acc->normal_balance === 'debit') {
                $lines[] = ['account_id' => $acc->id, 'debit' => $bal, 'credit' => 0];
                $netEquityOffset += $bal;
            } else {
                $lines[] = ['account_id' => $acc->id, 'debit' => 0, 'credit' => $bal];
                $netEquityOffset -= $bal;
            }
        }

        if ($netEquityOffset > 0) {
            $lines[] = ['account_id' => $equity->id, 'debit' => 0, 'credit' => round($netEquityOffset, 2)];
        } elseif ($netEquityOffset < 0) {
            $lines[] = ['account_id' => $equity->id, 'debit' => round(abs($netEquityOffset), 2), 'credit' => 0];
        }

        return $this->recordJournalEntry([
            'entry_date' => $date ?? now()->toDateString(),
            'description' => 'قيد أرصدة أول المدة',
            'lines' => $lines,
        ]);
    }

    /**
     * تقرير أعمار الديون والمتأخرات (Aging Report) للعملاء أو الموردين.
     *
     * @return array{current: float, days_1_30: float, days_31_60: float, days_61_90: float, over_90: float, total: float}
     */
    public function agingReport(string $invoiceType = 'sale'): array
    {
        $buckets = [
            'current' => 0.0,
            'days_1_30' => 0.0,
            'days_31_60' => 0.0,
            'days_61_90' => 0.0,
            'over_90' => 0.0,
            'total' => 0.0,
        ];

        $invoices = Invoice::query()
            ->where('invoice_type', $invoiceType)
            ->whereIn('status', ['issued', 'partial', 'overdue'])
            ->get();

        foreach ($invoices as $inv) {
            $due = $inv->remainingBalance();
            if ($due <= 0) {
                continue;
            }

            $buckets['total'] += $due;
            $dueDate = $inv->due_date ?? $inv->issue_date;
            $daysOverdue = (int) $dueDate->diffInDays(now(), false);

            if ($daysOverdue <= 0) {
                $buckets['current'] += $due;
            } elseif ($daysOverdue <= 30) {
                $buckets['days_1_30'] += $due;
            } elseif ($daysOverdue <= 60) {
                $buckets['days_31_60'] += $due;
            } elseif ($daysOverdue <= 90) {
                $buckets['days_61_90'] += $due;
            } else {
                $buckets['over_90'] += $due;
            }
        }

        return array_map(fn (float $v): float => round($v, 2), $buckets);
    }

    /**
     * تسجيل مصروف تشغيلي سريع (من خزينة محددة أو حساب النقدية الافتراضي).
     *
     * @throws InvalidArgumentException إذا كان المبلغ <= 0
     */
    public function recordExpense(
        float $amount,
        string $description,
        ?Account $expenseAccount = null,
        ?Treasury $treasury = null,
    ): JournalEntry {
        if ($amount <= 0) {
            throw new InvalidArgumentException('يجب أن يكون مبلغ المصروف أكبر من الصفر.');
        }

        $expenseAcc = $expenseAccount ?? Account::query()->where('code', config('suite.accounting.default_expense_account_code', '5000'))->firstOrFail();

        if ($treasury) {
            $tx = $this->recordTreasuryTransaction($treasury, 'out', $amount, $description, $expenseAcc);

            return $tx->journalEntry;
        }

        $cashAcc = Account::query()->where('code', config('suite.accounting.default_cash_account_code', '1000'))->firstOrFail();

        return $this->recordJournalEntry([
            'description' => "مصروف: {$description}",
            'lines' => [
                ['account_id' => $expenseAcc->id, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $cashAcc->id, 'debit' => 0, 'credit' => $amount],
            ],
        ]);
    }

    /**
     * ميزان المراجعة لجميع الحسابات (Trial Balance).
     *
     * @return list<array{code: string, name: string, type: string, debit: float, credit: float, balance: float}>
     */
    public function trialBalance(): array
    {
        return Account::query()
            ->orderBy('code')
            ->get()
            ->map(function (Account $account): array {
                $totals = $account->journalLines()
                    ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
                    ->selectRaw('COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')
                    ->first();

                return [
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'debit' => (float) ($totals?->debit ?? 0),
                    'credit' => (float) ($totals?->credit ?? 0),
                    'balance' => $account->balance(),
                ];
            })
            ->all();
    }

    /**
     * قائمة الدخل لفترة محددة أو شاملة (Income Statement).
     *
     * @return array{revenue: float, expenses: float, net_income: float}
     */
    public function incomeStatement(?string $from = null, ?string $to = null): array
    {
        $revenue = $this->sumAccountsByType('revenue', $from, $to);
        $expenses = $this->sumAccountsByType('expense', $from, $to);

        return [
            'revenue' => $revenue,
            'expenses' => $expenses,
            'net_income' => round($revenue - $expenses, 2),
        ];
    }

    /**
     * الميزانية العمومية (Balance Sheet).
     *
     * @return array{assets: float, liabilities: float, equity: float}
     */
    public function balanceSheet(): array
    {
        return [
            'assets' => $this->sumAccountsByType('asset'),
            'liabilities' => $this->sumAccountsByType('liability'),
            'equity' => $this->sumAccountsByType('equity'),
        ];
    }

    /**
     * إقفال الفترة المالية بترحيل صافي الربح/الخسارة إلى حساب حقوق الملكية.
     */
    public function closeFiscalPeriod(string $from, string $to, ?Account $equityAccount = null): ?JournalEntry
    {
        $income = $this->incomeStatement($from, $to);
        $netIncome = $income['net_income'];
        $closingEntry = null;

        if (abs($netIncome) >= 0.01) {
            $equity = $equityAccount ?? Account::query()->where('code', '3000')->firstOrFail();
            $revenueAcc = Account::query()->where('code', config('suite.accounting.default_revenue_account_code', '4000'))->firstOrFail();
            $expenseAcc = Account::query()->where('code', config('suite.accounting.default_expense_account_code', '5000'))->firstOrFail();

            $lines = [];
            if ($income['revenue'] > 0) {
                $lines[] = ['account_id' => $revenueAcc->id, 'debit' => $income['revenue'], 'credit' => 0];
            }
            if ($income['expenses'] > 0) {
                $lines[] = ['account_id' => $expenseAcc->id, 'debit' => 0, 'credit' => $income['expenses']];
            }

            if ($netIncome > 0) {
                $lines[] = ['account_id' => $equity->id, 'debit' => 0, 'credit' => $netIncome];
            } else {
                $lines[] = ['account_id' => $equity->id, 'debit' => abs($netIncome), 'credit' => 0];
            }

            $closingEntry = $this->recordJournalEntry([
                'entry_date' => $to,
                'description' => "قيد إقفال الفترة المالية ({$from} إلى {$to})",
                'lines' => $lines,
                'allow_closed_period' => true,
            ]);
        }

        FiscalPeriod::query()->updateOrCreate(
            ['starts_at' => $from, 'ends_at' => $to],
            [
                'name' => "فترة {$from} - {$to}",
                'is_closed' => true,
                'closed_at' => now(),
                'closed_by' => auth()->id(),
            ],
        );

        return $closingEntry;
    }

    /**
     * كشف حساب تفصيلي لحساب محدد مع الرصيد الافتتاحي والرصيد التراكمي لكل حركة.
     *
     * @return array{
     *     account: array{id: int, code: string, name: string, type: string, normal_balance: string},
     *     opening_balance: float,
     *     closing_balance: float,
     *     lines: list<array{date: string, entry_number: string, description: string, debit: float, credit: float, running_balance: float}>
     * }
     */
    public function accountStatement(Account|int $account, ?string $from = null, ?string $to = null): array
    {
        $acc = $account instanceof Account ? $account : Account::query()->findOrFail($account);

        $openingBalance = 0.0;
        if ($from) {
            $prior = $acc->journalLines()
                ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted')->whereDate('entry_date', '<', $from))
                ->selectRaw('COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')
                ->first();
            $pDebit = (float) ($prior?->debit ?? 0);
            $pCredit = (float) ($prior?->credit ?? 0);
            $openingBalance = $acc->normal_balance === 'debit' ? ($pDebit - $pCredit) : ($pCredit - $pDebit);
        }

        $query = $acc->journalLines()
            ->with('journalEntry')
            ->whereHas('journalEntry', function ($q) use ($from, $to): void {
                $q->where('status', 'posted');
                if ($from) {
                    $q->whereDate('entry_date', '>=', $from);
                }
                if ($to) {
                    $q->whereDate('entry_date', '<=', $to);
                }
            })
            ->orderBy('id');

        $running = $openingBalance;
        $lines = [];

        foreach ($query->get() as $line) {
            $debit = (float) $line->debit;
            $credit = (float) $line->credit;
            $running += $acc->normal_balance === 'debit' ? ($debit - $credit) : ($credit - $debit);
            $running = round($running, 2);

            $lines[] = [
                'date' => $line->journalEntry->entry_date->toDateString(),
                'entry_number' => $line->journalEntry->entry_number,
                'description' => $line->memo ?: $line->journalEntry->description,
                'debit' => $debit,
                'credit' => $credit,
                'running_balance' => $running,
            ];
        }

        return [
            'account' => [
                'id' => $acc->id,
                'code' => $acc->code,
                'name' => $acc->name,
                'type' => $acc->type,
                'normal_balance' => $acc->normal_balance,
            ],
            'opening_balance' => round($openingBalance, 2),
            'closing_balance' => round($running, 2),
            'lines' => $lines,
        ];
    }

    /**
     * إنشاء خزينة نقدية أو حساب بنكي وربطه بحساب أصل في شجرة الحسابات.
     */
    public function createTreasury(array $data): Treasury
    {
        $accountId = $data['account_id'] ?? null;
        if (! $accountId) {
            $account = $this->createAccount([
                'code' => $data['account_code'] ?? '10'.Str::upper(Str::random(4)),
                'name' => "خزينة: {$data['name']}",
                'type' => 'asset',
                'normal_balance' => 'debit',
            ]);
            $accountId = $account->id;
        }

        return Treasury::query()->create([
            'code' => $data['code'],
            'name' => $data['name'],
            'type' => $data['type'] ?? 'cashbox',
            'account_id' => $accountId,
            'current_balance' => $data['opening_balance'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /**
     * تسجيل حركة إيداع ('in') أو صرف ('out') في الخزينة مع قيد محاسبي آلي.
     *
     * @throws InvalidArgumentException إذا كان الرصيد غير كافٍ عند الصرف
     */
    public function recordTreasuryTransaction(
        Treasury $treasury,
        string $type,
        float $amount,
        string $description,
        ?Account $contraAccount = null,
    ): TreasuryTransaction {
        if ($amount <= 0) {
            throw new InvalidArgumentException('يجب أن يكون مبلغ الحركة أكبر من الصفر.');
        }

        if ($type === 'out' && (float) $treasury->current_balance < $amount) {
            throw new InvalidArgumentException('رصيد الخزينة غير كافٍ لإتمام عملية الصرف.');
        }

        return DB::transaction(function () use ($treasury, $type, $amount, $description, $contraAccount): TreasuryTransaction {
            $contra = $contraAccount ?? Account::query()->where('code', $type === 'in' ? '4000' : '5000')->firstOrFail();

            $lines = $type === 'in'
                ? [
                    ['account_id' => $treasury->account_id, 'debit' => $amount, 'credit' => 0],
                    ['account_id' => $contra->id, 'debit' => 0, 'credit' => $amount],
                ]
                : [
                    ['account_id' => $contra->id, 'debit' => $amount, 'credit' => 0],
                    ['account_id' => $treasury->account_id, 'debit' => 0, 'credit' => $amount],
                ];

            $entry = $this->recordJournalEntry([
                'description' => $description,
                'reference_type' => $treasury->getMorphClass(),
                'reference_id' => $treasury->getKey(),
                'lines' => $lines,
            ]);

            $delta = $type === 'in' ? $amount : -$amount;
            $treasury->update([
                'current_balance' => round((float) $treasury->current_balance + $delta, 2),
            ]);

            return TreasuryTransaction::query()->create([
                'treasury_id' => $treasury->id,
                'type' => $type,
                'amount' => $amount,
                'transaction_date' => now()->toDateString(),
                'description' => $description,
                'journal_entry_id' => $entry->id,
            ]);
        });
    }

    /**
     * تحويل مبلغ مالي بين خزينتين أو بنكين مع إثبات القيد المحاسبي.
     *
     * @throws InvalidArgumentException إذا كان الرصيد في الخزينة المحوّل منها غير كافٍ
     */
    public function transferBetweenTreasuries(
        Treasury $from,
        Treasury $to,
        float $amount,
        string $description = 'تحويل بين الخزائن',
    ): void {
        if ($amount <= 0) {
            throw new InvalidArgumentException('يجب أن يكون مبلغ التحويل أكبر من الصفر.');
        }
        if ((float) $from->current_balance < $amount) {
            throw new InvalidArgumentException('الرصيد غير كافٍ في الخزينة المحوّل منها.');
        }

        DB::transaction(function () use ($from, $to, $amount, $description): void {
            $entry = $this->recordJournalEntry([
                'description' => $description,
                'lines' => [
                    ['account_id' => $to->account_id, 'debit' => $amount, 'credit' => 0],
                    ['account_id' => $from->account_id, 'debit' => 0, 'credit' => $amount],
                ],
            ]);

            $from->update(['current_balance' => round((float) $from->current_balance - $amount, 2)]);
            $to->update(['current_balance' => round((float) $to->current_balance + $amount, 2)]);

            TreasuryTransaction::query()->create([
                'treasury_id' => $from->id,
                'type' => 'transfer',
                'amount' => $amount,
                'transaction_date' => now()->toDateString(),
                'description' => "تحويل إلى {$to->name}: {$description}",
                'journal_entry_id' => $entry->id,
            ]);

            TreasuryTransaction::query()->create([
                'treasury_id' => $to->id,
                'type' => 'transfer',
                'amount' => $amount,
                'transaction_date' => now()->toDateString(),
                'description' => "تحويل من {$from->name}: {$description}",
                'journal_entry_id' => $entry->id,
            ]);
        });
    }

    /**
     * إنشاء مخزن وربطه بحساب مخزون في شجرة الحسابات.
     */
    public function createWarehouse(array $data): Warehouse
    {
        $accountId = $data['account_id'] ?? null;
        if (! $accountId) {
            $account = Account::query()->where('code', '1200')->first()
                ?? $this->createAccount([
                    'code' => $data['account_code'] ?? '12'.Str::upper(Str::random(4)),
                    'name' => "مخزن: {$data['name']}",
                    'type' => 'asset',
                    'normal_balance' => 'debit',
                ]);
            $accountId = $account->id;
        }

        return Warehouse::query()->create([
            'code' => $data['code'],
            'name' => $data['name'],
            'location' => $data['location'] ?? null,
            'account_id' => $accountId,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /**
     * توريد رصيد مخزني جديد إلى مخزن وإثبات قيد المخزون والموردين.
     */
    public function addInventoryStock(
        Warehouse $warehouse,
        string $sku,
        string $name,
        float $quantity,
        float $unitCost,
        ?Account $creditAccount = null,
    ): InventoryItem {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('يجب أن تكون الكمية الموردة أكبر من الصفر.');
        }

        return DB::transaction(function () use ($warehouse, $sku, $name, $quantity, $unitCost, $creditAccount): InventoryItem {
            $item = InventoryItem::query()->firstOrNew([
                'warehouse_id' => $warehouse->id,
                'sku' => $sku,
            ]);

            $item->name = $name;
            $item->quantity = round((float) ($item->quantity ?? 0) + $quantity, 2);
            $item->unit_cost = $unitCost;
            $item->save();

            $totalCost = round($quantity * $unitCost, 2);
            $contra = $creditAccount ?? Account::query()->where('code', '2000')->first();

            $entry = null;
            if ($totalCost > 0 && $contra) {
                $entry = $this->recordJournalEntry([
                    'description' => "توريد مخزون: {$name} ({$quantity} × {$unitCost})",
                    'reference_type' => $item->getMorphClass(),
                    'reference_id' => $item->getKey(),
                    'lines' => [
                        ['account_id' => $warehouse->account_id, 'debit' => $totalCost, 'credit' => 0],
                        ['account_id' => $contra->id, 'debit' => 0, 'credit' => $totalCost],
                    ],
                ]);
            }

            InventoryMovement::query()->create([
                'inventory_item_id' => $item->id,
                'type' => 'in',
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
                'movement_date' => now()->toDateString(),
                'reason' => 'توريد مخزني',
                'journal_entry_id' => $entry?->id,
            ]);

            return $item->fresh();
        });
    }

    /**
     * صرف كمية من المخزون (مبيعات / استخدام) وترحيل تكلفة البضاعة المباعة (5200).
     *
     * @throws InvalidArgumentException إذا كانت الكمية المطلوبة أكبر من المتاح
     */
    public function issueInventoryStock(
        InventoryItem $item,
        float $quantity,
        string $reason = 'صرف مخزني',
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('يجب أن تكون الكمية المصروفة أكبر من الصفر.');
        }

        if ((float) $item->quantity < $quantity) {
            throw new InvalidArgumentException('الكمية المطلوب صرفها تتجاوز الرصيد المتاح في المخزن.');
        }

        return DB::transaction(function () use ($item, $quantity, $reason): InventoryMovement {
            $warehouse = $item->warehouse;
            $totalCost = round($quantity * (float) $item->unit_cost, 2);

            $item->update([
                'quantity' => round((float) $item->quantity - $quantity, 2),
            ]);

            $cogsAccount = Account::query()->where('code', '5200')->first()
                ?? Account::query()->where('code', '5000')->first();

            $entry = null;
            if ($totalCost > 0 && $cogsAccount) {
                $entry = $this->recordJournalEntry([
                    'description' => "صرف مخزون: {$item->name} ({$reason})",
                    'reference_type' => $item->getMorphClass(),
                    'reference_id' => $item->getKey(),
                    'lines' => [
                        ['account_id' => $cogsAccount->id, 'debit' => $totalCost, 'credit' => 0],
                        ['account_id' => $warehouse->account_id, 'debit' => 0, 'credit' => $totalCost],
                    ],
                ]);
            }

            return InventoryMovement::query()->create([
                'inventory_item_id' => $item->id,
                'type' => 'out',
                'quantity' => $quantity,
                'unit_cost' => (float) $item->unit_cost,
                'total_cost' => $totalCost,
                'movement_date' => now()->toDateString(),
                'reason' => $reason,
                'journal_entry_id' => $entry?->id,
            ]);
        });
    }

    /**
     * إثبات مخزون تالف وترحيل خسارته تلقائياً إلى حساب خسائر المخزون التالف (5100).
     *
     * @throws InvalidArgumentException إذا كانت الكمية التالفة أكبر من المتاح
     */
    public function recordDamagedInventory(
        InventoryItem $item,
        float $quantity,
        string $reason = 'مخزون تالف',
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('يجب أن تكون الكمية التالفة أكبر من الصفر.');
        }

        if ((float) $item->quantity < $quantity) {
            throw new InvalidArgumentException('الكمية التالفة تتجاوز الرصيد المتاح في المخزن.');
        }

        return DB::transaction(function () use ($item, $quantity, $reason): InventoryMovement {
            $warehouse = $item->warehouse;
            $totalLoss = round($quantity * (float) $item->unit_cost, 2);

            $item->update([
                'quantity' => round((float) $item->quantity - $quantity, 2),
                'damaged_quantity' => round((float) $item->damaged_quantity + $quantity, 2),
            ]);

            $lossAccount = Account::query()->where('code', '5100')->first()
                ?? Account::query()->where('code', '5000')->first();

            $entry = null;
            if ($totalLoss > 0 && $lossAccount) {
                $entry = $this->recordJournalEntry([
                    'description' => "إثبات مخزون تالف: {$item->name} ({$reason})",
                    'reference_type' => $item->getMorphClass(),
                    'reference_id' => $item->getKey(),
                    'lines' => [
                        ['account_id' => $lossAccount->id, 'debit' => $totalLoss, 'credit' => 0],
                        ['account_id' => $warehouse->account_id, 'debit' => 0, 'credit' => $totalLoss],
                    ],
                ]);
            }

            return InventoryMovement::query()->create([
                'inventory_item_id' => $item->id,
                'type' => 'damage',
                'quantity' => $quantity,
                'unit_cost' => (float) $item->unit_cost,
                'total_cost' => $totalLoss,
                'movement_date' => now()->toDateString(),
                'reason' => $reason,
                'journal_entry_id' => $entry?->id,
            ]);
        });
    }

    /**
     * إنشاء ميزانية تقديرية لحساب معين خلال فترة زمنية.
     */
    public function createBudget(array $data): Budget
    {
        return Budget::query()->create([
            'account_id' => $data['account_id'],
            'name' => $data['name'],
            'period_start' => $data['period_start'],
            'period_end' => $data['period_end'],
            'allocated_amount' => $data['allocated_amount'],
        ]);
    }

    /**
     * تقرير مقارنة الميزانيات التقديرية بالصرف الفعلي ونسبة الاستهلاك.
     *
     * @return list<array{id: int, name: string, account_name: string, allocated: float, actual: float, remaining: float, utilization_percent: float}>
     */
    public function budgetReport(): array
    {
        return Budget::query()
            ->with('account')
            ->get()
            ->map(function (Budget $budget): array {
                $row = $budget->account->journalLines()
                    ->whereHas('journalEntry', function ($q) use ($budget): void {
                        $q->where('status', 'posted')
                            ->whereDate('entry_date', '>=', $budget->period_start->toDateString())
                            ->whereDate('entry_date', '<=', $budget->period_end->toDateString());
                    })
                    ->selectRaw('COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')
                    ->first();

                $debit = (float) ($row?->debit ?? 0);
                $credit = (float) ($row?->credit ?? 0);
                $actual = $budget->account->normal_balance === 'debit'
                    ? ($debit - $credit)
                    : ($credit - $debit);
                $allocated = (float) $budget->allocated_amount;

                return [
                    'id' => $budget->id,
                    'name' => $budget->name,
                    'account_name' => $budget->account->name,
                    'allocated' => round($allocated, 2),
                    'actual' => round($actual, 2),
                    'remaining' => round($allocated - $actual, 2),
                    'utilization_percent' => $allocated > 0 ? round(($actual / $allocated) * 100, 2) : 0.0,
                ];
            })
            ->all();
    }

    /**
     * التقرير المحاسبي الشامل (ميزان المراجعة، قائمة الدخل، الميزانية العمومية، الخزائن، المخزون، والميزانيات).
     */
    public function comprehensiveReport(?string $from = null, ?string $to = null): array
    {
        $items = InventoryItem::query()->get();

        return [
            'trial_balance' => $this->trialBalance(),
            'income_statement' => $this->incomeStatement($from, $to),
            'balance_sheet' => $this->balanceSheet(),
            'treasuries' => Treasury::query()->get()->map(fn (Treasury $t): array => [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'type' => $t->type,
                'balance' => (float) $t->current_balance,
            ])->all(),
            'inventory_summary' => [
                'total_items' => $items->count(),
                'healthy_stock_value' => round($items->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_cost), 2),
                'damaged_stock_value' => round($items->sum(fn ($i) => (float) $i->damaged_quantity * (float) $i->unit_cost), 2),
            ],
            'budgets' => $this->budgetReport(),
        ];
    }

    private function sumAccountsByType(string $type, ?string $from = null, ?string $to = null): float
    {
        $accounts = Account::query()->where('type', $type)->get();
        $total = 0.0;

        foreach ($accounts as $account) {
            $query = $account->journalLines()
                ->whereHas('journalEntry', function ($q) use ($from, $to): void {
                    $q->where('status', 'posted');
                    if ($from) {
                        $q->whereDate('entry_date', '>=', $from);
                    }
                    if ($to) {
                        $q->whereDate('entry_date', '<=', $to);
                    }
                });

            $row = $query->selectRaw('COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')->first();
            $debit = (float) ($row?->debit ?? 0);
            $credit = (float) ($row?->credit ?? 0);

            $total += $account->normal_balance === 'debit'
                ? ($debit - $credit)
                : ($credit - $debit);
        }

        return round($total, 2);
    }

    private function postInvoiceJournalEntry(Invoice $invoice): ?JournalEntry
    {
        if ((float) $invoice->total <= 0) {
            return null;
        }

        $tax = (float) $invoice->tax_amount;
        $netAmount = round((float) $invoice->total - $tax, 2);
        $vatAccount = $tax > 0 ? Account::query()->where('code', '2100')->first() : null;

        if ($invoice->invoice_type === 'purchase') {
            $payable = Account::query()->where('code', '2000')->first();
            $inventoryOrExpense = Account::query()->where('code', '1200')->first()
                ?? Account::query()->where('code', '5000')->first();

            if (! $payable || ! $inventoryOrExpense) {
                return null;
            }

            $lines = [
                ['account_id' => $inventoryOrExpense->id, 'debit' => $vatAccount ? $netAmount : (float) $invoice->total, 'credit' => 0],
            ];
            if ($vatAccount) {
                $lines[] = ['account_id' => $vatAccount->id, 'debit' => $tax, 'credit' => 0];
            }
            $lines[] = ['account_id' => $payable->id, 'debit' => 0, 'credit' => (float) $invoice->total];

            return $this->recordJournalEntry([
                'entry_date' => $invoice->issue_date->toDateString(),
                'description' => "فاتورة مشتريات {$invoice->invoice_number}",
                'reference_type' => $invoice->getMorphClass(),
                'reference_id' => $invoice->getKey(),
                'lines' => $lines,
            ]);
        }

        $receivable = Account::query()->where('code', config('suite.accounting.default_receivable_account_code', '1100'))->first();
        $revenue = Account::query()->where('code', config('suite.accounting.default_revenue_account_code', '4000'))->first();

        if (! $receivable || ! $revenue) {
            return null;
        }

        $lines = [
            ['account_id' => $receivable->id, 'debit' => (float) $invoice->total, 'credit' => 0],
            ['account_id' => $revenue->id, 'debit' => 0, 'credit' => $vatAccount ? $netAmount : (float) $invoice->total],
        ];
        if ($vatAccount) {
            $lines[] = ['account_id' => $vatAccount->id, 'debit' => 0, 'credit' => $tax];
        }

        return $this->recordJournalEntry([
            'entry_date' => $invoice->issue_date->toDateString(),
            'description' => "فاتورة رقم {$invoice->invoice_number}",
            'reference_type' => $invoice->getMorphClass(),
            'reference_id' => $invoice->getKey(),
            'lines' => $lines,
        ]);
    }

    private function postPaymentJournalEntry(Invoice $invoice, float $amount, array $options): ?JournalEntry
    {
        $cash = Account::query()->where('code', config('suite.accounting.default_cash_account_code', '1000'))->first();

        if ($invoice->invoice_type === 'purchase') {
            $payable = Account::query()->where('code', '2000')->first();
            if (! $cash || ! $payable) {
                return null;
            }

            return $this->recordJournalEntry([
                'entry_date' => $options['payment_date'] ?? now()->toDateString(),
                'description' => "سداد دفعة للمورد عن {$invoice->invoice_number}",
                'reference_type' => $invoice->getMorphClass(),
                'reference_id' => $invoice->getKey(),
                'lines' => [
                    ['account_id' => $payable->id, 'debit' => $amount, 'credit' => 0],
                    ['account_id' => $cash->id, 'debit' => 0, 'credit' => $amount],
                ],
            ]);
        }

        $receivable = Account::query()->where('code', config('suite.accounting.default_receivable_account_code', '1100'))->first();

        if (! $cash || ! $receivable) {
            return null;
        }

        return $this->recordJournalEntry([
            'entry_date' => $options['payment_date'] ?? now()->toDateString(),
            'description' => "تحصيل دفعة للفاتورة {$invoice->invoice_number}",
            'reference_type' => $invoice->getMorphClass(),
            'reference_id' => $invoice->getKey(),
            'lines' => [
                ['account_id' => $cash->id, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $receivable->id, 'debit' => 0, 'credit' => $amount],
            ],
        ]);
    }

    private function defaultNormalBalance(string $type): string
    {
        return in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit';
    }
}
