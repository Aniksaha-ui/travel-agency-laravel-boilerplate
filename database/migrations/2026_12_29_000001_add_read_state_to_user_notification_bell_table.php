<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddReadStateToUserNotificationBellTable extends Migration
{
    /**
     * Older databases had this table before its create migration, without these columns.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('user_notification_bell', function (Blueprint $table) {
            if (!Schema::hasColumn('user_notification_bell', 'type')) {
                $table->string('type', 50)->nullable();
            }
            if (!Schema::hasColumn('user_notification_bell', 'reference_id')) {
                $table->unsignedBigInteger('reference_id')->nullable();
            }
            if (!Schema::hasColumn('user_notification_bell', 'is_read')) {
                $table->boolean('is_read')->default(false);
            }
            $table->index('user_id', 'user_notification_bell_user_id_idx');
        });

        // It was latin1, which turns Bangla names and titles into question marks.
        DB::statement('ALTER TABLE user_notification_bell CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        // Until now only ticket updates were saved without a type.
        DB::table('user_notification_bell')->whereNull('type')->update(['type' => 'ticket']);
    }

    /**
     * The columns stay: on newer databases they belong to the create migration.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('user_notification_bell', function (Blueprint $table) {
            $table->dropIndex('user_notification_bell_user_id_idx');
        });
    }
}
