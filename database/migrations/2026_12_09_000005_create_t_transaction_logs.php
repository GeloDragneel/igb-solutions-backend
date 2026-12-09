<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// who inserted / updated / voided / deleted a transaction, when, and the data before and after
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('t_transaction_logs')) return;
        Schema::create('t_transaction_logs', function (Blueprint $t) {
            $t->id();
            $t->string('module', 40);                    // sales · purchases · expenses · purchase_order · receive_inventory · inventory_adjustment · memo · receive_money · pay_bill
            $t->string('action', 20);                    // insert · update · void · cancel · delete · post · status
            $t->string('reference_no', 60)->nullable();  // generated no: invoice no · PO no · GRN no · memo no · RV / PV no
            $t->string('document_no', 100)->nullable();  // the printed document no (OR / SI / DR …)
            $t->string('related_no', 60)->nullable();    // payments: the invoice / bill / PO they are for
            $t->unsignedBigInteger('record_id')->nullable();
            $t->unsignedBigInteger('added_by')->nullable();      // the client account the record belongs to
            $t->string('user_type', 20)->nullable();             // employee · client · client_staff
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->string('user_name', 150)->nullable();
            $t->json('old_data')->nullable();            // { master: {...}, lines: [...] } before
            $t->json('new_data')->nullable();            // after
            $t->json('changes')->nullable();             // master fields that changed: { field: [old, new] }
            $t->string('method', 10)->nullable();
            $t->string('route', 191)->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();

            $t->index(['module', 'reference_no']);
            $t->index('document_no');
            $t->index('related_no');
            $t->index(['added_by', 'created_at']);
            $t->index(['user_type', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('t_transaction_logs');
    }
};
