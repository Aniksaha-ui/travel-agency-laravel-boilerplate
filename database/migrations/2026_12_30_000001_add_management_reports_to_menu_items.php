<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddManagementReportsToMenuItems extends Migration
{
    private const REPORTS = [
        ['Business Overview Report', '/admin/business-overview-report', 'ReportManagementIcon'],
        ['Hotel Performance Report', '/admin/hotel-performance-report', 'HotelManagementIcon'],
        ['Visa Performance Report', '/admin/visa-performance-report', 'VisaManagementIcon'],
        ['Car Rental Performance', '/admin/car-performance-report', 'CarRentalIcon'],
        ['Route Occupancy Report', '/admin/route-occupancy-report', 'RouteManagementIcon'],
        ['Payment Method Report', '/admin/payment-method-report', 'MoneyIcon'],
        ['Guide Revenue vs Cost', '/admin/guide-performance-vs-cost', 'GuideManagementIcon'],
        ['Guide Visa Report', '/admin/guide-visa-report', 'GuideManagementIcon'],
    ];

    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        $parentId = DB::table('menu_items')->where('path', '/admin/financialReport')->value('parent_id');

        // A new database has no menu yet. Its Reports page lists these reports anyway.
        if (!$parentId) {
            return;
        }

        foreach (self::REPORTS as $index => [$title, $path, $icon]) {
            DB::table('menu_items')->insert([
                'title' => $title, 'path' => $path, 'icon' => $icon, 'location' => 'bottom', 'parent_id' => $parentId,
                'order' => 20 + $index, 'roles' => '["admin"]', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        DB::table('menu_items')->whereIn('path', array_column(self::REPORTS, 1))->delete();
    }
}
