<?php

use Ikidnapmyself\AiBilling\Database\BillingDatabase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return BillingDatabase::connectionName();
    }

    public function up(): void
    {
        Schema::create(BillingDatabase::table('holds'), function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('payer_type');
            $table->string('payer_id', 64);
            $table->string('subject_type');
            $table->string('subject_id', 64);
            $table->string('per', 16);
            // Set while a hold per subject is open, so a subject has one open hold at most.
            $table->string('open_subject', 255)->nullable()->unique();
            $table->char('currency', 3);
            $table->uuid('wallet_account_id');
            $table->uuid('held_account_id');
            $table->bigInteger('amount');
            $table->bigInteger('charged')->nullable();
            // Calls that reused an open hold per subject after the call that placed it.
            $table->unsignedInteger('reuses')->default(0);
            $table->string('status', 16);
            $table->uuid('placed_transaction_id')->nullable();
            $table->uuid('closed_transaction_id')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('expires_at', 6);
            $table->dateTime('closed_at', 6)->nullable();
            $table->index(['status', 'expires_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index(['payer_type', 'payer_id']);
        });

        Schema::create(BillingDatabase::table('call_postings'), function (Blueprint $table) {
            $table->id();
            $table->uuid('call_id');
            $table->string('kind', 16);
            $table->uuid('hold_id')->nullable()->index();
            $table->string('ledger', 64);
            $table->uuid('transaction_id')->nullable();
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->dateTime('created_at', 6);
            $table->unique(['call_id', 'kind']);
            $table->index('created_at');
        });

        Schema::create(BillingDatabase::table('inner_references'), function (Blueprint $table) {
            $table->uuid('call_id')->primary();
            $table->text('reference');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(BillingDatabase::table('inner_references'));
        Schema::dropIfExists(BillingDatabase::table('call_postings'));
        Schema::dropIfExists(BillingDatabase::table('holds'));
    }
};
