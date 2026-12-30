<?php
/**
 * AdminRequestSanitizer registration: method/region definitions
 * legitimately contain &, <, >, quotes, commas, colons, wildcards
 * and JSON. Without registration the strict default HTML-escapes
 * them and values grow on every save. Scoped to this plugin's
 * admin page and the product edit page.
 *
 * @license GNU General Public License v2.0
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
if (class_exists('AdminRequestSanitizer')) {
    $zenxSophSanitizer = AdminRequestSanitizer::getInstance();
    if (method_exists($zenxSophSanitizer, 'addComplexSanitization')) {
        $fields = [];
        $page = ['zenx_sophisticated_shipper'];
        foreach ([
            'method_id', 'method_title', 'method_admin_title', 'method_enabled',
            'method_sort_order', 'method_selection_mode', 'method_selection_values',
            'method_exclude_values', 'method_title_template', 'method_processing_days',
            'method_transit_min', 'method_transit_max', 'method_cutoff_time',
            'method_ship_weekdays', 'method_holidays', 'method_available_from',
            'method_available_to', 'method_handling_fee', 'method_surcharge_flat',
            'method_surcharge_percent', 'method_insurance_percent',
            'method_insurance_flat', 'method_insurance_min', 'method_insurance_max',
            'method_large_threshold', 'method_large_surcharge', 'method_free_over',
            'method_min_charge', 'method_max_charge', 'method_pickup',
            'method_contact_store', 'method_package_weight',
            'method_max_package_weight', 'method_min_shipment_weight',
            'method_max_shipment_weight', 'method_dim_divisor',
            'method_calculator_type', 'method_carrier_services',
            'method_carrier_rate_type', 'method_carrier_residential',
            'method_carrier_markup_percent', 'method_carrier_markup_flat',
            'method_carrier_fallback', 'method_carrier_show_all',
            'method_carrier_declared_value', 'method_carrier_signature',
            'method_carrier_accessorials',
            'region_id', 'region_method_id', 'region_title', 'region_definition',
            'region_basis', 'region_rate_table', 'region_flat_rate',
            'region_per_unit', 'region_percent_rate', 'region_per_item',
            'region_source_company', 'region_source_address', 'region_source_city',
            'region_source_state', 'region_source_postcode', 'region_source_country',
            'region_enabled', 'region_sort_order',
            'test_country', 'test_postcode', 'test_state', 'test_city',
            'test_weight', 'test_value', 'test_quantity', 'test_tag',
            'test_length', 'test_width', 'test_height',
            'import_json', 'action',
        ] as $field) {
            $fields[$field] = ['sanitizerType' => 'PRODUCT_DESC_REGEX', 'method' => 'post', 'pages' => $page];
        }
        foreach ([
            'zenx_soph_tag', 'zenx_soph_individual_rate',
            'zenx_soph_individual_rate_us', 'zenx_soph_individual_rate_ca',
            'zenx_soph_individual_rate_intl',
            'zenx_soph_individual_rate_additional',
            'zenx_soph_individual_rate_max', 'zenx_soph_individual_rate_mode',
            'products_length', 'products_width', 'products_height',
            'product_ships_in_own_box', 'zenx_soph_freight_class',
            'zenx_soph_nmfc', 'zenx_soph_package_type', 'zenx_soph_pallet_qty',
            'zenx_soph_hazmat', 'zenx_soph_stackable',
        ] as $field) {
            $fields[$field] = ['sanitizerType' => 'PRODUCT_DESC_REGEX', 'method' => 'post', 'pages' => ['product']];
        }
        $zenxSophSanitizer->addComplexSanitization($fields);
    }
    unset($zenxSophSanitizer);
}
