<?php

namespace App\Constants;

/**
 * The admin panel and the customer site use the type to pick the page a notification opens.
 */
class NotificationType
{

    public const REFUND = "refund";
    public const TRANSACTION = "transaction";
    public const BOOKING = "booking";
    public const GUIDE_COST = "guide_cost";
    public const PACKAGE = "package";
    public const REVIEW = "review";
    public const TICKET = "ticket";
    public const TRIP_DRAFT = "trip_draft";
    public const VISA = "visa";
}
