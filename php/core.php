<?php
declare(strict_types=1);

// All dates are UTC; display conversion belongs to the client.
date_default_timezone_set("UTC");

require_once __DIR__ . "/Support/helpers.php";
require_once __DIR__ . "/Config/environment.php";
require_once __DIR__ . "/Database/DB.php";
require_once __DIR__ . "/Sms/Gateway.php";
require_once __DIR__ . "/Sms/Service.php";
require_once __DIR__ . "/Sms/Codes.php";
require_once __DIR__ . "/Shop/CheckoutPolicy.php";
require_once __DIR__ . "/Shop/AdminFactor.php";
require_once __DIR__ . "/Shop/Freight.php";
require_once __DIR__ . "/Operations/Status.php";
require_once __DIR__ . "/Storefront/Brand.php";
require_once __DIR__ . "/Storefront/Guides.php";
require_once __DIR__ . "/Shop/Shop.php";
