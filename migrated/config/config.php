<?php
/**
 * MedCare CRM - Configuration
 *
 * Errors are LOGGED, never shown in the page: display_errors = 1 could print
 * file paths, SQL details or a stack trace with the database host and user to
 * any visitor. Notices and deprecations are no longer suppressed, so PHP 8
 * migration problems show up in the error log (the server's error_log setting
 * decides where that is).
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('Asia/Singapore');

define('APP_NAME', 'MedCare CRM');
define('APP_VERSION', '5.7.2-php8'); // Product version (often confused with PHP version!)
define('TAX_RATE', 0.09);              // 9% GST

define('DB_HOST', getenv('DB_HOST'));
define('DB_PORT', getenv('DB_PORT'));
define('DB_USER', getenv('DB_USER'));
define('DB_PASS', getenv('DB_PASS'));
define('DB_NAME', getenv('DB_NAME'));

define('LOG_FILE', dirname(__FILE__) . '/../logs/app.log');
define('LEGACY_CRYPTO_KEY', 'medcare_static_key_2015'); // Legacy static key for mcrypt example
