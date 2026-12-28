<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddCustomerReviewColumnsToGuidePerformancesTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // Visa reviews have no package. Raw SQL because ->change() needs doctrine/dbal.
        DB::statement('ALTER TABLE guide_performances MODIFY package_id BIGINT UNSIGNED NULL');

        Schema::table('guide_performances', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->after('id'); // customer; null when an admin added it
            $table->unsignedBigInteger('booking_id')->nullable()->unique()->after('package_id');
            $table->unsignedBigInteger('visa_application_id')->nullable()->unique()->after('booking_id');
        });
    }

    /**
     * Reverse the migrations. package_id stays nullable so visa reviews are not lost.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('guide_performances', function (Blueprint $table) {
            $table->dropColumn(['user_id', 'booking_id', 'visa_application_id']);
        });
    }
}
