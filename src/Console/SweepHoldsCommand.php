<?php

namespace Ikidnapmyself\AiBilling\Console;

use Ikidnapmyself\AiBilling\Holds\Holds;
use Illuminate\Console\Command;

class SweepHoldsCommand extends Command
{
    protected $signature = 'ai-billing:sweep {--limit=1000 : The most holds to release in one run}';

    protected $description = 'Release holds whose call was never settled or voided';

    public function handle(Holds $holds): int
    {
        $released = $holds->sweep(limit: max(1, (int) $this->option('limit')));

        $this->info("Released {$released} expired ".($released === 1 ? 'hold' : 'holds').'.');

        return self::SUCCESS;
    }
}
