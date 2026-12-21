<?php


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * Requests whose bearer token does not verify (e.g. expired sessions, or a token signed by
     * another key) have no initiator. The NOT NULL constraint
     * made those audit rows fail to insert (SQLSTATE 23502, S20-5072).
     *
     * On Postgres this only drops the constraint: no table rewrite, a brief lock, and it is a
     * no-op if the column is already nullable.
     *
     * @return void
     */
    public function up()
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            // Every request inserts into activity_logs. Fail fast rather than queue the ACCESS
            // EXCLUSIVE lock behind a long transaction and stall those inserts; rerun the
            // migration if it times out. SET LOCAL lasts for the migration's transaction.
            DB::statement("SET LOCAL lock_timeout = '10s'");
            DB::statement('ALTER TABLE activity_logs ALTER COLUMN initiator_id DROP NOT NULL');

            return;
        }

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->uuid('initiator_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Fails once any row has a null initiator_id: backfill those rows first (or keep the column
     * nullable; nothing depends on it being NOT NULL).
     *
     * @return void
     */
    public function down()
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE activity_logs ALTER COLUMN initiator_id SET NOT NULL');

            return;
        }

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->uuid('initiator_id')->nullable(false)->change();
        });
    }
};
