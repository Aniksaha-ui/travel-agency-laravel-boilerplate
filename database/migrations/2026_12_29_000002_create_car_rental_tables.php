<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateCarRentalTables extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // One row is one real car, so two bookings of the same row can never share a day.
        Schema::create('cars', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('registration_no', 50)->unique();
            $table->string('car_type', 50);
            $table->unsignedTinyInteger('seats');
            $table->string('transmission', 20);
            $table->boolean('with_driver')->default(true);
            $table->string('location');
            $table->decimal('price_per_day', 10, 2);
            $table->string('image')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('car_bookings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booking_id')->unique();
            $table->unsignedBigInteger('car_id');
            $table->date('pickup_date');
            $table->date('return_date');
            $table->string('pickup_address');
            $table->string('phone', 30);
            $table->decimal('total_cost', 10, 2);
            $table->string('status', 20)->default('reserved');
            $table->timestamps();
            $table->index(['car_id', 'return_date']);
            $table->foreign('car_id')->references('id')->on('cars');
        });

        $menuItem = ['location' => 'bottom', 'order' => 5, 'roles' => '["admin"]', 'icon' => 'CarRentalIcon', 'created_at' => now(), 'updated_at' => now()];
        $parentId = DB::table('menu_items')->insertGetId(['title' => 'Car Rental'] + $menuItem);
        DB::table('menu_items')->insert([
            ['title' => 'Cars', 'path' => '/admin/cars', 'parent_id' => $parentId, 'order' => 0] + $menuItem,
            ['title' => 'Car Bookings', 'path' => '/admin/cars/bookings', 'parent_id' => $parentId, 'order' => 1] + $menuItem,
        ]);
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        DB::table('menu_items')->whereIn('path', ['/admin/cars', '/admin/cars/bookings'])->delete();
        DB::table('menu_items')->where('icon', 'CarRentalIcon')->whereNull('parent_id')->delete();
        Schema::dropIfExists('car_bookings');
        Schema::dropIfExists('cars');
    }
}
