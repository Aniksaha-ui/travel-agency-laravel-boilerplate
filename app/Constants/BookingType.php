<?php

namespace App\Constants;

class BookingType
{

    public const TRIP = "trip";
    public const PACKAGE = "package";
    public const HOTEL = "hotel";
    public const VISA = "visa";
    public const CAR = "car rental";

    public static function all(): array
    {
        return [
            self::TRIP,
            self::PACKAGE,
            self::HOTEL,
            self::VISA,
            self::CAR,
        ];
    }
}
