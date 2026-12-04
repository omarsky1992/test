<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «sending»: a message a sending round has claimed (so a round running beside it never sends it twice);
 * one left behind by a round that was stopped goes back to «pending» after a few minutes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE whatsapp_outbox DROP CONSTRAINT IF EXISTS whatsapp_outbox_status_check');
        DB::statement("ALTER TABLE whatsapp_outbox ADD CONSTRAINT whatsapp_outbox_status_check CHECK (status IN ('pending','sending','sent','failed','skipped'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE whatsapp_outbox SET status = 'pending' WHERE status = 'sending'");
        DB::statement('ALTER TABLE whatsapp_outbox DROP CONSTRAINT IF EXISTS whatsapp_outbox_status_check');
        DB::statement("ALTER TABLE whatsapp_outbox ADD CONSTRAINT whatsapp_outbox_status_check CHECK (status IN ('pending','sent','failed','skipped'))");
    }
};
