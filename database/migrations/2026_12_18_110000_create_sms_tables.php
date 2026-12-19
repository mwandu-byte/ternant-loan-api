<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * SMS a business sends to its own customers: its own approved sender ID
     * (registered with Kilakona by CareSmart), prepaid credits bought as
     * packages (one credit per SMS segment) and a log of every message.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->unsignedInteger('sms_credits')->default(0)->after('requires_guarantor');
        });

        Schema::create('sms_sender_ids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sender_id', 11);
            $table->string('purpose', 500)->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('admin_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
        });

        Schema::create('sms_packages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->unsignedInteger('credits');
            $table->decimal('price', 15, 2);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('sms_topup_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sms_package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('package_name', 100);
            $table->unsignedInteger('credits');
            $table->decimal('amount', 15, 2);
            $table->string('payment_reference', 100);
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('admin_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->unique('payment_reference');
        });

        Schema::create('sms_credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->integer('change');
            $table->unsignedInteger('balance_after');
            $table->string('reason', 30); // topup | send | refund | adjustment
            $table->string('reference', 191)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['business_id', 'created_at']);
        });

        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('loan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('phone', 20);
            $table->string('recipient_name')->nullable();
            $table->text('body');
            $table->string('sender_id', 11);
            $table->unsignedSmallInteger('segments');
            $table->string('status', 20); // sent | failed
            $table->json('provider_response')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
        Schema::dropIfExists('sms_credit_transactions');
        Schema::dropIfExists('sms_topup_requests');
        Schema::dropIfExists('sms_packages');
        Schema::dropIfExists('sms_sender_ids');

        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('sms_credits');
        });
    }
};
