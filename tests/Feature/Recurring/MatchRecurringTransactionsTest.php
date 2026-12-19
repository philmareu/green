<?php

use App\Enums\MatchSource;
use App\Enums\OccurrenceResolution;
use App\Enums\OccurrenceStatus;
use App\Models\Account;
use App\Models\Occurrence;
use App\Models\Recurring;
use App\Models\Transaction;
use App\Services\Recurring\MatchRecurringTransactions;

beforeEach(function () {
    $this->travelTo('2026-10-21 12:00');
    $this->account = Account::factory()->create();
});

function payment(Account $account, string $date, float $amount, string $name, ?string $merchant = null): Transaction
{
    return Transaction::factory()->for($account)->create([
        'date' => $date,
        'authorized_date' => $date,
        'amount' => $amount,
        'name' => $name,
        'merchant_name' => $merchant,
    ]);
}

function bill(Account $account, array $attributes = []): Recurring
{
    return Recurring::factory()->for($account)->create(['starts_on' => '2026-10-15', ...$attributes]);
}

function matchAccount(Account $account): int
{
    return app(MatchRecurringTransactions::class)->forAccounts([$account->id]);
}

function linkedTo(Recurring $recurring): array
{
    return $recurring->occurrences()->whereNotNull('transaction_id')->with('transaction')->get()
        ->mapWithKeys(fn ($occurrence) => [$occurrence->due_on->toDateString() => $occurrence->transaction->name])
        ->all();
}

it('links the closest payment whose description contains the payee, despite a small price change', function () {
    $comcast = bill($this->account);
    payment($this->account, '2026-10-12', 89.00, 'COMCAST CABLE 1111');
    $closest = payment($this->account, '2026-10-16', 91.20, 'COMCAST CABLE 8823');

    expect(matchAccount($this->account))->toBe(1);

    $occurrence = $comcast->occurrences()->whereDate('due_on', '2026-10-15')->sole();
    expect($occurrence)
        ->transaction_id->toBe($closest->id)
        ->matched_by->toBe(MatchSource::Auto)
        ->and($occurrence->status())->toBe(OccurrenceStatus::Paid);
});

it('never links a payment on amount alone', function () {
    $spotify = bill($this->account, ['name' => 'Spotify', 'payee' => 'spotify', 'amount' => 11, 'starts_on' => '2026-10-20']);
    payment($this->account, '2026-10-20', 11.00, 'SHELL OIL 57442', 'Shell');

    matchAccount($this->account);
    expect(linkedTo($spotify))->toBeEmpty();

    payment($this->account, '2026-10-21', 11.50, 'SPOTIFY USA P2F1A');
    matchAccount($this->account);
    expect(linkedTo($spotify))->toBe(['2026-10-20' => 'SPOTIFY USA P2F1A']);
});

it('only links amounts within the tolerance, unless any amount is allowed', function () {
    $comcast = bill($this->account);
    payment($this->account, '2026-10-15', 120.00, 'COMCAST CABLE 8823');

    matchAccount($this->account);
    expect(linkedTo($comcast))->toBeEmpty();

    $comcast->update(['amount_tolerance' => null]);
    expect(linkedTo($comcast))->toBe(['2026-10-15' => 'COMCAST CABLE 8823']);
});

it('links income only to money coming in', function () {
    $retainer = Recurring::factory()->for($this->account)->income()->create(['starts_on' => '2026-10-20']);
    payment($this->account, '2026-10-20', 2500, 'ACME SUPPLIES');
    payment($this->account, '2026-10-21', -2500, 'ACME CORP PAYMENT');

    matchAccount($this->account);

    expect(linkedTo($retainer))->toBe(['2026-10-20' => 'ACME CORP PAYMENT']);
});

it('never links a transaction again after you unlink it', function () {
    $comcast = bill($this->account);
    payment($this->account, '2026-10-16', 89.00, 'COMCAST CABLE 8823');
    matchAccount($this->account);

    $comcast->occurrences()->whereNotNull('transaction_id')->sole()->unlink();
    matchAccount($this->account);
    $comcast->update(['payee' => 'comcast cable']);

    expect(linkedTo($comcast))->toBeEmpty();
});

it('finds earlier payments when added, but drops older unpaid due dates', function () {
    payment($this->account, '2026-08-14', 89.00, 'COMCAST CABLE 8823');

    $comcast = bill($this->account, ['starts_on' => '2026-06-15']);

    expect(linkedTo($comcast))->toBe(['2026-08-15' => 'COMCAST CABLE 8823'])
        ->and($comcast->occurrences()->whereDate('due_on', '<', '2026-10-15')->pluck('due_on')->map->toDateString()->all())->toBe(['2026-08-15'])
        ->and($comcast->occurrences()->whereDate('due_on', '2026-10-15')->sole()->status())->toBe(OccurrenceStatus::Overdue);
});

it('keeps earlier links when the price changes, and releases them when the payee does', function () {
    payment($this->account, '2026-08-14', 89.00, 'COMCAST CABLE 8823');
    $comcast = bill($this->account, ['starts_on' => '2026-08-15']);
    $manual = payment($this->account, '2026-10-15', 89.00, 'ONLINE PAYMENT 4471');
    $comcast->occurrences()->whereDate('due_on', '2026-10-15')->sole()->link($manual, MatchSource::Manual);

    $comcast->update(['amount' => 120]);
    expect(linkedTo($comcast))->toBe(['2026-08-15' => 'COMCAST CABLE 8823', '2026-10-15' => 'ONLINE PAYMENT 4471']);

    $comcast->update(['payee' => 'xfinity']);
    expect(linkedTo($comcast))->toBe(['2026-10-15' => 'ONLINE PAYMENT 4471']);
});

it('links a postponed bill to a payment near its new date, outside the old date’s window', function () {
    $comcast = bill($this->account);
    $comcast->occurrences()->whereDate('due_on', '2026-10-15')->sole()->update(['postponed_to' => '2026-10-30']);
    $this->travelTo('2026-10-30 12:00');
    payment($this->account, '2026-10-29', 89.00, 'COMCAST CABLE 8823');

    matchAccount($this->account);

    expect(linkedTo($comcast))->toBe(['2026-10-15' => 'COMCAST CABLE 8823']);
});

it('keeps payments on the nearest new due dates when the first due date changes', function () {
    payment($this->account, '2026-08-25', 89.00, 'COMCAST CABLE AUG');
    payment($this->account, '2026-09-25', 89.00, 'COMCAST CABLE SEP');
    $comcast = bill($this->account, ['starts_on' => '2026-08-26']);

    $comcast->update(['starts_on' => '2026-08-16']);

    expect(linkedTo($comcast))->toBe(['2026-08-16' => 'COMCAST CABLE AUG', '2026-09-16' => 'COMCAST CABLE SEP'])
        ->and($comcast->occurrences()->pluck('due_on')->map->toDateString()->all())
        ->toBe(['2026-08-16', '2026-09-16', '2026-10-16', '2026-11-16', '2026-12-16', '2027-01-16']);
});

it('moves due dates you linked by hand, marked paid or skipped along with the schedule', function () {
    $comcast = bill($this->account, ['starts_on' => '2026-10-26']);
    $this->travelTo('2026-12-28 12:00');
    matchAccount($this->account);
    $dueOn = fn (string $date): Occurrence => $comcast->occurrences()->whereDate('due_on', $date)->sole();
    $dueOn('2026-10-26')->update(['resolution' => OccurrenceResolution::Skipped]);
    $dueOn('2026-11-26')->update(['resolution' => OccurrenceResolution::Paid]);
    $dueOn('2026-12-26')->link(payment($this->account, '2026-12-27', 89.00, 'ONLINE PAYMENT 4471'), MatchSource::Manual);

    $comcast->update(['starts_on' => '2026-10-16']);

    expect($comcast->occurrences()->whereDate('due_on', '<', '2027-01-01')->get()
        ->mapWithKeys(fn (Occurrence $occurrence): array => [$occurrence->due_on->toDateString() => $occurrence->status()])->all())
        ->toBe([
            '2026-10-16' => OccurrenceStatus::Skipped,
            '2026-11-16' => OccurrenceStatus::MarkedPaid,
            '2026-12-16' => OccurrenceStatus::Paid,
        ]);
});

it('drops an automatic link, and leaves one made by hand in place, when no new due date is near', function () {
    payment($this->account, '2026-08-25', 89.00, 'COMCAST CABLE AUG');
    $comcast = bill($this->account, ['starts_on' => '2026-08-26']);
    $comcast->occurrences()->whereDate('due_on', '2026-10-26')->sole()
        ->link(payment($this->account, '2026-10-20', 89.00, 'ONLINE PAYMENT 4471'), MatchSource::Manual);

    $comcast->update(['starts_on' => '2026-11-16']);

    expect(linkedTo($comcast))->toBe(['2026-10-26' => 'ONLINE PAYMENT 4471']);
});

it('puts a closed due date that is off the schedule back on it, in place of the open one', function () {
    $comcast = bill($this->account, ['starts_on' => '2026-10-16']);
    Occurrence::factory()->for($comcast)->create(['due_on' => '2026-10-06', 'postponed_to' => '2026-10-12', 'resolution' => OccurrenceResolution::Paid]);

    matchAccount($this->account);

    expect($comcast->occurrences()->whereDate('due_on', '<', '2026-11-01')->get()
        ->map(fn (Occurrence $occurrence): array => [$occurrence->due_on->toDateString(), $occurrence->postponed_to, $occurrence->status()])->all())
        ->toBe([['2026-10-16', null, OccurrenceStatus::MarkedPaid]]);
});
