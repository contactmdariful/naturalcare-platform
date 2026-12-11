<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Indexes for the admin lists/dashboards that sort or filter by date/status. Additive; each one is skipped if the table/columns are missing, already indexed, or the type cannot be indexed. */
return new class extends Migration
{
    private const INDEXES = [
        'orders' => [['created_at'], ['status', 'created_at'], ['is_deleted', 'created_at']],
        'visitor_events' => [['created_at'], ['visitor_id', 'created_at']],
        'tracking_event_logs' => [['created_at'], ['status', 'created_at']],
        'activity_logs' => [['created_at'], ['entity_type', 'entity_id']],
        'abandoned_checkouts' => [['status', 'created_at'], ['updated_at']],
        'user_roles' => [['user_id', 'role']],
        'sms_logs' => [['status', 'created_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($sets as $cols) {
                if (! Schema::hasColumns($table, $cols) || Schema::hasIndex($table, $cols)) {
                    continue;
                }
                try {
                    Schema::table($table, fn ($t) => $t->index($cols, 'idx_spd_'.$table.'_'.implode('_', $cols)));
                } catch (\Throwable $e) {
                    // unindexable column type or name clash: not worth failing a deploy for
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $sets) {
            foreach ($sets as $cols) {
                try {
                    Schema::table($table, fn ($t) => $t->dropIndex('idx_spd_'.$table.'_'.implode('_', $cols)));
                } catch (\Throwable $e) {
                }
            }
        }
    }
};
