<?php

namespace Ikidnapmyself\AiBilling\Database;

use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Illuminate\Database\Connection;

/**
 * Billing tables live on the ledger's connection, so a hold and its posting commit in one transaction.
 */
final class BillingDatabase
{
    public static function connectionName(): ?string
    {
        return LedgerDatabase::connectionName();
    }

    public static function connection(): Connection
    {
        return LedgerDatabase::connection();
    }

    /**
     * @param  'holds'|'call_postings'|'inner_references'  $name
     */
    public static function table(string $name): string
    {
        $table = config("ai-billing.tables.{$name}");

        return is_string($table) && $table !== '' ? $table : match ($name) {
            'holds' => 'ai_billing_holds',
            'call_postings' => 'ai_call_postings',
            'inner_references' => 'ai_billing_inner_references',
        };
    }
}
