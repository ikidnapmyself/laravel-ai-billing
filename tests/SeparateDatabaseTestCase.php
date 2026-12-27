<?php

namespace Ikidnapmyself\AiBilling\Tests;

/**
 * The ledger, and with it the billing tables, on its own connection with prefixed ledger tables.
 */
abstract class SeparateDatabaseTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $default = $app['config']->get('database.default');
        $app['config']->set('database.connections.ledger', $app['config']->get("database.connections.{$default}"));
        $app['config']->set('ledger.database.connection', 'ledger');
        $app['config']->set('ledger.database.table_prefix', 'acct_');
        $app['config']->set('ai-billing.tables', ['holds' => 'acct_ai_holds', 'call_postings' => 'acct_ai_call_postings', 'inner_references' => 'acct_ai_inner_references']);
    }
}
