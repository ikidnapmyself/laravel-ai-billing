<?php

namespace Ikidnapmyself\AiBilling;

use Ikidnapmyself\AiBilling\Database\BillingDatabase;
use Ikidnapmyself\AiBilling\Exceptions\NotPriced;
use Ikidnapmyself\AiBilling\Exceptions\OutOfCredit;
use Ikidnapmyself\AiBilling\Holds\Holds;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiBilling\Pricing\Pricer;
use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Charges the actor of each call from their wallet. Authorize holds the estimated price, settle charges the real
 * price and gives back the rest, void gives back the hold. The house's cost goes to the provider's payable.
 *
 * The authorization's reference is the hold id. The inner gate's reference is stored by call id, so it survives
 * retries without extending the tracker's reference. A refusal releases a hold placed for this call.
 */
final class LedgerGate implements UsageGate
{
    public function __construct(
        private Holds $holds,
        private Pricer $pricer,
        private Repository $config,
        private Container $container,
    ) {}

    /**
     * @throws OutOfCredit when the actor's wallet is empty
     * @throws NotPriced when the model has no price
     * @throws UsageRefused when the inner gate refuses, or the call has no actor to charge
     */
    public function authorize(UsageRequest $request): Authorization
    {
        $payer = $request->actor ?? throw new UsageRefused('A billed call needs an actor to charge.');
        $estimate = $this->pricer->estimate($request);
        $per = $this->per();

        if (! ($per === Hold::PER_SUBJECT && $this->holds->openFor($request->subject) !== null) && ($balance = $this->holds->available($payer)) <= 0) {
            throw $this->holds->outOfCredit($balance, $estimate);
        }

        $admit = function () use ($payer, $request, $estimate, $per): Authorization|Throwable {
            $hold = $this->holds->place($payer, $request->subject, $estimate, $per);

            try {
                $inner = $this->inner()?->authorize($request);

                if ($inner?->reference !== null) {
                    BillingDatabase::connection()->table(BillingDatabase::table('inner_references'))->insert([
                        'call_id' => $inner->id,
                        'reference' => $inner->reference,
                    ]);
                }
            } catch (Throwable $refused) {
                if ($hold->wasRecentlyCreated) {
                    $this->holds->release($hold);
                }

                // Commit the release before propagating the refusal.
                return $refused;
            }

            return ($inner ?? new Authorization($request))->withReference($hold->id);
        };

        // Keep the subject hold locked until admission or cleanup is complete.
        $result = $per === Hold::PER_SUBJECT ? BillingDatabase::connection()->transaction($admit) : $admit();

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    public function settle(Authorization $authorization, ModelCall $call): void
    {
        $this->holds->settle($this->hold($authorization, $call), $call, $this->pricer->price($call), $authorization->request->actor);
        $this->holds->cost($call);
        $this->inner()?->settle($authorization->withReference($this->innerReference($authorization)), $call);
    }

    /**
     * A hold per call is released. A hold per subject stays open for the next attempt.
     */
    public function void(Authorization $authorization, ModelCall $call): void
    {
        $hold = $this->hold($authorization, $call);

        if ($hold !== null && $hold->per === Hold::PER_CALL) {
            $this->holds->release($hold);
        }

        $this->holds->cost($call);
        $this->inner()?->void($authorization->withReference($this->innerReference($authorization)), $call);
    }

    /**
     * The hold the authorization names, refused unless it's this call's and was placed for its payer and subject.
     */
    private function hold(Authorization $authorization, ModelCall $call): ?Hold
    {
        if ($call->id !== $authorization->id) {
            throw new LogicException("Call {$call->id} isn't the call of authorization {$authorization->id}.");
        }

        $id = explode(':', (string) $authorization->reference, 2)[0];
        $hold = Str::isUuid($id) ? Hold::query()->find($id) : null;
        $request = $authorization->request;

        if ($hold !== null && (
            $request->actor === null
            || $hold->payer_type !== $request->actor->getMorphClass() || $hold->payer_id !== (string) $request->actor->getKey()
            || $hold->subject_type !== $request->subject->getMorphClass() || $hold->subject_id !== (string) $request->subject->getKey()
        )) {
            throw new LogicException("Hold {$hold->id} wasn't placed for the payer and subject of call {$call->id}.");
        }

        return $hold;
    }

    private function innerReference(Authorization $authorization): ?string
    {
        $stored = BillingDatabase::connection()->table(BillingDatabase::table('inner_references'))
            ->where('call_id', $authorization->id)->value('reference');

        if ($stored !== null && ! is_string($stored)) {
            throw new LogicException("The inner reference for call {$authorization->id} is not a string.");
        }

        return $stored ?? (explode(':', (string) $authorization->reference, 2)[1] ?? null);
    }

    private function per(): string
    {
        $per = $this->config->get('ai-billing.holds.per', Hold::PER_CALL);

        return is_string($per) ? $per : Hold::PER_CALL;
    }

    private function inner(): ?UsageGate
    {
        $class = $this->config->get('ai-billing.inner_gate');

        if ($class === null || $class === '') {
            return null;
        }

        $gate = is_string($class) && $class !== self::class ? $this->container->make($class) : null;

        return $gate instanceof UsageGate ? $gate : throw new InvalidArgumentException('ai-billing.inner_gate must be null or another class that implements '.UsageGate::class.'.');
    }
}
