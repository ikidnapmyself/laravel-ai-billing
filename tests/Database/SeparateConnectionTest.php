<?php

use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\Schema;

it('keeps holds and call postings on the ledger connection', function () {
    grant(user(), 1_000);
    $call = settle(authorize(usage(user())));

    expect(Schema::connection('ledger')->hasTable('acct_ai_holds'))->toBeTrue()
        ->and((new Hold)->getConnectionName())->toBe('ledger')
        ->and(CallPosting::query()->where('call_id', $call->id)->count())->toBe(2)
        ->and(balance('wallet', user()))->toBe(100)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('keeps inner references on the ledger connection', function () {
    $inner = new class implements UsageGate
    {
        public ?string $settledReference = null;

        public function authorize(UsageRequest $request): Authorization
        {
            return (new Authorization($request))->withReference(str_repeat('x', 191));
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            $this->settledReference = $authorization->reference;
        }

        public function void(Authorization $authorization, ModelCall $call): void {}
    };
    app()->instance($inner::class, $inner);
    config(['ai-billing.inner_gate' => $inner::class]);
    grant(user(), 1_000);
    $call = settle(authorize(usage(user())));

    expect(Schema::connection('ledger')->hasTable('acct_ai_inner_references'))->toBeTrue()
        ->and($call)->not->toBeNull()
        ->and($inner->settledReference)->toBe(str_repeat('x', 191));
});
