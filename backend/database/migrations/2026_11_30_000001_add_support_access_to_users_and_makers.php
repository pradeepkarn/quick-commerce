<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Support sign-in (docs/prompts/support-sign-in.md): whether a Super Admin put the account on the support allow-list
 * (and who), when the person themselves allowed it (customers need both), and the last support sign-in. New, empty
 * columns only.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'makers'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('support_allowed_at')->nullable();
                $t->unsignedBigInteger('support_allowed_by_admin_id')->nullable();
                $t->timestamp('support_access_at')->nullable();
                $t->timestamp('last_support_signin_at')->nullable();
                $t->unsignedBigInteger('last_support_admin_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['users', 'makers'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['support_allowed_at', 'support_allowed_by_admin_id', 'support_access_at', 'last_support_signin_at', 'last_support_admin_id']));
        }
    }
};
