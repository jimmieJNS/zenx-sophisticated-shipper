<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Sophisticated Shipper installer.
 * Creates the methods/regions tables (seeding editable examples
 * only when empty), the product tag/individual-rate columns, the
 * Tools admin page, and - when the shipping module is already
 * installed - any settings new in this version, preserving
 * merchant values. Uninstall removes the admin page and module
 * settings; tables and product data are retained (purge SQL is
 * in README/INSTRUCTIONS).
 *
 * @license GNU General Public License v2.0
 */
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    private function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    }

    private function registerAdminPage(): void
    {
        global $db;
        zen_deregister_admin_pages(['toolsZenxSophisticatedShipper']);
        zen_register_admin_page('toolsZenxSophisticatedShipper',
            'BOX_TOOLS_ZENX_SOPHISTICATED_SHIPPER',
            'FILENAME_ZENX_SOPHISTICATED_SHIPPER', '', 'tools', 'Y', 27);
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : $this->dbPrefix() . 'admin_pages_to_profiles';
        $db->Execute("INSERT IGNORE INTO " . $profilesTable
            . " (profile_id, page_key) VALUES (1, 'toolsZenxSophisticatedShipper')");
    }

    private function moduleInstance(): zenxsophisticatedshipper
    {
        $moduleFile = dirname(__DIR__)
            . '/catalog/includes/modules/shipping/zenxsophisticatedshipper.php';
        if (!class_exists('zenxsophisticatedshipper')) {
            if (!is_file($moduleFile)) {
                throw new RuntimeException(
                    'zenX Sophisticated Shipper module file not found: ' . $moduleFile);
            }
            require_once $moduleFile;
        }
        return new zenxsophisticatedshipper();
    }

    private function ensureSchemaAndSettings(): void
    {
        global $db;
        $module = $this->moduleInstance();
        $module->createTables();
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION : $this->dbPrefix() . 'configuration';
        $installed = $db->Execute("SELECT configuration_value FROM " . $configTable
            . " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1");
        $list = $installed->EOF ? [] : array_filter(array_map('trim',
            explode(';', (string)$installed->fields['configuration_value'])));
        if (in_array('zenxsophisticatedshipper.php', $list, true)) {
            // Adds missing settings only; existing values survive.
            $module->install();
        }
    }

    /** Zen Cart 2.1.0 added ModuleFinder, which discovers shipping /
     *  order-total modules inside zc_plugins. On 2.0.0/2.0.1 core only
     *  loads modules from the webroot (includes/modules/... plus the
     *  matching language files), so an encapsulated-only module never
     *  appears in Modules > Shipping and never quotes at checkout.
     *  On those versions the installer copies the module + language
     *  files into the webroot (refreshed on upgrade); on 2.1+ it
     *  removes any such copy left from a 2.0 install when the copy is
     *  byte-identical to the plugin file. Uninstall removes the
     *  copies the same way. A webroot file you edited by hand (md5
     *  differs) is never deleted. */
    private function zenxSyncWebrootModuleFiles(bool $remove = false): void
    {
        $files = [
            'includes/modules/shipping/zenxsophisticatedshipper.php',
            'includes/languages/english/modules/shipping/zenxsophisticatedshipper.php',
            'includes/languages/english/modules/shipping/lang.zenxsophisticatedshipper.php',
        ];
        $catalogRoot = defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG : dirname(__DIR__, 4) . '/';
        $pluginCatalog = dirname(__DIR__) . '/catalog/';
        $encapsulatedDiscovery = file_exists($catalogRoot . 'includes/classes/ResourceLoaders/ModuleFinder.php');
        foreach ($files as $rel) {
            $src = $pluginCatalog . $rel;
            $dst = $catalogRoot . $rel;
            if (!is_file($src)) continue;
            if ($remove || $encapsulatedDiscovery) {
                if (is_file($dst) && md5_file($dst) === md5_file($src)) @unlink($dst);
                continue;
            }
            $dir = dirname($dst);
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            if (!is_file($dst) || md5_file($dst) !== md5_file($src)) {
                @copy($src, $dst);
                @chmod($dst, 0644);
            }
        }
    }

    protected function executeInstall()
    {
        $this->ensureSchemaAndSettings();
        $this->registerAdminPage();
        $this->zenxSyncWebrootModuleFiles();
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $this->ensureSchemaAndSettings();
        $this->registerAdminPage();
        $this->zenxSyncWebrootModuleFiles();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        $this->zenxSyncWebrootModuleFiles(true);
        global $db;
        zen_deregister_admin_pages(['toolsZenxSophisticatedShipper']);
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : $this->dbPrefix() . 'admin_pages_to_profiles';
        $db->Execute("DELETE FROM " . $profilesTable
            . " WHERE page_key = 'toolsZenxSophisticatedShipper'");
        $this->moduleInstance()->remove();
        parent::executeUninstall();
    }
}
