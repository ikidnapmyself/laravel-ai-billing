<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiBilling\Audits\Audits;
use Ikidnapmyself\AiBilling\Holds\Holds;
use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiCostTracker\Tracker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => grant(user(), 10_000));

afterEach(fn () => date_default_timezone_set('UTC'));

dataset('timezones', ['east of UTC' => 'Asia/Tokyo', 'west of UTC' => 'America/New_York']);

function useTimezone(string $timezone): void
{
    config(['app.timezone' => $timezone]);
    date_default_timezone_set($timezone);
}

it('reads the timestamps of holds and call postings as the UTC they were stored in', function (string $timezone) {
    useTimezone($timezone);
    $this->travelTo(CarbonImmutable::parse('2027-03-10 12:00:00', 'UTC'));
    $authorization = authorize(usage(user()));
    $this->travelTo(CarbonImmutable::parse('2027-03-10 12:10:00', 'UTC'));
    $call = settle($authorization);

    $hold = holdOf($authorization);
    $posting = CallPosting::query()->where('call_id', $call->id)->where('kind', CallPosting::CHARGE)->sole();

    expect($hold->getRawOriginal('created_at'))->toStartWith('2027-03-10 12:00:00')
        ->and($hold->created_at->toIso8601String())->toBe('2027-03-10T12:00:00+00:00')
        ->and($hold->expires_at->toIso8601String())->toBe('2027-03-10T13:00:00+00:00')
        ->and($hold->closed_at?->toIso8601String())->toBe('2027-03-10T12:10:00+00:00')
        ->and($posting->getRawOriginal('created_at'))->toStartWith('2027-03-10 12:10:00')
        ->and($posting->created_at->toIso8601String())->toBe('2027-03-10T12:10:00+00:00');
})->with('timezones');

it('sweeps a hold once it has expired and not before', function (string $timezone) {
    useTimezone($timezone);
    $authorization = authorize(usage(user()));

    $this->travel(59)->minutes();
    expect(app(Holds::class)->sweep())->toBe(0);

    $this->travel(2)->minutes();
    expect(app(Holds::class)->sweep())->toBe(1)
        ->and(holdOf($authorization)->status)->toBe(Hold::RELEASED);
})->with('timezones');

it('keeps a subject hold extended while the sweeper runs', function (string $timezone) {
    useTimezone($timezone);
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    $authorization = authorize(usage(user(), $work));
    $this->travel(61)->minutes();
    $extended = false;

    DB::listen(function (QueryExecuted $query) use ($work, &$extended): void {
        if (! $extended && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'expires_at')) {
            $extended = true;
            authorize(usage(user(), $work));
        }
    });

    expect(app(Holds::class)->sweep())->toBe(0)
        ->and($extended)->toBeTrue()
        ->and(holdOf($authorization)->isOpen())->toBeTrue();
})->with('timezones');

it('audits accepted calls by the UTC day', function (string $timezone) {
    useTimezone($timezone);
    $calls = [];

    foreach (['2027-03-09 23:30:00', '2027-03-10 00:30:00', '2027-03-10 23:30:00', '2027-03-11 00:30:00'] as $time) {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
        $calls[] = settle(authorize(usage(user())))->id;
    }

    CallPosting::query()->whereIn('call_id', $calls)->delete();

    expect(app(Audits::class)->acceptedButNotCharged(CarbonImmutable::parse('2027-03-10', 'UTC')))->toEqualCanonicalizing([
        "Accepted call {$calls[1]} (anthropic claude-test) has no charge.",
        "Accepted call {$calls[2]} (anthropic claude-test) has no charge.",
    ]);
})->with('timezones');

it('audits charges by the UTC day', function (string $timezone) {
    useTimezone($timezone);
    $calls = [];

    foreach (['2027-03-09 23:30:00', '2027-03-10 00:30:00', '2027-03-10 23:30:00', '2027-03-11 00:30:00'] as $time) {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
        $call = app(Tracker::class)->void(authorize(usage(user())));
        CallPosting::query()->create([
            'call_id' => $call->id, 'kind' => CallPosting::CHARGE, 'ledger' => 'credit',
            'amount' => 5, 'currency' => 'EUR', 'created_at' => CarbonImmutable::now('UTC'),
        ]);
        $calls[] = $call->id;
    }

    expect(app(Audits::class)->chargedButNotAccepted(CarbonImmutable::parse('2027-03-10', 'UTC')))->toBe([
        "Call {$calls[1]} was failed and charged 5 EUR.",
        "Call {$calls[2]} was failed and charged 5 EUR.",
    ]);
})->with('timezones');
