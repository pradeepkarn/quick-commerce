<?php

use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\CustomerOrder;
use App\Services\AdminActivityLogger;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

test('activity log subject ids are text so ULID subjects fit (MariaDB refused them in an integer column)', function () {
    expect(Schema::getColumnType('admin_activity_logs', 'subject_id'))->toBeIn(['varchar', 'string', 'text']);
});

test('logging an action on a ULID subject keeps the whole id', function () {
    $order = new CustomerOrder;
    $order->id = strtolower((string) Str::ulid());

    $log = AdminActivityLogger::log('app_orders.status_advanced', $order, ['status' => 'accepted'], Admin::factory()->create());

    expect(AdminActivityLog::findOrFail($log->id)->subject_id)->toBe($order->id);
});
