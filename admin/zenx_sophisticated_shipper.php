<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * Tools > zenX Sophisticated Shipper: table and live-carrier
 * methods, regions, test quote, import/export and instructions.
 * @license GNU General Public License v2.0
 */
require 'includes/application_top.php';
global $db, $messageStack;

function zss_e($s) {
    return htmlspecialchars(is_scalar($s) ? (string)$s : '', ENT_QUOTES, 'UTF-8');
}
function zss_post($key, $default = '') {
    $value = $_POST[$key] ?? null;
    return is_scalar($value) ? trim((string)$value) : $default;
}
function zss_get($key, $default = '') {
    $value = $_GET[$key] ?? null;
    return is_scalar($value) ? trim((string)$value) : $default;
}
function zss_num($key, $default = 0) {
    $value = str_replace(['$', ','], '', zss_post($key));
    return is_numeric($value) ? (float)$value : $default;
}
function zss_int($key, $default = 0) {
    return (int)round(zss_num($key, $default));
}
function zss_table($suffix) {
    global $db;
    $base = 'zenx_soph_' . $suffix;
    $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    if ($prefix === '') {
        return $base;
    }
    try {
        $row = $db->Execute("SELECT TABLE_NAME FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
            . $db->prepare_input($prefix . $base) . "' LIMIT 1");
        if (!$row->EOF) {
            return $prefix . $base;
        }
        $row = $db->Execute("SELECT TABLE_NAME FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
            . $db->prepare_input($base) . "' LIMIT 1");
        return $row->EOF ? $prefix . $base : $base;
    } catch (Throwable $e) {
        return $prefix . $base;
    }
}
function zss_load_module() {
    if (class_exists('zenxsophisticatedshipper')) {
        return true;
    }
    $file = dirname(__DIR__)
        . '/catalog/includes/modules/shipping/zenxsophisticatedshipper.php';
    if (is_file($file)) {
        require_once $file;
    }
    return class_exists('zenxsophisticatedshipper');
}
function zss_redirect($anchor = '') {
    zen_redirect(zen_href_link(FILENAME_ZENX_SOPHISTICATED_SHIPPER) . $anchor);
}
function zss_instructions_html() {
    $file = dirname(__DIR__) . '/INSTRUCTIONS.html';
    if (!is_readable($file)) {
        return '<p>Instructions file not found. See INSTRUCTIONS.md in the plugin folder.</p>';
    }
    $html = (string)file_get_contents($file);
    $start = strpos($html, '<!-- zenx-instructions:start -->');
    $end = strpos($html, '<!-- zenx-instructions:end -->');
    if ($start === false || $end === false || $end <= $start) {
        return '<p>Instructions could not be read. See INSTRUCTIONS.md in the plugin folder.</p>';
    }
    return substr($html, $start, $end - $start);
}

$methodsTable = zss_table('methods');
$regionsTable = zss_table('regions');
$testResults = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sessionToken = is_scalar($_SESSION['securityToken'] ?? null)
        ? (string)$_SESSION['securityToken'] : '';
    if ($sessionToken === '' || !isset($_POST['securityToken'])
        || !is_scalar($_POST['securityToken'])
        || !hash_equals($sessionToken, (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zss_redirect();
    }
    $action = zss_post('action');

    if ($action === 'save_method') {
        $id = zss_int('method_id');
        $title = zss_post('method_title');
        if ($title === '') {
            $messageStack->add_session('Method title is required.', 'error');
            zss_redirect('#methods');
        }
        $mode = strtolower(zss_post('method_selection_mode', 'fallover'));
        if (!in_array($mode, ['fallover', 'all', 'tag', 'category', 'manufacturer', 'product'], true)) {
            $mode = 'fallover';
        }
        $fields = [
            'title' => $title,
            'admin_title' => zss_post('method_admin_title'),
            'enabled' => zss_post('method_enabled') === '1' ? 1 : 0,
            'sort_order' => zss_int('method_sort_order'),
            'selection_mode' => $mode,
            'selection_values' => zss_post('method_selection_values'),
            'exclude_values' => zss_post('method_exclude_values'),
            'title_template' => zss_post('method_title_template'),
            'processing_days' => max(0, zss_int('method_processing_days')),
            'transit_min' => max(0, zss_int('method_transit_min')),
            'transit_max' => max(0, zss_int('method_transit_max')),
            'cutoff_time' => preg_match('/^[0-9]{1,2}:[0-9]{2}$/', zss_post('method_cutoff_time'))
                ? zss_post('method_cutoff_time') : '',
            'ship_weekdays' => zss_post('method_ship_weekdays', '1,2,3,4,5'),
            'holidays' => zss_post('method_holidays'),
            'available_from' => zss_post('method_available_from'),
            'available_to' => zss_post('method_available_to'),
            'handling_fee' => zss_num('method_handling_fee'),
            'surcharge_flat' => zss_num('method_surcharge_flat'),
            'surcharge_percent' => zss_num('method_surcharge_percent'),
            'insurance_percent' => zss_num('method_insurance_percent'),
            'insurance_flat' => zss_num('method_insurance_flat'),
            'insurance_min' => zss_num('method_insurance_min'),
            'insurance_max' => zss_num('method_insurance_max'),
            'large_threshold' => zss_num('method_large_threshold'),
            'large_surcharge' => zss_num('method_large_surcharge'),
            'free_over' => zss_num('method_free_over'),
            'min_charge' => zss_num('method_min_charge'),
            'max_charge' => zss_num('method_max_charge'),
            'pickup' => zss_post('method_pickup') === '1' ? 1 : 0,
            'contact_store' => zss_post('method_contact_store') === '1' ? 1 : 0,
            'package_weight' => zss_num('method_package_weight'),
            'max_package_weight' => zss_num('method_max_package_weight'),
            'min_shipment_weight' => zss_num('method_min_shipment_weight'),
            'max_shipment_weight' => zss_num('method_max_shipment_weight'),
            'dim_divisor' => zss_num('method_dim_divisor'),
            'calculator_type' => in_array(zss_post('method_calculator_type'), ['table','usps','ups','fedex','freightquote'], true) ? zss_post('method_calculator_type') : 'table',
            'carrier_services' => zss_post('method_carrier_services'),
            'carrier_rate_type' => zss_post('method_carrier_rate_type'),
            'carrier_residential' => zss_post('method_carrier_residential') === '1' ? 1 : 0,
            'carrier_markup_percent' => zss_num('method_carrier_markup_percent'),
            'carrier_markup_flat' => zss_num('method_carrier_markup_flat'),
            'carrier_fallback' => zss_post('method_carrier_fallback') === '1' ? 1 : 0,
            'carrier_show_all' => zss_post('method_carrier_show_all') === '1' ? 1 : 0,
            'carrier_declared_value' => zss_post('method_carrier_declared_value') === '1' ? 1 : 0,
            'carrier_signature' => zss_post('method_carrier_signature'),
            'carrier_accessorials' => zss_post('method_carrier_accessorials'),
        ];
        $sets = [];
        foreach ($fields as $column => $value) {
            $sets[] = $column . " = '" . $db->prepare_input((string)$value) . "'";
        }
        if ($id > 0) {
            $db->Execute("UPDATE " . $methodsTable . " SET " . implode(', ', $sets)
                . ", last_modified = now() WHERE id = " . $id);
            $messageStack->add_session('Method saved: ' . $title, 'success');
        } else {
            $db->Execute("INSERT INTO " . $methodsTable . " SET " . implode(', ', $sets)
                . ", date_added = now()");
            $messageStack->add_session('Method added: ' . $title
                . '. Now add at least one region for it below.', 'success');
        }
        zss_redirect('#methods');
    }

    if ($action === 'delete_method') {
        $id = zss_int('method_id');
        if ($id > 0) {
            $db->Execute("DELETE FROM " . $regionsTable . " WHERE method_id = " . $id);
            $db->Execute("DELETE FROM " . $methodsTable . " WHERE id = " . $id);
            $messageStack->add_session('Method and its regions deleted.', 'success');
        }
        zss_redirect('#methods');
    }

    if ($action === 'clone_method') {
        $id = zss_int('method_id');
        $row = $db->Execute("SELECT * FROM " . $methodsTable . " WHERE id = " . $id . " LIMIT 1");
        if (!$row->EOF) {
            $f = $row->fields;
            unset($f['id'], $f['date_added'], $f['last_modified']);
            $f['title'] .= ' (copy)';
            $f['enabled'] = 0;
            $sets = [];
            foreach ($f as $column => $value) {
                $sets[] = $column . " = '" . $db->prepare_input((string)($value ?? '')) . "'";
            }
            $db->Execute("INSERT INTO " . $methodsTable . " SET " . implode(', ', $sets)
                . ", date_added = now()");
            $newId = (int)$db->insert_ID();
            $regions = $db->Execute("SELECT * FROM " . $regionsTable
                . " WHERE method_id = " . $id);
            while (!$regions->EOF) {
                $r = $regions->fields;
                unset($r['id']);
                $r['method_id'] = $newId;
                $rsets = [];
                foreach ($r as $column => $value) {
                    $rsets[] = $column . " = '" . $db->prepare_input((string)($value ?? '')) . "'";
                }
                $db->Execute("INSERT INTO " . $regionsTable . " SET " . implode(', ', $rsets));
                $regions->MoveNext();
            }
            $messageStack->add_session('Method cloned (disabled). Edit and enable it when ready.', 'success');
        }
        zss_redirect('#methods');
    }

    if ($action === 'save_region') {
        $id = zss_int('region_id');
        $methodId = zss_int('region_method_id');
        if ($methodId <= 0) {
            $messageStack->add_session('Choose a method for the region.', 'error');
            zss_redirect('#regions');
        }
        $basis = strtolower(zss_post('region_basis', 'weight'));
        if (!in_array($basis, ['weight', 'value', 'quantity', 'packages'], true)) {
            $basis = 'weight';
        }
        $fields = [
            'method_id' => $methodId,
            'title' => zss_post('region_title'),
            'definition' => zss_post('region_definition'),
            'basis' => $basis,
            'rate_table' => zss_post('region_rate_table'),
            'flat_rate' => zss_num('region_flat_rate'),
            'per_unit' => zss_num('region_per_unit'),
            'percent_rate' => zss_num('region_percent_rate'),
            'per_item' => zss_num('region_per_item'),
            'source_company' => zss_post('region_source_company'),
            'source_address' => zss_post('region_source_address'),
            'source_city' => zss_post('region_source_city'),
            'source_state' => strtoupper(zss_post('region_source_state')),
            'source_postcode' => zss_post('region_source_postcode'),
            'source_country' => strtoupper(zss_post('region_source_country')),
            'enabled' => zss_post('region_enabled') === '1' ? 1 : 0,
            'sort_order' => zss_int('region_sort_order'),
        ];
        $sets = [];
        foreach ($fields as $column => $value) {
            $sets[] = $column . " = '" . $db->prepare_input((string)$value) . "'";
        }
        if ($id > 0) {
            $db->Execute("UPDATE " . $regionsTable . " SET " . implode(', ', $sets)
                . " WHERE id = " . $id);
            $messageStack->add_session('Region saved.', 'success');
        } else {
            $db->Execute("INSERT INTO " . $regionsTable . " SET " . implode(', ', $sets));
            $messageStack->add_session('Region added.', 'success');
        }
        zss_redirect('#regions');
    }

    if ($action === 'delete_region') {
        $id = zss_int('region_id');
        if ($id > 0) {
            $db->Execute("DELETE FROM " . $regionsTable . " WHERE id = " . $id);
            $messageStack->add_session('Region deleted.', 'success');
        }
        zss_redirect('#regions');
    }


    if ($action === 'carrier_examples') {
        // [title, calculator, services, rate type, min shipment, max shipment]
        // Parcel examples stop at the carrier cap; freight activates
        // at 150 so heavy shipments quote freight (+ pickup) only.
        $examples = [
            ['USPS Live Rates', 'usps', 'USPS_GROUND_ADVANTAGE, PRIORITY_MAIL, PRIORITY_MAIL_EXPRESS', 'COMMERCIAL', 0, 70],
            ['UPS Live Rates', 'ups', '03, 12, 02, 13, 01', 'negotiated', 0, 150],
            ['FedEx Live Rates', 'fedex', 'FEDEX_GROUND, FEDEX_HOME_DELIVERY, FEDEX_2_DAY, STANDARD_OVERNIGHT, PRIORITY_OVERNIGHT', 'ACCOUNT', 0, 150],
            ['Freightquote Live Rates', 'freightquote', '', 'LTL', 150, 0],
        ];
        $added = 0;
        foreach ($examples as [$title, $calculator, $services, $rateType, $minShipment, $maxShipment]) {
            $exists = $db->Execute("SELECT id FROM " . $methodsTable
                . " WHERE calculator_type = '" . $db->prepare_input($calculator) . "' LIMIT 1");
            if (!$exists->EOF) continue;
            $db->Execute("INSERT INTO " . $methodsTable
                . " (title, admin_title, enabled, sort_order, selection_mode,"
                . " calculator_type, carrier_services, carrier_rate_type,"
                . " carrier_residential, carrier_fallback, carrier_show_all,"
                . " carrier_declared_value, package_weight, max_package_weight,"
                . " min_shipment_weight, max_shipment_weight,"
                . " date_added) VALUES ('" . $db->prepare_input($title) . "',"
                . " 'Disabled example - add credentials, source and fallback table, then enable',"
                . " 0, 40, 'fallover', '" . $calculator . "', '"
                . $db->prepare_input($services) . "', '" . $db->prepare_input($rateType)
                . "', 1, 1, 1, 1, 0.5, " . ($calculator === 'usps' ? 70 : 150)
                . ", " . (float)$minShipment . ", " . (float)$maxShipment
                . ", now())");
            $newId = (int)$db->insert_ID();
            $db->Execute("INSERT INTO " . $regionsTable
                . " (method_id, title, definition, basis, rate_table, enabled, sort_order)"
                . " VALUES (" . $newId . ", 'United States', 'country:US', 'weight',"
                . " '1:9.95, 5:14.95, 10:19.95, *:0.75/lb', 1, 10)");
            $added++;
        }
        $messageStack->add_session($added > 0
            ? 'Added ' . $added . ' disabled live-carrier example method(s).'
            : 'Live-carrier methods already exist.', 'success');
        zss_redirect('#methods');
    }

    if ($action === 'import') {
        $data = json_decode(zss_post('import_json'), true);
        if (!is_array($data) || !isset($data['methods']) || !is_array($data['methods'])) {
            $messageStack->add_session('Import failed: paste JSON exported from this page.', 'error');
            zss_redirect('#importexport');
        }
        $methodColumns = ['title','admin_title','enabled','sort_order','selection_mode',
            'selection_values','exclude_values','title_template','processing_days',
            'transit_min','transit_max','cutoff_time','ship_weekdays','holidays',
            'available_from','available_to','handling_fee','surcharge_flat',
            'surcharge_percent','insurance_percent','insurance_flat','insurance_min',
            'insurance_max','large_threshold','large_surcharge','free_over',
            'min_charge','max_charge','pickup','contact_store','package_weight',
            'max_package_weight','min_shipment_weight','max_shipment_weight',
            'dim_divisor','calculator_type','carrier_services',
            'carrier_rate_type','carrier_residential','carrier_markup_percent',
            'carrier_markup_flat','carrier_fallback','carrier_show_all',
            'carrier_declared_value','carrier_signature','carrier_accessorials'];
        $regionColumns = ['title','definition','basis','rate_table','flat_rate',
            'per_unit','percent_rate','per_item','source_company','source_address',
            'source_city','source_state','source_postcode','source_country',
            'enabled','sort_order'];
        $imported = 0;
        foreach ($data['methods'] as $method) {
            if (!is_array($method) || trim((string)($method['title'] ?? '')) === '') {
                continue;
            }
            $sets = [];
            foreach ($methodColumns as $column) {
                $sets[] = $column . " = '"
                    . $db->prepare_input((string)($method[$column] ?? '')) . "'";
            }
            $db->Execute("INSERT INTO " . $methodsTable . " SET " . implode(', ', $sets)
                . ", date_added = now()");
            $newId = (int)$db->insert_ID();
            foreach ((array)($method['regions'] ?? []) as $region) {
                if (!is_array($region)) {
                    continue;
                }
                $rsets = ["method_id = " . $newId];
                foreach ($regionColumns as $column) {
                    $rsets[] = $column . " = '"
                        . $db->prepare_input((string)($region[$column] ?? '')) . "'";
                }
                $db->Execute("INSERT INTO " . $regionsTable . " SET " . implode(', ', $rsets));
            }
            $imported++;
        }
        $messageStack->add_session('Imported ' . $imported . ' method(s). Review them before relying on the rates.', 'success');
        zss_redirect('#methods');
    }

    if ($action === 'test') {
        if (zss_load_module()) {
            $module = new zenxsophisticatedshipper();
            $testResults = $module->testQuote([
                'country' => strtoupper(zss_post('test_country', 'US')),
                'postcode' => zss_post('test_postcode'),
                'state' => strtoupper(zss_post('test_state')),
                'state_name' => '',
                'city' => zss_post('test_city'),
            ], zss_num('test_weight'), zss_num('test_value'),
                max(1, zss_num('test_quantity', 1)), zss_post('test_tag'),
                zss_num('test_length'), zss_num('test_width'), zss_num('test_height'));
        }
    }
}

$methods = [];
$rows = $db->Execute("SELECT * FROM " . $methodsTable . " ORDER BY sort_order, id");
while (!$rows->EOF) {
    $methods[] = $rows->fields;
    $rows->MoveNext();
}
$regionsByMethod = [];
$rows = $db->Execute("SELECT * FROM " . $regionsTable . " ORDER BY method_id, sort_order, id");
while (!$rows->EOF) {
    $regionsByMethod[(int)$rows->fields['method_id']][] = $rows->fields;
    $rows->MoveNext();
}
$editMethodId = (int)zss_get('edit_method');
$editRegionId = (int)zss_get('edit_region');
$tokenField = '<input type="hidden" name="securityToken" value="'
    . zss_e($_SESSION['securityToken'] ?? '') . '">';
$formAction = zen_href_link(FILENAME_ZENX_SOPHISTICATED_SHIPPER);
$exportData = ['methods' => []];
foreach ($methods as $method) {
    $copy = $method;
    unset($copy['id'], $copy['date_added'], $copy['last_modified']);
    $copy['regions'] = [];
    foreach ($regionsByMethod[(int)$method['id']] ?? [] as $region) {
        unset($region['id'], $region['method_id']);
        $copy['regions'][] = $region;
    }
    $exportData['methods'][] = $copy;
}

function zss_row($label, $input, $hint = '') {
    echo '<tr><th scope="row">' . zss_e($label) . '</th><td>' . $input;
    if ($hint !== '') {
        echo '<div class="zss-hint">' . zss_e($hint) . '</div>';
    }
    echo '</td></tr>';
}
function zss_text($name, $value, $extra = '') {
    return '<input type="text" name="' . $name . '" value="' . zss_e($value)
        . '" class="form-control" ' . $extra . '>';
}
function zss_area($name, $value, $rows = 3) {
    return '<textarea name="' . $name . '" rows="' . $rows
        . '" class="form-control">' . zss_e($value) . '</textarea>';
}
function zss_select($name, array $options, $current) {
    $html = '<select name="' . $name . '" class="form-control">';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . zss_e($value) . '"'
            . ((string)$value === (string)$current ? ' selected' : '')
            . '>' . zss_e($label) . '</option>';
    }
    return $html . '</select>';
}
function zss_method_form($method, $tokenField, $formAction) {
    $m = array_merge([
        'id' => 0, 'title' => '', 'admin_title' => '', 'enabled' => 1,
        'sort_order' => 10, 'selection_mode' => 'fallover',
        'selection_values' => '', 'exclude_values' => '', 'title_template' => '',
        'processing_days' => 0, 'transit_min' => 0, 'transit_max' => 0,
        'cutoff_time' => '', 'ship_weekdays' => '1,2,3,4,5', 'holidays' => '',
        'available_from' => '', 'available_to' => '', 'handling_fee' => 0,
        'surcharge_flat' => 0, 'surcharge_percent' => 0,
        'insurance_percent' => 0, 'insurance_flat' => 0, 'insurance_min' => 0,
        'insurance_max' => 0, 'large_threshold' => 0, 'large_surcharge' => 0,
        'free_over' => 0, 'min_charge' => 0, 'max_charge' => 0, 'pickup' => 0,
        'contact_store' => 0, 'package_weight' => 0,
        'max_package_weight' => 0, 'min_shipment_weight' => 0,
        'max_shipment_weight' => 0, 'dim_divisor' => 0,
        'calculator_type' => 'table', 'carrier_services' => '',
        'carrier_rate_type' => '', 'carrier_residential' => 1,
        'carrier_markup_percent' => 0, 'carrier_markup_flat' => 0,
        'carrier_fallback' => 1, 'carrier_show_all' => 1,
        'carrier_declared_value' => 1, 'carrier_signature' => '',
        'carrier_accessorials' => '',
    ], is_array($method) ? $method : []);
    ?>
    <form method="post" autocomplete="off" action="<?php echo $formAction; ?>">
    <?php echo $tokenField; ?>
    <input type="hidden" name="action" value="save_method">
    <input type="hidden" name="method_id" value="<?php echo (int)$m['id']; ?>">
    <table class="zss-form">
    <?php
    zss_row('Method title (customer sees)', zss_text('method_title', $m['title'], 'required'));
    zss_row('Admin title / note', zss_text('method_admin_title', $m['admin_title']));
    zss_row('Enabled', zss_select('method_enabled', [1 => 'Yes', 0 => 'No'], $m['enabled']));
    zss_row('Sort order', zss_text('method_sort_order', $m['sort_order'], 'inputmode="numeric"'));
    zss_row('Product selection', zss_select('method_selection_mode', [
        'fallover' => 'Fallover - all products not specifically assigned',
        'all' => 'All products (always offered)',
        'tag' => 'Custom tag (product edit: Sophisticated Shipper Tag)',
        'category' => 'Category IDs (includes subcategories)',
        'manufacturer' => 'Manufacturer IDs or names',
        'product' => 'Product IDs or models',
    ], $m['selection_mode']),
        'A product matched by a specific method (tag/category/manufacturer/product) only ships by its specific methods, plus any All-products methods. Otherwise fallover methods apply.');
    zss_row('Selection values', zss_area('method_selection_values', $m['selection_values'], 2),
        'Comma or newline separated. Leave blank for fallover/all.');
    zss_row('Exclusions', zss_area('method_exclude_values', $m['exclude_values'], 2),
        'Optional. tag:Heavy, category:12, manufacturer:5, product:MODEL, or bare tag/model/ID.');
    zss_row('Title template', zss_text('method_title_template', $m['title_template'],
        'placeholder="{method} | Est. delivery {date}"'),
        'Optional. Placeholders: {method} {date} {ship_date} {transit} {processing} {weight} {packages}. Blank = automatic title with estimated delivery.');
    zss_row('Processing days', zss_text('method_processing_days', $m['processing_days'], 'inputmode="numeric"'),
        '0 = in stock / ready today, ships same business day.');
    zss_row('Transit days (min)', zss_text('method_transit_min', $m['transit_min'], 'inputmode="numeric"'));
    zss_row('Transit days (max)', zss_text('method_transit_max', $m['transit_max'], 'inputmode="numeric"'));
    zss_row('Order cutoff time', zss_text('method_cutoff_time', $m['cutoff_time'], 'placeholder="15:00"'),
        '24-hour HH:MM store time. Orders after cutoff start processing the next shipping day.');
    zss_row('Shipping weekdays', zss_text('method_ship_weekdays', $m['ship_weekdays']),
        '1=Mon ... 7=Sun, comma separated.');
    zss_row('Holidays', zss_area('method_holidays', $m['holidays'], 2),
        'Dates you do not ship, YYYY-MM-DD, comma or newline separated.');
    zss_row('Available from', zss_text('method_available_from', $m['available_from'], 'placeholder="YYYY-MM-DD HH:MM"'));
    zss_row('Available to', zss_text('method_available_to', $m['available_to'], 'placeholder="YYYY-MM-DD HH:MM"'));
    zss_row('Handling fee ($)', zss_text('method_handling_fee', $m['handling_fee'], 'inputmode="decimal"'));
    zss_row('Surcharge flat ($)', zss_text('method_surcharge_flat', $m['surcharge_flat'], 'inputmode="decimal"'));
    zss_row('Surcharge percent (%)', zss_text('method_surcharge_percent', $m['surcharge_percent'], 'inputmode="decimal"'),
        'Percent of the region rate.');
    zss_row('Insurance percent (%)', zss_text('method_insurance_percent', $m['insurance_percent'], 'inputmode="decimal"'),
        'Percent of merchandise value, added to the shipping charge.');
    zss_row('Insurance flat ($)', zss_text('method_insurance_flat', $m['insurance_flat'], 'inputmode="decimal"'));
    zss_row('Insurance minimum ($)', zss_text('method_insurance_min', $m['insurance_min'], 'inputmode="decimal"'));
    zss_row('Insurance maximum ($)', zss_text('method_insurance_max', $m['insurance_max'], 'inputmode="decimal"'),
        '0 = no maximum.');
    zss_row('Large-order threshold ($)', zss_text('method_large_threshold', $m['large_threshold'], 'inputmode="decimal"'));
    zss_row('Large-order surcharge ($)', zss_text('method_large_surcharge', $m['large_surcharge'], 'inputmode="decimal"'));
    zss_row('Free over merchandise ($)', zss_text('method_free_over', $m['free_over'], 'inputmode="decimal"'),
        '0 = never free by threshold. Never-free products still cannot ride a $0 method.');
    zss_row('Minimum charge ($)', zss_text('method_min_charge', $m['min_charge'], 'inputmode="decimal"'));
    zss_row('Maximum charge ($)', zss_text('method_max_charge', $m['max_charge'], 'inputmode="decimal"'),
        '0 = no maximum.');
    zss_row('Store pickup method', zss_select('method_pickup', [0 => 'No', 1 => 'Yes'], $m['pickup']),
        'Pickup titles read Ready today / Ready by date.');
    zss_row('Contact-store method', zss_select('method_contact_store', [0 => 'No', 1 => 'Yes'], $m['contact_store']),
        'Shows the method with contact text instead of a calculated rate.');
    zss_row('Package weight (each)', zss_text('method_package_weight', $m['package_weight'], 'inputmode="decimal"'),
        'Packaging/tare weight added per package, same unit as product weights.');
    zss_row('Max package weight', zss_text('method_max_package_weight', $m['max_package_weight'], 'inputmode="decimal"'),
        'Heavier shipments split into multiple packages for package-basis tables. 0 = one package.');
    zss_row('Min shipment weight', zss_text('method_min_shipment_weight', $m['min_shipment_weight'], 'inputmode="decimal"'),
        'Method only quotes at or over this total shipment weight. 0 = no minimum. For a freight method this is its activation weight: once freight quotes at/over it, every other method except store pickup is hidden.');
    zss_row('Max shipment weight', zss_text('method_max_shipment_weight', $m['max_shipment_weight'], 'inputmode="decimal"'),
        'Method stops quoting over this total shipment weight. 0 = no limit, except parcel carriers still stop at their carrier cap (USPS 70 lb, UPS/FedEx 150 lb total) - set a higher max here only if you really ship multi-package parcel over the cap.');
    zss_row('Dimensional divisor', zss_text('method_dim_divisor', $m['dim_divisor'], 'inputmode="decimal"'),
        'When product dimensions are known: dim weight = L x W x H / divisor (e.g. 139 for inches/lb, 5000 for cm/kg). 0 = off.');
    zss_row('Calculator', zss_select('method_calculator_type', [
        'table' => 'Table rates (no carrier account)',
        'usps' => 'USPS live rates',
        'ups' => 'UPS live rates',
        'fedex' => 'FedEx live rates',
        'freightquote' => 'Freightquote / Navisphere live LTL rates',
    ], $m['calculator_type']),
        'Live methods use the region definition to decide where they apply and the region source address (or global origin) to rate from. The region rate table is the fallback if the carrier cannot quote.');
    zss_row('Carrier services', zss_area('method_carrier_services', $m['carrier_services'], 2),
        'Blank = all returned services. USPS mail classes (PRIORITY_MAIL), UPS codes (03 Ground, 02 2nd Day, 01 Next Day), FedEx service types (FEDEX_GROUND), or Freightquote carrier names.');
    zss_row('Carrier rate type', zss_text('method_carrier_rate_type', $m['carrier_rate_type']),
        'USPS: RETAIL/COMMERCIAL/CONTRACT. UPS: negotiated/list. FedEx: ACCOUNT/LIST/PREFERRED. Freightquote: LTL/TL.');
    zss_row('Residential delivery', zss_select('method_carrier_residential', [1 => 'Yes - rate residential when no company', 0 => 'No - commercial'], $m['carrier_residential']));
    zss_row('Carrier markup percent (%)', zss_text('method_carrier_markup_percent', $m['carrier_markup_percent'], 'inputmode="decimal"'));
    zss_row('Carrier markup flat ($)', zss_text('method_carrier_markup_flat', $m['carrier_markup_flat'], 'inputmode="decimal"'));
    zss_row('Table fallback if carrier fails', zss_select('method_carrier_fallback', [1 => 'Yes', 0 => 'No - hide method'], $m['carrier_fallback']));
    zss_row('Show all carrier services', zss_select('method_carrier_show_all', [1 => 'Yes', 0 => 'Cheapest only'], $m['carrier_show_all']));
    zss_row('Declared value / insurance', zss_select('method_carrier_declared_value', [1 => 'Send value over $100', 0 => 'Do not send'], $m['carrier_declared_value']));
    zss_row('Signature option', zss_text('method_carrier_signature', $m['carrier_signature']),
        'Blank = none. USPS extra-service code, UPS signature/adult, FedEx DIRECT/ADULT/INDIRECT as supported by your account.');
    zss_row('Freight accessorials', zss_text('method_carrier_accessorials', $m['carrier_accessorials']),
        'Freightquote codes, comma separated: RES, LFT, IDL, CON, LTD, TERM, NOTIFY. Residential adds RES+LFT automatically.');
    ?>
    </table>
    <p><button type="submit" class="btn btn-primary"><?php echo (int)$m['id'] > 0 ? 'Save method' : 'Add method'; ?></button></p>
    </form>
    <?php
}
function zss_region_form($region, $methods, $tokenField, $formAction, $defaultMethodId = 0) {
    $r = array_merge([
        'id' => 0, 'method_id' => $defaultMethodId, 'title' => '',
        'definition' => 'country:US', 'basis' => 'weight',
        'rate_table' => '1:7.95, 2:9.95, 5:12.95, *:0.65/lb',
        'flat_rate' => 0, 'per_unit' => 0, 'percent_rate' => 0,
        'per_item' => 0, 'source_company' => '', 'source_address' => '',
        'source_city' => '', 'source_state' => '', 'source_postcode' => '',
        'source_country' => '', 'enabled' => 1, 'sort_order' => 10,
    ], is_array($region) ? $region : []);
    $methodOptions = [];
    foreach ($methods as $method) {
        $methodOptions[(int)$method['id']] = $method['title']
            . ((int)$method['enabled'] ? '' : ' (disabled)');
    }
    ?>
    <form method="post" autocomplete="off" action="<?php echo $formAction; ?>">
    <?php echo $tokenField; ?>
    <input type="hidden" name="action" value="save_region">
    <input type="hidden" name="region_id" value="<?php echo (int)$r['id']; ?>">
    <table class="zss-form">
    <?php
    zss_row('Method', zss_select('region_method_id', $methodOptions, $r['method_id']));
    zss_row('Region title', zss_text('region_title', $r['title'], 'placeholder="United States"'));
    zss_row('Region definition', zss_area('region_definition', $r['definition'], 3),
        'Examples: country:US | country:US, state:NY | country:US, postcode:100* | postcode:10001-10010 | city:New York | country:* | country:US, !state:HI, !state:AK. Kinds combine (AND), values within a kind are OR, ! excludes. Blank = everywhere. Regions are tried in sort order; first match wins.');
    zss_row('Rate basis', zss_select('region_basis', [
        'weight' => 'Weight', 'value' => 'Merchandise value ($)',
        'quantity' => 'Quantity', 'packages' => 'Packages',
    ], $r['basis']));
    zss_row('Rate table', zss_area('region_rate_table', $r['rate_table'], 3),
        'Tiers: 5:12.95 = up to 5 costs 12.95. *:0.65/lb = each unit over the last tier adds 0.65. Block rates: block:5:10 = every started block of 5 costs 10. Blank = no tier charge.');
    zss_row('Flat rate ($)', zss_text('region_flat_rate', $r['flat_rate'], 'inputmode="decimal"'),
        'Added to the tier charge. Use alone (blank table) for a simple flat rate.');
    zss_row('Per unit ($)', zss_text('region_per_unit', $r['per_unit'], 'inputmode="decimal"'),
        'Per basis unit (per lb / per $ / per item / per package), added to the tier charge.');
    zss_row('Percent of value (%)', zss_text('region_percent_rate', $r['percent_rate'], 'inputmode="decimal"'));
    zss_row('Per item ($)', zss_text('region_per_item', $r['per_item'], 'inputmode="decimal"'));
    zss_row('Source company (drop-ship)', zss_text('region_source_company', $r['source_company']),
        'Live-carrier origin for this region. Blank fields use Modules > Shipping > zenX Sophisticated Shipper origin settings.');
    zss_row('Source address', zss_text('region_source_address', $r['source_address']));
    zss_row('Source city', zss_text('region_source_city', $r['source_city']));
    zss_row('Source state/province', zss_text('region_source_state', $r['source_state']));
    zss_row('Source postcode', zss_text('region_source_postcode', $r['source_postcode']));
    zss_row('Source country', zss_text('region_source_country', $r['source_country'], 'placeholder="US"'));
    zss_row('Enabled', zss_select('region_enabled', [1 => 'Yes', 0 => 'No'], $r['enabled']));
    zss_row('Sort order', zss_text('region_sort_order', $r['sort_order'], 'inputmode="numeric"'));
    ?>
    </table>
    <p><button type="submit" class="btn btn-primary"><?php echo (int)$r['id'] > 0 ? 'Save region' : 'Add region'; ?></button></p>
    </form>
    <?php
}
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zss-wrap.zss-wrap{background:#fff;color:#17202a;padding:16px;border-radius:8px}
.zss-wrap.zss-wrap h1,.zss-wrap.zss-wrap h2,.zss-wrap.zss-wrap h3,.zss-wrap.zss-wrap th,.zss-wrap.zss-wrap td,.zss-wrap.zss-wrap label,.zss-wrap.zss-wrap p,.zss-wrap.zss-wrap li{color:#17202a;background:transparent}
.zss-wrap .zss-card{background:#fff;color:#17202a;border:1px solid #ccd6e0;border-radius:8px;padding:14px;margin:14px 0}
.zss-wrap .zss-jump a{display:inline-block;margin:0 6px 6px 0;padding:7px 12px;border:1px solid #17365d;border-radius:6px;background:#fff;color:#17365d;font-weight:700;text-decoration:none}
.zss-wrap .zss-jump a.zss-primary{background:#17365d;color:#fff}
.zss-wrap table.zss-list{width:100%;border-collapse:collapse;background:#fff}
.zss-wrap table.zss-list th,.zss-wrap table.zss-list td{border-bottom:1px solid #dde5ee;padding:7px;text-align:left;vertical-align:top}
.zss-wrap table.zss-form{width:100%;border-collapse:collapse}
.zss-wrap table.zss-form th{width:300px;text-align:left;vertical-align:top;padding:7px 12px 7px 0}
.zss-wrap table.zss-form td{padding:5px 0}
.zss-wrap .form-control{background:#fff;color:#17202a;border:1px solid #9fb3c8;border-radius:5px;padding:6px 8px;max-width:760px;width:100%}
.zss-wrap .zss-hint{color:#44566b;font-size:12px;margin-top:3px;max-width:760px}
.zss-wrap code{background:#eef3f8;color:#17202a;padding:1px 4px;border-radius:3px}
.zss-wrap pre{background:#eef3f8;color:#17202a;padding:10px;overflow:auto}
@media(max-width:760px){.zss-wrap table.zss-form th{width:auto;display:block}.zss-wrap table.zss-form td{display:block}}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid"><div class="zss-wrap">
<h1>zenX Sophisticated Shipper</h1>
<p>Advanced table-rate shipping plus optional live <strong>USPS, UPS, FedEx and Freightquote</strong> calculators. Table methods need no carrier account. For live methods, enter credentials and origin in <strong>Modules &gt; Shipping &gt; zenX Sophisticated Shipper</strong>, then manage methods and regions here.</p>
<nav class="zss-jump">
<a href="#methods">Methods</a><a href="#regions">Regions &amp; rates</a>
<a href="#test">Test quote</a><a href="#importexport">Import / export</a>
<a class="zss-primary" href="#instructions">Instructions</a>
</nav>

<section class="zss-card" id="methods">
<h2>Shipping methods</h2>
<?php if ($methods === []): ?>
<p>No methods yet. Add one below, then add its regions.</p>
<?php else: ?>
<table class="zss-list"><thead><tr>
<th>Title</th><th>Calculator</th><th>Selection</th><th>Regions</th><th>Enabled</th><th>Sort</th><th>Actions</th>
</tr></thead><tbody>
<?php foreach ($methods as $method): ?>
<tr>
<td><strong><?php echo zss_e($method['title']); ?></strong>
<?php if (trim((string)$method['admin_title']) !== ''): ?><div class="zss-hint"><?php echo zss_e($method['admin_title']); ?></div><?php endif; ?></td>
<td><?php echo zss_e($method['calculator_type'] ?? 'table'); ?></td>
<td><?php echo zss_e($method['selection_mode']); ?>
<?php if (trim((string)$method['selection_values']) !== ''): ?><div class="zss-hint"><?php echo zss_e($method['selection_values']); ?></div><?php endif; ?></td>
<td><?php echo count($regionsByMethod[(int)$method['id']] ?? []); ?></td>
<td><?php echo (int)$method['enabled'] ? 'Yes' : 'No'; ?></td>
<td><?php echo (int)$method['sort_order']; ?></td>
<td>
<a class="btn btn-default btn-sm" href="<?php echo zen_href_link(FILENAME_ZENX_SOPHISTICATED_SHIPPER, 'edit_method=' . (int)$method['id']); ?>#methods">Edit</a>
<form method="post" style="display:inline" action="<?php echo $formAction; ?>"><?php echo $tokenField; ?>
<input type="hidden" name="action" value="clone_method">
<input type="hidden" name="method_id" value="<?php echo (int)$method['id']; ?>">
<button type="submit" class="btn btn-default btn-sm">Clone</button></form>
<form method="post" style="display:inline" action="<?php echo $formAction; ?>"
 onsubmit="return confirm('Delete this method and all its regions?');"><?php echo $tokenField; ?>
<input type="hidden" name="action" value="delete_method">
<input type="hidden" name="method_id" value="<?php echo (int)$method['id']; ?>">
<button type="submit" class="btn btn-danger btn-sm">Delete</button></form>
</td></tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
<form method="post" action="<?php echo $formAction; ?>"><?php echo $tokenField; ?>
<input type="hidden" name="action" value="carrier_examples">
<p><button type="submit" class="btn btn-default">Add disabled USPS / UPS / FedEx / Freightquote examples</button></p></form>
<h3><?php echo $editMethodId > 0 ? 'Edit method' : 'Add method'; ?></h3>
<?php
$editMethod = null;
foreach ($methods as $method) {
    if ((int)$method['id'] === $editMethodId) {
        $editMethod = $method;
    }
}
zss_method_form($editMethod, $tokenField, $formAction);
?>
</section>

<section class="zss-card" id="regions">
<h2>Regions &amp; rate tables</h2>
<p>Regions are tried in sort order for each method; the first matching region with a covering rate table wins. Put specific regions (state/city/postcode) before broad ones (country), and a <code>country:*</code> rest-of-world region last.</p>
<?php foreach ($methods as $method): ?>
<h3><?php echo zss_e($method['title']); ?></h3>
<?php $methodRegions = $regionsByMethod[(int)$method['id']] ?? []; ?>
<?php if ($methodRegions === []): ?>
<p class="zss-hint">No regions yet - this method cannot quote until it has one.</p>
<?php else: ?>
<table class="zss-list"><thead><tr>
<th>Region</th><th>Definition</th><th>Basis</th><th>Rate table</th><th>Enabled</th><th>Sort</th><th>Actions</th>
</tr></thead><tbody>
<?php foreach ($methodRegions as $region): ?>
<tr>
<td><?php echo zss_e($region['title']); ?></td>
<td><code><?php echo zss_e($region['definition']); ?></code></td>
<td><?php echo zss_e($region['basis']); ?></td>
<td><code><?php echo zss_e($region['rate_table']); ?></code>
<?php if ((float)$region['flat_rate'] > 0 || (float)$region['per_unit'] > 0 || (float)$region['percent_rate'] > 0 || (float)$region['per_item'] > 0): ?>
<div class="zss-hint">+ flat <?php echo zss_e($region['flat_rate']); ?>, per unit <?php echo zss_e($region['per_unit']); ?>, <?php echo zss_e($region['percent_rate']); ?>% of value, per item <?php echo zss_e($region['per_item']); ?></div>
<?php endif; ?></td>
<td><?php echo (int)$region['enabled'] ? 'Yes' : 'No'; ?></td>
<td><?php echo (int)$region['sort_order']; ?></td>
<td>
<a class="btn btn-default btn-sm" href="<?php echo zen_href_link(FILENAME_ZENX_SOPHISTICATED_SHIPPER, 'edit_region=' . (int)$region['id']); ?>#regions">Edit</a>
<form method="post" style="display:inline" action="<?php echo $formAction; ?>"
 onsubmit="return confirm('Delete this region?');"><?php echo $tokenField; ?>
<input type="hidden" name="action" value="delete_region">
<input type="hidden" name="region_id" value="<?php echo (int)$region['id']; ?>">
<button type="submit" class="btn btn-danger btn-sm">Delete</button></form>
</td></tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
<?php endforeach; ?>
<h3><?php echo $editRegionId > 0 ? 'Edit region' : 'Add region'; ?></h3>
<?php
$editRegion = null;
foreach ($regionsByMethod as $list) {
    foreach ($list as $region) {
        if ((int)$region['id'] === $editRegionId) {
            $editRegion = $region;
        }
    }
}
zss_region_form($editRegion, $methods, $tokenField, $formAction,
    $methods !== [] ? (int)$methods[0]['id'] : 0);
?>
</section>

<section class="zss-card" id="test">
<h2>Test quote</h2>
<p>Rates the fallover/tag methods for a pretend shipment. Category/manufacturer/product methods need a real cart to test.</p>
<form method="post" autocomplete="off" action="<?php echo $formAction; ?>#test">
<?php echo $tokenField; ?>
<input type="hidden" name="action" value="test">
<table class="zss-form">
<?php
zss_row('Country (ISO code)', zss_text('test_country', zss_post('test_country', 'US')));
zss_row('Postcode', zss_text('test_postcode', zss_post('test_postcode')));
zss_row('State code', zss_text('test_state', zss_post('test_state')));
zss_row('City', zss_text('test_city', zss_post('test_city')));
zss_row('Weight', zss_text('test_weight', zss_post('test_weight', '3'), 'inputmode="decimal"'));
zss_row('Merchandise value ($)', zss_text('test_value', zss_post('test_value', '50'), 'inputmode="decimal"'));
zss_row('Quantity', zss_text('test_quantity', zss_post('test_quantity', '1'), 'inputmode="numeric"'));
zss_row('Product tag (optional)', zss_text('test_tag', zss_post('test_tag')));
zss_row('Length', zss_text('test_length', zss_post('test_length', '12'), 'inputmode="decimal"'));
zss_row('Width', zss_text('test_width', zss_post('test_width', '12'), 'inputmode="decimal"'));
zss_row('Height', zss_text('test_height', zss_post('test_height', '12'), 'inputmode="decimal"'));
?>
</table>
<p><button type="submit" class="btn btn-primary">Get test quote</button></p>
</form>
<?php if ($testResults !== null): ?>
<table class="zss-list"><thead><tr><th>Method</th><th>Cost</th><th>Note</th></tr></thead><tbody>
<?php foreach ($testResults as $result): ?>
<tr><td><?php echo zss_e($result['title']); ?></td>
<td><?php echo $result['cost'] === null ? '-' : '$' . number_format((float)$result['cost'], 2); ?></td>
<td><?php echo zss_e($result['note']); ?></td></tr>
<?php endforeach; ?>
<?php if ($testResults === []): ?><tr><td colspan="3">No eligible methods. Check method selection and availability dates.</td></tr><?php endif; ?>
</tbody></table>
<?php endif; ?>
</section>

<section class="zss-card" id="importexport">
<h2>Import / export</h2>
<p>Export copies every method and region as JSON. Import adds methods from pasted JSON (existing methods are kept).</p>
<h3>Export</h3>
<textarea class="form-control" rows="8" readonly onclick="this.select()"><?php
echo zss_e(json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
?></textarea>
<h3>Import</h3>
<form method="post" autocomplete="off" action="<?php echo $formAction; ?>">
<?php echo $tokenField; ?>
<input type="hidden" name="action" value="import">
<textarea name="import_json" rows="8" class="form-control" placeholder="Paste exported JSON here"></textarea>
<p><button type="submit" class="btn btn-primary">Import methods</button></p>
</form>
</section>

<section class="zss-card" id="instructions">
<?php echo zss_instructions_html(); ?>
</section>
</div></div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
