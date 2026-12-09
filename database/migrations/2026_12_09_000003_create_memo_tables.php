<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Banking → Credit Memo / Debit Memo
//   CM customer : return / discount on a sales invoice  → lowers AR · Output VAT · returned goods back in stock
//   DM customer : extra charge to a customer            → raises AR · Output VAT
//   DM supplier : return / deduction on a vendor bill   → lowers AP · Input VAT · returned goods out of stock
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('t_memo_master')) {
            Schema::create('t_memo_master', function (Blueprint $t) {
                $t->id();
                $t->string('memo_no', 40)->unique();
                $t->string('memo_type', 2);                       // CM | DM
                $t->string('side', 10);                           // customer | supplier
                $t->date('memo_date');
                $t->string('declared_month', 7);
                $t->unsignedBigInteger('party_id')->nullable();   // m_vendor_customer
                $t->string('ref_invoice_no', 60)->nullable();     // sales invoice / vendor bill it adjusts
                $t->string('ref_document_no', 100)->nullable();
                $t->string('ref_type', 20)->nullable();           // sales | purchases | expenses
                $t->string('document_no', 100)->nullable();       // the memo's own printed no.
                $t->string('account_code', 20)->nullable();       // AR / AP (or cash) side
                $t->string('reason', 60)->nullable();
                $t->string('remarks', 1000)->nullable();
                $t->decimal('net_amount', 18, 4)->default(0);
                $t->decimal('vat_amount', 18, 4)->default(0);
                $t->decimal('exempt_amount', 18, 4)->default(0);
                $t->decimal('zero_rated_amount', 18, 4)->default(0);
                $t->decimal('total', 18, 4)->default(0);
                $t->boolean('return_stock')->default(false);
                $t->string('status', 10)->default('posted');      // posted | void
                $t->unsignedBigInteger('added_by')->index();
                $t->unsignedBigInteger('employee_id')->nullable();
                $t->timestamps();
                $t->index(['added_by', 'memo_type', 'declared_month']);
                $t->index('ref_invoice_no');
            });
        }
        if (!Schema::hasTable('t_memo_detail')) {
            Schema::create('t_memo_detail', function (Blueprint $t) {
                $t->id();
                $t->string('memo_no', 40)->index();
                $t->unsignedBigInteger('ref_line_id')->nullable();
                $t->unsignedBigInteger('item_id')->nullable();
                $t->unsignedBigInteger('unit_type_id')->nullable();
                $t->string('description', 255)->nullable();
                $t->string('account_code', 20)->nullable();
                $t->decimal('quantity', 18, 4)->default(0);
                $t->decimal('unit_price', 18, 4)->default(0);
                $t->string('vat_type', 10)->default('vatable');  // vatable | exempt | zero | nonvat
                $t->decimal('amount', 18, 4)->default(0);        // VAT inclusive
                $t->decimal('net_of_vat', 18, 4)->default(0);
                $t->decimal('vat', 18, 4)->default(0);
                $t->decimal('vat_exempt', 18, 4)->default(0);
                $t->decimal('zero_rated', 18, 4)->default(0);
                $t->decimal('non_vat', 18, 4)->default(0);
                $t->decimal('base_qty', 18, 4)->default(0);      // stock moved, base units
                $t->decimal('unit_cost', 18, 4)->default(0);     // cost per base unit (returns)
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('t_memo_detail');
        Schema::dropIfExists('t_memo_master');
    }
};
