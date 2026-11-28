<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Reply options: when the right reply depends on a decision only staff can
 * make (refund, replacement, cancellation, an exception), the writer gives
 * 2 to 4 complete alternative replies, one per outcome, and staff pick one.
 * A list of {label, reply, staff_action, when}; null when the reply does not
 * depend on a decision. `draft` stays the first option's reply.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->jsonb('options')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
