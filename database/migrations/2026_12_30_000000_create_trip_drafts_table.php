<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateTripDraftsTable extends Migration
{
    /**
     * Drafts have their own table because everything that reads trips (site, dashboard, reports) must not see them.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('trip_drafts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_id');
            $table->unsignedBigInteger('route_id');
            $table->string('trip_name');
            $table->dateTime('departure_time');
            $table->dateTime('arrival_time');
            $table->string('departure_at')->nullable();
            $table->string('arrival_at')->nullable();
            $table->decimal('price', 8, 2);
            $table->text('description')->nullable();
            $table->string('image', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();
            $table->unique(['route_id', 'departure_time']);
            $table->foreign('route_id')->references('id')->on('routes')->onDelete('cascade');
            $table->foreign('vehicle_id')->references('id')->on('vehicles')->onDelete('cascade');
        });

        DB::table('menu_items')->insert([
            'title' => 'Trip Drafts', 'path' => '/admin/trip-drafts', 'icon' => 'TripManagementIcon', 'location' => 'main',
            'order' => 5, 'roles' => '["admin"]', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        DB::table('menu_items')->where('path', '/admin/trip-drafts')->delete();
        Schema::dropIfExists('trip_drafts');
    }
}
