<?php

use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Models\Payment;
use App\Services\AdminActivityLogger;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

test('activity log subject ids are text so ULID subjects fit (MariaDB refused them in an integer column)', function () {
    expect(Schema::getColumnType('admin_activity_logs', 'subject_id'))->toBeIn(['varchar', 'string', 'text']);
});

test('logging an action on a ULID subject keeps the whole id', function () {
    $payment = new Payment(['gateway' => 'razorpay', 'status' => PaymentAttemptStatus::Captured]);
    $payment->id = strtolower((string) Str::ulid());

    $log = AdminActivityLogger::log('payments.rechecked', $payment, ['status' => 'captured'], Admin::factory()->create());

    expect(AdminActivityLog::findOrFail($log->id)->subject_id)->toBe($payment->id);
});
