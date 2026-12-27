<?php

use Ikidnapmyself\AiBilling\Exceptions\OutOfCredit;
use Ikidnapmyself\AiBilling\Holds\Holds;
use Ikidnapmyself\AiBilling\LedgerGate;
use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Forked writers need a database server.');
    }
});

it('charges two concurrent calls on one wallet in full', function () {
    grant(user(), 1_000);
    $work = [document('a'), document('b')];

    // Each holds an estimate of 900 and is charged 450, so the second hold gets what the first left.
    inParallel(2, fn (int $worker) => settle(authorize(usage(user(), $work[$worker], new TokenUsage(1_000_000, 100_000))), 500_000, 50_000));

    expect(balance('wallet', user()))->toBe(100)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(balance('ai.revenue'))->toBe(900)
        ->and(Hold::query()->where('status', Hold::SETTLED)->count())->toBe(2)
        ->and(CallPosting::query()->where('kind', 'charge')->count())->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('overdraws the wallet when concurrent calls cost more than it holds', function () {
    grant(user(), 1_000);
    $work = [document('a'), document('b')];

    inParallel(2, fn (int $worker) => settle(authorize(usage(user(), $work[$worker], new TokenUsage(1_000_000, 100_000)))));

    expect(balance('wallet', user()))->toBe(1_000 - 1_800)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(balance('ai.revenue'))->toBe(1_800)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses the call the wallet cannot cover when both race with require_full', function () {
    config(['ai-billing.holds.require_full' => true]);
    grant(user(), 1_000);
    $work = [document('a'), document('b')];

    inParallel(2, function (int $worker) use ($work) {
        config(['ai-billing.holds.require_full' => true]);

        try {
            settle(authorize(usage(user(), $work[$worker], new TokenUsage(1_000_000, 100_000))));
        } catch (OutOfCredit) {
        }
    });

    expect(balance('wallet', user()))->toBe(100)
        ->and(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('posts one charge when a settle is replayed concurrently', function () {
    grant(user(), 1_000);
    $authorization = authorize(usage(user()));
    $call = (new ModelCall)->forceFill([
        'id' => $authorization->id, 'outcome' => ModelCallOutcome::Accepted, 'provider' => 'anthropic', 'model' => 'claude-test',
        'input_tokens' => 1_000_000, 'output_tokens' => 100_000, 'currency' => 'USD', 'cost_nanos' => 4_500_000_000,
    ]);

    inParallel(4, fn () => app(LedgerGate::class)->settle($authorization, $call));

    expect(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(LedgerTransaction::query()->where('type', 'ai_cost')->count())->toBe(1)
        ->and(CallPosting::query()->count())->toBe(2)
        ->and(balance('wallet', user()))->toBe(100)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('opens one hold when calls for one subject race', function () {
    config(['ai-billing.holds.per' => 'subject']);
    grant(user(), 1_000);
    $work = document();

    inParallel(4, function () use ($work) {
        config(['ai-billing.holds.per' => 'subject']);
        authorize(usage(user(), $work, new TokenUsage(100_000, 10_000)));
    });

    expect(Hold::query()->count())->toBe(1)
        ->and(balance('ai.held', user()))->toBe(90)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not release a subject hold while another call is admitted', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $payer = user();
    grant($payer, 1_000);
    $work = document();
    $pipes = [
        stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP),
        stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP),
    ];
    DB::disconnect();
    $children = [];

    foreach ([0, 1] as $worker) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            fclose($pipes[$worker][0]);
            fclose($pipes[1 - $worker][0]);
            fclose($pipes[1 - $worker][1]);
            $pipe = $pipes[$worker][1];
            stream_set_timeout($pipe, 15);
            $inner = new class($pipe, $worker === 0) implements UsageGate
            {
                public function __construct(private $pipe, private bool $refuse) {}

                public function authorize(UsageRequest $request): Authorization
                {
                    fwrite($this->pipe, 'a');

                    if ($this->refuse) {
                        fread($this->pipe, 1);
                        throw new UsageRefused('Refused.');
                    }

                    return new Authorization($request);
                }

                public function settle(Authorization $authorization, ModelCall $call): void {}

                public function void(Authorization $authorization, ModelCall $call): void {}
            };
            app()->instance($inner::class, $inner);
            config(['ai-billing.inner_gate' => $inner::class]);

            try {
                if ($worker === 1) {
                    fwrite($pipe, 's');
                }

                app(LedgerGate::class)->authorize(usage($payer, $work, new TokenUsage(100_000, 10_000)));
                pcntl_exec('/usr/bin/'.($worker === 1 ? 'true' : 'false'));
            } catch (UsageRefused $exception) {
                pcntl_exec('/usr/bin/'.($worker === 0 ? 'true' : 'false'));
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
                pcntl_exec('/usr/bin/false');
            }
        }

        $children[] = $pid;

        if ($worker === 0) {
            stream_set_timeout($pipes[0][0], 15);
            $firstAdmission = fread($pipes[0][0], 1);
        }
    }

    fclose($pipes[0][1]);
    fclose($pipes[1][1]);
    stream_set_timeout($pipes[1][0], 15);
    $secondStarted = fread($pipes[1][0], 1);
    $read = [$pipes[1][0]];
    $write = $except = [];
    $enteredEarly = stream_select($read, $write, $except, 2) > 0;
    fwrite($pipes[0][0], 'r');
    $secondAdmission = fread($pipes[1][0], 1);

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        expect(pcntl_wexitstatus($status))->toBe(0);
    }

    fclose($pipes[0][0]);
    fclose($pipes[1][0]);

    expect($firstAdmission)->toBe('a')
        ->and($secondStarted)->toBe('s')
        ->and($enteredEarly)->toBeFalse()
        ->and($secondAdmission)->toBe('a')
        ->and(Hold::query()->where('status', Hold::OPEN)->count())->toBe(1)
        ->and(balance('ai.held', $payer))->toBe(90)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('releases a hold once when the sweeper races a late settle', function () {
    grant(user(), 1_000);
    $authorization = authorize(usage(user()));
    $this->travel(2)->hours();

    inParallel(4, fn (int $worker) => $worker % 2 === 0 ? app(Holds::class)->sweep() : settle($authorization));

    expect(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(LedgerTransaction::query()->where('type', 'ai_release')->count())->toBeLessThanOrEqual(1)
        ->and(balance('wallet', user()))->toBe(100)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(app(Verifier::class)->verify())->toBe([]);
});
