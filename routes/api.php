<?php

use App\Http\Controllers\AuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});



Route::post('/login', [AuthController::class, 'login'])->name('login');
Route::post('/register', [AuthController::class, 'register']);



Route::middleware(['auth:sanctum', 'query.monitor'])->group(function () {
    Route::get('/admin/menu', 'Admin\MenuController@index');
});

// For every role. Without query.monitor: both sites call this every minute and would fill query_logs.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/notifications', 'NotificationController@index');
    Route::post('/notifications/read', 'NotificationController@markAsRead');
});

Route::middleware(['auth:sanctum', 'admin', 'query.monitor'])->group(function () {

    /*************************************routes api start**************************************/
    Route::get('admin/dashboard', 'AdminController@dashboard');
    // Route::get('admin/dashboard/databaseList', action: 'AdminController@databaseList');
    Route::get('/admin/routes', 'Admin\RouteController@index');
    Route::get('/admin/routes/dropdown', 'Admin\RouteController@dropdown');
    Route::post('/admin/routes', 'Admin\RouteController@insert');
    Route::get('/admin/routes/{id}', 'Admin\RouteController@findRouteById');
    Route::delete('/admin/routes/{id}', 'Admin\RouteController@delete');

    /*************************************routes api end**************************************/





    /*************************************users api start**************************************/

    Route::get('/admin/users', 'Admin\Users\UserController@index');
    Route::get('/admin/users/{id}/profile', 'Admin\Users\UserController@profile');

    /*************************************users api end**************************************/




    /*************************************vehicles api start**************************************/

    Route::get('/admin/vehicles', 'Admin\Vehicles\VehiclesController@index');
    Route::get('/admin/vehicles/dropdown', 'Admin\Vehicles\VehiclesController@dropdown');
    Route::post('/admin/vehicles', 'Admin\Vehicles\VehiclesController@insert');
    Route::get('/admin/vehicles/{id}', 'Admin\Vehicles\VehiclesController@findVehicleById');
    Route::delete('/admin/vehicles/{id}', 'Admin\Vehicles\VehiclesController@delete');
    Route::post('/admin/trip/vehicle/booking', 'Admin\Vehicles\VehiclesController@vehicleBooking');


    /*************************************vehicles api end**************************************/



    /*************************************seats api start**************************************/

    Route::get('/admin/seat', 'Admin\Seat\SeatController@index');
    Route::post('/admin/seat', 'Admin\Seat\SeatController@insert');
    Route::get('/admin/seat/{id}', 'Admin\Seat\SeatController@findVehicleById');
    Route::delete('/admin/seat/{id}', 'Admin\Seat\SeatController@delete');

    /*************************************seats api end**************************************/

    /*************************************Trips api end**************************************/
    Route::get('/admin/trip', 'Admin\Trip\TripController@index');
    Route::get('/admin/trip/dropdown', 'Admin\Trip\TripController@dropdown');
    Route::post('/admin/trip', 'Admin\Trip\TripController@insert');
    Route::get('/admin/trip/{tripId}', 'Admin\Trip\TripController@inactiveTripByTripId');
    Route::get('/admin/single/trip/{id}', 'Admin\Trip\TripController@singleTrip');
    Route::post('/admin/trip/update/{id}', 'Admin\Trip\TripController@update');
    Route::get('/admin/trip-drafts', 'Admin\Trip\TripDraftController@index');
    Route::post('/admin/trip-drafts/status', 'Admin\Trip\TripDraftController@changeStatus');


    /*************************************seats api end**************************************/

    /*************************************Booking**************************************/
    Route::get('/admin/booking', 'Admin\booking\bookingController@index');
    Route::post('/admin/booking-invoice', 'Admin\booking\bookingController@invoice');
    Route::post('/admin/tripsummery', 'Admin\booking\bookingController@tripwiseBooking');
    Route::post('/admin/dailybookingReport', 'Admin\booking\bookingController@dailybookingReport');

    /*************************************Booking**************************************/





    /***************************************accounting api end ***********************************/
    Route::get('/admin/accountBalance', 'Admin\Reports\ReportController@accountBalance');
    Route::get('/admin/accountHistory/{accountId}', 'Admin\Reports\ReportController@accountHistory');

    /***************************************accounting api end ***********************************/


    /****************************************packages api start ********************************** */

    Route::post('/admin/packages', 'Admin\Package\PackageController@index');
    Route::post('/admin/packages/create', 'Admin\Package\PackageController@create');

    /****************************************packages api start ********************************** */

    /*************************************Visa processing api start**************************************/
    Route::get('admin/visa/countries', 'Admin\Visa\VisaCountryController@index');
    Route::get('admin/visa/countries/dropdown', 'Admin\Visa\VisaCountryController@dropdown');
    Route::post('admin/visa/countries', 'Admin\Visa\VisaCountryController@store');
    Route::get('admin/visa/countries/{id}', 'Admin\Visa\VisaCountryController@show');
    Route::post('admin/visa/countries/update/{id}', 'Admin\Visa\VisaCountryController@update');
    Route::delete('admin/visa/countries/{id}', 'Admin\Visa\VisaCountryController@destroy');

    Route::get('admin/visa/types', 'Admin\Visa\VisaTypeController@index');
    Route::get('admin/visa/types/dropdown', 'Admin\Visa\VisaTypeController@dropdown');
    Route::post('admin/visa/types', 'Admin\Visa\VisaTypeController@store');
    Route::get('admin/visa/types/{id}', 'Admin\Visa\VisaTypeController@show');
    Route::post('admin/visa/types/update/{id}', 'Admin\Visa\VisaTypeController@update');
    Route::delete('admin/visa/types/{id}', 'Admin\Visa\VisaTypeController@destroy');

    Route::get('admin/visa/requirements', 'Admin\Visa\VisaDocumentRequirementController@index');
    Route::post('admin/visa/requirements', 'Admin\Visa\VisaDocumentRequirementController@store');
    Route::get('admin/visa/requirements/{id}', 'Admin\Visa\VisaDocumentRequirementController@show');
    Route::post('admin/visa/requirements/update/{id}', 'Admin\Visa\VisaDocumentRequirementController@update');
    Route::delete('admin/visa/requirements/{id}', 'Admin\Visa\VisaDocumentRequirementController@destroy');

    Route::get('admin/visa/packages', 'Admin\Visa\VisaPackageController@index');
    Route::get('admin/visa/packages/dropdown', 'Admin\Visa\VisaPackageController@dropdown');
    Route::post('admin/visa/packages', 'Admin\Visa\VisaPackageController@store');
    Route::get('admin/visa/packages/{id}', 'Admin\Visa\VisaPackageController@show');
    Route::post('admin/visa/packages/update/{id}', 'Admin\Visa\VisaPackageController@update');
    Route::delete('admin/visa/packages/{id}', 'Admin\Visa\VisaPackageController@destroy');

    Route::get('admin/visa/package-documents', 'Admin\Visa\VisaPackageDocumentController@index');
    Route::get('admin/visa/package-documents/by-package/{visaPackageId}', 'Admin\Visa\VisaPackageDocumentController@listByPackage');
    Route::post('admin/visa/package-documents', 'Admin\Visa\VisaPackageDocumentController@store');
    Route::get('admin/visa/package-documents/{id}', 'Admin\Visa\VisaPackageDocumentController@show');
    Route::post('admin/visa/package-documents/update/{id}', 'Admin\Visa\VisaPackageDocumentController@update');
    Route::delete('admin/visa/package-documents/{id}', 'Admin\Visa\VisaPackageDocumentController@destroy');

    /*************************************Visa processing api end**************************************/

    /*************************************Guide api start **********************************/

    Route::get('admin/guide', 'Admin\guide\guideController@getGuides');
    Route::post('admin/guide', 'Admin\guide\guideController@store');
    Route::get('admin/guide/dropdown', 'Admin\guide\guideController@getGuidesdropdown');
    Route::post('admin/guide/update', 'Admin\guide\guideController@update');
    Route::get('guide/performance', 'Admin\guide\guideController@getGuidePerformance');
    Route::post('guide/performance', 'Admin\guide\guideController@guidePerformance');
    Route::delete('guide/performance/{id}', 'Admin\guide\guideController@deleteGuidePerformance');
    Route::get('admin/guidepackagesassign', 'Admin\guide\guideController@getGuidePackageAssign');
    Route::get('admin/guide/{id}', 'Admin\guide\guideController@getGuideById');


    #Guide api start ********************************** */

    Route::get('admin/refund', 'Admin\refund\refundController@getRefunds');
    Route::post('admin/refund/disburse', 'Admin\refund\refundController@disburseRefund');

    #Hotel management api
    Route::get('admin/hotel', 'Admin\hotel\hotelController@getHotels');
    Route::post('admin/hotel', 'Admin\hotel\hotelController@store');
    Route::post('admin/hotel/update/{hotel_id}', 'Admin\hotel\hotelController@update');

    Route::get('admin/hotel/checkin', 'Admin\hotel\hotelController@hotelCheckinList');
    Route::post('/hotel/update/checkin', 'User\hotel\hotelController@hotelCheckinStatusUpdate');
    Route::get('admin/hotel/bookings', 'Admin\hotel\hotelController@hotelBooking');

    #Car rental api
    Route::get('admin/cars', 'Admin\Car\CarController@index');
    Route::post('admin/cars', 'Admin\Car\CarController@store');
    Route::post('admin/cars/update/{id}', 'Admin\Car\CarController@update');
    Route::delete('admin/cars/{id}', 'Admin\Car\CarController@destroy');
    Route::get('admin/cars/bookings', 'Admin\Car\CarController@bookings');
    Route::post('admin/cars/bookings/status', 'Admin\Car\CarController@changeStatus');

    #transactions and payment api
    Route::get('admin/transaction', 'Admin\transaction\transactionController@getTransactions');


    /*************************************Menu Items api start**************************************/
    Route::get('admin/menu_items', 'Admin\Menu\MenuController@index');
    Route::post('admin/menu_items', 'Admin\Menu\MenuController@store');
    Route::get('admin/menu_items/{id}', 'Admin\Menu\MenuController@show');
    Route::post('admin/menu_items/update/{id}', 'Admin\Menu\MenuController@update'); // Using POST for update to avoid potential method spoofing issues if any
    Route::delete('admin/menu_items/{id}', 'Admin\Menu\MenuController@destroy');
    /*************************************Menu Items api end**************************************/

    /*************************************Blog api start**************************************/
    Route::get('admin/blogs', 'Admin\Blog\BlogController@index');
    Route::post('admin/blogs', 'Admin\Blog\BlogController@store');
    Route::get('admin/blogs/{id}', 'Admin\Blog\BlogController@show');
    Route::post('admin/blogs/update/{id}', 'Admin\Blog\BlogController@update');
    Route::delete('admin/blogs/{id}', 'Admin\Blog\BlogController@destroy');
    /*************************************Blog api end**************************************/

    /*****Tickets */
    Route::get('admin/tickets', 'Admin\tickets\ticketsController@getTickets');
    Route::post('admin/tickets/update/{id}', 'Admin\tickets\ticketsController@updateTicket');
    Route::get('admin/monitoring', 'Admin\monitoring\monitoringController@monitoring');
    #tickets api

    #online payment configure
    Route::get('admin/online-configure', 'Admin\configure\OnlineConfigureController@onlineConfigureList');
    Route::post('admin/online-configure', 'Admin\configure\OnlineConfigureController@storeNewConfigure');
    Route::get('admin/online-configure/{id}', 'Admin\configure\OnlineConfigureController@findConfigureById');
    Route::post('admin/online-configure/update', 'Admin\configure\OnlineConfigureController@updateOnlineConfigure');

    #account history
    Route::post('admin/account-history', 'Admin\account\AccountHistoryController@accountHistory');





    #reports api

    Route::get('/admin/vehiclewisetotalseat', 'Admin\Reports\ReportController@vehicleWiseSeatTotalReport');
    Route::get('/admin/vehiclewiseseat/{id}', 'Admin\Reports\ReportController@vehicleWiseAllSeatReport');
    Route::get('/admin/packageWiseBooking', 'Admin\Reports\ReportController@packageWiseBooking');
    Route::get('/admin/customer-compare', 'Admin\Reports\ReportController@customerCompare');
    Route::post('/admin/useageOfVehicle', 'Admin\Reports\ReportController@useageOfVehicle');
    Route::get('/admin/tripwiseBookingUsers/{id}', 'Admin\Reports\ReportController@tripwiseBookingUsers');
    Route::get('/admin/tripPerformance', 'Admin\Reports\ReportController@tripPerformance');
    Route::get('/admin/packagePerformance', 'Admin\Reports\ReportController@packagePerformance');
    Route::get('/admin/guideEfficency', 'Admin\Reports\ReportController@guideEfficencyReport');
    Route::get('/admin/customerValue', 'Admin\Reports\ReportController@customerValueReport');
    Route::get('/admin/transactionHistory', 'Admin\Reports\ReportController@transactionHistoryReport');
    Route::get('/admin/monthRunningBalance', 'Admin\Reports\ReportController@monthRunningBalanceReport');
    Route::get('/admin/monthlyDailyBalanceReport', 'Admin\Reports\ReportController@dailyBalanceReport');
    Route::get('admin/financial_report', 'Admin\Reports\ReportController@financialReport');
    Route::get('/admin/financial_report/{financialReportId}', 'Admin\Reports\ReportController@financialReportById');


    Route::get('/admin/booking-summary', 'Admin\Reports\ReportController@bookingSummary');
    Route::get('/admin/overall-sales-summary', 'Admin\Reports\ReportController@salesSummary');
    Route::get('/admin/route-wise-sales-summary', 'Admin\Reports\ReportController@routeWiseSalesSummary');
    Route::get('/admin/current-month-trip-sales-report', 'Admin\Reports\ReportController@currentMonthTripSales');


    Route::get('/admin/unpaid-booking-report', 'Admin\Reports\ReportController@unpaidBookingReport');
    Route::get('/admin/ticket-status-report', 'Admin\Reports\ReportController@ticketStatusReport');
    Route::get('/admin/low-occupancy-trip-report', 'Admin\Reports\ReportController@lowOccupancyTripReport');

    Route::get('/admin/user-growth-report', 'Admin\Reports\ReportController@userGrowthReport');
    Route::get('/admin/top-active-customers', 'Admin\Reports\ReportController@topActiveCustomers');
    Route::get('/admin/booking-frequency-per-user', 'Admin\Reports\ReportController@bookingFrequencyPerUser');
    Route::get('/admin/refund-status-report', 'Admin\Reports\ReportController@refundStatusReport');
    Route::get('/admin/avg-booking-value-report', 'Admin\Reports\ReportController@avgBookingValueReport');
    Route::get('/admin/low-performing-packages', 'Admin\Reports\ReportController@lowPerformingPackages');
    Route::get('/admin/high-cancellation-packages', 'Admin\Reports\ReportController@highCancellationPackages');
    Route::get('/admin/package-profit-margin', 'Admin\Reports\ReportController@packageProfitMargin');



    Route::get('/admin/business-overview-report', 'Admin\Reports\ReportController@businessOverviewReport');
    Route::get('/admin/visa-performance-report', 'Admin\Reports\ReportController@visaPerformanceReport');
    Route::get('/admin/car-performance-report', 'Admin\Reports\ReportController@carPerformanceReport');
    Route::get('/admin/hotel-performance-report', 'Admin\Reports\ReportController@hotelPerformanceReport');
    Route::get('/admin/room-type-popularity-report', 'Admin\Reports\ReportController@roomTypePopularityReport');
    Route::get('/admin/refund-reason-analysis', 'Admin\Reports\ReportController@refundReasonAnalysis');
    Route::get('/admin/vehicle-type-performance-report', 'Admin\Reports\ReportController@vehicleTypePerformanceReport');
    Route::get('/admin/package-passenger-summary', 'Admin\Reports\ReportController@packagePassengerSummary');
    Route::get('/admin/city-wise-hotel-revenue', 'Admin\Reports\ReportController@cityWiseHotelRevenue');
    Route::get('/admin/monthly-booking-trend', 'Admin\Reports\ReportController@monthlyBookingTrend');
    Route::get('/admin/payment-method-analytics', 'Admin\Reports\ReportController@paymentMethodAnalytics');
    Route::get('/admin/guide-performance-vs-cost', 'Admin\Reports\ReportController@guidePerformanceVsCost');
    Route::get('/admin/guide-visa-report', 'Admin\Reports\ReportController@guideVisaReport');
    Route::get('/admin/hotel-guest-status-report', 'Admin\Reports\ReportController@hotelGuestStatusReport');
    Route::get('/admin/package-inclusion-revenue', 'Admin\Reports\ReportController@packageInclusionRevenue');
    Route::get('/admin/user-loyalty-analytics', 'Admin\Reports\ReportController@userLoyaltyAnalytics');
    Route::get('/admin/route-efficiency-analytics', 'Admin\Reports\ReportController@routeEfficiencyAnalytics');
    Route::get('/admin/booking-lead-time-analysis', 'Admin\Reports\ReportController@bookingLeadTimeAnalysis');
    Route::get('/admin/occupancy-alert-report', 'Admin\Reports\ReportController@occupancyAlertReport');
    Route::get('/admin/monthly-daily-balance-reports', 'Admin\Reports\ReportController@monthlyDailyBalanceReportsList');

    #reports api



});

/************************************* User api start *******************************/

Route::get('/countries', 'User\Visa\VisaController@countries');
Route::get('/visa-types', 'User\Visa\VisaController@visaTypes');
Route::get('/visa/requirements', 'User\Visa\VisaController@requirements');

Route::post('/trips', 'User\trip\TripController@index');
Route::get('/trip/{id}', 'User\trip\TripController@singleTrip');
Route::get('/packages', 'User\trip\PackageController@getPackages');
Route::get('/packages/{id}', 'User\trip\PackageController@singlePackageInformation');   //can be also used for admin
Route::get('/tripwisepackages/{tripId}', 'User\trip\PackageController@tripwisePackages');
Route::post('/hotels', 'User\hotel\hotelController@index')->name('hotel.list');
Route::get('/hotel/{hotel_id}', 'Admin\hotel\hotelController@getHotelById');
Route::get('/cars', 'User\Car\CarController@index');
Route::get('/cars/{id}', 'User\Car\CarController@show');
Route::get('/guides', 'Admin\guide\guideController@getGuides');

/*************************************Blog api start**************************************/
Route::get('/blogs', 'User\Blog\BlogController@index');
Route::get('/blogs/details/{id}', 'User\Blog\BlogController@show');
/*************************************Blog api end**************************************/

/*************************************Influence api start**********************************/
Route::get('/influence/trending', 'User\InfluenceController@trendingPackages');
Route::get('/influence/recent-activity', 'User\InfluenceController@recentActivity');
Route::get('/influence/statistics', 'User\InfluenceController@siteStatistics');
/*************************************Influence api end**************************************/


// Route::get('admin/guide/{id}', 'Admin\guide\guideController@getGuideById');

Route::middleware(['auth:sanctum', 'users', 'query.monitor'])->group(function () {
    Route::post('/user/tripsummery', 'Admin\booking\bookingController@tripwiseBooking');
    Route::post('/booking', 'User\booking\bookingController@tripBooking');
    Route::post('/mybookings', 'User\booking\bookingController@mybookings');
    Route::post('/invoice', 'User\booking\bookingController@invoice');
    Route::post('/refund', 'User\refund\refundController@refund');
    Route::post('/booking/cancle', 'User\booking\bookingController@cancleBooking');
    Route::post('/packages/booking', 'User\trip\PackageController@packageBooking');
    Route::post('/hotel/booking', 'User\hotel\hotelController@hotelBookings');
    Route::post('/cars/booking', 'User\Car\CarController@book');
    Route::post('/user/createTicket', 'User\ticket\ticketController@createTicket');
    Route::get('/user/ticketList', 'User\ticket\ticketController@ticketList');
    Route::post('/visa/apply', 'User\Visa\VisaApplicationController@apply');
    Route::post('/visa/update/{id}', 'User\Visa\VisaApplicationController@updateApplication');
    Route::delete('/visa/{id}', 'User\Visa\VisaApplicationController@deleteApplication');
    Route::post('/visa/applicant-info', 'User\Visa\VisaApplicationController@storeApplicantInfo');
    Route::post('/visa/applicant-info/update/{applicationId}', 'User\Visa\VisaApplicationController@updateApplicantInfo');
    Route::delete('/visa/applicant-info/{applicationId}', 'User\Visa\VisaApplicationController@deleteApplicantInfo');
    Route::post('/visa/upload-document', 'User\Visa\VisaApplicationController@uploadDocument');
    Route::post('/visa/document/update/{id}', 'User\Visa\VisaApplicationController@updateDocument');
    Route::delete('/visa/document/{id}', 'User\Visa\VisaApplicationController@deleteDocument');
    Route::post('/visa/submit', 'User\Visa\VisaApplicationController@submit');
    Route::post('/visa/pay', 'User\Visa\VisaApplicationController@pay');
    Route::get('/visa/my-applications', 'User\Visa\VisaApplicationController@myApplications');
    Route::get('/visa/my-applications/{id}', 'User\Visa\VisaApplicationController@show');
    Route::get('/my-guide-review/{type}/{id}', 'Admin\guide\guideController@customerReview')
        ->where(['type' => 'booking|visa_application', 'id' => '[0-9]+']);
    Route::post('/my-guide-review/{type}/{id}', 'Admin\guide\guideController@storeCustomerReview')
        ->where(['type' => 'booking|visa_application', 'id' => '[0-9]+']);
});


// Shared by admins and guides. Register each URL once: a repeat in another group replaces this one.
Route::middleware(['auth:sanctum', 'admin:guide', 'query.monitor'])->group(function () {
    Route::get('admin/visa/applications', 'Admin\Visa\VisaApplicationController@index');
    Route::post('admin/visa/applications/update/{id}', 'Admin\Visa\VisaApplicationController@update');
    Route::delete('admin/visa/applications/{id}', 'Admin\Visa\VisaApplicationController@destroy');
    Route::get('admin/visa/applications/{id}', 'Admin\Visa\VisaApplicationController@show');
    Route::post('admin/visa/assign', 'Admin\Visa\VisaApplicationController@assign');
    Route::post('admin/visa/document-verify', 'Admin\Visa\VisaApplicationController@documentVerify');
    Route::post('admin/visa/status-update', 'Admin\Visa\VisaApplicationController@statusUpdate');
    Route::get('admin/visa/print/{id}', 'Admin\Visa\VisaApplicationController@printApplication');
});

/************************************* User api start *******************************/
Route::middleware(['auth:sanctum', 'guide'])->group(function () {
    Route::post('guide/costingByPackageList', 'Admin\guide\guideController@costingByPackageList');
    Route::post('guide/myAssignPackage', 'Admin\guide\guideController@myAssignPackages');
    Route::post('guide/myFeedBackByPackage', 'Admin\guide\guideController@myFeedBackByPackage');
    Route::post('admin/guide/costingbypackage', 'Admin\guide\guideController@costingByPackage');
    Route::post('admin/guide/costingbypackage/update', 'Admin\guide\guideController@updatePackageCosting');
    Route::post('admin/guide/costingbypackage/{id}', 'Admin\guide\guideController@findCostingById');
});






// costing of packages and others



//payment redirect
Route::post('/payment/success', 'User\booking\bookingController@successPayment')->name('payment.success');
Route::post('/users/order/fail', 'User\booking\bookingController@failedPayment')->name('payment.fail');
Route::post('/users/order/cancel', 'User\booking\bookingController@failedPayment')->name('payment.cancel');
Route::post('/visa/payment/success', 'User\Visa\VisaApplicationController@paymentSuccess')->name('visa.payment.success');
Route::post('/visa/payment/fail', 'User\Visa\VisaApplicationController@paymentFailed')->defaults('paymentStatus', 'failed')->name('visa.payment.fail');
Route::post('/visa/payment/cancel', 'User\Visa\VisaApplicationController@paymentFailed')->defaults('paymentStatus', 'cancelled')->name('visa.payment.cancel');
