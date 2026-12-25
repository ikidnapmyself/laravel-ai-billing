<?php

use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiBilling\Models\Hold;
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
