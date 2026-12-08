<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** «coords»: a house location typed as latitude/longitude (or pasted from a Google Maps link). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE subscriber_locations DROP CONSTRAINT IF EXISTS subscriber_locations_source_check');
        DB::statement("ALTER TABLE subscriber_locations ADD CONSTRAINT subscriber_locations_source_check CHECK (source IS NULL OR source IN ('gps','map','coords'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE subscriber_locations SET source = 'map' WHERE source = 'coords'");
        DB::statement('ALTER TABLE subscriber_locations DROP CONSTRAINT IF EXISTS subscriber_locations_source_check');
        DB::statement("ALTER TABLE subscriber_locations ADD CONSTRAINT subscriber_locations_source_check CHECK (source IS NULL OR source IN ('gps','map'))");
    }
};
