<?php

namespace LaravelSuite\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'suite:install {--force : فرض إعادة نشر الملفات}';

    protected $description = 'تثبيت حزمة Laravel Suite (نشر الإعدادات وملفات الواجهة وأداة artisanJs وتشغيل الترحيلات)';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'suite-config',
            '--force' => $this->option('force'),
        ]);

        $this->call('vendor:publish', [
            '--tag' => 'suite-frontend',
            '--force' => $this->option('force'),
        ]);

        $this->call('migrate');

        $this->components->info('تم تثبيت حزمة Laravel Suite (Backend + Frontend + artisanJs) بنجاح!');

        return self::SUCCESS;
    }
}
