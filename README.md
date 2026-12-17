# حزمة Laravel Suite (المحاسبة + التعليم + المواعيد + الإحصائيات)

حزمة **Backend** متكاملة وقابلة لإعادة الاستخدام في أي مشروع **PHP / Laravel**، مبنية بنظام **القيد المزدوج (Double-Entry)** مع توثيق كامل في الكود (PHPDoc) وأمثلة عملية.

---

## التثبيت في أي مشروع Laravel

### الطريقة 1: التثبيت مباشرة من GitHub (بدون Packagist)

أضف رابط مستودع GitHub إلى قسم `repositories` في ملف `composer.json` الخاص بمشروعك:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/USERNAME/laravel-suite"
    }
]
```

ثم شغّل سطر التثبيت:

```bash
composer require frontend/laravel-suite:dev-main && php artisan suite:install
```

### الطريقة 2: التثبيت عبر Packagist (بعد ربط المستودع بـ Packagist)

```bash
composer require frontend/laravel-suite && php artisan suite:install
```

*(يقوم أمر `php artisan suite:install` تلقائياً بنشر ملف الإعدادات `config/suite.php` وتشغيل ترحيلات الجداول `suite_*`).*

---

## 1. وحدة المحاسبة الشاملة (`AccountingService`)

### أ) تهيئة شجرة الحسابات وتسجيل القيود اليومية

```php
use LaravelSuite\Services\AccountingService;

$accounting = app(AccountingService::class);

// إنشاء شجرة الحسابات الافتراضية (1000 النقدية، 1100 العملاء، 1200 المخزون، 2000 الموردون، 3000 رأس المال، 4000 الإيرادات، 5000 المصروفات، 5100 المخزون التالف، 5200 تكلفة البضاعة المباعة)
$accounts = $accounting->seedDefaultChartOfAccounts();

// تسجيل قيد يومية متوازن
$entry = $accounting->recordJournalEntry([
    'description' => 'سداد إيجار المكتب',
    'lines' => [
        ['account_id' => $accounts['5000']->id, 'debit' => 3000, 'credit' => 0],
        ['account_id' => $accounts['1000']->id, 'debit' => 0, 'credit' => 3000],
    ],
]);

// عكس / إلغاء قيد يومية (ينشئ قيداً عكسياً ويعلّم القيد الأصلي كملغى)
$accounting->voidJournalEntry($entry, 'خطأ في الإدخال');
```

### ب) الفواتير، التحصيلات، والمصروفات

```php
// إصدار فاتورة (ترحّل قيد العملاء والإيرادات تلقائياً)
$invoice = $accounting->createInvoice([
    'billable' => $customer, // User أو Student أو Customer
    'items' => [
        ['description' => 'اشتراك سنوي', 'quantity' => 1, 'unit_price' => 1200],
    ],
]);

// تحصيل دفعة (ترحّل قيد النقدية والعملاء تلقائياً)
$accounting->recordPayment($invoice, 1200, ['method' => 'cash']);

// تسجيل مصروف سريع
$accounting->recordExpense(250, 'فاتورة إنترنت');
```

### ج) الخزائن والبنوك والتحويلات

```php
$cashbox = $accounting->createTreasury(['code' => 'TR-01', 'name' => 'الخزينة الرئيسية', 'type' => 'cashbox']);
$bank = $accounting->createTreasury(['code' => 'BK-01', 'name' => 'حساب البنك', 'type' => 'bank']);

$accounting->recordTreasuryTransaction($cashbox, 'in', 5000, 'إيداع رأس مال');
$accounting->transferBetweenTreasuries($cashbox->fresh(), $bank, 2000, 'إيداع بنكي');
```

### د) المخازن، الصرف، والمخزون التالف

```php
$warehouse = $accounting->createWarehouse(['code' => 'WH-01', 'name' => 'المخزن الرئيسي']);

// توريد مخزون
$item = $accounting->addInventoryStock($warehouse, 'SKU-100', 'كتاب البرمجة', 20, 50);

// صرف مخزون (يرحّل تكلفة البضاعة المباعة 5200)
$accounting->issueInventoryStock($item, 5, 'بيع للعميل');

// إثبات مخزون تالف (يرحّل الخسارة لحساب 5100 تلقائياً)
$accounting->recordDamagedInventory($item->fresh(), 2, 'تلف بسبب الرطوبة');
```

### هـ) كشوف الحسابات، الميزانيات، والتقارير، وإقفال الفترة

```php
// كشف حساب تفصيلي مع الرصيد التراكمي
$statement = $accounting->accountStatement($accounts['1000'], '2026-01-01', '2026-12-31');

// ميزان المراجعة، قائمة الدخل، والميزانية العمومية
$trialBalance = $accounting->trialBalance();
$incomeStatement = $accounting->incomeStatement('2026-01-01', '2026-12-31');
$balanceSheet = $accounting->balanceSheet();

// الميزانيات التقديرية
$accounting->createBudget([
    'account_id' => $accounts['5000']->id,
    'name' => 'ميزانية التشغيل الشهرية',
    'period_start' => '2026-12-01',
    'period_end' => '2026-12-31',
    'allocated_amount' => 10000,
]);

// التقرير المحاسبي الشامل
$report = $accounting->comprehensiveReport();

// إقفال الفترة المالية
$accounting->closeFiscalPeriod('2026-01-01', '2026-12-31');
```

---

## 2. وحدة التعليم (`EducationService`)

```php
$education = app(\LaravelSuite\Services\EducationService::class);

$course = $education->createCourse(['code' => 'LAR-101', 'title' => 'دورة لارافيل', 'price' => 1500, 'capacity' => 30]);
$enrollment = $education->enroll($course, $student); // يصدر فاتورة تلقائياً
$education->recordAttendance($enrollment, now()->toDateString(), 'present');
$rate = $education->attendanceRate($course);
```

---

## 3. وحدة جداول المواعيد (`ScheduleService`)

```php
$schedules = app(\LaravelSuite\Services\ScheduleService::class);

$session = $schedules->schedule([
    'host' => $instructor,
    'title' => 'محاضرة قواعد البيانات',
    'starts_at' => now()->addDay()->setTime(10, 0),
    'ends_at' => now()->addDay()->setTime(12, 0),
]); // يمنع التعارض لنفس المضيف تلقائياً
```

---

## 4. وحدة الإحصائيات الشاملة (`AnalyticsService`)

```php
$analytics = app(\LaravelSuite\Services\AnalyticsService::class);

$totalCopies = $analytics->for(\App\Models\Book::class)->sum('copies');
$byCategory = $analytics->for(\App\Models\Book::class)->groupByCount('category');
$financial = $analytics->financialSummary();
```

---

## 5. واجهة Inertia.js + React (`inertia-framework` + `artisanJs`)

أمر `php artisan suite:install` ينشر تلقائياً ملفات الواجهة إلى `resources/js/inertia-framework/` وأداة `artisanJs` إلى جذر المشروع.

1. أضف الـ alias في `vite.config.ts` / `vite.config.js`:

```js
resolve: {
    alias: {
        'inertia-framework': path.resolve(__dirname, 'resources/js/inertia-framework/index.js'),
    },
}
```

2. أوامر `artisanJs` لإنشاء الكلاسات داخل `resources/js/pages/`:

```bash
node artisanJs make:controller DemoController
node artisanJs make:request DemoBookRequest
node artisanJs make:model SampleUsers
node artisanJs make:page books/index
```

3. الدوال والأدوات المتوفرة في `inertia-framework`:
   - `collect()` / `Collection` + `dd()`
   - `Controller` / `useController`
   - `Request` / `useRequest`
   - `Route.get/post/put/patch/delete/group`
   - `ModalProvider`, `useModal`, `openModal`, `closeModal`, `view`
   - `redirect(...).with(...)`, `flash()`, `compact()`
