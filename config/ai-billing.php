<?php

use Ikidnapmyself\AiBilling\Pricing\RatePricer;
use Ikidnapmyself\AiCostTracker\Gates\CapOnlyGate;

return [

    /*
     * The tables holds, call postings and inner references are kept in. They live on the ledger's connection, so a
     * hold and its posting commit together.
     */
    'tables' => [
        'holds' => 'ai_billing_holds',
        'call_postings' => 'ai_call_postings',
        'inner_references' => 'ai_billing_inner_references',
    ],

    /*
     * Users pay in this ISO 4217 currency, in its minor unit. There's no default: set it before the first call. Their
     * accounts live in the `user` ledger. Provider costs are posted to the `house` ledger in nanos of the provider's
     * currency, not in minor units, so the house ledger must hold nothing else: it can't be the user ledger, and a
     * cost posting refuses a house ledger with other accounts in it. Set `house` to null to skip costs. Both ledgers
     * must be named in config ledger.ledgers.
     */
    'currency' => env('AI_BILLING_CURRENCY'),

    'ledgers' => [
        'user' => 'credit',
        'house' => 'ai-costs',
    ],

    /*
     * Account codes. `wallet` is the account users spend from, and `wallet_allows_negative` must match how your
     * app created it. `payable` gets the provider's name appended.
     */
    'accounts' => [
        'wallet' => 'wallet',
        'wallet_allows_negative' => false,
        'held' => 'ai.held',
        'revenue' => 'ai.revenue',
        'cost' => 'ai.cost',
        'payable' => 'ai.payable',
    ],

    /*
     * A hold covers one `call`, or every call for one `subject` until one of them is settled. An open hold that
     * nobody settles or voids is released by `ai-billing:sweep` after `ttl_minutes`. With `require_full` a call is
     * refused when the wallet can't cover its estimate. Without it, a positive wallet holds what it has, and the
     * rest of the price overdraws it at settlement.
     */
    'holds' => [
        'per' => 'call',
        'ttl_minutes' => 60,
        'require_full' => false,
    ],

    /*
     * The gate that runs after the wallet check, such as the tracker's daily caps. Null for none.
     */
    'inner_gate' => CapOnlyGate::class,

    /*
     * Shown to the user when the wallet is empty.
     */
    'out_of_credit_message' => "You're out of credit.",

    /*
     * The class that prices a call for the user. RatePricer reads `pricing`.
     */
    'pricer' => RatePricer::class,

    /*
     * What users pay, in minor units of `currency` per million tokens, keyed by provider and model as the call names
     * them. `cache_read` and `cache_write` fall back to `input`. `per_call` is added to every charge. The token part
     * is multiplied by (10,000 + markup_bps) / 10,000 and rounded up once. A charge is at least `minimum`. A call
     * without an estimate holds `default_hold`. A call to a model without a rate is refused.
     *
     * 'anthropic' => [
     *     'claude-sonnet-4-5' => ['input' => 300, 'output' => 1_500, 'cache_read' => 30, 'cache_write' => 375],
     * ],
     */
    'pricing' => [
        'markup_bps' => 0,
        'minimum' => 1,
        'default_hold' => 100,
        'rates' => [],
    ],

];
