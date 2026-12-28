{
const root = document.getElementById('how-app');
const RISKS = [
  {id: 'fail', step: 'release', ask: 'What if the call fails?', answer: 'The whole hold goes back. A failed call costs the user nothing.', limit: 'If the provider billed you anyway, that cost is yours. It shows in your own books.', test: ['Feature/LedgerGateTest.php', 'releases the whole hold when a call is voided, so failed work costs nothing']},
  {id: 'twice', step: 'charge', ask: 'What if a charge runs twice?', answer: 'It’s posted once. Each charge carries the id its call got before it was made.', limit: 'A second call to the provider is a new call with its own charge, unless you set one hold per piece of work.', test: ['Concurrency/OneWalletTest.php', 'posts one charge when a settle is replayed concurrently']},
  {id: 'crash', step: 'crash', ask: 'What if the server dies mid-call?', answer: 'The held credit goes back to the user. If the charge turns up late, it still goes through once.', limit: 'Schedule the sweeper. It waits 60 minutes by default before it frees a hold.', test: ['Feature/HoldSweeperTest.php', 'releases a hold whose call was never settled or voided']},
  {id: 'race', step: 'hold', ask: 'What if two calls hit one wallet at once?', answer: 'They queue, and the second sees what the first left. With require_full on, it’s refused when the rest isn’t enough.', limit: 'Use MySQL or PostgreSQL for this. The test races separate processes on both.', test: ['Concurrency/OneWalletTest.php', 'refuses the call the wallet cannot cover when both race with require_full']},
  {id: 'empty', step: 'hold', ask: 'What if the wallet is empty?', answer: 'The call is refused before it’s sent, so it costs you nothing.', limit: 'A wallet with a little left still gets the call, unless you turn on require_full.', test: ['Feature/LedgerGateTest.php', 'refuses with a message for the user when the wallet is empty']},
  {id: 'above', step: 'charge', ask: 'What if it costs more than planned?', answer: 'The user keeps the reply and pays the real price. The wallet goes below zero for the difference.', limit: 'Give each call a realistic estimate to keep that difference small.', test: ['Feature/LedgerGateTest.php', 'charges a price above the hold in full and overdraws the wallet']},
  {id: 'unpriced', step: 'hold', ask: 'What if a model has no price?', answer: 'The call is refused before it’s sent, so nobody uses it for free by accident.', limit: 'You keep the price list in your config up to date.', test: ['Feature/LedgerGateTest.php', 'refuses a model without a price']},
  {id: 'missed', step: 'check', ask: 'What if a charge goes missing?', answer: 'A daily check lists every answered call that wasn’t charged, and every charge that shouldn’t be there.', limit: 'It tells you, it doesn’t fix it. The tracker’s retry command charges marked calls again.', test: ['Feature/AuditTest.php', 'finds an accepted call that was not charged']},
];
const NEEDS = [
  {id: 'charge', step: 'charge', ask: 'How do I charge users for AI?', answer: 'They spend prepaid credit. Each call takes its real price from their wallet, once.'},
  {id: 'price', step: 'charge', ask: 'Can I set my own prices?', answer: 'Yes. Per model and token type, plus a fixed amount per call if you like. No markup unless you add one.'},
  {id: 'free', step: 'topup', ask: 'Can I give people free credit?', answer: 'Yes. A gift, a top-up and a monthly allowance are all ordinary bookings into the wallet.'},
  {id: 'retry', step: 'charge', ask: 'Can a retry cost the user only once?', answer: 'Yes. Set one hold per piece of work. The first call that succeeds is charged.'},
  {id: 'earn', step: 'charge', ask: 'Can I see what I earn and what I owe?', answer: 'Yes. Income is in your currency, provider costs are in theirs, and each has its own book.'},
  {id: 'limits', step: 'hold', ask: 'Can I still limit daily use?', answer: 'Yes. The cost tracker’s daily limits run right after the wallet check.'},
  {id: 'jobs', step: 'charge', ask: 'Can I price by job instead of tokens?', answer: 'Yes. Write one small pricing class, and charge a fixed price for each piece of work.'},
  {id: 'three', step: 'charge', ask: 'Do I need all three packages?', answer: 'To charge users, yes, and Composer installs them together. The other two also work alone.', more: ['See what’s missing without AI billing ↓', 'off']},
];
const NODES = {
  request: [20, 60, 175, 'app', ['A user asks', 'chat, search, images'], ['UsageRequest', 'who pays, which model']],
  provider: [20, 165, 175, 'app', ['AI provider', 'the model you call'], ['Your own client', 'HTTP, SDK or laravel/ai']],
  topup: [20, 375, 175, 'app', ['Top-ups', 'credit you sell or give'], ['Grant', 'extends Posting']],
  before: [270, 60, 184, 'tracker', ['Before the call', 'asks if it may go ahead'], ['authorize()', 'on the Tracker']],
  after: [270, 165, 184, 'tracker', ['After the call', 'counts what it used'], ['settle()', 'or void() if it failed']],
  calls: [270, 270, 184, 'tracker', ['Call history', 'tokens and your cost'], ['model_calls', 'one row per call']],
  hold: [526, 60, 184, 'billing', ['Holds credit', 'the estimated price'], ['LedgerGate', 'authorize(): ai_hold']],
  charge: [526, 165, 184, 'billing', ['Charges the price', 'and gives the rest back'], ['LedgerGate', 'settle(), void()']],
  sweep: [526, 270, 184, 'billing', ['Lost and found', 'frees forgotten holds'], ['ai-billing:sweep', 'holds past their TTL']],
  audit: [526, 375, 184, 'billing', ['Daily check', 'was every call charged?'], ['ai-billing:audit', 'calls against charges']],
  wallet: [785, 60, 163, 'ledger', ['The user’s wallet', 'prepaid credit'], ['wallet', 'owned by a user']],
  earned: [785, 165, 163, 'ledger', ['Your income', 'what users paid'], ['ai.revenue', 'system account']],
  house: [785, 270, 163, 'ledger', ['Your AI costs', 'what you owe them'], ['ai.cost', 'house ledger, nanos']],
  chain: [785, 375, 163, 'ledger', ['Sealed history', 'edits show up'], ['ledger_transactions', 'SHA-256 chain']],
  ghold: [526, 60, 184, 'gap', ['Is there credit?', 'nothing checks the wallet'], ['Your UsageGate', 'reserve, safely in parallel']],
  gcharge: [526, 165, 184, 'gap', ['Charge it, once', 'nothing takes the price'], ['Your settle()', 'price it, key it, post it']],
  gsweep: [526, 270, 184, 'gap', ['Free lost credit', 'nothing cleans up'], ['Your own command', 'find and release holds']],
  gaudit: [526, 375, 184, 'gap', ['Check the charges', 'nothing compares them'], ['Your own report', 'calls against postings']],
};
const EDGES = {
  request_before: ['M195,86H270', 'asks', 232, 78, 'middle'],
  request_provider: ['M107,112V165', 'the call', 115, 143],
  provider_after: ['M195,191H270', 'tokens', 232, 183, 'middle'],
  after_calls: ['M362,217V270', 'saved', 370, 248],
  topup_wallet: ['M107,427V462H961V86H948', 'your top-ups', 490, 466, 'middle'],
  house_chain: ['M866,322V375', 'sealed', 874, 353],
  before_hold: ['M454,86H526', 'OK?', 490, 78, 'middle'],
  hold_wallet: ['M710,86H785', 'set aside', 747, 78, 'middle'],
  after_charge: ['M454,191H526', 'used', 490, 183, 'middle'],
  charge_earned: ['M710,191H785', 'the price', 747, 207, 'middle'],
  charge_wallet: ['M710,177C752,177 742,102 785,102', 'the rest', 747, 143, 'middle'],
  sweep_wallet: ['M710,296C772,296 722,108 785,108', 'release', 744, 262, 'middle'],
  calls_audit: ['M362,322V401H526', 'calls', 444, 393, 'middle'],
  charge_house: ['M710,207C750,207 745,296 785,296', 'AI cost', 747, 262, 'middle'],
  before_ghold: ['M454,86H526', 'OK?', 490, 78, 'middle'],
  ghold_wallet: ['M710,86H785', 'set aside', 747, 78, 'middle'],
  after_gcharge: ['M454,191H526', 'used', 490, 183, 'middle'],
  gcharge_earned: ['M710,191H785', 'the price', 747, 207, 'middle'],
  gcharge_wallet: ['M710,177C752,177 742,102 785,102', 'the rest', 747, 143, 'middle'],
  gsweep_wallet: ['M710,296C772,296 722,108 785,108', 'release', 744, 262, 'middle'],
  calls_gaudit: ['M362,322V401H526', 'calls', 444, 393, 'middle'],
};
const STEPS = {
  gcall: {name: 'Make a call', view: 'off', on: ['request', 'before', 'provider', 'after', 'calls'], via: ['request_before', 'request_provider', 'provider_after', 'after_calls'], plain: 'The cost tracker does its job. You see what the call cost you, and daily limits work. But nobody pays for it.', code: 'CapOnlyGate allows the call and charges nobody. The model_calls row holds your cost, not a price for the user.', run: `'gate' => CapOnlyGate::class, // the tracker's default`},
  gtopup: {name: 'Add credit', view: 'off', on: ['topup', 'wallet'], via: ['topup_wallet'], plain: 'The ledger does its job too. Users can top up a wallet, and it always adds up. But AI calls don’t touch it.', code: 'A top-up is an ordinary posting. Nothing links the tracker’s calls to this wallet.', run: 'app(LedgerWriter::class)->post(new Grant($user, 500));'},
  ghold: {name: 'Missing: the credit check', view: 'off', on: ['before', 'ghold', 'wallet'], via: ['before_ghold', 'ghold_wallet'], plain: 'A user with an empty wallet can keep calling. You’d have to check and reserve credit first, also when two calls arrive at once.', code: 'You’d write a UsageGate whose authorize() estimates a price, locks the wallet and reserves the amount.', run: 'final class CreditGate implements UsageGate { /* yours to write and test */ }'},
  gcharge: {name: 'Missing: the charge', view: 'off', on: ['after', 'gcharge', 'wallet', 'earned'], via: ['after_gcharge', 'gcharge_wallet', 'gcharge_earned'], plain: 'You’d have to turn tokens into a price, take it once even when a job is retried, and give the rest back.', code: 'You’d write settle() and void(), key every posting on the call’s id, and handle prices above the reservation.', run: 'public function settle(Authorization $authorization, ModelCall $call): void { /* ... */ }'},
  gsweep: {name: 'Missing: the cleanup', view: 'off', on: ['gsweep', 'wallet'], via: ['gsweep_wallet'], plain: 'When a server dies mid-call, the reserved credit stays locked until you find it and free it.', code: 'You’d write a command that releases old reservations without racing a late settle().', run: `Schedule::command('your:release-holds')->everyFifteenMinutes();`},
  gaudit: {name: 'Missing: the check', view: 'off', on: ['calls', 'gaudit'], via: ['calls_gaudit'], plain: 'Nothing tells you that a call was never charged, or that a failed one was.', code: 'You’d compare model_calls with your own charges, day by day.', run: `Schedule::command('your:compare-charges')->dailyAt('03:00');`},
  topup: {name: 'Add credit', view: 'on', on: ['topup', 'wallet'], via: ['topup_wallet'], plain: 'Your app sells or gives credit. It lands in the user’s wallet in the ledger.', code: 'A grant is an ordinary ledger posting into wallet. AI billing never creates credit itself.', run: 'app(LedgerWriter::class)->post(new Grant($user, 500));'},
  hold: {name: 'Hold credit', view: 'on', on: ['request', 'before', 'hold', 'wallet'], via: ['request_before', 'before_hold', 'hold_wallet'], plain: 'Before anything is sent, the estimated price is set aside from the user’s wallet. An empty wallet stops the call.', code: 'LedgerGate posts an ai_hold from wallet to ai.held, then runs the inner gate for daily caps. An empty wallet throws OutOfCredit, and a model with no rate throws NotPriced.', run: `$authorization = $tracker->authorize(new UsageRequest(
    'anthropic', 'claude-sonnet-4-5', subject: $user, actor: $user,
    estimate: new TokenUsage(inputTokens: 100_000, outputTokens: 20_000),
));`},
  call: {name: 'Make the call', view: 'on', on: ['request', 'provider', 'after', 'calls'], via: ['request_provider', 'provider_after', 'after_calls'], plain: 'Your app talks to the AI provider the way it does today. The cost tracker counts the tokens and saves the call.', code: 'track() wraps the call, reads the usage from the reply and settles it. Your inference key stays in your own client.', run: '$reply = $tracker->track($request, fn () => $client->send($prompt));'},
  charge: {name: 'Charge', view: 'on', on: ['after', 'charge', 'wallet', 'earned', 'house'], via: ['after_charge', 'charge_earned', 'charge_wallet', 'charge_house'], plain: 'The user pays the real price and gets the rest of the hold back. What the provider bills you goes in a separate book.', code: 'settle posts ai_charge to the user ledger and ai_cost to the house ledger, both keyed on the call’s id. Replaying it posts nothing more.', run: `$tracker->settle($authorization, new TokenUsage(inputTokens: 80_000, outputTokens: 10_000));
// 0.90 was held, 0.60 is charged, 0.30 goes back`},
  release: {name: 'If the call fails', view: 'on', on: ['after', 'charge', 'wallet'], via: ['after_charge', 'charge_wallet'], plain: 'No answer, no charge. The whole hold goes back to the user’s wallet.', code: 'void posts ai_release from ai.held back to wallet. Tokens the provider billed anyway become an ai_cost for the house.', run: '$tracker->void($authorization, $usage, ModelCallOutcome::Rejected);'},
  crash: {name: 'If the server dies', view: 'on', on: ['sweep', 'wallet'], via: ['sweep_wallet'], plain: 'Nobody said how the call ended, so a cleanup job frees the credit after a while.', code: 'ai-billing:sweep releases holds past holds.ttl_minutes. It locks the hold first, so a late settle and the sweep can’t both close it.', run: `Schedule::command('ai-billing:sweep')->everyFifteenMinutes();`},
  seal: {name: 'Seal', view: 'on', on: ['wallet', 'earned', 'house', 'chain'], via: ['house_chain'], plain: 'Every booking is sealed to the one before it. If someone changes an old charge, the check finds it.', code: 'Each ledger keeps its own SHA-256 chain. ledger:verify recomputes every hash and balance.', run: 'php artisan ledger:verify'},
  check: {name: 'Check the charges', view: 'on', on: ['calls', 'audit'], via: ['calls_audit'], plain: 'A daily check that every answered call was charged, and that nothing else was.', code: 'Lists accepted calls with an actor and no charge, and charges for calls that were rejected, failed or never recorded.', run: `Schedule::command('ai-billing:audit')->dailyAt('03:00');`},
};
const PKG = 'billing';
const VIEWS = {
  off: ['Without AI billing', '0 0 980 480', 'gcall'],
  on: ['With AI billing', '0 0 980 480', 'hold'],
};
const START = 'on';
const ZONES = [
  ['app', 8, 199, 'Your app', 10, 433],
  ['tracker', 254, 216, 'laravel-ai-cost-tracker', 10, 433],
  ['billing', 510, 216, 'laravel-ai-billing', 10, 433],
  ['gap', 510, 216, 'You’d write this yourself', 10, 433],
  ['ledger', 773, 199, 'laravel-double-entry-ledger', 10, 433],
];
const ONLY = {billing: 'on', gap: 'off'};
const OFFER = {view: 'off', title: 'Don’t build the middle part', text: 'AI billing is that middle part. Install it, and Composer brings the cost tracker and the ledger along.'};

// Everything below is the same in docs/how.js of all three packages.
const REPO = {ledger: 'laravel-double-entry-ledger', tracker: 'laravel-ai-cost-tracker', billing: 'laravel-ai-billing'};
const flow = () => Object.keys(STEPS).filter(id => (STEPS[id].view ?? state.view) === state.view);
const SETS = {risks: RISKS, needs: NEEDS};
const esc = text => String(text).replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));

document.head.append(Object.assign(document.createElement('style'), {textContent: `
.how[data-side=billing],.how [data-side=billing]{--c:light-dark(#a3203f,#ff8fa8);--on:light-dark(#fff,#1a070b)}.how[data-side=tracker],.how [data-side=tracker]{--c:light-dark(#1f47c4,#8aa6ff);--on:light-dark(#fff,#0b1020)}
.how[data-view=off] .v-on,.how[data-view=on] .v-off{display:none}.how .get.offer{margin:18px 0 0}.how [data-owner=gap] rect{stroke-dasharray:6 5}.how .get.offer p a{color:inherit;font-weight:600}
.how .steps2 [hidden]{display:none}
.how .stage{position:relative}.how .explore{display:none}
.how.idle .top,.how.idle .steps2,.how.idle .say,.how.idle .offer{display:none}
.how.idle .explore{display:flex;position:absolute;inset:1px;align-items:flex-end;justify-content:center;padding:0 16px 28px;border:0;border-radius:13px;background:linear-gradient(transparent 45%,color-mix(in srgb,var(--bg) 88%,transparent) 88%);cursor:pointer}
.how .explore span{padding:13px 30px;border-radius:999px;background:var(--c);color:var(--on);font-size:18px;font-weight:600;box-shadow:0 6px 24px rgba(0,0,0,.28)}
.how .explore:hover span{filter:brightness(1.12)}.how .explore:focus-visible{outline-offset:-6px}
.how .also{border:0;background:none;padding:0;min-height:0;text-align:left;font-size:16px;text-decoration:underline;text-underline-offset:3px;display:inline-block;margin-top:10px;color:inherit;font-weight:600}.how .also[hidden]{display:none}
.how{text-align:left}.how[data-side=ledger],.how [data-side=ledger]{--c:light-dark(#0b5d63,#62b6bc);--on:light-dark(#fff,#101014)}
.how [data-side=out]{--c:light-dark(#5a6068,#a9b0ba);--on:light-dark(#fff,#101014)}
.how .asks{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:22px}
.how .asks button{display:flex;flex-direction:column;justify-content:space-between;gap:14px;text-align:left;font-size:16px;line-height:1.35;font-weight:600;padding:14px;border-radius:12px;border:1px solid var(--rule);background:var(--bg);color:var(--ink)}
.how .asks button:hover{border-color:var(--c)}
.how .asks button[aria-pressed=true]{background:var(--c);border-color:var(--c);color:var(--on)}
.how .top{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;margin-bottom:12px}
.how .set{display:inline-flex;flex-wrap:wrap;background:var(--panel);border:1px solid var(--rule);border-radius:12px;padding:3px}
.how .set button{border:0;background:transparent;border-radius:9px;min-height:44px;padding:6px 14px;font-size:15px;color:var(--ink)}
.how .set button[aria-pressed=true]{background:var(--ink);color:var(--bg)}
.how .map{position:relative;overflow-x:auto;border:1px solid var(--rule);border-radius:14px;background:var(--bg)}
.how svg{display:block;width:100%;min-width:820px;height:auto}
.how .zone rect{fill:color-mix(in srgb,var(--c) 5%,var(--bg));stroke:transparent;stroke-width:2.5}
.how .zone.on rect{fill:color-mix(in srgb,var(--c) 17%,var(--bg));stroke:var(--c)}
.how .zone:not(.on) text{opacity:.7}
.how .zone.on text{font-size:13px;font-weight:700}
.how .zone text{font:600 12px Inter,system-ui,sans-serif;fill:var(--c)}
.how .node rect{fill:var(--bg);stroke:color-mix(in srgb,var(--c) 38%,var(--bg));stroke-width:1.5}
.how .node .a{font:600 14px Inter,system-ui,sans-serif;fill:var(--ink)}
.how .node .b{font:11.5px Inter,system-ui,sans-serif;fill:var(--soft)}
.how.code .node .a{font:600 12.5px var(--mono)}
.how .node.on rect{fill:var(--c);stroke:var(--c)}
.how .node.on text{fill:var(--on)}
.how .edge path{fill:none;stroke:var(--soft);opacity:.45;stroke-width:1.5;marker-end:url(#how-a)}
.how .edge text{display:none;font:600 12px Inter,system-ui,sans-serif;fill:var(--ink);paint-order:stroke;stroke:var(--bg);stroke-width:5px;stroke-linejoin:round}
.how .edge.on path{stroke:var(--ink);opacity:1;stroke-width:2.5;stroke-dasharray:7 5}
.how .edge.on text{display:block}
.how .steps2{display:flex;gap:6px;overflow-x:auto;padding:14px 2px 12px}
.how .steps2 button{flex:none;border-radius:999px;font-size:15px;color:var(--ink)}
.how .steps2 button[aria-current=step]{background:var(--ink);border-color:var(--ink);color:var(--bg)}
.how .say{background:var(--bg);border:1px solid var(--rule);border-radius:14px;padding:20px}
.how .say h3,.how .get h3{font-family:"Libre Caslon Text",Georgia,serif;font-weight:400;font-size:25px;margin:0 0 8px}
.how .say p{font-size:17px;margin:0 0 14px}
.how .say pre{background:var(--panel);margin:0 0 14px}
.how .pickset{margin:0 auto 16px;display:flex;width:fit-content;max-width:100%}
.how dl{margin:0;font-size:15px;line-height:1.45}.how dl[hidden]{display:none}.how dt{font-weight:600}.how dd{margin:0 0 10px}.how dd:last-child{margin:0}.how dd a{color:inherit;text-underline-offset:3px}
.how .top{scroll-margin-top:72px}.how .walkers{display:flex;gap:8px}
.how .get{background:var(--c);color:var(--on);border-radius:14px;padding:22px;margin-bottom:26px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 40px;align-items:start}
.how .get:has(dl[hidden]) code{align-self:center}
.how .get p{margin:0;font-size:18px}
.how .get code{display:block;background:color-mix(in srgb,var(--on) 14%,var(--c));color:inherit;border-radius:8px;padding:12px;font-size:14px}
:root .how .get code{overflow-wrap:anywhere}
.how .go2{display:flex;flex-wrap:wrap;gap:8px;}
.how .go2 a,.how .go2 button{display:inline-flex;align-items:center;min-height:44px;padding:8px 16px;border-radius:999px;border:1px solid currentColor;background:transparent;color:inherit;font-size:15px;font-weight:600;text-decoration:none}
.how .go2 .first{background:var(--on);color:var(--c);border-color:var(--on)}
.how .get :focus-visible{outline-color:var(--on)}
@media(prefers-reduced-motion:no-preference){.how .zone rect,.how .node rect{transition:fill .25s,stroke .25s}.how .edge.on path{animation:how-run 1s linear infinite}@keyframes how-run{to{stroke-dashoffset:-24}}}
@media(min-width:901px){.how .steps2{flex-wrap:wrap}}
@media(max-width:900px){.how .asks{grid-template-columns:repeat(2,minmax(0,1fr))}.how .get{grid-template-columns:minmax(0,1fr);gap:16px}}
@media(max-width:480px){.how .asks button{font-size:15px;padding:12px}.how .set{display:flex}.how .set button{flex:1 1 auto;padding:6px 10px}}
`}));

const only = view => view ? ` v-${view}` : '';
const side = owner => ` data-side="${REPO[owner] ? owner : 'out'}"`;
root.dataset.side = PKG;
root.className = 'how';
root.innerHTML = `
<div class="set pickset" role="group" aria-label="Questions"><button type="button" data-set="risks">What if it goes wrong?</button><button type="button" data-set="needs">What can it do for me?</button></div>
<div class="asks" role="group" aria-label="Pick a question"></div>
<div class="get"><div aria-live="polite"><h3></h3><p></p><button type="button" class="also" data-jump hidden></button></div><dl><dt>Where it stops</dt><dd class="limit"></dd><dt>The test for it</dt><dd><a class="proof"></a></dd></dl><code>composer require ikidnapmyself/${REPO[PKG]}</code><div class="go2"><a class="first" href="#try"></a><a href="#start">Add it to your app</a><button type="button" data-copy-install>Copy command</button><a href="https://github.com/ikidnapmyself/${REPO[PKG]}">GitHub</a></div></div>
<div class="top"><div class="set" role="group" aria-label="What to show">${Object.entries(VIEWS).map(([id, [label]]) => `<button type="button" data-show="${id}">${label}</button>`).join('')}</div><div class="set" role="group" aria-label="Level of detail"><button type="button" data-level="plain">In plain words</button><button type="button" data-level="code">In code</button></div></div>
<div class="stage"><div class="map" tabindex="0" role="group" aria-label="Diagram of the package. The text below describes the highlighted step.">
  <svg viewBox="0 0 980 455" aria-hidden="true">
    <defs><marker id="how-a" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" markerUnits="userSpaceOnUse" orient="auto"><path d="M0,0L10,5L0,10z" style="fill:var(--ink);stroke:none;opacity:1;animation:none"/></marker></defs>
    ${ZONES.map(([id, x, w, label, y, height]) => `<g class="zone${only(ONLY[id])}" data-owner="${id}"${side(id)}><rect x="${x}" y="${y}" width="${w}" height="${height}" rx="10"/><text x="${x + 12}" y="${y + 28}">${label}</text></g>`).join('')}
    ${Object.entries(EDGES).map(([id, [d, label, x, y, anchor = 'start']]) => `<g class="edge${only(ONLY[id] ?? id.split('_').map(n => ONLY[NODES[n][3]]).find(Boolean))}" data-edge="${id}"><path d="${d}"/><text x="${x}" y="${y}" text-anchor="${anchor}">${label}</text></g>`).join('')}
    ${Object.entries(NODES).map(([id, [x, y, w, owner]]) => `<g class="node${only(ONLY[owner])}" data-node="${id}" data-owner="${owner}"${side(owner)}><rect x="${x}" y="${y}" width="${w}" height="52" rx="8"/><text class="a" x="${x + 11}" y="${y + 22}"></text><text class="b" x="${x + 11}" y="${y + 40}"></text></g>`).join('')}
  </svg>
</div><button type="button" class="explore" data-explore><span>Explore it</span></button></div>
<div class="steps2" role="group" aria-label="Steps">${Object.keys(STEPS).map(id => `<button type="button" data-how-step="${id}">${STEPS[id].name}</button>`).join('')}</div>
<div class="say"><div aria-live="polite"><h3></h3><p></p></div><pre hidden></pre><div class="walkers"><button type="button" data-move="-1">Back</button><button type="button" class="main" data-move="1">Next step</button></div></div>
<div class="get offer v-${OFFER.view}" data-side="billing"><div><h3>${OFFER.title}</h3><p>${OFFER.text}</p></div><div><code>composer require ikidnapmyself/laravel-ai-billing</code><div class="go2" style="margin-top:14px"><a class="first" href="${PKG === 'billing' ? '' : 'https://ikidnapmyself.github.io/laravel-ai-billing/'}#try">Try AI billing</a><button type="button" data-copy-install>Copy command</button><a href="https://github.com/ikidnapmyself/laravel-ai-billing">GitHub</a></div></div></div>`;

const one = selector => root.querySelector(selector);
const all = selector => [...root.querySelectorAll(selector)];
const state = {set: 'risks', ask: RISKS[0], level: 'plain', step: RISKS[0].step, view: START, open: false};

function renderAsks() {
  one('.asks').innerHTML = SETS[state.set].map(q => `<button type="button" data-need="${q.id}">${esc(q.ask)}</button>`).join('');
  all('[data-set]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.set === state.set)));
}

function render(scroll) {
  const {ask, level} = state;
  const mine = Object.keys(NODES).filter(id => NODES[id][3] === PKG);
  const step = state.open ? STEPS[state.step] : {...STEPS[state.step], on: mine, via: Object.keys(EDGES).filter(id => id.split('_').every(n => mine.includes(n)))};
  root.classList.toggle('idle', !state.open);
  root.classList.toggle('code', level === 'code');
  root.dataset.view = state.view;
  one('.map svg').setAttribute('viewBox', VIEWS[state.view][1]);
  all('.set [data-show]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.show === state.view)));
  all('[data-how-step]').forEach(b => b.hidden = !flow().includes(b.dataset.howStep));
  all('[data-need]').forEach(b => b.setAttribute('aria-pressed', String(ask.id === b.dataset.need)));
  all('[data-level]').forEach(b => b.setAttribute('aria-pressed', String(level === b.dataset.level)));
  all('.zone').forEach(g => g.classList.toggle('on', step.on.some(id => NODES[id][3] === g.dataset.owner)));
  all('.node').forEach(g => {
    const [title, note] = NODES[g.dataset.node][level === 'code' ? 5 : 4];
    g.classList.toggle('on', step.on.includes(g.dataset.node));
    g.querySelector('.a').textContent = title;
    g.querySelector('.b').textContent = note;
  });
  all('.edge').forEach(g => g.classList.toggle('on', step.via.includes(g.dataset.edge)));
  all('[data-how-step]').forEach(b => b.dataset.howStep === state.step ? b.setAttribute('aria-current', 'step') : b.removeAttribute('aria-current'));
  one('.say h3').textContent = step.name;
  one('.say p').textContent = level === 'code' ? step.code : step.plain;
  one('.say pre').hidden = level !== 'code';
  one('.say pre').textContent = step.run;
  const at = flow().indexOf(state.step);
  one('[data-move="-1"]').disabled = at === 0;
  one('[data-move="1"]').disabled = at === flow().length - 1;
  one('.get h3').textContent = ask.ask;
  one('.get p').textContent = ask.answer;
  one('.also').hidden = !ask.more;
  [one('.also').textContent, one('.also').dataset.show] = ask.more ?? ['', ''];
  one('.get dl').hidden = !ask.test;
  one('.get .first').textContent = ask.test ? 'Try to break it' : 'Try it in your browser';
  if (ask.test) {
    one('.limit').textContent = ask.limit;
    one('.proof').textContent = ask.test[1];
    one('.proof').href = `https://github.com/ikidnapmyself/${REPO[PKG]}/blob/main/tests/${ask.test[0]}`;
  }
  if (scroll) {
    const map = one('.map');
    const boxes = step.on.map(id => NODES[id]);
    const left = Math.min(...boxes.map(n => n[0])), right = Math.max(...boxes.map(n => n[0] + n[2]));
    map.scrollTo({left: (left + right) / 2 * one('svg').clientWidth / 980 - map.clientWidth / 2, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
    const chips = one('.steps2');
    chips.scrollLeft = one('[aria-current=step]').offsetLeft - chips.offsetLeft - 16;
  }
}

root.addEventListener('click', async event => {
  const button = event.target.closest('button');
  if (!button) return;
  const {need, level, howStep: step, move, set} = button.dataset;
  if ('copyInstall' in button.dataset) {
    try { await navigator.clipboard.writeText(button.closest('.get').querySelector('code').textContent); button.textContent = 'Copied'; } catch { button.textContent = 'Select and copy'; }
    setTimeout(() => button.textContent = 'Copy command', 1600);
    return;
  }
  state.open = true;
  if (set) { state.set = set; renderAsks(); }
  if (set || need) {
    state.ask = need ? SETS[state.set].find(q => q.id === need) : SETS[state.set][0];
    state.step = state.ask.step;
    state.view = STEPS[state.step].view ?? state.view;
  }
  if (button.dataset.show) {
    state.view = button.dataset.show;
    state.step = VIEWS[state.view][2] ?? state.ask.step;
  }
  if (level) state.level = level;
  if (step) state.step = step;
  if (move) state.step = flow()[flow().indexOf(state.step) + Number(move)];
  render(true);
  if ('explore' in button.dataset) one('[aria-current=step]').focus({preventScroll: true});
  if ('jump' in button.dataset) one('.top').scrollIntoView({behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
});
renderAsks();
render(true);
}
