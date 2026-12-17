<?php


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * Requests whose bearer token does not verify (expired or revoked sessions) or has no user
     * subject (client-credentials, service tokens) have no initiator. The NOT NULL constraint
     * made those audit rows fail to insert (SQLSTATE 23502, S20-5072).
     *
     * On Postgres this only drops the constraint: no table rewrite.
     *
     * @return void
     */
    public function up()
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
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
     * Fails once any row has a null initiator_id: delete or backfill those rows first.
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
