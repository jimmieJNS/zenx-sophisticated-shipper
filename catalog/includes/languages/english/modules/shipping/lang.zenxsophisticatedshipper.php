<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * @license GNU General Public License v2.0
 */
$define = [
    'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_TITLE' => 'zenX Sophisticated Shipper',
    'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_DESCRIPTION' => 'Advanced table-rate shipping with optional live USPS, UPS, FedEx and Freightquote calculators. Configure methods, product selection, regions, source addresses and rates in Tools > zenX Sophisticated Shipper; carrier credentials are in module settings.',
    'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_WAY' => 'Shipping',
    'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_ERROR' => 'Shipping rates are unavailable for this order right now. Please contact us for a shipping quote.',
];
return $define;
