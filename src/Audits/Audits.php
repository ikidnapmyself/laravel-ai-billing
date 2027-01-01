<?php

namespace Ikidnapmyself\AiBilling\Audits;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;

/**
 * Checks that billing matches the recorded calls for a day in UTC. Each check returns its findings as sentences, and
 * an empty list when everything matches. Calls and postings may live on different connections, so nothing is joined.
 */
final class Audits
{
    public const MAX_FINDINGS = 100;

    /**
     * Every finding of every check.
     *
     * @return list<string>
     */
    public function run(CarbonImmutable $day): array
    {
        return array_slice([...$this->chargedButNotAccepted($day), ...$this->acceptedButNotCharged($day)], 0, self::MAX_FINDINGS);
    }

    /**
     * Charges whose call was rejected, failed, or isn't recorded. Failed work must cost the user nothing.
     *
     * @return list<string>
     */
    public function chargedButNotAccepted(CarbonImmutable $day): array
    {
        $findings = [];

        CallPosting::query()
            ->where('kind', CallPosting::CHARGE)
            ->where('created_at', '>=', $day->startOfDay())
            ->where('created_at', '<', $day->startOfDay()->addDay())
            ->orderBy('id')
            ->chunk(500, function ($charges) use (&$findings): void {
                $calls = ModelCall::query()->whereIn('id', $charges->pluck('call_id')->all())->get()->keyBy('id');

                foreach ($charges as $charge) {
                    $call = $calls->get($charge->call_id);

                    if ($call === null) {
                        $findings[] = 'Charge '.($charge->transaction_id ?? 'of 0')." is for call {$charge->call_id}, which isn't recorded.";
                    } elseif ($call->outcome !== ModelCallOutcome::Accepted) {
                        $findings[] = "Call {$call->id} was {$call->outcome->value} and charged {$charge->amount} {$charge->currency}.";
                    }
                }
            });

        return $findings;
    }

    /**
     * Accepted calls with an actor that have no charge, such as one whose settlement failed and wasn't retried. The
     * tracker stores calls in the app's timezone, so the day is converted before comparing.
     *
     * @return list<string>
     */
    public function acceptedButNotCharged(CarbonImmutable $day): array
    {
        $findings = [];
        $timezone = (string) config('app.timezone', 'UTC');
        $from = $day->startOfDay();

        ModelCall::query()
            ->where('outcome', ModelCallOutcome::Accepted)
            ->whereNotNull('actor_type')
            ->where('created_at', '>=', $from->setTimezone($timezone))
            ->where('created_at', '<', $from->addDay()->setTimezone($timezone))
            ->orderBy('id')
            ->chunk(500, function ($calls) use (&$findings): void {
                $charged = CallPosting::query()
                    ->where('kind', CallPosting::CHARGE)
                    ->whereIn('call_id', $calls->pluck('id')->all())
                    ->pluck('call_id')
                    ->flip();

                foreach ($calls as $call) {
                    if (! $charged->has($call->id)) {
                        $findings[] = "Accepted call {$call->id} ({$call->provider} {$call->model}) has no charge.";
                    }
                }
            });

        return $findings;
    }
}
