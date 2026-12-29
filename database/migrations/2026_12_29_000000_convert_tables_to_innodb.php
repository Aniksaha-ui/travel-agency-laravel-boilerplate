<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class ConvertTablesToInnodb extends Migration
{
    /**
     * Most tables were MyISAM, which ignores transactions: a failed booking or payment stayed half saved.
     *
     * @return void
     */
    public function up()
    {
        $tables = DB::select(
            "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'MyISAM'"
        );

        foreach ($tables as $table) {
            DB::statement("ALTER TABLE `{$table->name}` ENGINE = InnoDB");
        }

        // Whole numbers only: the ledger lost the decimals of every payment.
        DB::statement('ALTER TABLE account_history MODIFY amount DECIMAL(12,2) NOT NULL');

        // Longer support messages were cut off after 191 characters.
        DB::statement('ALTER TABLE tickets MODIFY description TEXT NOT NULL');

        // Package bookings stayed "pending" although they were paid, so reports skipped them.
        DB::statement(
            "UPDATE package_bookings pb JOIN bookings b ON b.id = pb.booking_id
             SET pb.payment_status = b.status
             WHERE pb.payment_status = 'pending' AND b.status IN ('paid', 'cancelled')"
        );

        // Cancelling one trip also freed the same seats on other trips.
        DB::statement(
            "UPDATE seat_availablities sa
             JOIN bookings b ON b.trip_id = sa.trip_id AND b.status = 'paid'
             JOIN booking_seats bs ON bs.booking_id = b.id AND bs.seat_id = sa.seat_id
             SET sa.is_available = 0"
        );
    }

    /**
     * Going back to MyISAM would bring the problem back.
     *
     * @return void
     */
    public function down()
    {
        //
    }
}
