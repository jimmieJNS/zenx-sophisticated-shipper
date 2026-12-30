<?php
/**
 * Product-edit fields for zenX Sophisticated Shipper: shipping
 * tag, individual rates, dimensions, freight data and the
 * Never Free Shipping choice. No core file changes.
 *
 * @license GNU General Public License v2.0
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class zcObserverZenxSophisticatedShipperProduct extends base
{
    private function columnExists(string $column): bool
    {
        global $db;
        static $cache = [];
        if (!isset($cache[$column])) {
            try {
                $row = $db->Execute("SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                    . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                    . $db->prepare_input(TABLE_PRODUCTS) . "' AND COLUMN_NAME = '"
                    . $db->prepare_input($column) . "' LIMIT 1");
                $cache[$column] = !$row->EOF;
            } catch (Throwable $e) {
                $cache[$column] = false;
            }
        }
        return $cache[$column];
    }

    private function individualFields(): array
    {
        return [
            'zenx_soph_individual_rate' => ['Individual Shipping Rate ($)',
                'Fixed shipping for the first unit. Blank = method table rate. 0 = ships for $0.'],
            'zenx_soph_individual_rate_us' => ['Individual Rate - US ($)',
                'Optional. Wins over the default rate for US destinations.'],
            'zenx_soph_individual_rate_ca' => ['Individual Rate - Canada ($)',
                'Optional. Wins over the default rate for Canada.'],
            'zenx_soph_individual_rate_intl' => ['Individual Rate - International ($)',
                'Optional. Wins over the default rate for other countries.'],
            'zenx_soph_individual_rate_additional' => ['Individual Rate - Each Additional Unit ($)',
                'Optional. Blank = same as the first-unit rate.'],
            'zenx_soph_individual_rate_max' => ['Individual Rate - Maximum Per Line ($)',
                'Optional cap on this product line total individual charge.'],
        ];
    }

    private function values(int $productsId): array
    {
        global $db;
        if ($productsId <= 0) {
            return [];
        }
        $cols = array_filter(array_merge(['zenx_soph_tag'],
            array_keys($this->individualFields()),
            ['zenx_soph_individual_rate_mode','products_length','products_width',
                'products_height','product_ships_in_own_box','zenx_soph_freight_class',
                'zenx_soph_nmfc','zenx_soph_package_type','zenx_soph_pallet_qty',
                'zenx_soph_hazmat','zenx_soph_stackable']),
            fn($c) => $this->columnExists($c));
        if ($cols === []) {
            return [];
        }
        try {
            $row = $db->Execute("SELECT " . implode(', ', $cols) . " FROM "
                . TABLE_PRODUCTS . " WHERE products_id = " . $productsId . " LIMIT 1");
            return $row->EOF ? [] : $row->fields;
        } catch (Throwable $e) {
            return [];
        }
    }

    private function knownTags(): array
    {
        global $db;
        $tags = [];
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        foreach ([$prefix . 'zenx_soph_methods', 'zenx_soph_methods'] as $table) {
            try {
                $rows = $db->Execute("SELECT selection_values FROM " . $table
                    . " WHERE selection_mode = 'tag'");
                while (!$rows->EOF) {
                    foreach (preg_split('/[\r\n,;]+/', (string)$rows->fields['selection_values']) as $tag) {
                        $tag = trim($tag);
                        if ($tag !== '') {
                            $tags[$tag] = true;
                        }
                    }
                    $rows->MoveNext();
                }
                break;
            } catch (Throwable $e) {
                continue;
            }
        }
        return array_keys($tags);
    }

    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ADMIN_PRODUCT_COLLECT_INFO_EXTRA_INPUTS',
            'NOTIFY_MODULES_UPDATE_PRODUCT_END',
        ]);
    }

    public function update(&$class, $eventID, $paramsArray = [], &$extraProductInputs = null)
    {
        if ($eventID === 'NOTIFY_ADMIN_PRODUCT_COLLECT_INFO_EXTRA_INPUTS') {
            static $rendered = false;
            if ($rendered || !is_array($extraProductInputs)) {
                return;
            }
            foreach ($extraProductInputs as $existing) {
                if ((string)($existing['label']['field_name'] ?? '') === 'zenx_soph_tag') {
                    return;
                }
            }
            $rendered = true;
            $pInfo = $paramsArray;
            $productsId = isset($pInfo->products_id) ? (int)$pInfo->products_id : 0;
            $values = $this->values($productsId);

            if ($this->columnExists('zenx_soph_tag')) {
                $options = '';
                foreach ($this->knownTags() as $tag) {
                    $options .= '<option value="'
                        . htmlspecialchars($tag, ENT_QUOTES, 'UTF-8') . '">';
                }
                $extraProductInputs[] = [
                    'label' => ['text' => 'Sophisticated Shipper Tag:',
                        'field_name' => 'zenx_soph_tag'],
                    'input' => zen_draw_input_field('zenx_soph_tag',
                        (string)($values['zenx_soph_tag'] ?? ''),
                        'class="form-control" list="zenx_soph_tags" placeholder="blank = fallover methods"')
                        . '<datalist id="zenx_soph_tags">' . $options . '</datalist>'
                        . '<div class="help-block">Assigns this product to methods whose '
                        . 'product selection is Tag with this value. Blank uses fallover methods.</div>',
                ];
            }

            if ($this->columnExists('product_is_always_free_shipping')) {
                $already = false;
                foreach ($extraProductInputs as $existing) {
                    if ((string)($existing['label']['field_name'] ?? '')
                        === 'product_is_always_free_shipping') {
                        $already = true;
                    }
                }
                if (!$already) {
                    $current = isset($pInfo->product_is_always_free_shipping)
                        ? (int)$pInfo->product_is_always_free_shipping : 0;
                    $extraProductInputs[] = [
                        'label' => ['text' => 'Never Free Shipping:',
                            'field_name' => 'product_is_always_free_shipping'],
                        'input' => '<label class="radio-inline">'
                            . zen_draw_radio_field('product_is_always_free_shipping', '3', $current === 3)
                            . 'No, Never Free Shipping</label>'
                            . '<div class="help-block">One of the Always Free Shipping '
                            . 'choices below - picking any other choice there turns this off. '
                            . 'Never-free items do not ride a $0 shipping method (pickup excepted).</div>',
                    ];
                }
            }

            foreach ($this->individualFields() as $column => [$label, $hint]) {
                if (!$this->columnExists($column)) {
                    continue;
                }
                $value = $values[$column] ?? null;
                $extraProductInputs[] = [
                    'label' => ['text' => $label . ':', 'field_name' => $column],
                    'input' => zen_draw_input_field($column,
                        $value === null || $value === '' ? ''
                            : rtrim(rtrim(number_format((float)$value, 4, '.', ''), '0'), '.'),
                        'class="form-control" inputmode="decimal" placeholder="blank = none"')
                        . '<div class="help-block">'
                        . htmlspecialchars($hint, ENT_QUOTES, 'UTF-8') . '</div>',
                ];
            }
            if ($this->columnExists('zenx_soph_individual_rate_mode')) {
                $mode = strtolower(trim((string)($values['zenx_soph_individual_rate_mode'] ?? 'replace')));
                $extraProductInputs[] = [
                    'label' => ['text' => 'Individual Rate Mode:',
                        'field_name' => 'zenx_soph_individual_rate_mode'],
                    'input' => zen_draw_pull_down_menu('zenx_soph_individual_rate_mode', [
                        ['id' => 'replace', 'text' => 'Replace method rate (fixed amount only)'],
                        ['id' => 'add', 'text' => 'Add on top of method rate'],
                    ], $mode === 'add' ? 'add' : 'replace',
                        'class="form-control" id="zenx_soph_individual_rate_mode"'),
                ];
            }
            $extraFields = [
                'products_length' => ['Package Length', 'Product/package length in the dimension unit set in module settings.'],
                'products_width' => ['Package Width', 'Product/package width.'],
                'products_height' => ['Package Height', 'Product/package height.'],
                'zenx_soph_freight_class' => ['Freight Class', 'Freightquote LTL class, e.g. 50, 55, 60, 70, 125.'],
                'zenx_soph_nmfc' => ['NMFC Code', 'Freightquote NMFC code for this product.'],
                'zenx_soph_package_type' => ['Freight Package Type', 'PLT pallet, BOX, CRT crate, etc.'],
                'zenx_soph_pallet_qty' => ['Quantity Per Pallet', 'Units/cartons per pallet for Freightquote. Blank/0 = one package line per unit.'],
            ];
            foreach ($extraFields as $column => [$label, $hint]) {
                if (!$this->columnExists($column)) continue;
                $extraProductInputs[] = [
                    'label' => ['text' => $label . ':', 'field_name' => $column],
                    'input' => zen_draw_input_field($column, (string)($values[$column] ?? ''),
                        'class="form-control"')
                        . '<div class="help-block">' . htmlspecialchars($hint, ENT_QUOTES, 'UTF-8') . '</div>',
                ];
            }
            foreach ([
                'product_ships_in_own_box' => 'Ships In Own Box',
                'zenx_soph_hazmat' => 'Hazardous Material (Freight)',
                'zenx_soph_stackable' => 'Stackable (Freight)',
            ] as $column => $label) {
                if (!$this->columnExists($column)) continue;
                $current = (int)($values[$column] ?? ($column === 'zenx_soph_stackable' ? 1 : 0));
                $extraProductInputs[] = [
                    'label' => ['text' => $label . ':', 'field_name' => $column],
                    'input' => zen_draw_pull_down_menu($column, [
                        ['id' => '0', 'text' => 'No'], ['id' => '1', 'text' => 'Yes'],
                    ], (string)$current, 'class="form-control"'),
                ];
            }
            return;
        }

        if ($eventID === 'NOTIFY_MODULES_UPDATE_PRODUCT_END') {
            $productsId = (int)($paramsArray['products_id'] ?? 0);
            if ($productsId <= 0) {
                return;
            }
            global $db;
            $sets = [];
            if (isset($_POST['zenx_soph_tag']) && is_scalar($_POST['zenx_soph_tag'])
                && $this->columnExists('zenx_soph_tag')) {
                $tag = trim((string)$_POST['zenx_soph_tag']);
                if (strlen($tag) <= 191) {
                    $sets[] = "zenx_soph_tag = '" . $db->prepare_input($tag) . "'";
                }
            }
            foreach (array_keys($this->individualFields()) as $column) {
                if (!isset($_POST[$column]) || !is_scalar($_POST[$column])
                    || !$this->columnExists($column)) {
                    continue;
                }
                $raw = trim(str_replace(['$', ','], '', (string)$_POST[$column]));
                if ($raw === '') {
                    $sets[] = $column . " = NULL";
                } elseif (is_numeric($raw) && (float)$raw >= 0) {
                    $sets[] = $column . " = " . number_format((float)$raw, 4, '.', '');
                }
            }
            if (isset($_POST['zenx_soph_individual_rate_mode'])
                && is_scalar($_POST['zenx_soph_individual_rate_mode'])
                && $this->columnExists('zenx_soph_individual_rate_mode')) {
                $mode = strtolower(trim((string)$_POST['zenx_soph_individual_rate_mode']));
                $sets[] = "zenx_soph_individual_rate_mode = '"
                    . ($mode === 'add' ? 'add' : 'replace') . "'";
            }
            foreach (['products_length','products_width','products_height','zenx_soph_pallet_qty'] as $column) {
                if (isset($_POST[$column]) && is_scalar($_POST[$column]) && $this->columnExists($column)) {
                    $raw = trim((string)$_POST[$column]);
                    if ($raw === '' || (is_numeric($raw) && (float)$raw >= 0)) {
                        $sets[] = $column . ' = ' . number_format((float)$raw, 3, '.', '');
                    }
                }
            }
            foreach (['zenx_soph_freight_class','zenx_soph_nmfc','zenx_soph_package_type'] as $column) {
                if (isset($_POST[$column]) && is_scalar($_POST[$column]) && $this->columnExists($column)) {
                    $sets[] = $column . " = '" . $db->prepare_input(substr(trim((string)$_POST[$column]), 0, 30)) . "'";
                }
            }
            foreach (['product_ships_in_own_box','zenx_soph_hazmat','zenx_soph_stackable'] as $column) {
                if (isset($_POST[$column]) && is_scalar($_POST[$column]) && $this->columnExists($column)) {
                    $sets[] = $column . ' = ' . ((string)$_POST[$column] === '1' ? 1 : 0);
                }
            }
            if ($sets === []) {
                return;
            }
            try {
                $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET "
                    . implode(', ', $sets) . " WHERE products_id = " . $productsId);
            } catch (Throwable $e) {
            }
        }
    }
}
