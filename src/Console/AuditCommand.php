<?php

namespace Ikidnapmyself\AiBilling\Console;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiBilling\Audits\Audits;
use Illuminate\Console\Command;

class AuditCommand extends Command
{
    protected $signature = 'ai-billing:audit {--date= : The day to check, Y-m-d in UTC. Yesterday by default}';

    protected $description = 'Check that accepted calls were charged and that no other call was';

    public function handle(Audits $audits): int
    {
        $date = $this->option('date');
        $day = is_string($date) && $date !== '' ? CarbonImmutable::parse($date, 'UTC') : CarbonImmutable::now('UTC')->subDay();
        $findings = $audits->run($day);

        foreach ($findings as $finding) {
            $this->error($finding);
        }

        if ($findings !== []) {
            return self::FAILURE;
        }

        $this->info("Billing for {$day->toDateString()} matches the recorded calls.");

        return self::SUCCESS;
    }
}
