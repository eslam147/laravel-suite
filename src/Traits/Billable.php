<?php

namespace LaravelSuite\Traits;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use LaravelSuite\Models\Invoice;

trait Billable
{
    public function invoices(): MorphMany
    {
        return $this->morphMany(Invoice::class, 'billable');
    }
}
