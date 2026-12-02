<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Task → Banking → Bank Reconciliation
//   t_bank_recon       one reconciliation of a bank / cash account (draft = saved for later · done = reconciled)
//   t_bank_recon_item  the book transactions ticked as cleared in it (source:id → e.g. rv:12, pv:8, si:40, ap:7, gj:155)
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('t_bank_recon')) {
            Schema::create('t_bank_recon', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('added_by');
                $t->string('account_code', 20);
                $t->date('statement_date');
                $t->decimal('beginning_balance', 18, 2)->default(0);
                $t->decimal('statement_balance', 18, 2)->default(0);
                $t->decimal('cleared_deposits', 18, 2)->default(0);
                $t->decimal('cleared_payments', 18, 2)->default(0);
                $t->decimal('charge_amount', 18, 2)->default(0);
                $t->string('charge_account', 20)->nullable();
                $t->date('charge_date')->nullable();
                $t->decimal('interest_amount', 18, 2)->default(0);
                $t->string('interest_account', 20)->nullable();
                $t->date('interest_date')->nullable();
                $t->string('status', 10)->default('draft');          // draft | done
                $t->string('jv_no', 40)->nullable();                // General Journal entry of the charge / interest
                $t->unsignedBigInteger('employee_id')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->timestamps();
                $t->index(['added_by', 'account_code', 'status'], 'ix_brc_acct');
            });
        }
        if (!Schema::hasTable('t_bank_recon_item')) {
            Schema::create('t_bank_recon_item', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('recon_id');
                $t->unsignedBigInteger('added_by');
                $t->string('account_code', 20);
                $t->string('item_key', 40);                          // rv:12 · pv:8 · si:40 · ap:7 · gj:155
                $t->date('txn_date')->nullable();
                $t->string('reference', 100)->nullable();
                $t->decimal('amount', 18, 2)->default(0);            // + deposit · − payment
                $t->timestamps();
                $t->index('recon_id');
                $t->index(['added_by', 'account_code', 'item_key'], 'ix_bri_key');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('t_bank_recon_item');
        Schema::dropIfExists('t_bank_recon');
    }
};
