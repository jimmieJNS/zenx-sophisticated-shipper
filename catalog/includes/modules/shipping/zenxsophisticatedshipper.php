<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Sophisticated Shipper - advanced shipping with table rates and optional live
 * USPS, UPS, FedEx and Freightquote (C.H. Robinson Navisphere)
 * calculators. Table methods need no carrier account.
 *
 * Methods are assigned to products by custom tag, category
 * (including subcategories), manufacturer, product ID/model, or
 * as fallover methods covering everything not specifically
 * assigned. Each method has regions (country / postcode /
 * state / city matching with exclusions) and region rates that
 * can be flat, tier tables by weight/value/quantity/packages,
 * per-unit overage, per-item, percentage, or a combination.
 * Mixed carts whose items belong to different methods produce
 * combined options (one choice per product group).
 *
 * @license GNU General Public License v2.0
 */

class zenxsophisticatedshipper extends base
{
    public $code;
    public $title;
    public $description;
    public $icon;
    public $enabled;
    public $sort_order;
    public $tax_class;
    public $tax_basis;
    public $quotes = [];
    protected $_check;
    private $_tableCache = [];
    private $_columnCache = [];
    private $_categoryCache = [];
    private $_tokenCache = [];
    public $lastCarrierError = '';

    public function __construct()
    {
        $this->code = 'zenxsophisticatedshipper';
        $this->title = defined('MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_TITLE')
            ? MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_TITLE
            : 'zenX Sophisticated Shipper';
        $this->description = defined('MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_DESCRIPTION')
            ? MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_DESCRIPTION : '';
        $this->sort_order = defined('MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_SORT_ORDER')
            ? MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_SORT_ORDER : null;
        if ($this->sort_order === null) {
            return;
        }
        $this->icon = '';
        $this->tax_class = (int)$this->cfg('TAX_CLASS', '0');
        $this->tax_basis = $this->cfg('TAX_BASIS', 'Shipping');
        $this->enabled = $this->cfg('STATUS') === 'True';
        if ($this->enabled && function_exists('zen_get_shipping_enabled')) {
            $this->enabled = zen_get_shipping_enabled($this->code);
        }
        $this->update_status();
    }

    public function cfg(string $suffix, string $default = ''): string
    {
        $key = 'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_' . $suffix;
        return defined($key) ? trim((string)constant($key)) : $default;
    }

    private function cfgBool(string $suffix, bool $default = false): bool
    {
        $value = $this->cfg($suffix, $default ? 'True' : 'False');
        return in_array(strtolower($value), ['true', '1', 'yes', 'on'], true);
    }

    private function esc($value): string
    {
        global $db;
        return $db->prepare_input(is_scalar($value) ? (string)$value : '');
    }

    private function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    }

    private function tableExists(string $table): bool
    {
        global $db;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }
        if (!isset($this->_tableCache[$table])) {
            try {
                $row = $db->Execute("SELECT TABLE_NAME FROM information_schema.TABLES"
                    . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                    . $this->esc($table) . "' LIMIT 1");
                $this->_tableCache[$table] = !$row->EOF;
            } catch (Throwable $e) {
                $this->_tableCache[$table] = false;
            }
        }
        return $this->_tableCache[$table];
    }

    public function sophTable(string $suffix): string
    {
        $allowed = ['methods', 'regions'];
        if (!in_array($suffix, $allowed, true)) {
            throw new InvalidArgumentException('Unknown table: ' . $suffix);
        }
        $base = 'zenx_soph_' . $suffix;
        $prefix = $this->dbPrefix();
        if ($prefix === '') {
            return $base;
        }
        $prefixed = $prefix . $base;
        return ($this->tableExists($prefixed) || !$this->tableExists($base))
            ? $prefixed : $base;
    }

    private function columnExists(string $table, string $column): bool
    {
        global $db;
        $key = $table . '.' . $column;
        if (!isset($this->_columnCache[$key])) {
            try {
                $row = $db->Execute("SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                    . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                    . $this->esc($table) . "' AND COLUMN_NAME = '"
                    . $this->esc($column) . "' LIMIT 1");
                $this->_columnCache[$key] = !$row->EOF;
            } catch (Throwable $e) {
                $this->_columnCache[$key] = false;
            }
        }
        return $this->_columnCache[$key];
    }

    public function update_status(): void
    {
        global $order;
        if ($this->enabled && (int)$this->cfg('ZONE', '0') > 0
            && isset($order->delivery['country']['id'])) {
            global $db;
            $check = $db->Execute("SELECT zone_id FROM " . TABLE_ZONES_TO_GEO_ZONES
                . " WHERE geo_zone_id = " . (int)$this->cfg('ZONE', '0')
                . " AND zone_country_id = " . (int)$order->delivery['country']['id']
                . " ORDER BY zone_id");
            if ($check->EOF) {
                $this->enabled = false;
                return;
            }
            $zoneId = (int)($order->delivery['zone_id'] ?? 0);
            if ($zoneId > 0) {
                $found = false;
                while (!$check->EOF) {
                    if ((int)$check->fields['zone_id'] < 1
                        || (int)$check->fields['zone_id'] === $zoneId) {
                        $found = true;
                        break;
                    }
                    $check->MoveNext();
                }
                if (!$found) {
                    $this->enabled = false;
                }
            }
        }
    }

    /* ---------------- schema ---------------- */

    public function createTables(): void
    {
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $this->sophTable('methods') . " (
            id int NOT NULL AUTO_INCREMENT,
            title varchar(191) NOT NULL DEFAULT '',
            admin_title varchar(191) NOT NULL DEFAULT '',
            enabled tinyint NOT NULL DEFAULT 1,
            sort_order int NOT NULL DEFAULT 0,
            selection_mode varchar(20) NOT NULL DEFAULT 'fallover',
            selection_values text,
            exclude_values text,
            title_template varchar(255) NOT NULL DEFAULT '',
            processing_days int NOT NULL DEFAULT 0,
            transit_min int NOT NULL DEFAULT 0,
            transit_max int NOT NULL DEFAULT 0,
            cutoff_time varchar(5) NOT NULL DEFAULT '',
            ship_weekdays varchar(20) NOT NULL DEFAULT '1,2,3,4,5',
            holidays text,
            available_from varchar(19) NOT NULL DEFAULT '',
            available_to varchar(19) NOT NULL DEFAULT '',
            handling_fee decimal(10,2) NOT NULL DEFAULT 0,
            surcharge_flat decimal(10,2) NOT NULL DEFAULT 0,
            surcharge_percent decimal(8,3) NOT NULL DEFAULT 0,
            insurance_percent decimal(8,3) NOT NULL DEFAULT 0,
            insurance_flat decimal(10,2) NOT NULL DEFAULT 0,
            insurance_min decimal(10,2) NOT NULL DEFAULT 0,
            insurance_max decimal(10,2) NOT NULL DEFAULT 0,
            large_threshold decimal(10,2) NOT NULL DEFAULT 0,
            large_surcharge decimal(10,2) NOT NULL DEFAULT 0,
            free_over decimal(10,2) NOT NULL DEFAULT 0,
            min_charge decimal(10,2) NOT NULL DEFAULT 0,
            max_charge decimal(10,2) NOT NULL DEFAULT 0,
            pickup tinyint NOT NULL DEFAULT 0,
            contact_store tinyint NOT NULL DEFAULT 0,
            package_weight decimal(10,3) NOT NULL DEFAULT 0,
            max_package_weight decimal(10,3) NOT NULL DEFAULT 0,
            min_shipment_weight decimal(10,3) NOT NULL DEFAULT 0,
            max_shipment_weight decimal(10,3) NOT NULL DEFAULT 0,
            dim_divisor decimal(10,2) NOT NULL DEFAULT 0,
            calculator_type varchar(20) NOT NULL DEFAULT 'table',
            carrier_services text,
            carrier_rate_type varchar(30) NOT NULL DEFAULT '',
            carrier_residential tinyint NOT NULL DEFAULT 1,
            carrier_markup_percent decimal(8,3) NOT NULL DEFAULT 0,
            carrier_markup_flat decimal(10,2) NOT NULL DEFAULT 0,
            carrier_fallback tinyint NOT NULL DEFAULT 1,
            carrier_show_all tinyint NOT NULL DEFAULT 1,
            carrier_declared_value tinyint NOT NULL DEFAULT 1,
            carrier_signature varchar(30) NOT NULL DEFAULT '',
            carrier_accessorials text,
            date_added datetime DEFAULT NULL,
            last_modified datetime DEFAULT NULL,
            PRIMARY KEY (id), KEY idx_enabled_sort (enabled, sort_order)
            ) DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $this->sophTable('regions') . " (
            id int NOT NULL AUTO_INCREMENT,
            method_id int NOT NULL,
            title varchar(191) NOT NULL DEFAULT '',
            definition text,
            basis varchar(20) NOT NULL DEFAULT 'weight',
            rate_table text,
            flat_rate decimal(10,2) NOT NULL DEFAULT 0,
            per_unit decimal(10,4) NOT NULL DEFAULT 0,
            percent_rate decimal(8,3) NOT NULL DEFAULT 0,
            per_item decimal(10,2) NOT NULL DEFAULT 0,
            source_company varchar(191) NOT NULL DEFAULT '',
            source_address varchar(191) NOT NULL DEFAULT '',
            source_city varchar(100) NOT NULL DEFAULT '',
            source_state varchar(50) NOT NULL DEFAULT '',
            source_postcode varchar(30) NOT NULL DEFAULT '',
            source_country varchar(2) NOT NULL DEFAULT '',
            enabled tinyint NOT NULL DEFAULT 1,
            sort_order int NOT NULL DEFAULT 0,
            PRIMARY KEY (id), KEY idx_method (method_id, enabled, sort_order)
            ) DEFAULT CHARSET=utf8mb4");
        $this->ensureSchemaColumns();
        $this->ensureProductColumns();
        $this->seedExamples();
    }


    public function ensureSchemaColumns(): void
    {
        global $db;
        $add = [
            'methods' => [
                'min_shipment_weight' => "decimal(10,3) NOT NULL DEFAULT 0",
                'max_shipment_weight' => "decimal(10,3) NOT NULL DEFAULT 0",
                'calculator_type' => "varchar(20) NOT NULL DEFAULT 'table'",
                'carrier_services' => 'text',
                'carrier_rate_type' => "varchar(30) NOT NULL DEFAULT ''",
                'carrier_residential' => 'tinyint NOT NULL DEFAULT 1',
                'carrier_markup_percent' => 'decimal(8,3) NOT NULL DEFAULT 0',
                'carrier_markup_flat' => 'decimal(10,2) NOT NULL DEFAULT 0',
                'carrier_fallback' => 'tinyint NOT NULL DEFAULT 1',
                'carrier_show_all' => 'tinyint NOT NULL DEFAULT 1',
                'carrier_declared_value' => 'tinyint NOT NULL DEFAULT 1',
                'carrier_signature' => "varchar(30) NOT NULL DEFAULT ''",
                'carrier_accessorials' => 'text',
            ],
            'regions' => [
                'source_company' => "varchar(191) NOT NULL DEFAULT ''",
                'source_address' => "varchar(191) NOT NULL DEFAULT ''",
                'source_city' => "varchar(100) NOT NULL DEFAULT ''",
                'source_state' => "varchar(50) NOT NULL DEFAULT ''",
                'source_postcode' => "varchar(30) NOT NULL DEFAULT ''",
                'source_country' => "varchar(2) NOT NULL DEFAULT ''",
            ],
        ];
        foreach ($add as $suffix => $columns) {
            $table = $this->sophTable($suffix);
            if (!$this->tableExists($table)) continue;
            foreach ($columns as $column => $definition) {
                if (!$this->columnExists($table, $column)) {
                    try {
                        $db->Execute('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
                        $this->_columnCache[$table . '.' . $column] = true;
                    } catch (Throwable $e) {
                    }
                }
            }
        }
    }

    public function ensureProductColumns(): void
    {
        global $db;
        $columns = [
            'zenx_soph_tag' => "varchar(191) NOT NULL DEFAULT ''",
            'zenx_soph_individual_rate' => "decimal(10,2) DEFAULT NULL",
            'zenx_soph_individual_rate_us' => "decimal(10,2) DEFAULT NULL",
            'zenx_soph_individual_rate_ca' => "decimal(10,2) DEFAULT NULL",
            'zenx_soph_individual_rate_intl' => "decimal(10,2) DEFAULT NULL",
            'zenx_soph_individual_rate_additional' => "decimal(10,2) DEFAULT NULL",
            'zenx_soph_individual_rate_max' => "decimal(10,2) DEFAULT NULL",
            'zenx_soph_individual_rate_mode' => "varchar(10) NOT NULL DEFAULT 'replace'",
            'product_is_always_free_shipping' => "tinyint(1) NOT NULL DEFAULT 0",
            'products_length' => "decimal(10,3) NOT NULL DEFAULT 0",
            'products_width' => "decimal(10,3) NOT NULL DEFAULT 0",
            'products_height' => "decimal(10,3) NOT NULL DEFAULT 0",
            'product_ships_in_own_box' => "tinyint(1) NOT NULL DEFAULT 0",
            'zenx_soph_freight_class' => "varchar(10) NOT NULL DEFAULT ''",
            'zenx_soph_nmfc' => "varchar(30) NOT NULL DEFAULT ''",
            'zenx_soph_package_type' => "varchar(10) NOT NULL DEFAULT 'PLT'",
            'zenx_soph_pallet_qty' => "decimal(12,3) NOT NULL DEFAULT 0",
            'zenx_soph_hazmat' => "tinyint(1) NOT NULL DEFAULT 0",
            'zenx_soph_stackable' => "tinyint(1) NOT NULL DEFAULT 1",
        ];
        foreach ($columns as $column => $definition) {
            if (!$this->columnExists(TABLE_PRODUCTS, $column)) {
                try {
                    $db->Execute("ALTER TABLE " . TABLE_PRODUCTS
                        . " ADD COLUMN " . $column . " " . $definition);
                    $this->_columnCache[TABLE_PRODUCTS . '.' . $column] = true;
                } catch (Throwable $e) {
                    // Guarded everywhere it is read; never fatal.
                }
            }
        }
    }

    private function seedExamples(): void
    {
        global $db;
        $row = $db->Execute("SELECT COUNT(*) AS c FROM " . $this->sophTable('methods'));
        if (!$row->EOF && (int)$row->fields['c'] > 0) {
            return;
        }
        // Table examples cap at 150 (lb) so heavy shipments fall to
        // freight; pickup has no weight cap. Adjust per store.
        $methods = [
            ['Standard Ground', 'Example - edit or disable', 10, 'fallover', '', 1, 3, 5, 0, 0, 150],
            ['Express', 'Example - edit or disable', 20, 'fallover', '', 0, 1, 2, 0, 0, 150],
            ['Store Pickup', 'Example - edit or disable', 30, 'fallover', '', 0, 0, 0, 1, 0, 0],
        ];
        $ids = [];
        foreach ($methods as [$title, $admin, $sort, $mode, $values, $proc, $tmin, $tmax, $pickup, $contact, $maxShipment]) {
            $db->Execute("INSERT INTO " . $this->sophTable('methods')
                . " (title, admin_title, enabled, sort_order, selection_mode,"
                . " selection_values, processing_days, transit_min, transit_max,"
                . " pickup, contact_store, package_weight, max_package_weight,"
                . " max_shipment_weight, date_added) VALUES ('"
                . $this->esc($title) . "', '"
                . $this->esc($admin) . "', 1, " . (int)$sort . ", '" . $mode
                . "', '" . $this->esc($values) . "', " . (int)$proc . ", "
                . (int)$tmin . ", " . (int)$tmax . ", " . (int)$pickup . ", "
                . (int)$contact . ", 0.5, 70, " . (float)$maxShipment
                . ", now())");
            $ids[$title] = (int)$db->insert_ID();
        }
        $regions = [
            [$ids['Standard Ground'], 'United States', 'country:US', 'weight',
                "1:7.95, 2:9.95, 5:12.95, 10:16.95, 20:22.95, 50:34.95, *:0.65/lb"],
            [$ids['Standard Ground'], 'Canada', 'country:CA', 'weight',
                "1:19.95, 2:24.95, 5:34.95, 10:49.95, *:2.50/lb"],
            [$ids['Standard Ground'], 'Rest of world', 'country:*', 'weight',
                "1:39.95, 2:49.95, 5:79.95, *:6.00/lb"],
            [$ids['Express'], 'United States', 'country:US', 'weight',
                "1:24.95, 2:29.95, 5:39.95, 10:54.95, *:2.25/lb"],
            [$ids['Express'], 'Rest of world', 'country:*', 'weight',
                "1:69.95, 5:119.95, *:9.00/lb"],
            [$ids['Store Pickup'], 'Pickup', 'country:*', 'weight', '*:0'],
        ];
        $sort = 10;
        foreach ($regions as [$methodId, $title, $definition, $basis, $table]) {
            $db->Execute("INSERT INTO " . $this->sophTable('regions')
                . " (method_id, title, definition, basis, rate_table, enabled,"
                . " sort_order) VALUES (" . (int)$methodId . ", '"
                . $this->esc($title) . "', '" . $this->esc($definition)
                . "', '" . $basis . "', '" . $this->esc($table) . "', 1, "
                . $sort . ")");
            $sort += 10;
        }
    }

    /* ---------------- region matching ---------------- */

    public static function normalizePostcode(string $postcode): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $postcode));
    }

    public static function postcodeTokenMatches(string $token, string $postcode): bool
    {
        $raw = trim($token);
        $postcode = self::normalizePostcode($postcode);
        if ($raw === '' || $postcode === '') {
            return false;
        }
        if ($raw === '*') {
            return true;
        }
        if (substr($raw, -1) === '*') {
            $prefix = self::normalizePostcode(substr($raw, 0, -1));
            return $prefix === '' || strpos($postcode, $prefix) === 0;
        }
        return self::normalizePostcode($raw) === $postcode;
    }

    private static function postcodeMatches(string $value, string $postcode): bool
    {
        $value = trim($value);
        if ($value === '*') {
            return true;
        }
        if (preg_match('/^([A-Za-z0-9]+)\s*-\s*([A-Za-z0-9]+)$/', $value, $m)) {
            $pc = self::normalizePostcode($postcode);
            $from = self::normalizePostcode($m[1]);
            $to = self::normalizePostcode($m[2]);
            if (is_numeric($pc) && is_numeric($from) && is_numeric($to)) {
                return (float)$pc >= (float)$from && (float)$pc <= (float)$to;
            }
            return strcmp($pc, $from) >= 0 && strcmp($pc, $to) <= 0;
        }
        return self::postcodeTokenMatches($value, $postcode);
    }

    /**
     * Region definition: comma/newline separated tokens, kinds
     * combine with AND across kinds and OR within a kind.
     * Tokens: country:US, state:NY, state:New York, city:New York,
     * zone:FL, postcode:10001, postcode:100*, postcode:10001-10010,
     * bare postcodes, US:10001 legacy form. Prefix ! to exclude.
     * Empty definition matches everywhere.
     */
    public static function regionMatches(string $definition, array $dest): bool
    {
        $definition = trim($definition);
        if ($definition === '') {
            return true;
        }
        $country = strtoupper(trim((string)($dest['country'] ?? '')));
        $postcode = trim((string)($dest['postcode'] ?? ''));
        $stateCode = strtoupper(trim((string)($dest['state'] ?? '')));
        $stateName = strtolower(trim((string)($dest['state_name'] ?? '')));
        $city = strtolower(trim((string)($dest['city'] ?? '')));
        $groups = [];
        foreach (preg_split('/[\r\n,;]+/', $definition) as $raw) {
            $token = trim($raw);
            if ($token === '') {
                continue;
            }
            $exclude = false;
            if ($token[0] === '!') {
                $exclude = true;
                $token = trim(substr($token, 1));
            }
            $kind = 'postcode';
            $value = $token;
            if (preg_match('/^([A-Za-z]+)\s*:\s*(.+)$/', $token, $m)) {
                $prefix = strtolower($m[1]);
                if (in_array($prefix, ['country', 'state', 'city', 'zone', 'postcode', 'zip'], true)) {
                    $kind = $prefix === 'zip' ? 'postcode' : $prefix;
                    if ($kind === 'zone') {
                        $kind = 'state';
                    }
                    $value = trim($m[2]);
                } elseif (strlen($prefix) === 2) {
                    // Legacy US:10001 form.
                    $groups['country'][] = [!$exclude, strtoupper($prefix)];
                    $kind = 'postcode';
                    $value = trim($m[2]);
                }
            }
            $groups[$kind][] = [!$exclude, $value];
        }
        foreach ($groups as $kind => $entries) {
            $includes = array_filter($entries, fn($e) => $e[0]);
            $excludes = array_filter($entries, fn($e) => !$e[0]);
            $matchOne = function (string $value) use ($kind, $country, $postcode, $stateCode, $stateName, $city): bool {
                switch ($kind) {
                    case 'country':
                        return $value === '*' || strtoupper($value) === $country;
                    case 'state':
                        return strtoupper($value) === $stateCode
                            || strtolower($value) === $stateName;
                    case 'city':
                        return strtolower($value) === $city;
                    default:
                        return self::postcodeMatches($value, $postcode);
                }
            };
            foreach ($excludes as [, $value]) {
                if ($matchOne($value)) {
                    return false;
                }
            }
            if ($includes !== []) {
                $ok = false;
                foreach ($includes as [, $value]) {
                    if ($matchOne($value)) {
                        $ok = true;
                        break;
                    }
                }
                if (!$ok) {
                    return false;
                }
            }
        }
        return true;
    }

    /* ---------------- rate tables ---------------- */

    /**
     * Tier table syntax, comma separated:
     *   5:12.95        up to and including 5 units costs 12.95
     *   *:0.65/lb      each unit over the last tier adds 0.65
     *                  (also /unit, /kg, /each, or bare * :0.65)
     *   block:5:10     every started block of 5 costs 10
     *                  (nested/block rates; combine with tiers by
     *                  using the block form alone)
     * Returns null when no tier covers the amount and there is
     * no overage rate.
     */
    public static function tierRate(string $table, float $amount): ?float
    {
        $table = trim($table);
        if ($table === '') {
            return null;
        }
        if (preg_match('/^block\s*:\s*([0-9]*\.?[0-9]+)\s*:\s*([0-9]*\.?[0-9]+)$/i', $table, $m)) {
            $block = (float)$m[1];
            if ($block <= 0) {
                return null;
            }
            return ceil(max(0.0, $amount) / $block - 0.000001) * (float)$m[2];
        }
        $tiers = [];
        $overage = null;
        foreach (preg_split('/[\r\n,;]+/', $table) as $raw) {
            $entry = trim($raw);
            if ($entry === '') {
                continue;
            }
            if (!preg_match('/^(\*|[0-9]*\.?[0-9]+)\s*:\s*([0-9]*\.?[0-9]+)\s*(\/\s*[A-Za-z]+)?$/', $entry, $m)) {
                continue;
            }
            if ($m[1] === '*') {
                $overage = (float)$m[2];
            } else {
                $tiers[] = [(float)$m[1], (float)$m[2]];
            }
        }
        if ($tiers === [] && $overage === null) {
            return null;
        }
        usort($tiers, fn($a, $b) => $a[0] <=> $b[0]);
        foreach ($tiers as [$limit, $rate]) {
            if ($amount <= $limit + 0.000001) {
                return $rate;
            }
        }
        if ($overage === null) {
            return null;
        }
        if ($tiers === []) {
            return $amount * $overage;
        }
        [$lastLimit, $lastRate] = $tiers[count($tiers) - 1];
        return $lastRate + max(0.0, $amount - $lastLimit) * $overage;
    }

    /**
     * Full region charge: tier table (by basis) + flat + per-unit
     * + per-item + percentage of merchandise value. Any part may
     * be zero; at least the tier table or a flat/percentage rate
     * should be configured. Returns null when the tier table
     * does not cover the amount.
     */
    public static function regionCharge(array $region, array $group): ?float
    {
        $basis = strtolower((string)($region['basis'] ?? 'weight'));
        $amounts = [
            'weight' => (float)($group['weight'] ?? 0),
            'value' => (float)($group['value'] ?? 0),
            'quantity' => (float)($group['quantity'] ?? 0),
            'packages' => (float)($group['packages'] ?? 1),
        ];
        $amount = $amounts[$basis] ?? $amounts['weight'];
        $charge = 0.0;
        $table = trim((string)($region['rate_table'] ?? ''));
        if ($table !== '') {
            $tier = self::tierRate($table, $amount);
            if ($tier === null) {
                return null;
            }
            $charge += $tier;
        }
        $charge += (float)($region['flat_rate'] ?? 0);
        $charge += (float)($region['per_unit'] ?? 0) * $amount;
        $charge += (float)($region['per_item'] ?? 0) * (float)($group['quantity'] ?? 0);
        $charge += (float)($region['percent_rate'] ?? 0) / 100 * (float)($group['value'] ?? 0);
        return round(max(0.0, $charge), 2);
    }

    /* ---------------- scheduling ---------------- */

    public static function methodAvailable(array $method, ?int $now = null): bool
    {
        $now = $now ?? time();
        $from = trim((string)($method['available_from'] ?? ''));
        $to = trim((string)($method['available_to'] ?? ''));
        if ($from !== '' && strtotime($from) !== false && $now < strtotime($from)) {
            return false;
        }
        if ($to !== '' && strtotime($to) !== false && $now > strtotime($to)) {
            return false;
        }
        return true;
    }

    /**
     * Estimated ship + delivery dates honoring processing days,
     * order cutoff, shipping weekdays (1=Mon..7=Sun) and holidays
     * (comma/newline Y-m-d list). Transit days are business days
     * on the same weekday set.
     */
    public static function estimatedDates(array $method, ?int $now = null): array
    {
        $now = $now ?? time();
        $weekdays = array_filter(array_map('intval',
            preg_split('/[^0-9]+/', (string)($method['ship_weekdays'] ?? '1,2,3,4,5'))));
        if ($weekdays === []) {
            $weekdays = [1, 2, 3, 4, 5];
        }
        $holidays = [];
        foreach (preg_split('/[\r\n,;]+/', (string)($method['holidays'] ?? '')) as $h) {
            $h = trim($h);
            if ($h !== '') {
                $holidays[$h] = true;
            }
        }
        $isShipDay = function (int $ts) use ($weekdays, $holidays): bool {
            return in_array((int)date('N', $ts), $weekdays, true)
                && !isset($holidays[date('Y-m-d', $ts)]);
        };
        $advance = function (int $ts, int $days) use ($isShipDay): int {
            $ts = strtotime(date('Y-m-d', $ts));
            while (!$isShipDay($ts)) {
                $ts = strtotime('+1 day', $ts);
            }
            for ($i = 0; $i < $days; $i++) {
                do {
                    $ts = strtotime('+1 day', $ts);
                } while (!$isShipDay($ts));
            }
            return $ts;
        };
        $start = $now;
        $cutoff = trim((string)($method['cutoff_time'] ?? ''));
        if ($cutoff !== '' && preg_match('/^([0-9]{1,2}):([0-9]{2})$/', $cutoff, $m)) {
            $cutoffTs = strtotime(date('Y-m-d', $now) . ' '
                . sprintf('%02d:%02d', (int)$m[1], (int)$m[2]));
            if ($now > $cutoffTs) {
                $start = strtotime('+1 day', $now);
            }
        }
        $ship = $advance($start, max(0, (int)($method['processing_days'] ?? 0)));
        $min = max(0, (int)($method['transit_min'] ?? 0));
        $max = max($min, (int)($method['transit_max'] ?? 0));
        return [
            'ship' => $ship,
            'delivery_min' => $advance($ship, $min),
            'delivery_max' => $advance($ship, $max),
        ];
    }

    public static function renderTitle(array $method, array $group, array $dates): string
    {
        $title = trim((string)($method['title'] ?? 'Shipping'));
        $template = trim((string)($method['title_template'] ?? ''));
        $fmt = fn($ts) => date('M j', (int)$ts);
        $delivery = $dates['delivery_min'] === $dates['delivery_max']
            ? $fmt($dates['delivery_max'])
            : $fmt($dates['delivery_min']) . '-' . $fmt($dates['delivery_max']);
        $processing = (int)($method['processing_days'] ?? 0);
        $replacements = [
            '{method}' => trim(preg_replace('/\s*(\(live\)|Live Rates)\s*$/i', '', $title)),
            '{title}' => trim(preg_replace('/\s*(\(live\)|Live Rates)\s*$/i', '', $title)),
            '{date}' => $delivery,
            '{delivery_date}' => $delivery,
            '{ship_date}' => $fmt($dates['ship']),
            '{days}' => (string)max(0, (int)($method['transit_max'] ?? 0)),
            '{transit}' => ((int)($method['transit_min'] ?? 0) === (int)($method['transit_max'] ?? 0)
                ? (string)(int)($method['transit_max'] ?? 0)
                : (int)($method['transit_min'] ?? 0) . '-' . (int)($method['transit_max'] ?? 0)),
            '{processing}' => $processing === 0 ? 'today' : $processing . ' business day' . ($processing === 1 ? '' : 's'),
            '{weight}' => rtrim(rtrim(number_format((float)($group['weight'] ?? 0), 2), '0'), '.'),
            '{packages}' => (string)(int)($group['packages'] ?? 1),
            '{carrier}' => (string)($group['carrier'] ?? ''),
            '{service}' => (string)($group['service'] ?? ''),
            '{method_extra_title}' => (string)($group['service'] ?? ''),
        ];
        if ($template !== '') {
            return trim(strtr($template, $replacements));
        }
        // Customer-facing title: never show internal labels such as
        // "(live)" or "Table-rate fallback", and do not repeat the
        // carrier when the service already names it (e.g. method
        // "USPS (live)" + service "USPS Ground Advantage" shows once).
        $out = trim(preg_replace('/\s*(\(live\)|Live Rates)\s*$/i', '', $title));
        $service = trim((string)($group['service'] ?? ''));
        if ($service !== '' && strcasecmp($service, 'Table-rate fallback') !== 0) {
            if (stripos($service, $out) === 0) {
                $out = $service;
            } elseif (stripos($out, $service) === false) {
                // "FedEx Live Rates" + "FedEx 2Day" -> "FedEx 2Day";
                // "Freightquote Live Rates" + carrier name keeps both.
                $out = ($out !== '' && stripos($service, $out) === 0)
                    ? $service : $out . ' - ' . $service;
            }
        }
        if (!empty($method['pickup'])) {
            $out .= $processing === 0 ? ' | Ready today' : ' | Ready by ' . $fmt($dates['ship']);
        } elseif ((int)($method['transit_max'] ?? 0) > 0 || $processing > 0) {
            $out .= ' | Est. delivery ' . $delivery;
        }
        return $out;
    }

    /* ---------------- data ---------------- */

    public function methods(bool $enabledOnly = true): array
    {
        global $db;
        if (!$this->tableExists($this->sophTable('methods'))) {
            return [];
        }
        $rows = $db->Execute("SELECT * FROM " . $this->sophTable('methods')
            . ($enabledOnly ? " WHERE enabled = 1" : "")
            . " ORDER BY sort_order, id");
        $methods = [];
        while (!$rows->EOF) {
            $methods[] = $rows->fields;
            $rows->MoveNext();
        }
        return $methods;
    }

    public function regionsFor(int $methodId): array
    {
        global $db;
        if (!$this->tableExists($this->sophTable('regions'))) {
            return [];
        }
        $rows = $db->Execute("SELECT * FROM " . $this->sophTable('regions')
            . " WHERE method_id = " . $methodId . " AND enabled = 1"
            . " ORDER BY sort_order, id");
        $regions = [];
        while (!$rows->EOF) {
            $regions[] = $rows->fields;
            $rows->MoveNext();
        }
        return $regions;
    }

    private function categoryAncestors(int $categoryId): array
    {
        global $db;
        if (isset($this->_categoryCache[$categoryId])) {
            return $this->_categoryCache[$categoryId];
        }
        $ids = [];
        $current = $categoryId;
        $guard = 0;
        while ($current > 0 && $guard++ < 50) {
            $ids[] = $current;
            $row = $db->Execute("SELECT parent_id FROM " . TABLE_CATEGORIES
                . " WHERE categories_id = " . $current . " LIMIT 1");
            if ($row->EOF) {
                break;
            }
            $current = (int)$row->fields['parent_id'];
        }
        return $this->_categoryCache[$categoryId] = $ids;
    }

    private function productCategories(int $productsId): array
    {
        global $db;
        $ids = [];
        $rows = $db->Execute("SELECT categories_id FROM "
            . TABLE_PRODUCTS_TO_CATEGORIES
            . " WHERE products_id = " . $productsId);
        while (!$rows->EOF) {
            foreach ($this->categoryAncestors((int)$rows->fields['categories_id']) as $id) {
                $ids[$id] = true;
            }
            $rows->MoveNext();
        }
        return array_keys($ids);
    }

    private static function valueList(string $values): array
    {
        return array_values(array_filter(array_map('trim',
            preg_split('/[\r\n,;]+/', $values)), fn($v) => $v !== ''));
    }

    private function selectionMatches(array $method, array $product, bool $exclude = false): bool
    {
        $mode = $exclude ? null : strtolower((string)($method['selection_mode'] ?? 'fallover'));
        $values = self::valueList((string)($exclude
            ? ($method['exclude_values'] ?? '') : ($method['selection_values'] ?? '')));
        if ($exclude) {
            // Exclusions accept tag:, category:, manufacturer:,
            // product: prefixes, or bare values matched against
            // tag/model/IDs.
            foreach ($values as $value) {
                if (preg_match('/^(tag|category|manufacturer|product)\s*:\s*(.+)$/i', $value, $m)) {
                    $kind = strtolower($m[1]);
                    $v = trim($m[2]);
                    $hit = ($kind === 'tag' && strcasecmp($v, (string)$product['tag']) === 0)
                        || ($kind === 'category' && in_array((int)$v, $product['categories'], true))
                        || ($kind === 'manufacturer' && ((int)$v === (int)$product['manufacturers_id']
                            || strcasecmp($v, (string)$product['manufacturer_name']) === 0))
                        || ($kind === 'product' && ((int)$v === (int)$product['id']
                            || strcasecmp($v, (string)$product['model']) === 0));
                    if ($hit) {
                        return true;
                    }
                } elseif (strcasecmp($value, (string)$product['tag']) === 0
                    || strcasecmp($value, (string)$product['model']) === 0
                    || (int)$value === (int)$product['id']) {
                    return true;
                }
            }
            return false;
        }
        switch ($mode) {
            case 'all':
            case 'fallover':
                return true;
            case 'tag':
                foreach ($values as $value) {
                    if (strcasecmp($value, (string)$product['tag']) === 0) {
                        return true;
                    }
                }
                return false;
            case 'category':
                foreach ($values as $value) {
                    if (in_array((int)$value, $product['categories'], true)) {
                        return true;
                    }
                }
                return false;
            case 'manufacturer':
                foreach ($values as $value) {
                    if ((int)$value === (int)$product['manufacturers_id']
                        || strcasecmp($value, (string)$product['manufacturer_name']) === 0) {
                        return true;
                    }
                }
                return false;
            case 'product':
                foreach ($values as $value) {
                    if ((int)$value === (int)$product['id']
                        || strcasecmp($value, (string)$product['model']) === 0) {
                        return true;
                    }
                }
                return false;
        }
        return false;
    }

    /** Eligible method IDs for one product. */
    public function eligibleMethods(array $methods, array $product): array
    {
        $specific = [];
        $fallover = [];
        foreach ($methods as $method) {
            if (!self::methodAvailable($method)) {
                continue;
            }
            if ($this->selectionMatches($method, $product, true)) {
                continue;
            }
            $mode = strtolower((string)($method['selection_mode'] ?? 'fallover'));
            if ($mode === 'fallover' || $mode === 'all') {
                // 'all' methods always apply; 'fallover' only when
                // no specific method matched.
                if ($mode === 'all') {
                    $specific[] = (int)$method['id'];
                } else {
                    $fallover[] = (int)$method['id'];
                }
            } elseif ($this->selectionMatches($method, $product)) {
                $specific[] = (int)$method['id'];
            }
        }
        return $specific !== [] ? $specific : $fallover;
    }

    private function individualCharge(array $product, string $country): ?array
    {
        $pick = function ($key) use ($product) {
            $value = $product[$key] ?? null;
            return ($value === null || $value === '') ? null : (float)$value;
        };
        $rate = null;
        if ($country === 'US') {
            $rate = $pick('zenx_soph_individual_rate_us');
        } elseif ($country === 'CA') {
            $rate = $pick('zenx_soph_individual_rate_ca');
        } else {
            $rate = $pick('zenx_soph_individual_rate_intl');
        }
        if ($rate === null) {
            $rate = $pick('zenx_soph_individual_rate');
        }
        if ($rate === null) {
            return null;
        }
        $qty = max(1.0, (float)$product['quantity']);
        $additional = $pick('zenx_soph_individual_rate_additional');
        if ($additional === null) {
            $additional = $rate;
        }
        $charge = $rate + max(0.0, $qty - 1) * $additional;
        $max = $pick('zenx_soph_individual_rate_max');
        if ($max !== null && $max > 0) {
            $charge = min($charge, $max);
        }
        $mode = strtolower((string)($product['zenx_soph_individual_rate_mode'] ?? 'replace'));
        return ['charge' => round(max(0.0, $charge), 2),
            'mode' => $mode === 'add' ? 'add' : 'replace'];
    }

    private function cartProducts(): array
    {
        global $db, $order;
        $items = [];
        if (isset($_SESSION['cart']) && is_object($_SESSION['cart'])
            && method_exists($_SESSION['cart'], 'get_products')) {
            $items = $_SESSION['cart']->get_products();
        }
        if ($items === [] && isset($order->products) && is_array($order->products)) {
            foreach ($order->products as $p) {
                $items[] = [
                    'id' => $p['id'] ?? 0,
                    'quantity' => $p['qty'] ?? 1,
                    'final_price' => $p['final_price'] ?? $p['price'] ?? 0,
                    'weight' => $p['weight'] ?? null,
                    'attributes' => [],
                ];
            }
        }
        $optional = ['zenx_soph_tag', 'zenx_soph_individual_rate',
            'zenx_soph_individual_rate_us', 'zenx_soph_individual_rate_ca',
            'zenx_soph_individual_rate_intl',
            'zenx_soph_individual_rate_additional',
            'zenx_soph_individual_rate_max', 'zenx_soph_individual_rate_mode',
            'product_is_always_free_shipping', 'products_length',
            'products_width', 'products_height', 'product_ships_in_own_box',
            'zenx_soph_freight_class', 'zenx_soph_nmfc',
            'zenx_soph_package_type', 'zenx_soph_pallet_qty',
            'zenx_soph_hazmat', 'zenx_soph_stackable'];
        $select = ['p.products_id', 'p.products_model', 'p.products_weight',
            'p.products_virtual', 'p.manufacturers_id', 'p.master_categories_id',
            'm.manufacturers_name'];
        foreach ($optional as $column) {
            $select[] = $this->columnExists(TABLE_PRODUCTS, $column)
                ? 'p.' . $column . ' AS ' . $column
                : "'' AS " . $column;
        }
        $products = [];
        foreach ($items as $item) {
            $pid = (int)($item['id'] ?? 0);
            if ($pid < 1) {
                continue;
            }
            $row = $db->Execute("SELECT " . implode(', ', $select)
                . " FROM " . TABLE_PRODUCTS . " p LEFT JOIN "
                . TABLE_MANUFACTURERS . " m ON m.manufacturers_id = p.manufacturers_id"
                . " WHERE p.products_id = " . $pid . " LIMIT 1");
            if ($row->EOF) {
                continue;
            }
            $f = $row->fields;
            $qty = max(0.0, (float)($item['quantity'] ?? 1));
            $unitWeight = isset($item['weight']) && $item['weight'] !== null
                ? (float)$item['weight'] : (float)$f['products_weight'];
            if (!empty($item['attributes']) && is_array($item['attributes'])
                && !(isset($item['weight']) && $item['weight'] !== null)) {
                foreach ($item['attributes'] as $optionId => $valueId) {
                    if (!is_numeric($valueId)) {
                        continue;
                    }
                    $attr = $db->Execute("SELECT options_values_weight,"
                        . " options_values_weight_prefix FROM "
                        . TABLE_PRODUCTS_ATTRIBUTES . " WHERE products_id = " . $pid
                        . " AND options_id = " . (int)$optionId
                        . " AND options_values_id = " . (int)$valueId . " LIMIT 1");
                    if (!$attr->EOF) {
                        $adj = (float)$attr->fields['options_values_weight'];
                        $unitWeight += $attr->fields['options_values_weight_prefix'] === '-'
                            ? -$adj : $adj;
                    }
                }
            }
            $products[] = [
                'id' => $pid,
                'model' => (string)($f['products_model'] ?? ''),
                'quantity' => $qty,
                'unit_weight' => max(0.0, $unitWeight),
                'price' => (float)($item['final_price'] ?? $item['price'] ?? 0),
                'virtual' => (int)($f['products_virtual'] ?? 0) === 1,
                'manufacturers_id' => (int)($f['manufacturers_id'] ?? 0),
                'manufacturer_name' => (string)($f['manufacturers_name'] ?? ''),
                'categories' => $this->productCategories($pid),
                'tag' => trim((string)($f['zenx_soph_tag'] ?? '')),
                'free_flag' => (int)($f['product_is_always_free_shipping'] ?? 0),
                'length' => (float)($f['products_length'] ?? 0),
                'width' => (float)($f['products_width'] ?? 0),
                'height' => (float)($f['products_height'] ?? 0),
                'own_box' => (int)($f['product_ships_in_own_box'] ?? 0) === 1,
                'name' => (string)($item['name'] ?? $f['products_model'] ?? 'Product'),
                'freight_class' => (string)($f['zenx_soph_freight_class'] ?? ''),
                'nmfc' => (string)($f['zenx_soph_nmfc'] ?? ''),
                'package_type' => (string)($f['zenx_soph_package_type'] ?? 'PLT'),
                'pallet_qty' => (float)($f['zenx_soph_pallet_qty'] ?? 0),
                'hazmat' => (int)($f['zenx_soph_hazmat'] ?? 0) === 1,
                'stackable' => (int)($f['zenx_soph_stackable'] ?? 1) === 1,
                'zenx_soph_individual_rate' => $f['zenx_soph_individual_rate'],
                'zenx_soph_individual_rate_us' => $f['zenx_soph_individual_rate_us'],
                'zenx_soph_individual_rate_ca' => $f['zenx_soph_individual_rate_ca'],
                'zenx_soph_individual_rate_intl' => $f['zenx_soph_individual_rate_intl'],
                'zenx_soph_individual_rate_additional' => $f['zenx_soph_individual_rate_additional'],
                'zenx_soph_individual_rate_max' => $f['zenx_soph_individual_rate_max'],
                'zenx_soph_individual_rate_mode' => $f['zenx_soph_individual_rate_mode'],
            ];
        }
        return $products;
    }

    private function destination(): array
    {
        global $order, $db;
        $countryId = (int)($order->delivery['country']['id'] ?? 0);
        $country = strtoupper(trim((string)($order->delivery['country']['iso_code_2'] ?? '')));
        if ($country === '' && $countryId > 0) {
            $row = $db->Execute("SELECT countries_iso_code_2 FROM " . TABLE_COUNTRIES
                . " WHERE countries_id = " . $countryId . " LIMIT 1");
            if (!$row->EOF) {
                $country = strtoupper((string)$row->fields['countries_iso_code_2']);
            }
        }
        if ($country === '') {
            $country = defined('STORE_COUNTRY') ? '' : 'US';
            if (defined('STORE_COUNTRY') && (int)STORE_COUNTRY > 0) {
                $row = $db->Execute("SELECT countries_iso_code_2 FROM " . TABLE_COUNTRIES
                    . " WHERE countries_id = " . (int)STORE_COUNTRY . " LIMIT 1");
                $country = !$row->EOF
                    ? strtoupper((string)$row->fields['countries_iso_code_2']) : 'US';
            }
        }
        $zoneId = (int)($order->delivery['zone_id'] ?? 0);
        $state = '';
        if ($zoneId > 0 && function_exists('zen_get_zone_code')) {
            $state = (string)zen_get_zone_code($countryId > 0 ? $countryId : 223, $zoneId, '');
        }
        $scalar = function ($key) {
            $value = $_REQUEST[$key] ?? ($_SESSION['cart_' . $key] ?? '');
            return is_scalar($value) ? trim((string)$value) : '';
        };
        return [
            'country' => $country,
            'country_id' => $countryId,
            'postcode' => trim((string)($order->delivery['postcode'] ?? '')) !== ''
                ? trim((string)$order->delivery['postcode'])
                : ($scalar('zone_postcode') !== '' ? $scalar('zone_postcode') : $scalar('zip_code')),
            'state' => $state,
            'state_name' => trim((string)($order->delivery['state'] ?? '')),
            'city' => trim((string)($order->delivery['city'] ?? '')) !== ''
                ? trim((string)$order->delivery['city']) : $scalar('zone_city'),
            'zone_id' => $zoneId,
            'address' => trim((string)($order->delivery['street_address'] ?? '')),
            'address2' => trim((string)($order->delivery['suburb'] ?? '')),
            'company' => trim((string)($order->delivery['company'] ?? '')),
            'name' => trim((string)($order->delivery['name'] ?? '')),
            'residential' => trim((string)($order->delivery['company'] ?? '')) === '',
        ];
    }

    /** Parcel carrier shipment cap in store weight units, or null. */
    private function parcelLimit(string $calculator): ?float
    {
        $lb = ['usps' => 70.0, 'ups' => 150.0, 'fedex' => 150.0][$calculator] ?? null;
        if ($lb === null) {
            return null;
        }
        return strtolower($this->cfg('WEIGHT_UNIT', 'lb')) === 'kg'
            ? $lb / 2.20462 : $lb;
    }

    /**
     * Why a method cannot quote this shipment weight, or null when
     * it can. Min/max shipment weight are per method (0 = no limit).
     * Parcel carriers also stop at their carrier cap (USPS 70 lb,
     * UPS/FedEx 150 lb total) unless the merchant sets a higher max
     * shipment weight to allow multi-package parcel shipments. A
     * single own-box item over the carrier per-package cap can
     * never go parcel, whatever the max is set to.
     */
    public function shipmentLimitReason(array $method, array $group): ?string
    {
        $weight = (float)($group['weight'] ?? 0);
        $min = (float)($method['min_shipment_weight'] ?? 0);
        if ($min > 0 && $weight < $min - 0.000001) {
            return 'Below this method minimum shipment weight ('
                . rtrim(rtrim(number_format($min, 3), '0'), '.') . ')';
        }
        $max = (float)($method['max_shipment_weight'] ?? 0);
        if ($max > 0 && $weight > $max + 0.000001) {
            return 'Over this method maximum shipment weight ('
                . rtrim(rtrim(number_format($max, 3), '0'), '.') . ')';
        }
        $calculator = strtolower(trim((string)($method['calculator_type'] ?? 'table')));
        $limit = $this->parcelLimit($calculator);
        if ($limit !== null) {
            if ($max <= 0 && $weight > $limit + 0.000001) {
                return 'Over the ' . strtoupper($calculator)
                    . ' parcel limit - freight only at this weight';
            }
            foreach ((array)($group['items'] ?? []) as $item) {
                if (!empty($item['own_box'])
                    && (float)($item['unit_weight'] ?? 0) > $limit + 0.000001) {
                    return 'A single package is over the '
                        . strtoupper($calculator) . ' per-package limit';
                }
            }
        }
        return null;
    }

    /**
     * Freight takeover: once a freight method actually quotes at or
     * over its activation weight, every other shipping method for
     * that group is hidden except store pickup. Activation is the
     * freight method minimum shipment weight when set, otherwise
     * over the 150 lb parcel threshold. Below activation, freight
     * is just another option and hides nothing.
     */
    public function freightTakeover(array $methodsPresent, float $weight): bool
    {
        $threshold = strtolower($this->cfg('WEIGHT_UNIT', 'lb')) === 'kg'
            ? 150.0 / 2.20462 : 150.0;
        foreach ($methodsPresent as $method) {
            $calculator = strtolower(trim((string)($method['calculator_type'] ?? '')));
            if ($calculator !== 'freightquote') {
                continue;
            }
            $min = (float)($method['min_shipment_weight'] ?? 0);
            if ($min > 0 ? $weight >= $min - 0.000001
                : $weight > $threshold + 0.000001) {
                return true;
            }
        }
        return false;
    }

    private static function isFreightOrPickup(array $method): bool
    {
        return !empty($method['pickup'])
            || strtolower(trim((string)($method['calculator_type'] ?? '')))
                === 'freightquote';
    }

    /** Rate one method for one product group. Null = unavailable. */
    public function rateMethod(array $method, array $group, array $dest): ?array
    {
        if (!self::methodAvailable($method)) {
            return null;
        }
        if ($this->shipmentLimitReason($method, $group) !== null) {
            return null;
        }
        $packages = 1;
        $weight = (float)$group['weight'];
        $maxPackage = (float)($method['max_package_weight'] ?? 0);
        if ($maxPackage > 0 && $weight > $maxPackage) {
            $packages = (int)ceil($weight / $maxPackage - 0.000001);
        }
        if (!empty($group['own_box_packages'])) {
            $packages = max($packages, (int)$group['own_box_packages']);
        }
        $packageWeight = (float)($method['package_weight'] ?? 0);
        if ($packageWeight <= 0) {
            $packageWeight = max(0.0, (float)$this->cfg('DEFAULT_PACKAGE_WEIGHT', '0'));
        }
        $ratedGroup = $group;
        $ratedGroup['packages'] = $packages;
        $ratedGroup['weight'] = $weight + $packageWeight * $packages;

        if (!empty($method['contact_store'])) {
            return ['cost' => null, 'contact' => true, 'packages' => $packages,
                'weight' => $ratedGroup['weight']];
        }
        $region = null;
        $charge = null;
        foreach ($this->regionsFor((int)$method['id']) as $candidate) {
            if (!self::regionMatches((string)($candidate['definition'] ?? ''), $dest)) {
                continue;
            }
            $candidateCharge = self::regionCharge($candidate, $ratedGroup);
            if ($candidateCharge === null) {
                continue;
            }
            $region = $candidate;
            $charge = $candidateCharge;
            break;
        }
        if ($region === null) {
            return null;
        }
        $value = (float)$group['value'];
        if ((float)($method['free_over'] ?? 0) > 0
            && $value >= (float)$method['free_over']) {
            $charge = 0.0;
        } else {
            $charge += (float)($method['handling_fee'] ?? 0);
            $charge += (float)($method['surcharge_flat'] ?? 0);
            $charge += (float)($method['surcharge_percent'] ?? 0) / 100 * $charge;
            $insurance = (float)($method['insurance_flat'] ?? 0)
                + (float)($method['insurance_percent'] ?? 0) / 100 * $value;
            if ($insurance > 0) {
                if ((float)($method['insurance_min'] ?? 0) > 0) {
                    $insurance = max($insurance, (float)$method['insurance_min']);
                }
                if ((float)($method['insurance_max'] ?? 0) > 0) {
                    $insurance = min($insurance, (float)$method['insurance_max']);
                }
                $charge += $insurance;
            }
            if ((float)($method['large_threshold'] ?? 0) > 0
                && $value >= (float)$method['large_threshold']) {
                $charge += (float)($method['large_surcharge'] ?? 0);
            }
        }
        if ((float)($method['min_charge'] ?? 0) > 0 && $charge > 0) {
            $charge = max($charge, (float)$method['min_charge']);
        }
        if ((float)($method['max_charge'] ?? 0) > 0) {
            $charge = min($charge, (float)$method['max_charge']);
        }
        return ['cost' => round(max(0.0, $charge), 2), 'contact' => false,
            'packages' => $packages, 'weight' => $ratedGroup['weight'],
            'region' => $region['title'] ?? ''];
    }

    /** Simulator used by the admin test-quote form. */
    public function testQuote(array $dest, float $weight, float $value,
        float $quantity, string $tag = '', float $length = 0, float $width = 0,
        float $height = 0): array
    {
        $methods = $this->methods();
        $product = ['id' => 0, 'model' => '', 'tag' => $tag,
            'categories' => [], 'manufacturers_id' => 0,
            'manufacturer_name' => ''];
        $eligible = $this->eligibleMethods($methods, $product);
        $group = ['weight' => $weight, 'value' => $value,
            'quantity' => $quantity, 'packages' => 1, 'own_box_packages' => 0,
            'length' => $length, 'width' => $width, 'height' => $height,
            'items' => [['quantity' => $quantity, 'unit_weight' => $quantity > 0 ? $weight / $quantity : $weight,
                'price' => $quantity > 0 ? $value / $quantity : $value,
                'length' => $length, 'width' => $width, 'height' => $height,
                'own_box' => false, 'name' => 'Test shipment', 'model' => 'TEST']]];
        $out = [];
        foreach ($methods as $method) {
            if (!in_array((int)$method['id'], $eligible, true)) {
                continue;
            }
            $options = $this->rateMethodOptions($method, $group, $dest);
            if ($options === []) {
                $limitReason = $this->shipmentLimitReason($method, $group);
                $out[] = ['title' => $method['title'], 'cost' => null,
                    'note' => $limitReason !== null ? $limitReason
                        : ($this->lastCarrierError !== '' ? $this->lastCarrierError
                        : 'No matching region / rate table does not cover this amount'),
                    '_method' => $method];
                continue;
            }
            foreach ($options as $rated) {
                $methodForDates = $method;
                if (!empty($rated['transit_max'])) {
                    $methodForDates['transit_min'] = $rated['transit_min'];
                    $methodForDates['transit_max'] = $rated['transit_max'];
                }
                $dates = self::estimatedDates($methodForDates);
                $out[] = [
                    'title' => self::renderTitle($method, array_merge($group, $rated), $dates),
                    'cost' => $rated['cost'],
                    'note' => !empty($rated['contact']) ? 'Contact store'
                        : ('Region: ' . ($rated['region'] ?? '')
                            . (!empty($rated['carrier']) ? ' | ' . $rated['carrier'] . ' ' . ($rated['service_code'] ?? '') : '')),
                    '_method' => $method,
                ];
            }
        }
        // Mirror the storefront freight takeover in the simulator:
        // freight quoted at/over its activation weight hides every
        // other method except pickup.
        $quotedMethods = [];
        foreach ($out as $entry) {
            if (($entry['cost'] ?? null) !== null) {
                $quotedMethods[] = $entry['_method'];
            }
        }
        $takeover = $this->freightTakeover($quotedMethods, $weight);
        foreach ($out as &$entry) {
            if ($takeover && ($entry['cost'] ?? null) !== null
                && !self::isFreightOrPickup($entry['_method'])) {
                $entry['cost'] = null;
                $entry['note'] = 'Hidden: freight takes over at this weight'
                    . ' (only freight and pickup show)';
            }
            unset($entry['_method']);
        }
        unset($entry);
        return $out;
    }

    public function quote($method = '')
    {
        global $order;
        // Customer quotes show the method/service titles only under a
        // generic "Shipping" heading (Advanced Shipper style) - the
        // module name stays in admin, not in estimator/checkout quotes.
        $this->quotes = ['id' => $this->code, 'module' => 'Shipping', 'methods' => []];
        $methods = $this->methods();
        if ($methods === []) {
            $this->quotes['error'] = MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_ERROR;
            return $this->quotes;
        }
        $methodById = [];
        foreach ($methods as $m) {
            $methodById[(int)$m['id']] = $m;
        }
        $dest = $this->destination();
        $products = $this->cartProducts();
        if ($products === []) {
            $this->quotes['error'] = MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_ERROR;
            return $this->quotes;
        }

        $groups = [];       // signature => group
        $individualTotal = 0.0;
        $hasIndividual = false;
        $alwaysFree = 0;
        foreach ($products as $product) {
            if ($product['virtual'] || $product['free_flag'] === 1) {
                $alwaysFree++;
                continue;
            }
            $individual = $this->individualCharge($product, $dest['country']);
            if ($individual !== null) {
                $hasIndividual = true;
                $individualTotal += $individual['charge'];
                if ($individual['mode'] === 'replace') {
                    continue;
                }
            }
            $eligible = $this->eligibleMethods($methods, $product);
            if ($eligible === []) {
                $this->quotes['error'] = MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_ERROR;
                return $this->quotes;
            }
            sort($eligible);
            $signature = implode(',', $eligible);
            if (!isset($groups[$signature])) {
                $groups[$signature] = [
                    'eligible' => $eligible, 'weight' => 0.0, 'value' => 0.0,
                    'quantity' => 0.0, 'packages' => 1, 'own_box_packages' => 0,
                    'never_free' => false, 'items' => [],
                ];
            }
            // Dimensional weight uses the largest method divisor
            // among eligible methods when dimensions are known.
            $unitWeight = (float)$product['unit_weight'];
            if ($product['length'] > 0 && $product['width'] > 0 && $product['height'] > 0) {
                foreach ($eligible as $id) {
                    $divisor = (float)($methodById[$id]['dim_divisor'] ?? 0);
                    if ($divisor > 0) {
                        $unitWeight = max($unitWeight,
                            $product['length'] * $product['width'] * $product['height'] / $divisor);
                    }
                }
            }
            $groups[$signature]['weight'] += $unitWeight * $product['quantity'];
            $groups[$signature]['value'] += $product['price'] * $product['quantity'];
            $groups[$signature]['quantity'] += $product['quantity'];
            if ($product['own_box']) {
                $groups[$signature]['own_box_packages'] += (int)ceil($product['quantity']);
            }
            $groups[$signature]['items'][] = $product;
            if ($product['free_flag'] === 3) {
                $groups[$signature]['never_free'] = true;
            }
        }
        $individualTotal = round($individualTotal, 2);

        if ($groups === []) {
            $title = $hasIndividual ? 'Individual product shipping' : 'FREE Shipping';
            if ($alwaysFree > 0 && $hasIndividual) {
                $title .= ' | Other items ship free';
            } elseif ($alwaysFree > 0) {
                $title .= $alwaysFree === 1 ? ' | This item ships free' : ' | These items ship free';
            }
            $this->quotes['methods'][] = [
                'id' => 'fixed', 'title' => $title, 'cost' => $individualTotal,
            ];
            return $this->finishQuote((string)$method);
        }

        // Rate every eligible method for every group, then build
        // combinations (one method choice per group). Identical
        // method across groups collapses to a single option.
        $groupList = array_values($groups);
        $optionsPerGroup = [];
        foreach ($groupList as $gi => $group) {
            $options = [];
            foreach ($group['eligible'] as $id) {
              foreach ($this->rateMethodOptions($methodById[$id], $group, $dest) as $rated) {
                if (!empty($group['never_free']) && ($rated['cost'] ?? 0) <= 0
                    && empty($rated['contact'])) {
                    // Never-free items must not ride a $0 method
                    // unless it is pickup (customer collects).
                    if (empty($methodById[$id]['pickup'])) {
                        continue;
                    }
                }
                $options[] = ['method' => $methodById[$id], 'rated' => $rated,
                    'group' => $group];
              }
            }
            if ($options === []) {
                $this->quotes['error'] = MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_ERROR;
                return $this->quotes;
            }
            // Freight takeover: freight quoted at/over its
            // activation weight hides every other method for this
            // group except store pickup.
            if ($this->freightTakeover(
                array_map(fn($o) => $o['method'], $options),
                (float)$group['weight'])) {
                $options = array_values(array_filter($options,
                    fn($o) => self::isFreightOrPickup($o['method'])));
            }
            $optionsPerGroup[] = $options;
        }

        $combinations = [[]];
        foreach ($optionsPerGroup as $options) {
            $next = [];
            foreach ($combinations as $combo) {
                foreach ($options as $option) {
                    $next[] = array_merge($combo, [$option]);
                    if (count($next) >= 200) {
                        break 2;
                    }
                }
            }
            $combinations = $next;
        }

        $seen = [];
        foreach ($combinations as $combo) {
            $ids = array_map(fn($o) => (int)$o['method']['id'] . (!empty($o['rated']['service_code']) ? 's' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$o['rated']['service_code']) : ''), $combo);
            $contact = false;
            $cost = $individualTotal;
            $titles = [];
            foreach ($combo as $option) {
                if (!empty($option['rated']['contact'])) {
                    $contact = true;
                } else {
                    $cost += (float)$option['rated']['cost'];
                }
                $methodForDates = $option['method'];
                if (!empty($option['rated']['transit_max'])) {
                    $methodForDates['transit_min'] = $option['rated']['transit_min'];
                    $methodForDates['transit_max'] = $option['rated']['transit_max'];
                }
                $dates = self::estimatedDates($methodForDates);
                $titles[] = self::renderTitle($option['method'],
                    array_merge($option['group'], $option['rated']), $dates);
            }
            $titles = array_values(array_unique($titles));
            $title = implode(' + ', $titles);
            if ($hasIndividual && $individualTotal > 0) {
                $title .= ' (incl. ' . number_format($individualTotal, 2)
                    . ' individual product shipping)';
            }
            if ($alwaysFree > 0) {
                $title .= $alwaysFree === 1 ? ' | Other item ships free' : ' | Other items ship free';
            }
            if ($contact) {
                $title .= ' | ' . trim($this->cfg('CONTACT_TEXT',
                    'Please contact us for a shipping quote'));
                $cost = 0.0;
            }
            $id = 'm' . implode('-', $ids)
                . (count($combo) > 1 ? 'x' . count($combo) : '');
            $key = $id . '|' . $title . '|' . $cost;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $this->quotes['methods'][] = [
                'id' => $id, 'title' => $title, 'cost' => round($cost, 2),
            ];
        }
        usort($this->quotes['methods'], fn($a, $b) => $a['cost'] <=> $b['cost']);
        return $this->finishQuote((string)$method);
    }

    private function finishQuote(string $method): array
    {
        global $order;
        if ($method !== '') {
            $this->quotes['methods'] = array_values(array_filter(
                $this->quotes['methods'], fn($m) => $m['id'] === $method));
            if ($this->quotes['methods'] === []) {
                $this->quotes['error'] = MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_TEXT_ERROR;
            }
        }
        if (isset($this->tax_class) && $this->tax_class > 0
            && isset($order->delivery['country']['id'], $order->delivery['zone_id'])
            && function_exists('zen_get_tax_rate')) {
            $this->quotes['tax'] = zen_get_tax_rate($this->tax_class,
                $order->delivery['country']['id'], $order->delivery['zone_id']);
        }
        if ($this->cfgBool('DEBUG')) {
            $line = date('Y-m-d H:i:s') . ' zenX Sophisticated Shipper quote: '
                . json_encode($this->quotes['methods']) . PHP_EOL;
            if (defined('DIR_FS_LOGS')) {
                @file_put_contents(DIR_FS_LOGS . '/zenx_sophisticated_shipper_debug.log',
                    $line, FILE_APPEND);
            }
        }
        return $this->quotes;
    }

    /* ---------------- live carrier calculators ---------------- */

    private function adjustMethodCharge(array $method, array $group, float $charge): float
    {
        $value = (float)($group['value'] ?? 0);
        if ((float)($method['free_over'] ?? 0) > 0
            && $value >= (float)$method['free_over']) {
            $charge = 0.0;
        } else {
            $charge += (float)($method['handling_fee'] ?? 0);
            $charge += (float)($method['surcharge_flat'] ?? 0);
            $charge += (float)($method['surcharge_percent'] ?? 0) / 100 * $charge;
            $insurance = (float)($method['insurance_flat'] ?? 0)
                + (float)($method['insurance_percent'] ?? 0) / 100 * $value;
            if ($insurance > 0) {
                if ((float)($method['insurance_min'] ?? 0) > 0) {
                    $insurance = max($insurance, (float)$method['insurance_min']);
                }
                if ((float)($method['insurance_max'] ?? 0) > 0) {
                    $insurance = min($insurance, (float)$method['insurance_max']);
                }
                $charge += $insurance;
            }
            if ((float)($method['large_threshold'] ?? 0) > 0
                && $value >= (float)$method['large_threshold']) {
                $charge += (float)($method['large_surcharge'] ?? 0);
            }
        }
        if ((float)($method['min_charge'] ?? 0) > 0 && $charge > 0) {
            $charge = max($charge, (float)$method['min_charge']);
        }
        if ((float)($method['max_charge'] ?? 0) > 0) {
            $charge = min($charge, (float)$method['max_charge']);
        }
        return round(max(0.0, $charge), 2);
    }

    private function originFor(array $region): array
    {
        $pick = function (string $regionKey, string $cfgKey, string $default = '') use ($region): string {
            $value = trim((string)($region[$regionKey] ?? ''));
            return $value !== '' ? $value : $this->cfg($cfgKey, $default);
        };
        return [
            'company' => $pick('source_company', 'ORIGIN_COMPANY',
                defined('STORE_NAME') ? (string)STORE_NAME : 'Store'),
            'address' => $pick('source_address', 'ORIGIN_ADDRESS'),
            'address2' => $this->cfg('ORIGIN_ADDRESS2'),
            'city' => $pick('source_city', 'ORIGIN_CITY'),
            'state' => strtoupper($pick('source_state', 'ORIGIN_STATE')),
            'postcode' => $pick('source_postcode', 'ORIGIN_POSTCODE',
                defined('SHIPPING_ORIGIN_ZIP') ? (string)SHIPPING_ORIGIN_ZIP : ''),
            'country' => strtoupper($pick('source_country', 'ORIGIN_COUNTRY', 'US')),
        ];
    }

    private function buildPackages(array $method, array $group, string $carrier): array
    {
        $items = is_array($group['items'] ?? null) ? $group['items'] : [];
        $packageWeight = (float)($method['package_weight'] ?? 0);
        if ($packageWeight <= 0) {
            $packageWeight = max(0.0, (float)$this->cfg('DEFAULT_PACKAGE_WEIGHT', '0'));
        }
        $defaultL = max(1.0, (float)$this->cfg('DEFAULT_LENGTH', '12'));
        $defaultW = max(1.0, (float)$this->cfg('DEFAULT_WIDTH', '12'));
        $defaultH = max(1.0, (float)$this->cfg('DEFAULT_HEIGHT', '12'));
        $carrierMax = ['usps' => 70.0, 'ups' => 150.0, 'fedex' => 150.0,
            'freightquote' => 2000.0][$carrier] ?? 150.0;
        if (strtolower($this->cfg('WEIGHT_UNIT', 'lb')) === 'kg') {
            $carrierMax = $carrierMax / 2.20462;
        }
        $maxPackage = (float)($method['max_package_weight'] ?? 0);
        if ($maxPackage <= 0 || $maxPackage > $carrierMax) {
            $maxPackage = $carrierMax;
        }
        $packages = [];
        $looseWeight = 0.0;
        $looseValue = 0.0;
        $maxL = $defaultL; $maxW = $defaultW; $maxH = $defaultH;
        foreach ($items as $item) {
            $qty = max(0.0, (float)($item['quantity'] ?? 1));
            $unitWeight = max(0.0, (float)($item['unit_weight'] ?? 0));
            $l = (float)($item['length'] ?? 0) > 0 ? (float)$item['length'] : $defaultL;
            $w = (float)($item['width'] ?? 0) > 0 ? (float)$item['width'] : $defaultW;
            $h = (float)($item['height'] ?? 0) > 0 ? (float)$item['height'] : $defaultH;
            if (!empty($item['own_box']) || $carrier === 'freightquote') {
                $count = max(1, (int)ceil($qty));
                if ($carrier === 'freightquote' && (float)($item['pallet_qty'] ?? 0) > 0) {
                    $count = max(1, (int)ceil($qty / (float)$item['pallet_qty']));
                }
                $perWeight = $qty > 0 ? ($unitWeight * $qty / $count) : $unitWeight;
                for ($i = 0; $i < $count; $i++) {
                    $packages[] = [
                        'weight' => max(0.01, $perWeight + $packageWeight),
                        'length' => $l, 'width' => $w, 'height' => $h,
                        'value' => (float)($item['price'] ?? 0) * $qty / $count,
                        'quantity' => $qty / $count,
                        'item' => $item,
                    ];
                }
            } else {
                $looseWeight += $unitWeight * $qty;
                $looseValue += (float)($item['price'] ?? 0) * $qty;
                $maxL = max($maxL, $l); $maxW = max($maxW, $w); $maxH = max($maxH, $h);
            }
        }
        if ($items === []) {
            $looseWeight = max(0.01, (float)($group['weight'] ?? 0));
            $looseValue = (float)($group['value'] ?? 0);
            $maxL = (float)($group['length'] ?? 0) > 0 ? (float)$group['length'] : $defaultL;
            $maxW = (float)($group['width'] ?? 0) > 0 ? (float)$group['width'] : $defaultW;
            $maxH = (float)($group['height'] ?? 0) > 0 ? (float)$group['height'] : $defaultH;
        }
        if ($looseWeight > 0 || $packages === []) {
            $count = max(1, (int)ceil(max(0.01, $looseWeight) / $maxPackage - 0.000001));
            for ($i = 0; $i < $count; $i++) {
                $packages[] = [
                    'weight' => max(0.01, $looseWeight / $count + $packageWeight),
                    'length' => $maxL, 'width' => $maxW, 'height' => $maxH,
                    'value' => $looseValue / $count,
                    'quantity' => max(1.0, (float)($group['quantity'] ?? 1)) / $count,
                    'item' => [],
                ];
            }
        }
        return $packages;
    }

    private function cachePath(string $key): string
    {
        $dir = defined('DIR_FS_CACHE') && is_dir(DIR_FS_CACHE) ? DIR_FS_CACHE
            : (defined('DIR_FS_LOGS') && is_dir(DIR_FS_LOGS) ? DIR_FS_LOGS : sys_get_temp_dir());
        return rtrim($dir, '/\\') . '/zenx_soph_' . hash('sha256', $key) . '.json';
    }

    private function cacheGet(string $key)
    {
        $file = $this->cachePath($key);
        if (!is_readable($file)) return null;
        $data = json_decode((string)@file_get_contents($file), true);
        if (!is_array($data) || (int)($data['expires'] ?? 0) < time()) return null;
        return $data['value'] ?? null;
    }

    private function cachePut(string $key, $value, int $ttl): void
    {
        if ($ttl <= 0) return;
        $file = $this->cachePath($key);
        @file_put_contents($file, json_encode(['expires' => time() + $ttl, 'value' => $value]), LOCK_EX);
        @chmod($file, 0600);
    }

    protected function carrierHttp(string $method, string $url, array $headers, string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'PHP cURL extension is not available'];
        }
        $timeout = max(3, min(60, (int)$this->cfg('CARRIER_TIMEOUT', '20')));
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $response === false ? curl_error($ch) : '';
        curl_close($ch);
        return ['status' => $status, 'body' => (string)$response, 'error' => $error];
    }

    private function carrierJson(string $carrier, string $url, array $headers, $payload, bool $cache = true): ?array
    {
        $body = is_string($payload) ? $payload : json_encode($payload);
        $cacheKey = $carrier . '|' . $url . '|' . $body;
        if ($cache) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached)) return $cached;
        }
        $result = $this->carrierHttp('POST', $url, $headers, (string)$body);
        $data = json_decode($result['body'], true);
        if ($result['status'] < 200 || $result['status'] >= 300 || !is_array($data)) {
            $this->lastCarrierError = $carrier . ' HTTP ' . $result['status']
                . ($result['error'] !== '' ? ': ' . $result['error'] : '');
            if ($this->cfgBool('DEBUG')) {
                $this->debugCarrier($carrier, $this->lastCarrierError . ' ' . substr($result['body'], 0, 1000));
            }
            return null;
        }
        if ($cache) {
            $this->cachePut($cacheKey, $data, max(0, (int)$this->cfg('CARRIER_CACHE_MINUTES', '15')) * 60);
        }
        return $data;
    }

    private function debugCarrier(string $carrier, string $message): void
    {
        if (!defined('DIR_FS_LOGS')) return;
        $message = preg_replace('/(client_secret|access_token|Authorization)[^,}\s]*/i', '$1=[redacted]', $message);
        @file_put_contents(DIR_FS_LOGS . '/zenx_sophisticated_shipper_debug.log',
            date('Y-m-d H:i:s') . ' ' . $carrier . ': ' . $message . PHP_EOL, FILE_APPEND);
    }

    private function oauthToken(string $carrier, string $url, array $headers, string $body): string
    {
        $cacheKey = 'token|' . $carrier . '|' . $url . '|' . hash('sha256', $body . implode('|', $headers));
        if (isset($this->_tokenCache[$cacheKey])) return $this->_tokenCache[$cacheKey];
        $cached = $this->cacheGet($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $this->_tokenCache[$cacheKey] = $cached;
        }
        $result = $this->carrierHttp('POST', $url, $headers, $body);
        $data = json_decode($result['body'], true);
        $token = is_array($data) ? (string)($data['access_token'] ?? '') : '';
        if ($token === '') {
            $this->lastCarrierError = $carrier . ' authentication failed (HTTP ' . $result['status'] . ')';
            if ($this->cfgBool('DEBUG')) $this->debugCarrier($carrier, $this->lastCarrierError);
            return '';
        }
        $ttl = max(60, (int)($data['expires_in'] ?? 3600) - 120);
        $this->cachePut($cacheKey, $token, $ttl);
        return $this->_tokenCache[$cacheKey] = $token;
    }

    private function weightLb(float $weight): float
    {
        return strtolower($this->cfg('WEIGHT_UNIT', 'lb')) === 'kg' ? $weight * 2.20462 : $weight;
    }
    private function dimIn(float $dim): float
    {
        return strtolower($this->cfg('DIM_UNIT', 'in')) === 'cm' ? $dim / 2.54 : $dim;
    }
    private function convertCurrency(float $amount, string $currency): float
    {
        $store = strtoupper($this->cfg('CARRIER_CURRENCY', 'USD'));
        if ($currency === '' || strtoupper($currency) === $store) return $amount;
        $rate = (float)$this->cfg('CURRENCY_CONVERSION', '0');
        return $rate > 0 ? $amount * $rate : $amount;
    }

    public static function parseUspsRates(array $data): array
    {
        $out = [];
        $options = $data['rateOptions'] ?? $data['rates'] ?? [];
        if (isset($data['totalBasePrice'])) $options = [$data];
        foreach ((array)$options as $option) {
            if (!is_array($option)) continue;
            $rates = $option['rates'] ?? [$option];
            foreach ((array)$rates as $rate) {
                if (!is_array($rate)) continue;
                $price = $rate['totalPrice'] ?? $rate['price'] ?? $option['totalPrice']
                    ?? $option['totalBasePrice'] ?? $rate['totalBasePrice'] ?? null;
                if ($price === null) continue;
                $code = (string)($rate['mailClass'] ?? $option['mailClass'] ?? $rate['SKU'] ?? 'USPS');
                // Clean service name from the mail class; the API
                // description adds processing/SKU wording customers
                // do not need ("Machinable Single-piece" etc.).
                $title = self::uspsServiceTitle($code);
                $candidate = ['code' => $code, 'title' => $title, 'cost' => (float)$price,
                    'currency' => 'USD', 'transit_min' => 0, 'transit_max' => 0];
                // total-rates returns several SKUs/options for the
                // same mail class - keep only the cheapest per class
                // for this package instead of summing every option.
                $key = strtoupper($code);
                if (!isset($out[$key]) || $candidate['cost'] < $out[$key]['cost']) {
                    $out[$key] = $candidate;
                }
            }
        }
        return array_values($out);
    }
    public static function uspsServiceTitle(string $code): string
    {
        $map = [
            'PRIORITY_MAIL_EXPRESS' => 'Priority Mail Express',
            'PRIORITY_MAIL' => 'Priority Mail',
            'USPS_GROUND_ADVANTAGE' => 'USPS Ground Advantage',
            'PARCEL_SELECT' => 'Parcel Select',
            'MEDIA_MAIL' => 'Media Mail',
            'FIRST_CLASS_PACKAGE_SERVICE' => 'First-Class Package Service',
            'FIRST-CLASS_PACKAGE_SERVICE' => 'First-Class Package Service',
            'PRIORITY_MAIL_INTERNATIONAL' => 'Priority Mail International',
            'PRIORITY_MAIL_EXPRESS_INTERNATIONAL' => 'Priority Mail Express International',
            'FIRST_CLASS_PACKAGE_INTERNATIONAL_SERVICE' => 'First-Class Package International',
        ];
        return $map[strtoupper($code)] ?? ucwords(strtolower(str_replace(['_', '-'], ' ', $code)));
    }

    private function quoteUsps(array $method, array $region, array $group, array $dest, array $packages): array
    {
        $clientId = $this->cfg('USPS_CLIENT_ID');
        $secret = $this->cfg('USPS_CLIENT_SECRET');
        if ($clientId === '' || $secret === '') {
            $this->lastCarrierError = 'USPS credentials are not configured';
            return [];
        }
        $base = $this->cfgBool('USPS_TEST') ? 'https://apis-tem.usps.com' : 'https://apis.usps.com';
        $token = $this->oauthToken('usps', $base . '/oauth2/v3/token',
            ['Content-Type: application/json', 'Accept: application/json'],
            json_encode(['grant_type' => 'client_credentials', 'client_id' => $clientId,
                'client_secret' => $secret]));
        if ($token === '') return [];
        $origin = $this->originFor($region);
        $services = self::valueList((string)($method['carrier_services'] ?? ''));
        $domestic = strtoupper((string)$dest['country']) === 'US';
        if ($services === []) {
            $services = $domestic
                ? ['USPS_GROUND_ADVANTAGE', 'PRIORITY_MAIL', 'PRIORITY_MAIL_EXPRESS']
                : ['FIRST_CLASS_PACKAGE_INTERNATIONAL_SERVICE', 'PRIORITY_MAIL_INTERNATIONAL',
                    'PRIORITY_MAIL_EXPRESS_INTERNATIONAL'];
        }
        $priceType = strtoupper(trim((string)($method['carrier_rate_type'] ?? '')));
        if (!in_array($priceType, ['RETAIL', 'COMMERCIAL', 'CONTRACT'], true)) {
            $priceType = strtoupper($this->cfg('USPS_PRICE_TYPE', 'COMMERCIAL'));
        }
        $combined = [];
        foreach ($packages as $package) {
            $payload = [
                'originZIPCode' => substr(preg_replace('/\D/', '', $origin['postcode']), 0, 5),
                'weight' => round($this->weightLb((float)$package['weight']), 3),
                'length' => round($this->dimIn((float)$package['length']), 2),
                'width' => round($this->dimIn((float)$package['width']), 2),
                'height' => round($this->dimIn((float)$package['height']), 2),
                'mailClasses' => array_map('strtoupper', $services),
                'priceType' => $priceType,
                'mailingDate' => date('Y-m-d', strtotime('+' . max(0, (int)($method['processing_days'] ?? 0)) . ' days')),
            ];
            if ($domestic) {
                $payload['destinationZIPCode'] = substr(preg_replace('/\D/', '', (string)$dest['postcode']), 0, 5);
                $url = $base . '/prices/v3/total-rates/search';
            } else {
                $payload['destinationCountryCode'] = strtoupper((string)$dest['country']);
                if (trim((string)$dest['postcode']) !== '') {
                    $payload['destinationPostalCode'] = (string)$dest['postcode'];
                }
                $url = $base . '/international-prices/v3/total-rates/search';
            }
            $accountType = strtoupper($this->cfg('USPS_ACCOUNT_TYPE'));
            $accountNumber = $this->cfg('USPS_ACCOUNT_NUMBER');
            if ($accountType !== '' && $accountNumber !== '') {
                $payload['accountType'] = $accountType;
                $payload['accountNumber'] = $accountNumber;
            }
            $extra = [];
            if (!empty($method['carrier_declared_value']) && (float)$package['value'] > 100) {
                $extra[] = ['extraService' => 'INSURANCE', 'itemValue' => round((float)$package['value'], 2)];
            }
            if (trim((string)($method['carrier_signature'] ?? '')) !== '') {
                $extra[] = ['extraService' => strtoupper(trim((string)$method['carrier_signature']))];
            }
            if ($extra !== []) $payload['extraServices'] = $extra;
            $data = $this->carrierJson('usps', $url,
                ['Authorization: Bearer ' . $token, 'Content-Type: application/json',
                    'Accept: application/json'], $payload);
            if ($data === null) return [];
            $rates = self::parseUspsRates($data);
            if ($rates === []) return [];
            foreach ($rates as $rate) {
                $code = strtoupper($rate['code']);
                if (!isset($combined[$code])) { $combined[$code] = $rate; $combined[$code]['cost'] = 0.0; }
                $combined[$code]['cost'] += (float)$rate['cost'];
            }
            // A service must price every package.
            $combined = array_filter($combined, function ($rate) use ($rates) {
                foreach ($rates as $candidate) {
                    if (strtoupper($candidate['code']) === strtoupper($rate['code'])) return true;
                }
                return false;
            });
        }
        return array_values($combined);
    }

    public static function upsServiceTitle(string $code): string
    {
        $map = ['01' => 'UPS Next Day Air', '02' => 'UPS 2nd Day Air', '03' => 'UPS Ground',
            '07' => 'UPS Worldwide Express', '08' => 'UPS Worldwide Expedited',
            '11' => 'UPS Standard', '12' => 'UPS 3 Day Select', '13' => 'UPS Next Day Air Saver',
            '14' => 'UPS Next Day Air Early', '54' => 'UPS Worldwide Express Plus',
            '59' => 'UPS 2nd Day Air A.M.', '65' => 'UPS Worldwide Saver'];
        return $map[$code] ?? ('UPS Service ' . $code);
    }
    public static function parseUpsRates(array $data, bool $negotiated = true): array
    {
        $shipments = $data['RateResponse']['RatedShipment'] ?? [];
        if (isset($shipments['Service'])) $shipments = [$shipments];
        $out = [];
        foreach ((array)$shipments as $shipment) {
            if (!is_array($shipment)) continue;
            $code = (string)($shipment['Service']['Code'] ?? '');
            $charge = null; $currency = 'USD';
            if ($negotiated && isset($shipment['NegotiatedRateCharges']['TotalCharge']['MonetaryValue'])) {
                $charge = $shipment['NegotiatedRateCharges']['TotalCharge'];
            } elseif (isset($shipment['TotalCharges']['MonetaryValue'])) {
                $charge = $shipment['TotalCharges'];
            }
            if (!is_array($charge)) continue;
            $days = (int)($shipment['GuaranteedDelivery']['BusinessDaysInTransit']
                ?? $shipment['TimeInTransit']['ServiceSummary']['EstimatedArrival']['BusinessDaysInTransit'] ?? 0);
            $out[] = ['code' => $code, 'title' => self::upsServiceTitle($code),
                'cost' => (float)$charge['MonetaryValue'],
                'currency' => (string)($charge['CurrencyCode'] ?? $currency),
                'transit_min' => $days, 'transit_max' => $days];
        }
        return $out;
    }

    private function quoteUps(array $method, array $region, array $group, array $dest, array $packages): array
    {
        $clientId = $this->cfg('UPS_CLIENT_ID');
        $secret = $this->cfg('UPS_CLIENT_SECRET');
        $account = $this->cfg('UPS_ACCOUNT');
        if ($clientId === '' || $secret === '') {
            $this->lastCarrierError = 'UPS credentials are not configured';
            return [];
        }
        $base = $this->cfgBool('UPS_TEST') ? 'https://wwwcie.ups.com' : 'https://onlinetools.ups.com';
        $token = $this->oauthToken('ups', $base . '/security/v1/oauth/token',
            ['Authorization: Basic ' . base64_encode($clientId . ':' . $secret),
                'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            'grant_type=client_credentials');
        if ($token === '') return [];
        $origin = $this->originFor($region);
        $residential = !empty($method['carrier_residential']) && !empty($dest['residential']);
        $shipment = [
            'Shipper' => ['Name' => $origin['company'], 'ShipperNumber' => $account,
                'Address' => ['AddressLine' => array_values(array_filter([$origin['address'], $origin['address2']])),
                    'City' => $origin['city'], 'StateProvinceCode' => $origin['state'],
                    'PostalCode' => $origin['postcode'], 'CountryCode' => $origin['country']]],
            'ShipFrom' => ['Name' => $origin['company'],
                'Address' => ['AddressLine' => array_values(array_filter([$origin['address'], $origin['address2']])),
                    'City' => $origin['city'], 'StateProvinceCode' => $origin['state'],
                    'PostalCode' => $origin['postcode'], 'CountryCode' => $origin['country']]],
            'ShipTo' => ['Name' => ($dest['company'] ?? '') !== '' ? $dest['company'] : ($dest['name'] ?? 'Customer'),
                'Address' => ['AddressLine' => array_values(array_filter([$dest['address'] ?? '', $dest['address2'] ?? ''])),
                    'City' => (string)($dest['city'] ?? ''), 'StateProvinceCode' => (string)($dest['state'] ?? ''),
                    'PostalCode' => (string)($dest['postcode'] ?? ''), 'CountryCode' => (string)$dest['country']]],
            'Package' => [],
            'ShipmentRatingOptions' => ['NegotiatedRatesIndicator' => 'Y'],
        ];
        if ($residential) $shipment['ShipTo']['Address']['ResidentialAddressIndicator'] = 'Y';
        $services = self::valueList((string)($method['carrier_services'] ?? ''));
        $weightUnit = strtolower($this->cfg('WEIGHT_UNIT', 'lb')) === 'kg' ? 'KGS' : 'LBS';
        $dimUnit = strtolower($this->cfg('DIM_UNIT', 'in')) === 'cm' ? 'CM' : 'IN';
        foreach ($packages as $package) {
            $node = [
                'PackagingType' => ['Code' => '02', 'Description' => 'Customer Packaging'],
                'Dimensions' => ['UnitOfMeasurement' => ['Code' => $dimUnit],
                    'Length' => (string)round((float)$package['length'], 2),
                    'Width' => (string)round((float)$package['width'], 2),
                    'Height' => (string)round((float)$package['height'], 2)],
                'PackageWeight' => ['UnitOfMeasurement' => ['Code' => $weightUnit],
                    'Weight' => (string)round(max(0.01, (float)$package['weight']), 2)],
            ];
            $options = [];
            if (!empty($method['carrier_declared_value']) && (float)$package['value'] > 100) {
                $options['DeclaredValue'] = ['CurrencyCode' => strtoupper($this->cfg('CARRIER_CURRENCY', 'USD')),
                    'MonetaryValue' => (string)round((float)$package['value'], 2)];
            }
            if (trim((string)($method['carrier_signature'] ?? '')) !== '') {
                $options['DeliveryConfirmation'] = ['DCISType' =>
                    strtoupper(trim((string)$method['carrier_signature'])) === 'ADULT' ? '3' : '2'];
            }
            if ($options !== []) $node['PackageServiceOptions'] = $options;
            $shipment['Package'][] = $node;
        }
        $negotiated = strtolower(trim((string)($method['carrier_rate_type'] ?? ''))) !== 'list';
        // UPS "Shop" (all services in one request) is rejected for
        // some accounts/origins (111100 requested service invalid),
        // while single-service "Rate" requests work - so rate each
        // selected service separately. No selection = common set.
        $toRate = $services !== [] ? $services : ['03', '12', '02', '01'];
        $rates = [];
        foreach ($toRate as $serviceCode) {
            $oneShipment = $shipment;
            $oneShipment['Service'] = ['Code' => str_pad(trim((string)$serviceCode), 2, '0', STR_PAD_LEFT)];
            $payload = ['RateRequest' => [
                'Request' => ['RequestOption' => 'Rate',
                    'TransactionReference' => ['CustomerContext' => 'zenX Sophisticated Shipper']],
                'CustomerClassification' => ['Code' => $this->cfg('UPS_CLASSIFICATION', '00')],
                'Shipment' => $oneShipment,
            ]];
            $data = $this->carrierJson('ups', $base . '/api/rating/v2409/Rate',
                ['Authorization: Bearer ' . $token, 'Content-Type: application/json',
                    'Accept: application/json', 'transId: ' . bin2hex(random_bytes(8)),
                    'transactionSrc: zenX'], $payload);
            if ($data === null) continue;
            foreach (self::parseUpsRates($data, $negotiated) as $rate) {
                $rates[strtoupper((string)$rate['code'])] = $rate;
            }
        }
        if ($rates !== []) $this->lastCarrierError = '';
        return $this->filterServices(array_values($rates), $services);
    }

    public static function parseFedexRates(array $data, string $rateType = 'ACCOUNT'): array
    {
        $details = $data['output']['rateReplyDetails'] ?? $data['rateReplyDetails'] ?? [];
        $out = [];
        foreach ((array)$details as $detail) {
            if (!is_array($detail)) continue;
            $chosen = null;
            foreach ((array)($detail['ratedShipmentDetails'] ?? []) as $rated) {
                if (!is_array($rated)) continue;
                $type = strtoupper((string)($rated['rateType'] ?? ''));
                if ($chosen === null || ($rateType !== '' && strpos($type, strtoupper($rateType)) !== false)) {
                    $chosen = $rated;
                    if ($rateType !== '' && strpos($type, strtoupper($rateType)) !== false) break;
                }
            }
            if (!is_array($chosen)) continue;
            $cost = $chosen['totalNetCharge'] ?? $chosen['totalNetFedExCharge']
                ?? $chosen['shipmentRateDetail']['totalNetCharge'] ?? null;
            if ($cost === null) continue;
            $transit = (string)($detail['operationalDetail']['transitTime']
                ?? $detail['commit']['transitTime'] ?? '');
            $days = preg_match('/(\d+)/', $transit, $m) ? (int)$m[1] : 0;
            $candidate = ['code' => (string)($detail['serviceType'] ?? ''),
                'title' => (string)($detail['serviceName'] ?? $detail['serviceType'] ?? 'FedEx'),
                'cost' => (float)$cost,
                'currency' => (string)($chosen['currency']
                    ?? $chosen['shipmentRateDetail']['currency'] ?? 'USD'),
                'transit_min' => $days, 'transit_max' => $days];
            $key = strtoupper($candidate['code'] !== '' ? $candidate['code'] : $candidate['title']);
            if (!isset($out[$key]) || $candidate['cost'] < $out[$key]['cost']) {
                $out[$key] = $candidate;
            }
        }
        return array_values($out);
    }

    private function quoteFedex(array $method, array $region, array $group, array $dest, array $packages): array
    {
        $clientId = $this->cfg('FEDEX_CLIENT_ID');
        $secret = $this->cfg('FEDEX_CLIENT_SECRET');
        $account = $this->cfg('FEDEX_ACCOUNT');
        if ($clientId === '' || $secret === '' || $account === '') {
            $this->lastCarrierError = 'FedEx credentials/account are not configured';
            return [];
        }
        $base = $this->cfgBool('FEDEX_TEST') ? 'https://apis-sandbox.fedex.com' : 'https://apis.fedex.com';
        $grant = $this->cfg('FEDEX_GRANT_TYPE', 'client_credentials');
        $body = ['grant_type' => $grant, 'client_id' => $clientId, 'client_secret' => $secret];
        if ($this->cfg('FEDEX_CHILD_KEY') !== '') {
            $body['child_key'] = $this->cfg('FEDEX_CHILD_KEY');
            $body['child_secret'] = $this->cfg('FEDEX_CHILD_SECRET');
        }
        $token = $this->oauthToken('fedex', $base . '/oauth/token',
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query($body));
        if ($token === '') return [];
        $origin = $this->originFor($region);
        $services = array_map('strtoupper', self::valueList((string)($method['carrier_services'] ?? '')));
        $rateType = strtoupper(trim((string)($method['carrier_rate_type'] ?? '')));
        if (!in_array($rateType, ['ACCOUNT', 'LIST', 'PREFERRED'], true)) $rateType = 'ACCOUNT';
        $weightUnit = strtolower($this->cfg('WEIGHT_UNIT', 'lb')) === 'kg' ? 'KG' : 'LB';
        $dimUnit = strtolower($this->cfg('DIM_UNIT', 'in')) === 'cm' ? 'CM' : 'IN';
        $lineItems = [];
        foreach ($packages as $package) {
            $item = [
                'weight' => ['units' => $weightUnit, 'value' => round(max(0.01, (float)$package['weight']), 2)],
                'dimensions' => ['length' => max(1, (int)ceil((float)$package['length'])),
                    'width' => max(1, (int)ceil((float)$package['width'])),
                    'height' => max(1, (int)ceil((float)$package['height'])), 'units' => $dimUnit],
            ];
            if (!empty($method['carrier_declared_value']) && (float)$package['value'] > 100) {
                $item['declaredValue'] = ['amount' => round((float)$package['value'], 2),
                    'currency' => strtoupper($this->cfg('CARRIER_CURRENCY', 'USD'))];
            }
            $special = [];
            if (trim((string)($method['carrier_signature'] ?? '')) !== '') {
                $special[] = 'SIGNATURE_OPTION';
                $item['packageSpecialServices'] = ['specialServiceTypes' => $special,
                    'signatureOptionType' => strtoupper(trim((string)$method['carrier_signature']))];
            }
            $lineItems[] = $item;
        }
        $shipment = [
            'shipper' => ['address' => ['streetLines' => array_values(array_filter([$origin['address'], $origin['address2']])),
                'city' => $origin['city'], 'stateOrProvinceCode' => $origin['state'],
                'postalCode' => $origin['postcode'], 'countryCode' => $origin['country']]],
            'recipient' => ['address' => ['streetLines' => array_values(array_filter([$dest['address'] ?? '', $dest['address2'] ?? ''])),
                'city' => (string)($dest['city'] ?? ''), 'stateOrProvinceCode' => (string)($dest['state'] ?? ''),
                'postalCode' => (string)($dest['postcode'] ?? ''), 'countryCode' => (string)$dest['country'],
                'residential' => !empty($method['carrier_residential']) && !empty($dest['residential'])]],
            'pickupType' => $this->cfg('FEDEX_PICKUP_TYPE', 'DROPOFF_AT_FEDEX_LOCATION'),
            'packagingType' => 'YOUR_PACKAGING',
            'rateRequestType' => [$rateType],
            'preferredCurrency' => strtoupper($this->cfg('CARRIER_CURRENCY', 'USD')),
            'requestedPackageLineItems' => $lineItems,
        ];
        if (count($services) === 1) $shipment['serviceType'] = $services[0];
        $payload = [
            'accountNumber' => ['value' => $account],
            'rateRequestControlParameters' => ['returnTransitTimes' => true],
            'requestedShipment' => $shipment,
        ];
        $data = $this->carrierJson('fedex', $base . '/rate/v1/rates/quotes',
            ['Authorization: Bearer ' . $token, 'Content-Type: application/json',
                'Accept: application/json', 'X-locale: en_US',
                'x-customer-transaction-id: ' . bin2hex(random_bytes(8))], $payload);
        if ($data === null) return [];
        return $this->filterServices(self::parseFedexRates($data, $rateType), $services);
    }

    public static function parseFreightquoteRates(array $data): array
    {
        $quotes = $data['quoteSummaries'] ?? $data['quotes'] ?? [];
        $out = [];
        foreach ((array)$quotes as $quote) {
            if (!is_array($quote)) continue;
            $cost = $quote['totalCharge'] ?? $quote['total'] ?? $quote['charge'] ?? null;
            if ($cost === null || (float)$cost <= 0) continue;
            $carrier = (string)($quote['carrier']['carrierName'] ?? $quote['carrierName']
                ?? $quote['carrier'] ?? 'Freightquote');
            $min = (int)($quote['transit']['minimumTransitDays'] ?? $quote['minimumTransitDays'] ?? 0);
            $max = (int)($quote['transit']['maximumTransitDays'] ?? $quote['maximumTransitDays'] ?? $min);
            $out[] = ['code' => (string)($quote['quoteId'] ?? $carrier), 'title' => $carrier,
                'cost' => (float)$cost, 'currency' => 'USD',
                'transit_min' => $min, 'transit_max' => $max];
        }
        usort($out, fn($a, $b) => $a['cost'] <=> $b['cost']);
        return $out;
    }

    private function quoteFreightquote(array $method, array $region, array $group, array $dest, array $packages): array
    {
        $clientId = $this->cfg('FREIGHTQUOTE_CLIENT_ID');
        $secret = $this->cfg('FREIGHTQUOTE_CLIENT_SECRET');
        $customerCode = $this->cfg('FREIGHTQUOTE_CUSTOMER_CODE');
        if ($clientId === '' || $secret === '' || $customerCode === '') {
            $this->lastCarrierError = 'Freightquote/Navisphere credentials are not configured';
            return [];
        }
        $test = $this->cfgBool('FREIGHTQUOTE_TEST');
        $authUrl = $test ? 'https://sandbox-api.navisphere.com/v1/oauth/token'
            : 'https://api.navisphere.com/v1/oauth/token';
        $rateUrl = $test ? 'https://sandbox-api.navisphere.com/v1/quotes'
            : 'https://api.navisphere.com/v1/quotes';
        $token = $this->oauthToken('freightquote', $authUrl,
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query(['client_id' => $clientId, 'client_secret' => $secret,
                'audience' => 'https://inavisphere.chrobinson.com',
                'grant_type' => 'client_credentials']));
        if ($token === '') return [];
        $origin = $this->originFor($region);
        $accessorials = array_map('strtoupper',
            self::valueList((string)($method['carrier_accessorials'] ?? '')));
        $residential = !empty($method['carrier_residential']) && !empty($dest['residential']);
        if ($residential) {
            foreach (['RES', 'LFT'] as $code) {
                if (!in_array($code, $accessorials, true)) $accessorials[] = $code;
            }
        }
        $items = [];
        foreach ($packages as $package) {
            $item = is_array($package['item'] ?? null) ? $package['item'] : [];
            $items[] = [
                'description' => (string)($item['name'] ?? $item['model'] ?? 'Freight'),
                'freightClass' => (int)(($item['freight_class'] ?? '') !== ''
                    ? $item['freight_class'] : $this->cfg('FREIGHT_DEFAULT_CLASS', '70')),
                'actualWeight' => round($this->weightLb((float)$package['weight']), 2),
                'weightUnit' => 'Pounds',
                'length' => max(1, (int)ceil($this->dimIn((float)$package['length']))),
                'width' => max(1, (int)ceil($this->dimIn((float)$package['width']))),
                'height' => max(1, (int)ceil($this->dimIn((float)$package['height']))),
                'linearUnit' => 'Inches',
                'pallets' => 1,
                'pieces' => max(1, (int)ceil((float)($package['quantity'] ?? 1))),
                'productCode' => (string)($item['model'] ?? $item['id'] ?? ''),
                'packagingType' => strtoupper((string)($item['package_type'] ?? 'PLT')),
                'palletSpaces' => 1,
                'isStackable' => !empty($item['stackable']) || !isset($item['stackable']) ? 'true' : 'false',
                'isUsedGood' => 'false',
                'isHazardous' => !empty($item['hazmat']) ? 'true' : 'false',
                'temperatureSensitive' => 'Dry',
                'nmfc' => (string)(($item['nmfc'] ?? '') !== '' ? $item['nmfc']
                    : $this->cfg('FREIGHT_DEFAULT_NMFC', '156600')),
            ];
        }
        $shipDate = strtotime('+' . max(0, (int)($method['processing_days'] ?? 0)) . ' days');
        $payload = [
            'customerCode' => $customerCode,
            'shipDate' => gmdate('Y-m-d\TH:i:s.000\Z', $shipDate),
            'declaredValue' => (int)max(100, round((float)($group['value'] ?? 0))),
            'transportModes' => [['mode' => strtoupper(trim((string)($method['carrier_rate_type'] ?? ''))) === 'TL' ? 'TL' : 'LTL',
                'equipments' => [['equipmentType' => 'Van', 'quantity' => 1]]]],
            'referenceNumbers' => [['type' => 'MBOL', 'value' => 'ZENX' . time()]],
            'optionalAccessorials' => $accessorials,
            'specialServices' => [],
            'origin' => [
                'locationName' => $origin['company'], 'address1' => $origin['address'],
                'city' => $origin['city'],
                'stateProvinceCode' => $origin['state'], 'countryCode' => $origin['country'],
                'postalCode' => $origin['postcode'], 'isPort' => 'false',
                'specialRequirement' => ['liftGate' => in_array('LFT', $accessorials, true) ? 'true' : 'false',
                    'insidePickup' => 'false', 'residentialNonCommercial' => 'false',
                    'limitedAccess' => 'false', 'tradeShoworConvention' => 'false',
                    'constructionSite' => 'false', 'dropOffAtCarrierTerminal' => 'false'],
            ],
            'destination' => [
                'locationName' => ($dest['company'] ?? '') !== '' ? $dest['company'] : ($dest['name'] ?? 'Customer'),
                'address1' => (string)($dest['address'] ?? ''),
                'city' => (string)($dest['city'] ?? ''), 'stateProvinceCode' => (string)($dest['state'] ?? ''),
                'countryCode' => (string)$dest['country'], 'postalCode' => (string)($dest['postcode'] ?? ''),
                'isPort' => 'false',
                'specialRequirement' => ['liftGate' => in_array('LFT', $accessorials, true) ? 'true' : 'false',
                    'insideDelivery' => in_array('IDL', $accessorials, true) ? 'true' : 'false',
                    'residentialNonCommercial' => $residential ? 'true' : 'false',
                    'limitedAccess' => in_array('LTD', $accessorials, true) ? 'true' : 'false',
                    'tradeShoworConvention' => 'false',
                    'constructionSite' => in_array('CON', $accessorials, true) ? 'true' : 'false',
                    'pickupAtCarrierTerminal' => in_array('TERM', $accessorials, true) ? 'true' : 'false'],
            ],
            'items' => $items,
        ];
        // Navisphere rejects an empty address2 - only send it when set.
        if (trim((string)($origin['address2'] ?? '')) !== '') {
            $payload['origin']['address2'] = trim((string)$origin['address2']);
        }
        if (trim((string)($dest['address2'] ?? '')) !== '') {
            $payload['destination']['address2'] = trim((string)$dest['address2']);
        }
        $data = $this->carrierJson('freightquote', $rateUrl,
            ['Authorization: Bearer ' . $token, 'Content-Type: application/json',
                'Accept: application/json'], $payload);
        if ($data === null) return [];
        $rates = self::parseFreightquoteRates($data);
        $services = self::valueList((string)($method['carrier_services'] ?? ''));
        return $this->filterServices($rates, $services);
    }

    private function filterServices(array $rates, array $services): array
    {
        if ($services === []) return $rates;
        $wanted = array_map(fn($s) => strtolower(trim((string)$s)), $services);
        return array_values(array_filter($rates, function ($rate) use ($wanted) {
            return in_array(strtolower((string)$rate['code']), $wanted, true)
                || in_array(strtolower((string)$rate['title']), $wanted, true);
        }));
    }

    public function rateMethodOptions(array $method, array $group, array $dest): array
    {
        if (!self::methodAvailable($method)) return [];
        if ($this->shipmentLimitReason($method, $group) !== null) return [];
        $calculator = strtolower(trim((string)($method['calculator_type'] ?? 'table')));
        if (!in_array($calculator, ['usps', 'ups', 'fedex', 'freightquote'], true)) {
            $rated = $this->rateMethod($method, $group, $dest);
            return $rated === null ? [] : [$rated];
        }
        if (!empty($method['contact_store'])) {
            $rated = $this->rateMethod($method, $group, $dest);
            return $rated === null ? [] : [$rated];
        }
        $region = null;
        foreach ($this->regionsFor((int)$method['id']) as $candidate) {
            if (self::regionMatches((string)($candidate['definition'] ?? ''), $dest)) {
                $region = $candidate;
                break;
            }
        }
        if ($region === null) return [];
        $packages = $this->buildPackages($method, $group, $calculator);
        $rates = [];
        try {
            if ($calculator === 'usps') $rates = $this->quoteUsps($method, $region, $group, $dest, $packages);
            elseif ($calculator === 'ups') $rates = $this->quoteUps($method, $region, $group, $dest, $packages);
            elseif ($calculator === 'fedex') $rates = $this->quoteFedex($method, $region, $group, $dest, $packages);
            else $rates = $this->quoteFreightquote($method, $region, $group, $dest, $packages);
        } catch (Throwable $e) {
            $this->lastCarrierError = $calculator . ': ' . $e->getMessage();
            $rates = [];
        }
        if ($rates === []) {
            if (!empty($method['carrier_fallback'])) {
                $fallback = $this->rateMethod($method, $group, $dest);
                if ($fallback !== null) {
                    $fallback['carrier'] = strtoupper($calculator);
                    $fallback['service'] = '';
                    $fallback['service_code'] = 'fallback';
                    return [$fallback];
                }
            }
            return [];
        }
        usort($rates, fn($a, $b) => $a['cost'] <=> $b['cost']);
        if (empty($method['carrier_show_all'])) $rates = [reset($rates)];
        $totalWeight = array_sum(array_column($packages, 'weight'));
        $out = [];
        foreach ($rates as $rate) {
            $charge = $this->convertCurrency((float)$rate['cost'], (string)($rate['currency'] ?? 'USD'));
            $charge = $charge * (1 + (float)($method['carrier_markup_percent'] ?? 0) / 100)
                + (float)($method['carrier_markup_flat'] ?? 0);
            // Region flat/percentage fields act as carrier add-ons;
            // the tier table itself is the fallback rate.
            $charge += (float)($region['flat_rate'] ?? 0)
                + (float)($region['per_item'] ?? 0) * (float)($group['quantity'] ?? 0)
                + (float)($region['percent_rate'] ?? 0) / 100 * (float)($group['value'] ?? 0);
            $out[] = [
                'cost' => $this->adjustMethodCharge($method, $group, $charge),
                'contact' => false,
                'packages' => count($packages),
                'weight' => $totalWeight,
                'region' => $region['title'] ?? '',
                'carrier' => strtoupper($calculator),
                'service' => (string)$rate['title'],
                'service_code' => (string)$rate['code'],
                'transit_min' => (int)($rate['transit_min'] ?? 0),
                'transit_max' => (int)($rate['transit_max'] ?? 0),
            ];
        }
        return $out;
    }

    public function check()
    {
        global $db;
        if (!isset($this->_check)) {
            $row = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = 'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_STATUS'");
            $this->_check = $row->RecordCount();
        }
        return $this->_check;
    }

    public function settings(): array
    {
        return [
            ['STATUS', 'Enable zenX Sophisticated Shipper', 'True',
                'Table-rate and optional live USPS/UPS/FedEx/Freightquote shipping. Configure methods and carrier credentials in Tools > zenX Sophisticated Shipper and here.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['TAX_CLASS', 'Tax Class', '0',
                'Use the following tax class on the shipping fee.',
                'zen_cfg_pull_down_tax_classes('],
            ['TAX_BASIS', 'Tax Basis', 'Shipping',
                'On what basis is Shipping Tax calculated?',
                "zen_cfg_select_option(array('Shipping', 'Billing', 'Store'), "],
            ['ZONE', 'Shipping Zone', '0',
                'If a zone is selected, only enable this shipping method for that zone.',
                'zen_cfg_pull_down_zone_classes('],
            ['DEFAULT_PACKAGE_WEIGHT', 'Default Package Weight', '0',
                'Packaging weight added per package when a method does not set its own package weight. Use the same weight unit as your products.',
                ''],
            ['CONTACT_TEXT', 'Contact Store Text', 'Please contact us for a shipping quote',
                'Text appended to contact-store method titles at checkout.', ''],
            ['DEBUG', 'Debug Logging', 'False',
                'Log quoted methods to logs/zenx_sophisticated_shipper_debug.log.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['ORIGIN_COMPANY', 'Carrier Origin Company', '', 'Default ship-from company for live carrier methods. A region source can override it.', ''],
            ['ORIGIN_ADDRESS', 'Carrier Origin Address', '', 'Default ship-from street address.', ''],
            ['ORIGIN_ADDRESS2', 'Carrier Origin Address 2', '', 'Default ship-from street address line 2.', ''],
            ['ORIGIN_CITY', 'Carrier Origin City', '', 'Default ship-from city.', ''],
            ['ORIGIN_STATE', 'Carrier Origin State/Province', '', 'Default ship-from state/province code, e.g. FL.', ''],
            ['ORIGIN_POSTCODE', 'Carrier Origin Postcode', '', 'Default ship-from ZIP/postcode. Blank uses Zen Cart Shipping Origin ZIP if set.', ''],
            ['ORIGIN_COUNTRY', 'Carrier Origin Country', 'US', 'Default ship-from ISO country code.', ''],
            ['WEIGHT_UNIT', 'Product Weight Unit', 'lb', 'Unit used by product weights: lb or kg.', "zen_cfg_select_option(array('lb', 'kg'), "],
            ['DIM_UNIT', 'Product Dimension Unit', 'in', 'Unit used by product dimensions: in or cm.', "zen_cfg_select_option(array('in', 'cm'), "],
            ['DEFAULT_LENGTH', 'Default Package Length', '12', 'Used when a product has no dimensions.', ''],
            ['DEFAULT_WIDTH', 'Default Package Width', '12', 'Used when a product has no dimensions.', ''],
            ['DEFAULT_HEIGHT', 'Default Package Height', '12', 'Used when a product has no dimensions.', ''],
            ['CARRIER_CURRENCY', 'Carrier Currency', 'USD', 'Currency carrier charges are converted to / declared in.', ''],
            ['CURRENCY_CONVERSION', 'Currency Conversion Rate', '0', 'Multiplier applied when a carrier returns another currency. 0 = no conversion.', ''],
            ['CARRIER_TIMEOUT', 'Carrier API Timeout (seconds)', '20', 'Maximum wait for a carrier rate response.', ''],
            ['CARRIER_CACHE_MINUTES', 'Carrier Quote Cache (minutes)', '15', 'Cache identical carrier quotes and OAuth tokens. 0 disables quote caching.', ''],
            ['USPS_TEST', 'USPS Test Environment (TEM)', 'False', 'Use apis-tem.usps.com instead of apis.usps.com.', "zen_cfg_select_option(array('True', 'False'), "],
            ['USPS_CLIENT_ID', 'USPS Consumer Key', '', 'From your USPS Customer Onboarding Portal app.', ''],
            ['USPS_CLIENT_SECRET', 'USPS Consumer Secret', '', 'From your USPS Customer Onboarding Portal app.', ''],
            ['USPS_PRICE_TYPE', 'USPS Default Price Type', 'COMMERCIAL', 'RETAIL, COMMERCIAL or CONTRACT. A method can override it.', "zen_cfg_select_option(array('COMMERCIAL', 'RETAIL', 'CONTRACT'), "],
            ['USPS_ACCOUNT_TYPE', 'USPS Account Type', '', 'Optional for contract rates: EPS, PERMIT or METER.', ''],
            ['USPS_ACCOUNT_NUMBER', 'USPS Account Number', '', 'Optional account number for contract rates.', ''],
            ['UPS_TEST', 'UPS Test Environment (CIE)', 'False', 'Use wwwcie.ups.com instead of onlinetools.ups.com.', "zen_cfg_select_option(array('True', 'False'), "],
            ['UPS_CLIENT_ID', 'UPS Client ID', '', 'From your UPS Developer Portal app with Rating API enabled.', ''],
            ['UPS_CLIENT_SECRET', 'UPS Client Secret', '', 'From your UPS Developer Portal app.', ''],
            ['UPS_ACCOUNT', 'UPS Account / Shipper Number', '', 'Your UPS account number for negotiated rates.', ''],
            ['UPS_CLASSIFICATION', 'UPS Customer Classification', '00', '00 = account rates, 01 = daily rates, 04 = retail rates.', ''],
            ['FEDEX_TEST', 'FedEx Sandbox', 'False', 'Use apis-sandbox.fedex.com instead of apis.fedex.com.', "zen_cfg_select_option(array('True', 'False'), "],
            ['FEDEX_CLIENT_ID', 'FedEx API Key / Client ID', '', 'From your FedEx Developer Portal project.', ''],
            ['FEDEX_CLIENT_SECRET', 'FedEx Secret / Client Secret', '', 'From your FedEx Developer Portal project.', ''],
            ['FEDEX_ACCOUNT', 'FedEx Account Number', '', 'Your FedEx shipping account number.', ''],
            ['FEDEX_GRANT_TYPE', 'FedEx Grant Type', 'client_credentials', 'client_credentials, csp_credentials or client_pc_credentials.', ''],
            ['FEDEX_CHILD_KEY', 'FedEx Child Key', '', 'Only for compatible/integrator child accounts.', ''],
            ['FEDEX_CHILD_SECRET', 'FedEx Child Secret', '', 'Only for compatible/integrator child accounts.', ''],
            ['FEDEX_PICKUP_TYPE', 'FedEx Pickup Type', 'DROPOFF_AT_FEDEX_LOCATION', 'DROPOFF_AT_FEDEX_LOCATION, CONTACT_FEDEX_TO_SCHEDULE or USE_SCHEDULED_PICKUP.', ''],
            ['FREIGHTQUOTE_TEST', 'Freightquote Sandbox', 'False', 'Use sandbox-api.navisphere.com instead of api.navisphere.com.', "zen_cfg_select_option(array('True', 'False'), "],
            ['FREIGHTQUOTE_CLIENT_ID', 'Freightquote / Navisphere Client ID', '', 'From C.H. Robinson Navisphere API credentials.', ''],
            ['FREIGHTQUOTE_CLIENT_SECRET', 'Freightquote / Navisphere Client Secret', '', 'From C.H. Robinson Navisphere API credentials.', ''],
            ['FREIGHTQUOTE_CUSTOMER_CODE', 'Freightquote Customer Code', '', 'Your Navisphere customer code.', ''],
            ['FREIGHT_DEFAULT_CLASS', 'Default Freight Class', '70', 'Used when a product has no freight class.', ''],
            ['FREIGHT_DEFAULT_NMFC', 'Default NMFC', '156600', 'Used when a product has no NMFC code. Verify the correct NMFC for your goods.', ''],
            ['SORT_ORDER', 'Sort Order', '0', 'Sort order of display.', ''],
        ];
    }

    public function install(): void
    {
        global $db;
        $this->createTables();
        $sort = 0;
        foreach ($this->settings() as [$suffix, $title, $default, $description, $setFunction]) {
            $key = 'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_' . $suffix;
            $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = '" . $key . "' LIMIT 1");
            if (!$exists->EOF) {
                $db->Execute("UPDATE " . TABLE_CONFIGURATION
                    . " SET configuration_title = '" . $this->esc($title) . "',"
                    . " configuration_description = '" . $this->esc($description) . "'"
                    . " WHERE configuration_key = '" . $key . "'");
                $sort++;
                continue;
            }
            $useFunction = '';
            if ($suffix === 'TAX_CLASS') {
                $useFunction = 'zen_get_tax_class_title';
            } elseif ($suffix === 'ZONE') {
                $useFunction = 'zen_get_zone_class_title';
            }
            $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
                . " (configuration_title, configuration_key, configuration_value,"
                . " configuration_description, configuration_group_id, sort_order,"
                . " use_function, set_function, date_added) VALUES ('"
                . $this->esc($title) . "', '" . $key . "', '"
                . $this->esc($default) . "', '" . $this->esc($description)
                . "', '6', '" . $sort . "', '" . $this->esc($useFunction)
                . "', '" . $this->esc($setFunction) . "', now())");
            $sort++;
        }
    }

    public function remove(): void
    {
        global $db;
        // Settings go; methods/regions tables and product columns
        // are retained on purpose (see README purge SQL).
        $installed = $db->Execute("SELECT configuration_value FROM "
            . TABLE_CONFIGURATION
            . " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1");
        if (!$installed->EOF) {
            $list = array_filter(array_map('trim',
                explode(';', (string)$installed->fields['configuration_value'])));
            $list = array_values(array_diff($list, ['zenxsophisticatedshipper.php']));
            $db->Execute("UPDATE " . TABLE_CONFIGURATION
                . " SET configuration_value = '" . $this->esc(implode(';', $list)) . "'"
                . " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED'");
        }
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_%'");
    }

    public function keys(): array
    {
        $keys = [];
        foreach ($this->settings() as $setting) {
            $keys[] = 'MODULE_SHIPPING_ZENXSOPHISTICATEDSHIPPER_' . $setting[0];
        }
        return $keys;
    }
}
