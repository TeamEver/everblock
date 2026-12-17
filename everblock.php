<?php

/**
 * 2019-2025 Team Ever
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 *  @author    Team Ever <https://www.team-ever.com/>
 *  @copyright 2019-2025 Team Ever
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}

spl_autoload_register(static function ($className) {
    $prefix = 'Everblock\\Tools\\';
    if (strncmp($className, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $relativeClass = substr($className, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relativeClass) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once __DIR__ . '/src/Service/EverblockCache.php';

if (!function_exists('everblockRegisterLegacyAlias')) {
    function everblockRegisterLegacyAlias(string $className, string $legacyAlias, string $relativePath): void
    {
        if (class_exists($legacyAlias, false)) {
            return;
        }

        if (!class_exists($className, false)) {
            $file = __DIR__ . '/' . ltrim($relativePath, '/\\');
            if (is_file($file)) {
                require_once $file;
            }
        }

        if (!class_exists($className, false)) {
            return;
        }

        class_alias($className, $legacyAlias, false);
    }
}

everblockRegisterLegacyAlias(\Everblock\Tools\Entity\Block::class, 'EverBlockClass', 'src/Entity/Block.php');
everblockRegisterLegacyAlias(\Everblock\Tools\Entity\Shortcode::class, 'EverblockShortcode', 'src/Entity/Shortcode.php');
everblockRegisterLegacyAlias(\Everblock\Tools\Entity\ProductTab::class, 'EverblockTabsClass', 'src/Entity/ProductTab.php');
everblockRegisterLegacyAlias(\Everblock\Tools\Entity\ProductFlag::class, 'EverblockFlagsClass', 'src/Entity/ProductFlag.php');
everblockRegisterLegacyAlias(\Everblock\Tools\Entity\Modal::class, 'EverblockModal', 'src/Entity/Modal.php');
everblockRegisterLegacyAlias(\Everblock\Tools\Entity\Page::class, 'EverblockPage', 'src/Entity/Page.php');

use Everblock\Tools\Checkout\EverblockCheckoutStep;
use Everblock\Tools\ContactForm\GdprBridge;
use Everblock\Tools\ContactForm\SubmissionRepository;
use Everblock\Tools\Repository\RepositoryProvider;
use Everblock\Tools\Service\AdminTwigRenderer;
use Everblock\Tools\Service\EverblockCache;
use Everblock\Tools\Service\EverblockCustomerLoginToken;
use Everblock\Tools\Service\EverblockUploadGuard;
use PrestaShop\PrestaShop\Core\Grid\Action\Row\Type\LinkRowAction;
use Everblock\Tools\Service\QcdThirdPartyBlockRenderer;
use Everblock\Tools\Service\EverblockTools;
use Everblock\Tools\Service\ImportFile;
use Everblock\Tools\Service\ShortcodeDocumentationProvider;
use PrestaShop\PrestaShop\Adapter\SymfonyContainer;
use Symfony\Component\Form\FormBuilderInterface;

class_exists(EverblockTools::class);

class Everblock extends Module
{
    private const ADMIN_MENU_ICON = 'view_quilt';

    /** Configuration key holding the random cron secret (shop independent). */
    public const CRON_TOKEN_CONFIG_KEY = 'EVERBLOCK_CRON_TOKEN';
    /** Revision retention settings and the value used when they are missing or left empty. */
    private const REVISION_SETTING_DEFAULTS = [
        'EVERBLOCK_REVISION_LIMIT' => 50,
        'EVERBLOCK_REVISION_DELETED_DAYS' => 30,
    ];

    /** Contact form settings that are on/off switches (the others are integers >= 0). */
    private const FORM_SWITCH_SETTINGS = [
        'EVERBLOCK_FORM_STORE',
        'EVERBLOCK_FORM_HONEYPOT',
        'EVERBLOCK_FORM_MIN_DELAY',
        'EVERBLOCK_FORM_RATE_LIMIT',
    ];

    private $postErrors = [];
    private $postSuccess = [];
    /**
     * Actions the front office cron controller is allowed to run.
     *
     * Single source of truth: controllers/front/cron.php reads this very list, so the HTTP
     * surface and the links displayed in the back office can no longer diverge.
     *
     * Only genuinely periodic tasks belong here. Recovery and one-shot migration actions
     * (restoreblocks, removeinlinecsstags, securewithapache) stay available through the CLI
     * command everblock:tools:execute and through the back office buttons.
     */
    private $allowedActions = [
        'saveblocks',
        'droplogs',
        'refreshtokens',
        'fetchwordpressposts',
        'purgeRevisions',
        'purgeFormSubmissions',
    ];
    private $bypassedControllers = [
        'hookDisplayInvoiceLegalFreeText',
    ];
    /** @var Module|null */
    private $qcdBuilderModule;
    /** @var bool */
    private $qcdBuilderModuleResolved = false;

    public function __construct()
    {
        $this->name = 'everblock';
        $this->tab = 'front_office_features';
        $this->version = '9.2.0';
        $this->author = 'Team Ever';
        $this->need_instance = 0;
        $this->bootstrap = true;
        parent::__construct();
        $this->displayName = $this->l('Ever Block');
        $this->description = $this->l('Add HTML block everywhere !');
        $this->confirmUninstall = $this->l('Do yo really want to uninstall this module ?');
        $this->ps_versions_compliancy = [
            'min' => '8.0.0',
            'max' => _PS_VERSION_,
        ];
    }

    /**
     * Intercepte dynamiquement les hooks display non déclarés explicitement.
     *
     * Cette méthode évite de devoir créer une méthode hook* pour chaque hook display,
     * tout en limitant l'exécution au front-office (hors contrôleurs bypassés).
     *
     * @param string $method Nom de la méthode appelée (ex: hookDisplayHome)
     * @param array<int, mixed> $args Arguments transmis par PrestaShop
     *
     * @return mixed
     */
    public function __call($method, $args)
    {
        if (php_sapi_name() == 'cli') {
            return;
        }
        $controllerTypes = [
            'front',
            'modulefront',
        ];
        $context = Context::getContext();
        if (!in_array($context->controller->controller_type, $controllerTypes) && !in_array($method, $this->bypassedControllers)) {
            return;
        }
        if (Hook::isDisplayHookName(lcfirst(str_replace('hook', '', $method)))) {
            return $this->everHook($method, $args);
        }
    }

    /**
     * Installe le module et son socle fonctionnel (config, SQL, hooks, onglets BO).
     */
    public function install(): bool
    {
        if (!parent::install()) {
            return false;
        }

        if (!$this->installConfiguration()) {
            return false;
        }

        if (!$this->installTranslations()) {
            return false;
        }

        if (!$this->installSql()) {
            return false;
        }

        if (!$this->installHooks()) {
            return false;
        }

        if (!$this->installExampleBlock()) {
            return false;
        }

        if (!$this->installTabs()) {
            return false;
        }

        return true;
    }

    /**
     * Initialise les clés de configuration nécessaires au fonctionnement du module.
     */
    private function installConfiguration(): bool
    {
        $configuration = [
            ['EVERBLOCK_LOAD_FRONT_CSS', 1],
            ['EVERBLOCK_TINYMCE', 1],
            ['EVERPSCSS_P_LLOREM_NUMBER', 5],
            ['EVERPSCSS_S_LLOREM_NUMBER', 5],
            ['EVERPS_TAB_NB', 5],
            ['EVERPS_FLAG_NB', 5],
            ['EVERWP_API_URL', ''],
            ['EVERWP_BLOG_URL', '/blog'],
            ['EVERWP_POST_NBR', 3],
            ['EVERWP_POSTS_BG_IMAGE', ''],
            ['EVER_SOLDOUT_COLOR', '#ff0000'],
            ['EVER_SOLDOUT_TEXTCOLOR', '#ffffff'],
            ['EVERINSTA_SHOW_CAPTION', 0],
            ['EVERBLOCK_CONTACT_MAX_UPLOAD_SIZE', 2097152],
            ['EVERBLOCK_CONTACT_ALLOWED_EXTENSIONS', json_encode(['pdf', 'jpg', 'jpeg', 'png']), true],
            ['EVERBLOCK_CONTACT_ALLOWED_MIME_TYPES', json_encode(['application/pdf', 'image/jpeg', 'image/png']), true],
            ['EVERPS_FEATURES_AS_FLAGS', json_encode([1]), true],
            ['EVERBLOCK_SOLDOUT_FLAG', 0],
            ['EVERBLOCK_LOW_STOCK_THRESHOLD', 5],
            ['EVERBLOCK_STORELOCATOR_TOGGLE', 0],
            ['EVERBLOCK_GOOGLE_API_KEY', ''],
            ['EVERBLOCK_GOOGLE_PLACE_ID', ''],
            ['EVERBLOCK_GOOGLE_REVIEWS_LIMIT', 5],
            ['EVERBLOCK_GOOGLE_REVIEWS_MIN_RATING', 0],
            ['EVERBLOCK_GOOGLE_REVIEWS_SORT', 'most_relevant'],
            ['EVERBLOCK_GOOGLE_REVIEWS_SHOW_RATING', 1],
            ['EVERBLOCK_GOOGLE_REVIEWS_SHOW_AVATAR', 1],
            ['EVERBLOCK_GOOGLE_REVIEWS_SHOW_CTA', 1],
            ['EVERBLOCK_GOOGLE_REVIEWS_CTA_LABEL', $this->l('Read all reviews on Google')],
            ['EVERBLOCK_GOOGLE_REVIEWS_CTA_URL', ''],
            ['EVERBLOCK_PAGES_BASE_URL', 'guide'],
            ['EVERBLOCK_PAGES_PER_PAGE', 9],
            ['EVERBLOCK_REVISION_LIMIT', 50],
            ['EVERBLOCK_REVISION_DELETED_DAYS', 30],
        ];
        foreach (EverblockTools::FORM_SETTING_DEFAULTS as $formKey => $formDefault) {
            $configuration[] = [$formKey, $formDefault];
        }

        foreach ($configuration as $item) {
            $autoload = $item[2] ?? false;
            if (!Configuration::updateValue($item[0], $item[1], $autoload)) {
                return false;
            }
        }

        // Random cron secret, one per install.
        $this->regenerateAdminConfigurationCronToken();

        return true;
    }

    private function installTranslations(): bool
    {
        return $this->refreshTranslations();
    }

    /**
     * @param bool $insertOnly true: only add the missing translation rows, never overwrite one that
     *                         exists (upgrades: a merchant may have edited a translation since)
     */
    public function refreshTranslations(?int $idLang = null, bool $insertOnly = false): bool
    {
        try {
            $this->importLegacyTranslations($idLang, $insertOnly);
        } catch (Throwable $exception) {
            PrestaShopLogger::addLog('Everblock translations import failed: ' . $exception->getMessage(), 2);
        }

        return true;
    }

    /**
     * Exécute le script SQL d'installation et crée les tables du module.
     */
    private function installSql(): bool
    {
        $sql = require dirname(__FILE__) . '/sql/install.php';
        if (!is_array($sql)) {
            return false;
        }

        foreach ($sql as $query) {
            if (!Db::getInstance()->execute($query)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Crée les hooks personnalisés du module puis enregistre les hooks natifs requis.
     */
    private function installHooks(): bool
    {
        $customHooks = [
            ['actionGetEverBlockBefore', 'Before block is rendered', 'This hook triggers before block is rendered'],
            ['actionEverBlockChangeShortcodeBefore', 'Before block shortcodes are rendered', 'This hook triggers before every block shortcode is rendered'],
            ['actionEverBlockChangeShortcodeAfter', 'After block shortcodes are rendered', 'This hook triggers after every block shortcode is rendered'],
            ['displayBeforeRenderingShortcodes', 'Before rendering shortcodes', 'This hook triggers before shortcodes are rendered'],
            ['displayAfterRenderingShortcodes', 'After rendering shortcodes', 'This hook triggers after shortcodes are rendered'],
            ['actionEverBlockShortcodeDocumentation', 'Extend shortcode documentation', 'Allows modules to add their shortcode documentation'],
            ['displayFakeHook', 'Fake hook', 'Ne pas afficher ce hook en front, il sera utilisé pour du contenu asynchrone'],
        ];

        foreach ($customHooks as $customHook) {
            if (!$this->createHookIfNotExists($customHook[0], $customHook[1], $customHook[2])) {
                return false;
            }
        }

        $hooksToRegister = [
            'displayHeader',
            'actionAdminControllerSetMedia',
            'actionObjectLanguageAddAfter',
            'moduleRoutes',
            'registerGDPRConsent',
            'actionDeleteGDPRCustomer',
            'actionExportGDPRData',
        ];

        foreach ($hooksToRegister as $hookName) {
            if (!$this->registerHook($hookName)) {
                return false;
            }
        }

        if (!$this->registerQcdBuilderHooks()) {
            return false;
        }

        return true;
    }

    /**
     * Cree un bloc d'exemple desactive sur la home avec tous les shortcodes documentes.
     */
    private function installExampleBlock(): bool
    {
        $idHook = (int) Hook::getIdByName('displayHome');
        if ($idHook <= 0) {
            return false;
        }

        if (!$this->isRegisteredInHook('displayHome') && !$this->registerHook('displayHome')) {
            return false;
        }

        $content = $this->buildExampleBlockContent();
        if ($content === '') {
            return false;
        }

        $languages = Language::getLanguages(false);
        if (empty($languages) && isset($this->context->language->id)) {
            $languages = [
                ['id_lang' => (int) $this->context->language->id],
            ];
        }

        $shopIds = $this->getInstallShopIds();
        if (empty($shopIds)) {
            return false;
        }

        foreach ($shopIds as $idShop) {
            $existingBlockId = (int) Db::getInstance()->getValue(
                'SELECT `id_everblock`
                FROM `' . _DB_PREFIX_ . 'everblock`
                WHERE `id_shop` = ' . (int) $idShop . '
                  AND `name` = "' . pSQL('exemple') . '"'
            );
            if ($existingBlockId > 0) {
                continue;
            }

            $position = (int) Db::getInstance()->getValue(
                'SELECT COALESCE(MAX(`position`), 0) + 1
                FROM `' . _DB_PREFIX_ . 'everblock`
                WHERE `id_shop` = ' . (int) $idShop . '
                  AND `id_hook` = ' . (int) $idHook
            );

            if (!Db::getInstance()->insert('everblock', [
                'name' => 'exemple',
                'id_hook' => (int) $idHook,
                'only_home' => 1,
                'only_category' => 0,
                'only_category_product' => 0,
                'only_manufacturer' => 0,
                'only_supplier' => 0,
                'only_cms_category' => 0,
                'obfuscate_link' => 0,
                'add_container' => 1,
                'lazyload' => 0,
                'device' => 0,
                'id_shop' => (int) $idShop,
                'position' => $position,
                'categories' => json_encode([]),
                'manufacturers' => json_encode([]),
                'suppliers' => json_encode([]),
                'cms_categories' => json_encode([]),
                'groups' => json_encode([]),
                'background' => null,
                'css_class' => null,
                'data_attribute' => null,
                'bootstrap_class' => '0',
                'modal' => 0,
                'delay' => 0,
                'timeout' => 0,
                'date_start' => null,
                'date_end' => null,
                'active' => 0,
            ], true)) {
                return false;
            }

            $idBlock = (int) Db::getInstance()->Insert_ID();
            foreach ($languages as $language) {
                $idLang = (int) ($language['id_lang'] ?? $language['id'] ?? 0);
                if ($idLang <= 0) {
                    continue;
                }

                if (!Db::getInstance()->execute(
                    'INSERT INTO `' . _DB_PREFIX_ . 'everblock_lang`
                    (`id_everblock`, `id_lang`, `content`, `custom_code`)
                    VALUES (
                        ' . (int) $idBlock . ',
                        ' . (int) $idLang . ',
                        "' . pSQL($content, true) . '",
                        ""
                    )'
                )) {
                    Db::getInstance()->delete('everblock_lang', '`id_everblock` = ' . (int) $idBlock);
                    Db::getInstance()->delete('everblock', '`id_everblock` = ' . (int) $idBlock . ' AND `id_shop` = ' . (int) $idShop);

                    return false;
                }
            }
        }

        return true;
    }

    private function buildExampleBlockContent(): string
    {
        $shortcodes = [];
        foreach (ShortcodeDocumentationProvider::getDocumentation($this) as $group) {
            foreach ((array) ($group['entries'] ?? []) as $entry) {
                $code = trim((string) ($entry['code'] ?? ''));
                if ($code === '' || $code === '[storelocator]') {
                    continue;
                }

                $shortcodes[] = $code;
            }
        }

        $shortcodes = array_values(array_unique($shortcodes));
        if (empty($shortcodes)) {
            return '';
        }

        return '<h2>Exemple shortcodes Ever Block</h2>' . PHP_EOL
            . implode(PHP_EOL, array_map(static function (string $shortcode): string {
                return '<p>' . $shortcode . '</p>';
            }, $shortcodes));
    }

    /**
     * @return array<int, int>
     */
    private function getInstallShopIds(): array
    {
        $shopIds = [];
        try {
            $shopIds = class_exists('Shop') ? (array) Shop::getShops(false, null, true) : [];
        } catch (Throwable $exception) {
            $shopIds = [];
        }

        if (empty($shopIds)) {
            $shopIds[] = (int) ($this->context->shop->id ?? 0);
            $shopIds[] = (int) Configuration::get('PS_SHOP_DEFAULT');
        }

        return array_values(array_unique(array_filter(array_map('intval', $shopIds))));
    }

    /**
     * Enregistre les hooks d'intégration avec QCD Builder lorsqu'ils sont disponibles.
     */
    private function registerQcdBuilderHooks(): bool
    {
        $hooksToRegister = [
            'filterQcdPageBuilderBackOfficeTargets',
            'filterQcdPageBuilderDeclarativeBlocks',
            'filterQcdPageBuilderThirdPartyBlockFrontRender',
            'filterQcdPageBuilderThirdPartyBlockFrontAssets',
            'actionQcdPageBuilderRenderBlock',
            'actionQcdPageBuilderBeforeRenderBlockEverblockLatestPages',
        ];

        foreach ($hooksToRegister as $hookName) {
            if (!$this->createHookIfNotExists(
                $hookName,
                $hookName,
                'QCD Page Builder integration hook'
            )) {
                return false;
            }

            if (!$this->isRegisteredInHook($hookName) && !$this->registerHook($hookName)) {
                return false;
            }
        }

        return true;
    }

    private function ensureQcdBuilderHooksRegistered(): void
    {
        static $checked = false;

        if ($checked) {
            return;
        }

        $checked = true;

        try {
            if (class_exists('Module') && method_exists('Module', 'isEnabled') && !Module::isEnabled('qcdpagebuilder')) {
                return;
            }

            $this->registerQcdBuilderHooks();
        } catch (Throwable $exception) {
            PrestaShopLogger::addLog($this->name . ' | QCD Builder hooks registration failed: ' . $exception->getMessage(), 2);
        }
    }

    public function hookFilterQcdPageBuilderThirdPartyBlockFrontAssets(array $params)
    {
        $supportedTypes = [
            'everblock_select',
            'everblock_shortcode',
            'everblock_latest_pages',
        ];

        $rawContexts = $params['block_contexts'] ?? $params['block_types'] ?? [];
        if (!is_array($rawContexts) || empty($rawContexts)) {
            return [];
        }

        $hasEverblockBuilderBlock = false;
        foreach ($rawContexts as $rawContext) {
            $rawBlockType = '';
            if (is_array($rawContext)) {
                $rawBlockType = (string) (
                    $rawContext['block_type']
                    ?? $rawContext['type']
                    ?? $rawContext['code']
                    ?? $rawContext['normalized']['block_type']
                    ?? $rawContext['normalized']['type']
                    ?? $rawContext['normalized']['code']
                    ?? ''
                );
            } else {
                $rawBlockType = (string) $rawContext;
            }

            $blockType = Tools::strtolower(trim($rawBlockType));
            if ($blockType !== '' && preg_match('/[.:\/]/', $blockType)) {
                $parts = preg_split('/[.:\/]/', $blockType);
                if (isset($parts[0]) && $parts[0] === $this->name && isset($parts[count($parts) - 1])) {
                    $blockType = (string) $parts[count($parts) - 1];
                }
            }

            if (in_array($blockType, $supportedTypes, true)) {
                $hasEverblockBuilderBlock = true;
                break;
            }
        }

        if (!$hasEverblockBuilderBlock) {
            return [];
        }

        return [
            'stylesheets' => [
                [
                    'id' => 'module-' . $this->name . '-builder-blocks-css',
                    'path' => 'modules/' . $this->name . '/views/css/' . $this->name . '.css',
                    'options' => [
                        'media' => 'all',
                        'priority' => 200,
                    ],
                ],
            ],
            'javascripts' => [
                [
                    'id' => 'module-' . $this->name . '-builder-blocks-loader-js',
                    'path' => 'modules/' . $this->name . '/views/js/' . $this->name . '-loader.js',
                    'options' => [
                        'position' => 'bottom',
                        'priority' => 200,
                        'version' => $this->version,
                    ],
                ],
            ],
        ];
    }

    private function installTabs(): bool
    {
        $tabs = [
            ['AdminEverBlockParent', 'IMPROVE', $this->l('Ever Block'), null],
            ['AdminEverBlockConfiguration', 'AdminEverBlockParent', $this->l('Configuration'), 'admin_everblock_configuration'],
            ['AdminEverBlock', 'AdminEverBlockParent', $this->l('HTML Blocks'), 'admin_everblock_blocks'],
            ['AdminEverBlockHook', 'AdminEverBlockParent', $this->l('Hooks'), 'admin_everblock_hooks'],
            ['AdminEverBlockShortcode', 'AdminEverBlockParent', $this->l('Shortcodes'), 'admin_everblock_shortcodes'],
            ['AdminEverBlockShortcodeDocumentation', 'AdminEverBlockParent', $this->l('Shortcode documentation'), 'admin_everblock_shortcodes_documentation'],
            ['AdminEverBlockPage', 'AdminEverBlockParent', $this->l('Pages'), 'admin_everblock_pages'],
            ['AdminEverBlockForm', 'AdminEverBlockParent', $this->l('Forms'), 'admin_everblock_forms'],
        ];

        foreach ($tabs as $tab) {
            if (!$this->installModuleTab($tab[0], $tab[1], $tab[2], $tab[3])) {
                return false;
            }
        }

        return true;
    }

    private function createHookIfNotExists(string $name, string $title, string $description): bool
    {
        if ((int) Hook::getIdByName($name) > 0) {
            return true;
        }

        $hook = new Hook();
        $hook->name = $name;
        $hook->title = $title;
        $hook->description = $description;

        return (bool) $hook->add();
    }

    public function uninstall()
    {
        // Uninstall SQL
        $sql = [];
        include dirname(__FILE__) . '/sql/uninstall.php';
        Configuration::deleteByName('EVERPSCSS_LINKS');
        Configuration::deleteByName('EVERPSJS_LINKS');
        Configuration::deleteByName('EVERPSCSS_P_LLOREM_NUMBER');
        Configuration::deleteByName('EVERPSCSS_S_LLOREM_NUMBER');
        Configuration::deleteByName('EVERBLOCK_TINYMCE');
        Configuration::deleteByName('EVERWP_API_URL');
        Configuration::deleteByName('EVERWP_BLOG_URL');
        Configuration::deleteByName('EVERWP_POST_NBR');
        Configuration::deleteByName('EVERWP_POSTS_BG_IMAGE');
        Configuration::deleteByName('EVER_SOLDOUT_COLOR');
        Configuration::deleteByName('EVER_SOLDOUT_TEXTCOLOR');
        Configuration::deleteByName('EVERBLOCK_LOAD_FRONT_CSS');
        Configuration::deleteByName('EVERBLOCK_SOLDOUT_FLAG');
        Configuration::deleteByName('EVERINSTA_SHOW_CAPTION');
        Configuration::deleteByName('EVERBLOCK_CONTACT_MAX_UPLOAD_SIZE');
        Configuration::deleteByName('EVERBLOCK_CONTACT_ALLOWED_EXTENSIONS');
        Configuration::deleteByName('EVERBLOCK_CONTACT_ALLOWED_MIME_TYPES');
        Configuration::deleteByName('EVERBLOCK_LOW_STOCK_THRESHOLD');
        Configuration::deleteByName('EVERBLOCK_STORELOCATOR_TOGGLE');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_API_KEY');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_PLACE_ID');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_REVIEWS_LIMIT');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_REVIEWS_MIN_RATING');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_REVIEWS_SORT');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_REVIEWS_SHOW_RATING');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_REVIEWS_SHOW_AVATAR');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_REVIEWS_SHOW_CTA');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_REVIEWS_CTA_LABEL');
        Configuration::deleteByName('EVERBLOCK_GOOGLE_REVIEWS_CTA_URL');
        Configuration::deleteByName('EVERBLOCK_PAGES_BASE_URL');
        Configuration::deleteByName('EVERBLOCK_PAGES_PER_PAGE');
        Configuration::deleteByName('EVERBLOCK_REVISION_LIMIT');
        Configuration::deleteByName('EVERBLOCK_REVISION_DELETED_DAYS');
        foreach (array_keys(EverblockTools::FORM_SETTING_DEFAULTS) as $formSetting) {
            Configuration::deleteByName($formSetting);
        }
        Configuration::deleteByName('EVERBLOCK_ENV_CHECKED');
        Configuration::deleteByName('EVERBLOCK_CACHE_GENERATION');
        Configuration::deleteByName(EverblockCustomerLoginToken::CONFIG_SECRET);
        Configuration::deleteByName(self::CRON_TOKEN_CONFIG_KEY);
        Configuration::deleteByName('EVERBLOCK_MAINTENANCE_PSSWD');
        Configuration::deleteByName('EVERBLOCK_MAINTENANCE_FAILS');
        $uninstalled = (parent::uninstall()
            && $this->uninstallModuleTab('AdminEverBlockConfiguration')
            && $this->uninstallModuleTab('AdminEverBlock')
            && $this->uninstallModuleTab('AdminEverBlockHook')
            && $this->uninstallModuleTab('AdminEverBlockShortcode')
            && $this->uninstallModuleTab('AdminEverBlockShortcodeDocumentation')
            && $this->uninstallModuleTab('AdminEverBlockPage')
            && $this->uninstallModuleTab('AdminEverBlockForm')
            && $this->uninstallModuleTab('AdminEverBlockParent'));


        return $uninstalled;
    }


    public function l($string, $specific = null, $idLang = null)
    {
        return Context::getContext()->getTranslator()->trans(
            $string,
            [],
            $this->getTranslationDomain($specific)
        );
    }

    private function getTranslationDomain($specific = null)
    {
        $domainKey = $specific ? $specific : $this->name;

        return sprintf('Modules.%s.%s', Tools::ucfirst($this->name), $this->normalizeDomainKey($domainKey));
    }

    private function normalizeDomainKey($key)
    {
        $key = trim((string) $key);

        if ($key === '') {
            $key = $this->name;
        }

        $key = str_replace(['-', '.'], '_', $key);
        $key = preg_replace('/[^A-Za-z0-9_]/', '', $key);
        $key = Tools::strtolower($key);

        return Tools::ucfirst($key);
    }

    public function hookActionObjectLanguageAddAfter($params): void
    {
        $language = $params['object'] ?? null;
        if ($language instanceof Language && Validate::isLoadedObject($language)) {
            $this->refreshTranslations((int) $language->id);

            return;
        }

        $this->refreshTranslations();
    }

    private function importLegacyTranslations(?int $idLang = null, bool $insertOnly = false)
    {
        $legacyDir = dirname(__FILE__) . '/translations';

        if (!is_dir($legacyDir)) {
            return;
        }

        $defaultMap = $this->loadDefaultLegacyTranslations($legacyDir);

        if (empty($defaultMap)) {
            return;
        }

        foreach ($this->getLanguagesForTranslationImport($idLang) as $language) {
            $legacyFile = $this->resolveLegacyFileForIso($legacyDir, $language['iso_code']);

            if (!$legacyFile) {
                continue;
            }

            $legacyTranslations = $this->loadLegacyTranslationsFromFile($legacyFile);

            if (empty($legacyTranslations)) {
                continue;
            }

            foreach ($legacyTranslations as $legacyKey => $translatedValue) {
                if (!isset($defaultMap[$legacyKey])) {
                    continue;
                }

                $domain = $this->buildDomainFromLegacyKey($legacyKey);

                if (!$domain) {
                    continue;
                }

                $source = $defaultMap[$legacyKey];

                if ($source === $translatedValue || $source === '') {
                    continue;
                }

                $this->upsertTranslation(
                    (int) $language['id_lang'],
                    $domain,
                    $source,
                    $translatedValue,
                    $insertOnly
                );
            }
        }
    }

    private function getLanguagesForTranslationImport(?int $idLang = null): array
    {
        if ($idLang === null || $idLang <= 0) {
            return Language::getLanguages(false);
        }

        $language = new Language($idLang);
        if (!Validate::isLoadedObject($language)) {
            return [];
        }

        return [[
            'id_lang' => (int) $language->id,
            'iso_code' => (string) $language->iso_code,
        ]];
    }

    private function loadDefaultLegacyTranslations($legacyDir)
    {
        $candidates = ['en.php', 'gb.php', 'us.php', 'modern_gb.php', 'modern_en.php'];

        foreach ($candidates as $candidate) {
            $path = $legacyDir . '/' . $candidate;

            if (is_file($path)) {
                return $this->loadLegacyTranslationsFromFile($path);
            }
        }

        foreach (glob($legacyDir . '/*.php') as $file) {
            if (basename($file) === 'index.php') {
                continue;
            }

            return $this->loadLegacyTranslationsFromFile($file);
        }

        return [];
    }

    private function resolveLegacyFileForIso($legacyDir, $isoCode)
    {
        $iso = Tools::strtolower($isoCode);
        $candidates = [$iso . '.php', 'modern_' . $iso . '.php'];

        if ($iso === 'en') {
            $candidates[] = 'gb.php';
            $candidates[] = 'us.php';
            $candidates[] = 'modern_gb.php';
            $candidates[] = 'modern_us.php';
        }

        foreach ($candidates as $candidate) {
            $path = $legacyDir . '/' . $candidate;

            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function loadLegacyTranslationsFromFile($path)
    {
        if (!is_file($path)) {
            return [];
        }

        $backup = isset($GLOBALS['_MODULE']) ? $GLOBALS['_MODULE'] : null;
        $GLOBALS['_MODULE'] = [];
        $_MODULE = &$GLOBALS['_MODULE'];

        include $path;

        $translations = isset($GLOBALS['_MODULE']) && is_array($GLOBALS['_MODULE'])
            ? $GLOBALS['_MODULE']
            : [];

        if ($backup !== null) {
            $GLOBALS['_MODULE'] = $backup;
        } else {
            unset($GLOBALS['_MODULE']);
        }

        return $translations;
    }

    private function buildDomainFromLegacyKey($legacyKey)
    {
        if (strpos($legacyKey, '>') === false) {
            return null;
        }

        $parts = explode('>', $legacyKey, 2);

        if (!isset($parts[1])) {
            return null;
        }

        $domainPart = $parts[1];
        $segments = explode('_', $domainPart);

        if (empty($segments)) {
            return null;
        }

        $domainKey = $segments[0];

        return sprintf('Modules.%s.%s', Tools::ucfirst($this->name), $this->normalizeDomainKey($domainKey));
    }

    private function upsertTranslation($idLang, $domain, $source, $translation, bool $insertOnly = false)
    {
        $db = Db::getInstance();
        $where = '`id_lang` = ' . (int) $idLang
            . " AND `domain` = '" . pSQL($domain) . "'"
            . " AND `key` = '" . pSQL($source, true) . "'"
            . " AND (`theme` IS NULL OR `theme` = '')";
        $idTranslation = (int) $db->getValue(
            'SELECT `id_translation` FROM `' . _DB_PREFIX_ . 'translation` WHERE ' . $where
        );

        if ($idTranslation > 0) {
            if ($insertOnly) {
                return;
            }
            $db->update(
                'translation',
                ['translation' => pSQL($translation, true)],
                '`id_translation` = ' . (int) $idTranslation
            );

            return;
        }

        $db->insert('translation', [
            'id_lang' => (int) $idLang,
            'domain' => pSQL($domain),
            'key' => pSQL($source, true),
            'translation' => pSQL($translation, true),
            'theme' => '',
        ], false, true, Db::INSERT);
    }

    /**
     * Cree l'onglet Formulaires (utilise par upgrade/upgrade-9.2.0.php).
     */
    public function installFormsTab(): bool
    {
        return $this->installModuleTab('AdminEverBlockForm', 'AdminEverBlockParent', $this->l('Forms'), 'admin_everblock_forms');
    }

    private function installModuleTab(string $className, string $parentClassName, string $name, ?string $routeName = null): bool
    {
        $existingId = (int) Tab::getIdFromClassName($className);
        if ($existingId > 0) {
            $existingTab = new Tab($existingId);
            $shouldSave = false;

            if ($routeName) {
                if (property_exists($existingTab, 'route_name')) {
                    $existingTab->route_name = $routeName;
                    $shouldSave = true;
                }
            }

            if ($className === 'AdminEverBlockParent'
                && property_exists($existingTab, 'icon')
                && $existingTab->icon !== self::ADMIN_MENU_ICON
            ) {
                $existingTab->icon = self::ADMIN_MENU_ICON;
                $shouldSave = true;
            }

            return $shouldSave ? (bool) $existingTab->save() : true;
        }

        $parentId = (int) Tab::getIdFromClassName($parentClassName);
        if ($parentId <= 0) {
            return false;
        }

        $tab = new Tab();
        $tab->active = true;
        $tab->class_name = $className;
        $tab->id_parent = $parentId;
        $tab->position = Tab::getNewLastPosition($tab->id_parent);
        $tab->module = $this->name;
        if ($routeName && property_exists($tab, 'route_name')) {
            $tab->route_name = $routeName;
        }

        if ($className === 'AdminEverBlockParent' && property_exists($tab, 'icon')) {
            $tab->icon = self::ADMIN_MENU_ICON;
        }

        foreach (Language::getLanguages(false) as $lang) {
            $tab->name[(int) $lang['id_lang']] = $name;
        }

        return (bool) $tab->add();
    }

    protected function uninstallModuleTab($tabClass)
    {
        $tabId = (int) Tab::getIdFromClassName($tabClass);
        if (!$tabId) {
            return true;
        }

        $tab = new Tab($tabId);
        return $tab->delete();
    }

    public function checkHooks()
    {
        $this->createHookIfNotExists(
            'actionEverBlockShortcodeDocumentation',
            'Extend shortcode documentation',
            'Allows modules to add their shortcode documentation'
        );

        if (!Hook::getIdByName('displayEverblockExtraOrderStep')) {
            $hook = new Hook();
            $hook->name = 'displayEverblockExtraOrderStep';
            $hook->title = 'Extra order step';
            $hook->description = 'This hook is triggered on extra order step';
            $hook->save();
        }
        if (!Hook::getIdByName('actionGetEverBlockBefore')) {
            $hook = new Hook();
            $hook->name = 'actionGetEverBlockBefore';
            $hook->title = 'Before block is rendered';
            $hook->description = 'This hook triggers before block is rendered';
            $hook->save();
        }
        if (!Hook::getIdByName('actionEverBlockChangeShortcodeBefore')) {
            $hook = new Hook();
            $hook->name = 'actionEverBlockChangeShortcodeBefore';
            $hook->title = 'Before block shortcodes are rendered';
            $hook->description = 'This hook triggers before every block shortcode is rendered';
            $hook->save();
        }
        if (!Hook::getIdByName('actionEverBlockChangeShortcodeAfter')) {
            $hook = new Hook();
            $hook->name = 'actionEverBlockChangeShortcodeAfter';
            $hook->title = 'After block shortcodes are rendered';
            $hook->description = 'This hook triggers after every block shortcode is rendered';
            $hook->save();
        }
        if (!Hook::getIdByName('displayBeforeRenderingShortcodes')) {
            $hook = new Hook();
            $hook->name = 'displayBeforeRenderingShortcodes';
            $hook->title = 'Before rendering shortcodes';
            $hook->description = 'This hook triggers before shortcodes are rendered';
            $hook->save();
        }
        if (!Hook::getIdByName('displayAfterRenderingShortcodes')) {
            $hook = new Hook();
            $hook->name = 'displayAfterRenderingShortcodes';
            $hook->title = 'After rendering shortcodes';
            $hook->description = 'This hook triggers after shortcodes are rendered';
            $hook->save();
        }
        if (!Hook::getIdByName('displayFakeHook')) {
            $hook = new Hook();
            $hook->name = 'displayFakeHook';
            $hook->title = 'Fake hook';
            $hook->description = 'Ne pas afficher ce hook en front, il sera utilisé pour du contenu asynchrone';
            $hook->save();
        }
        if (!Hook::getIdByName('displayBeforeStoreLocator')) {
            $hook = new Hook();
            $hook->name = 'displayBeforeStoreLocator';
            $hook->title = 'display before Everblock store locator';
            $hook->description = 'This hook triggers before store locator is rendered';
            $hook->save();
        }
        if (!Hook::getIdByName('displayAfterStoreLocator')) {
            $hook = new Hook();
            $hook->name = 'displayAfterStoreLocator';
            $hook->title = 'display after Everblock store locator';
            $hook->description = 'This hook triggers after store locator is rendered';
            $hook->save();
        }
        if (!Hook::getIdByName('displayAfterLocatorStore')) {
            $hook = new Hook();
            $hook->name = 'displayAfterLocatorStore';
            $hook->title = 'display after store content on store locator';
            $hook->description = 'This hook triggers after store content on store locator';
            $hook->save();
        }
        if (!Hook::getIdByName('displayBeforeProductMiniature')) {
            $hook = new Hook();
            $hook->name = 'displayBeforeProductMiniature';
            $hook->title = 'display before product miniature';
            $hook->description = 'This hook triggers before product miniature is rendered';
            $hook->save();
        }
        if (!Hook::getIdByName('displayAfterProductMiniature')) {
            $hook = new Hook();
            $hook->name = 'displayAfterProductMiniature';
            $hook->title = 'display after product miniature';
            $hook->description = 'This hook triggers after product miniature is rendered';
            $hook->save();
        }

        // Vérifier si l'onglet "AdminEverBlockParent" existe déjà
        $id_tab = Tab::getIdFromClassName('AdminEverBlockParent');
        if (!$id_tab) {
            $tab = new Tab();
            $tab->class_name = 'AdminEverBlockParent';
            $tab->module = $this->name;
            $tab->id_parent = Tab::getIdFromClassName('IMPROVE');
            $tab->position = Tab::getNewLastPosition($tab->id_parent);
            foreach (Language::getLanguages(false) as $lang) {
                $tab->name[(int) $lang['id_lang']] = $this->l('Ever Block');
            }
            $tab->add();
        }
        // Vérifier si l'onglet "AdminEverBlock" existe déjà
        $id_tab = Tab::getIdFromClassName('AdminEverBlock');
        if (!$id_tab) {
            $tab = new Tab();
            $tab->class_name = 'AdminEverBlock';
            $tab->module = $this->name;
            $tab->id_parent = Tab::getIdFromClassName('AdminEverBlockParent');
            $tab->position = Tab::getNewLastPosition($tab->id_parent);
            foreach (Language::getLanguages(false) as $lang) {
                $tab->name[(int) $lang['id_lang']] = $this->l('HTML blocks management');
            }
            $tab->add();
        }
        // Vérifier si l'onglet "Hook management" existe déjà
        $id_tab = Tab::getIdFromClassName('AdminEverBlockHook');
        if (!$id_tab) {
            $tab = new Tab();
            $tab->class_name = 'AdminEverBlockHook';
            $tab->module = $this->name;
            $tab->id_parent = Tab::getIdFromClassName('AdminEverBlockParent');
            $tab->position = Tab::getNewLastPosition($tab->id_parent);
            foreach (Language::getLanguages(false) as $lang) {
                $tab->name[(int) $lang['id_lang']] = $this->l('Hook management');
            }
            $tab->add();
        }
        // Vérifier si l'onglet "Shortcodes management" existe déjà
        $id_tab = Tab::getIdFromClassName('AdminEverBlockShortcode');
        if (!$id_tab) {
            $tab = new Tab();
            $tab->class_name = 'AdminEverBlockShortcode';
            $tab->module = $this->name;
            $tab->id_parent = Tab::getIdFromClassName('AdminEverBlockParent');
            $tab->position = Tab::getNewLastPosition($tab->id_parent);
            foreach (Language::getLanguages(false) as $lang) {
                $tab->name[(int) $lang['id_lang']] = $this->l('Shortcodes management');
            }
            $tab->add();
        }
        $id_tab = Tab::getIdFromClassName('AdminEverBlockPage');
        if (!$id_tab) {
            $tab = new Tab();
            $tab->class_name = 'AdminEverBlockPage';
            $tab->module = $this->name;
            $tab->id_parent = Tab::getIdFromClassName('AdminEverBlockParent');
            $tab->position = Tab::getNewLastPosition($tab->id_parent);
            foreach (Language::getLanguages(false) as $lang) {
                $tab->name[(int) $lang['id_lang']] = $this->l('Pages');
            }
            $tab->add();
        }
        $this->registerHook('displayContentWrapperTop');
        $this->registerHook('actionCmsPageFormBuilderModifier');
        $this->registerHook('actionObjectCmsUpdateAfter');
        $this->registerHook('displayMaintenance');
        $this->registerHook('displayPDFInvoice');
        $this->registerHook('displayPDFDeliverySlip');
        $this->registerHook('displayAdminOrder');
        $this->registerHook('actionCheckoutRender');
        $this->registerHook('displayOrderConfirmation');
        $this->unregisterHook('actionDispatcherBefore');
        $this->registerHook('actionGetAdminOrderButtons');
        $this->registerHook('displayAdminCustomers');
        $this->registerHook('actionCustomerGridDefinitionModifier');
        $this->registerHook('actionOrderGridDefinitionModifier');
        $this->registerHook('actionCustomerLogoutBefore');
        $this->registerHook('displayAdminProductsExtra');
        $this->registerHook('displayAdminProductsMainStepLeftColumnBottom');
        $this->registerHook('actionObjectProductAddAfter');
        $this->registerHook('displayReassurance');
        $this->registerHook('actionObjectProductUpdateAfter');
        $this->registerHook('actionObjectProductDeleteAfter');
        $this->registerHook('displayProductExtraContent');
        $this->registerHook('actionOutputHTMLBefore');
        $this->registerHook('displayHeader');
        $this->registerHook('actionAdminControllerSetMedia');
        $this->registerHook('actionObjectLanguageAddAfter');
        $this->registerHook('actionObjectEverBlockClassUpdateAfter');
        $this->registerHook('actionObjectEverBlockClassDeleteAfter');
        $this->registerHook('actionObjectEverBlockFlagsUpdateAfter');
        $this->registerHook('actionObjectEverBlockFlagsDeleteAfter');
        $this->registerHook('displayWrapperBottom');
        $this->registerHook('displayWrapperTop');
        $this->registerQcdBuilderHooks();
        $this->registerStoredBlockHooks();
        $this->updateProductFlagsHook();
        $this->registerHook('actionEmailAddAfterContent');
        $this->installTabs();
    }

    protected function registerStoredBlockHooks(): void
    {
        try {
            $blocksHooks = Db::getInstance()->executeS(
                'SELECT DISTINCT h.`name`
                FROM `' . _DB_PREFIX_ . 'everblock` b
                INNER JOIN `' . _DB_PREFIX_ . 'hook` h ON h.`id_hook` = b.`id_hook`
                WHERE b.`id_hook` > 0
                  AND h.`name` NOT LIKE "action%"
                  AND h.`name` NOT LIKE "filter%"'
            );
        } catch (Exception $exception) {
            PrestaShopLogger::addLog($this->name . ' | ' . $exception->getMessage());

            return;
        }

        if (!is_array($blocksHooks)) {
            return;
        }

        foreach ($blocksHooks as $hook) {
            $hookName = (string) ($hook['name'] ?? '');
            if (!$hookName || !Validate::isHookName($hookName) || $this->isRegisteredInHook($hookName)) {
                continue;
            }

            $this->registerHook($hookName);
        }
    }

    protected function updateProductFlagsHook()
    {
        $idShop = (int) $this->context->shop->id;
        $cacheId = $this->name . 'NeedProductFlagsHook_' . $idShop;

        if (!EverblockCache::isCacheStored($cacheId)) {
            $needHook = false;

            if (Configuration::get('EVERBLOCK_SOLDOUT_FLAG')) {
                $needHook = true;
            }

            $featuresAsFlags = json_decode(Configuration::get('EVERPS_FEATURES_AS_FLAGS'), true);
            if (!empty($featuresAsFlags)) {
                $needHook = true;
            }

            $sql = new DbQuery();
            $sql->select('id_everblock_flags');
            $sql->from('everblock_flags');
            $sql->where('id_shop = ' . (int) $idShop);
            if (Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue($sql)) {
                $needHook = true;
            }

            EverblockCache::cacheStore($cacheId, $needHook);
        }

        $needHook = (bool) EverblockCache::cacheRetrieve($cacheId);

        if ($needHook) {
            $this->registerHook('actionProductFlagsModifier');
        } else {
            $this->unregisterHook('actionProductFlagsModifier');
        }
    }

    public function hookFilterQcdPageBuilderBackOfficeTargets(array $params)
    {
        if (!isset($params['targets']) || !is_array($params['targets'])) {
            $params['targets'] = [];
        }

        $targets = [
            [
                'target_type' => 'everblock',
                'target_field' => 'content',
                'controllers' => ['admineverblock'],
                'selectors' => $this->buildQcdBuilderLocalizedSelectors('content'),
                'id_resolver' => $this->buildQcdBuilderEntityResolver(
                    ['id_everblock', 'everblockId', 'id'],
                    ['input[name="id_everblock"]', 'input[name="block[id]"]', 'input[name="block[id_everblock]"]'],
                    ['input[name="block[name]"]', 'input[name="name"]']
                ),
            ],
            [
                'target_type' => 'everblock_shortcode',
                'target_field' => 'content',
                'controllers' => ['admineverblockshortcode'],
                'selectors' => $this->buildQcdBuilderLocalizedSelectors('content'),
                'id_resolver' => $this->buildQcdBuilderEntityResolver(
                    ['id_everblock_shortcode', 'shortcodeId', 'id'],
                    ['input[name="id_everblock_shortcode"]', 'input[name="shortcode[id]"]', 'input[name="shortcode[id_everblock_shortcode]"]'],
                    ['input[name="shortcode[shortcode]"]', 'input[name="shortcode"]']
                ),
            ],
            [
                'target_type' => 'everblock_page',
                'target_field' => 'content',
                'controllers' => ['admineverblockpage'],
                'selectors' => $this->buildQcdBuilderLocalizedSelectors('content'),
                'id_resolver' => $this->buildQcdBuilderEntityResolver(
                    ['id_everblock_page', 'pageId', 'id'],
                    ['input[name="id_everblock_page"]', 'input[name="page[id]"]', 'input[name="page[id_everblock_page]"]'],
                    ['input[name^="page[link_rewrite_"]', 'input[name^="page[name_"]', 'input[name^="link_rewrite_"]', 'input[name^="name_"]']
                ),
            ],
            [
                'target_type' => 'everblock_global_tab',
                'target_field' => 'content',
                'controllers' => ['admineverblockconfiguration'],
                'selectors' => $this->buildQcdBuilderLocalizedSelectors('EVER_TAB_CONTENT'),
                'id_resolver' => [
                    'input_selectors' => [],
                    'data_attributes' => ['data-everblock-qcd-target-id', 'data-id-object', 'data-id'],
                    'meta_selectors' => [],
                    'query_params' => ['id_shop'],
                    'custom_extractors' => [],
                    'draft_key' => ['enabled' => false],
                    'path_fallback' => false,
                ],
            ],
            [
                'target_type' => 'everblock_product_modal',
                'target_field' => 'content',
                'controllers' => ['adminproducts', 'adminproductscontroller'],
                'selectors' => $this->buildQcdBuilderLocalizedSelectors('everblock_modal_content'),
                'id_resolver' => $this->buildQcdBuilderProductResolver(),
            ],
        ];

        $tabsNumber = max((int) Configuration::get('EVERPS_TAB_NB'), 1);
        for ($tabNumber = 1; $tabNumber <= $tabsNumber; ++$tabNumber) {
            $targets[] = [
                'target_type' => 'everblock_product_tab',
                'target_field' => 'tab_' . $tabNumber . '_content',
                'controllers' => ['adminproducts', 'adminproductscontroller'],
                'selectors' => $this->buildQcdBuilderLocalizedSelectors($tabNumber . '_everblock_content'),
                'id_resolver' => $this->buildQcdBuilderProductResolver(),
            ];
        }

        foreach ($targets as $target) {
            $params['targets'][] = $target;
        }

        return $params;
    }

    private function buildQcdBuilderLocalizedSelectors(string $baseName): array
    {
        $selectors = [];
        foreach (Language::getLanguages(false) as $language) {
            $langId = (int) ($language['id_lang'] ?? 0);
            if ($langId <= 0) {
                continue;
            }

            $fieldName = $baseName . '_' . $langId;
            $selectors[] = 'textarea[name="' . $fieldName . '"]';
            $selectors[] = 'textarea[name$="[' . $fieldName . ']"]';
            $selectors[] = 'textarea[id="' . $fieldName . '"]';
            $selectors[] = 'textarea[id$="_' . $fieldName . '"]';
        }

        return array_values(array_unique($selectors));
    }

    private function buildQcdBuilderEntityResolver(array $queryParams, array $inputSelectors, array $draftInputSelectors): array
    {
        return [
            'input_selectors' => $inputSelectors,
            'data_attributes' => ['data-id-object', 'data-id', 'data-everblock-id'],
            'meta_selectors' => [],
            'query_params' => $queryParams,
            'custom_extractors' => ['closest_form_action_query'],
            'draft_key' => [
                'enabled' => true,
                'input_selectors' => $draftInputSelectors,
                'data_attributes' => ['data-draft-key'],
                'query_params' => ['draft_key', 'draft'],
            ],
            'path_fallback' => true,
        ];
    }

    private function buildQcdBuilderProductResolver(): array
    {
        return [
            'input_selectors' => [
                'input[name="id_product"]',
                'input[name="product[id]"]',
                'input[name="form[id_product]"]',
            ],
            'data_attributes' => [
                'data-ever-product-id',
                'data-id-product',
                'data-product-id',
                'data-id-object',
                'data-id',
            ],
            'meta_selectors' => ['meta[name="qcdpb:id_product"]', 'meta[name="product:id"]'],
            'query_params' => ['id_product', 'productId', 'id'],
            'custom_extractors' => ['closest_form_action_query'],
            'draft_key' => [
                'enabled' => true,
                'input_selectors' => ['input[name="product[reference]"]', 'input[name="form[step1][reference]"]'],
                'data_attributes' => ['data-draft-key', 'data-reference'],
                'query_params' => ['draft_key', 'draft', 'reference'],
            ],
            'path_fallback' => true,
        ];
    }

    public function hookFilterQcdPageBuilderDeclarativeBlocks(array $params)
    {
        $this->ensureQcdBuilderHooksRegistered();

        $everblockLogo = 'modules/' . $this->name . '/views/img/svg/grid.svg';
        $shortcodeLogo = 'modules/' . $this->name . '/views/img/svg/copy.svg';
        $pagesLogo = 'modules/' . $this->name . '/views/img/svg/list.svg';

        $everblockTemplate = 'views/templates/hook/everblock.tpl';
        $shortcodeTemplate = 'views/templates/hook/everblock.tpl';
        $pagesTemplate = 'views/templates/front/pages-alt.tpl';

        return [
            [
                'name' => $this->l('Everblock selection'),
                'description' => $this->l('Display a selected Everblock'),
                'code' => 'everblock_select',
                'tab' => 'general',
                'icon_path' => $everblockLogo,
                'need_reload' => true,
                'templates' => [
                    'default' => $everblockTemplate,
                ],
                'config' => [
                    'fields' => [
                        [
                            'name' => 'id_everblock',
                            'type' => 'select',
                            'label' => $this->l('Everblock'),
                            'collection' => [
                                'class' => \EverBlockClass::class,
                                'label_field' => 'name',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'name' => $this->l('Shortcode selection'),
                'description' => $this->l('Display a selected shortcode entry'),
                'code' => 'everblock_shortcode',
                'tab' => 'general',
                'icon_path' => $shortcodeLogo,
                'need_reload' => true,
                'templates' => [
                    'default' => $shortcodeTemplate,
                ],
                'config' => [
                    'fields' => [
                        [
                            'name' => 'id_everblock_shortcode',
                            'type' => 'select',
                            'label' => $this->l('Shortcode'),
                            'collection' => [
                                'class' => \EverblockShortcode::class,
                                'label_field' => 'title',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'name' => $this->l('Latest pages'),
                'description' => $this->l('Display latest published pages'),
                'code' => 'everblock_latest_pages',
                'tab' => 'general',
                'icon_path' => $pagesLogo,
                'need_reload' => true,
                'templates' => [
                    'default' => $pagesTemplate,
                ],
                'config' => [
                    'fields' => [
                        [
                            'name' => 'limit',
                            'type' => 'number',
                            'label' => $this->l('Number of pages'),
                            'default' => 5,
                            'min' => 1,
                            'max' => 50,
                        ],
                    ],
                ],
            ],
        ];
    }

    public function hookFilterQcdPageBuilderThirdPartyBlockFrontRender(array $params)
    {
        $renderer = new QcdThirdPartyBlockRenderer(
            $this,
            $this->context,
            $this->getQcdBuilderModule()
        );
        $renderer->renderFromHookFilterQcdPageBuilderThirdPartyBlockFrontRender($params);
    }

    public function hookActionQcdPageBuilderRenderBlock(array $params)
    {
        $renderer = new QcdThirdPartyBlockRenderer(
            $this,
            $this->context,
            $this->getQcdBuilderModule()
        );
        $renderer->renderFromHookActionQcdPageBuilderRenderBlock($params);
    }

    public function hookActionQcdPageBuilderBeforeRenderBlockEverblockLatestPages(array $params)
    {
        $renderer = new QcdThirdPartyBlockRenderer(
            $this,
            $this->context,
            $this->getQcdBuilderModule()
        );
        $renderer->renderFromHookActionQcdPageBuilderBeforeRenderBlockEverblockLatestPages($params);
    }

    private function getQcdBuilderModule(): ?Module
    {
        if ($this->qcdBuilderModuleResolved) {
            return $this->qcdBuilderModule;
        }

        static $cachedQcdBuilderModule;
        static $cachedQcdBuilderModuleResolved = false;

        if (!$cachedQcdBuilderModuleResolved) {
            $module = Module::getInstanceByName('qcdpagebuilder');
            $cachedQcdBuilderModule = ($module instanceof Module) ? $module : null;
            $cachedQcdBuilderModuleResolved = true;
        }

        $this->qcdBuilderModule = $cachedQcdBuilderModule;
        $this->qcdBuilderModuleResolved = true;

        return $this->qcdBuilderModule;
    }

    public function renderQcdBuilderTargetField(
        string $targetType,
        int $targetId,
        string $targetField,
        string $nativeContent = '',
        ?int $idShop = null,
        ?int $idLang = null
    ): string {
        if ($targetId <= 0 || trim($targetType) === '' || trim($targetField) === '') {
            return $nativeContent;
        }

        if (!Module::isEnabled('qcdpagebuilder')) {
            return $nativeContent;
        }

        $builder = $this->getQcdBuilderModule();
        if (!$builder || !method_exists($builder, 'renderTargetField')) {
            return $nativeContent;
        }

        try {
            return (string) $builder->renderTargetField(
                $targetType,
                $targetId,
                $targetField,
                $nativeContent,
                $idShop,
                $idLang
            );
        } catch (Throwable $exception) {
            PrestaShopLogger::addLog(
                'Ever Block QCD Page Builder render failed: ' . $exception->getMessage(),
                2
            );

            return $nativeContent;
        }
    }

    public function getContent()
    {
        if ($this->isProductModalAjaxRequest()) {
            $this->ajaxProcessProductModalFile();
        }

        $this->prepareAdminConfigurationEnvironment();

        Tools::redirectAdmin($this->context->link->getAdminLink('AdminEverBlockConfiguration'));

        return '';
    }

    public function getAdminConfigurationLegacyFormValues(): array
    {
        return $this->getConfigFormValues();
    }

    public function getAdminConfigurationModuleStatistics(): array
    {
        return $this->getModuleStatistics();
    }

    public function getAdminConfigurationAllowedActions(): array
    {
        return $this->allowedActions;
    }

    /**
     * Secret shared with the cron scheduler.
     *
     * Used to be encrypt($this->name . '/evercron'), i.e. md5(_COOKIE_KEY_ . 'everblock/evercron'):
     * fully derivable from the cookie key and identical on every install of the same shop, with
     * no way to rotate it. It is now a dedicated random secret, created on first use so existing
     * shops are covered without waiting for an upgrade script.
     */
    public function getAdminConfigurationCronToken(): string
    {
        $token = (string) Configuration::getGlobalValue(self::CRON_TOKEN_CONFIG_KEY);

        if (Tools::strlen($token) >= 32) {
            return $token;
        }

        return $this->regenerateAdminConfigurationCronToken();
    }

    /**
     * Issues a brand new cron secret. Every previously generated cron URL stops working.
     */
    public function regenerateAdminConfigurationCronToken(): string
    {
        try {
            $token = bin2hex(random_bytes(32));
        } catch (Exception $exception) {
            return '';
        }

        Configuration::updateGlobalValue(self::CRON_TOKEN_CONFIG_KEY, $token);

        return $token;
    }

    /**
     * Constant time comparison of a token supplied over HTTP.
     */
    public function isValidAdminConfigurationCronToken($provided): bool
    {
        $provided = (string) $provided;
        if ($provided === '') {
            return false;
        }

        $expected = $this->getAdminConfigurationCronToken();
        if ($expected === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    /**
     * Contrôles d'environnement (index.php des dossiers, schéma SQL, hooks) : une fois par
     * version du module, et non à chaque ouverture de la configuration. Le bouton « vérifier la
     * base » et la commande checkdatabase restent disponibles pour forcer la réparation.
     */
    public function prepareAdminConfigurationEnvironment(): void
    {
        if ((string) Configuration::getGlobalValue('EVERBLOCK_ENV_CHECKED') === $this->version) {
            return;
        }
        $this->secureModuleFolder();
        EverblockTools::checkAndFixDatabase();
        $this->checkHooks();
        $this->ensureQcdBuilderHooksRegistered();
        Configuration::updateGlobalValue('EVERBLOCK_ENV_CHECKED', $this->version);
    }

    public function resetAdminConfigurationMessages(): void
    {
        $this->postErrors = [];
        $this->postSuccess = [];
    }

    public function getAdminConfigurationMessages(): array
    {
        return [
            'errors' => $this->postErrors,
            'success' => $this->postSuccess,
        ];
    }

    public function runAdminConfigurationPostValidation(): void
    {
        $this->postValidation();
    }

    public function runAdminConfigurationPostProcess(): void
    {
        $this->postProcess();
    }

    public function runAdminConfigurationTabsUpload(): void
    {
        $this->uploadTabsFile();
    }

    public function runAdminConfigurationCacheCleanup(): void
    {
        $this->emptyAllCache();
    }

    /**
     * Revision retention setting shown in the configuration form: the default when the key is missing
     * (files deployed before the 9.1.0 upgrade) or empty, never a misleading 0 (which means unlimited).
     */
    private function getRevisionSettingValue(string $key): int
    {
        $value = Configuration::get($key);
        if ($value === false || trim((string) $value) === '') {
            return self::REVISION_SETTING_DEFAULTS[$key];
        }

        return (int) $value;
    }

    /**
     * Contact form setting shown in the configuration form: the default when the key is missing
     * (files deployed before the 9.2.0 upgrade) or empty.
     */
    private function getFormSettingValue(string $key): int
    {
        $value = Configuration::get($key);
        if ($value === false || trim((string) $value) === '') {
            return EverblockTools::FORM_SETTING_DEFAULTS[$key];
        }

        return (int) $value;
    }

    private function renderAdminTwig(string $template, array $parameters = []): string
    {
        try {
            $renderer = $this->getAdminTwigRenderer();
            if ($renderer === null) {
                PrestaShopLogger::addLog(
                    $this->name . ' | Twig environment unavailable, cannot render ' . $template
                );

                return '';
            }

            return $renderer->render(
                '@Modules/' . $this->name . '/templates/admin/' . $template,
                $parameters
            );
        } catch (Throwable $exception) {
            PrestaShopLogger::addLog($this->name . ' | ' . $exception->getMessage());

            return '';
        }
    }

    /**
     * Resolves the Twig renderer used by the legacy admin hooks.
     *
     * PrestaShop 8 (Symfony 4.4) declares the "twig" service public, so
     * $container->get('twig') used to be enough. PrestaShop 9 (Symfony 6.4)
     * dropped that publicity: has('twig') always returns false from a legacy
     * context, because a compiled container only maps public services. We
     * therefore go through everblock.twig_renderer, a module-owned public
     * service that receives the environment by injection, and only fall back
     * to the raw "twig" id for setups where our own services are not loaded.
     */
    private function getAdminTwigRenderer(): ?AdminTwigRenderer
    {
        $container = SymfonyContainer::getInstance();
        if (!$container) {
            return null;
        }

        foreach (['everblock.twig_renderer', AdminTwigRenderer::class] as $serviceId) {
            try {
                if ($container->has($serviceId)) {
                    $service = $container->get($serviceId);
                    if ($service instanceof AdminTwigRenderer) {
                        return $service;
                    }
                }
            } catch (Throwable $exception) {
                // Keep looking, the fallback below may still succeed.
            }
        }

        try {
            if ($container->has('twig')) {
                $twig = $container->get('twig');
                if ($twig instanceof \Twig\Environment) {
                    return new AdminTwigRenderer($twig);
                }
            }
        } catch (Throwable $exception) {
            PrestaShopLogger::addLog($this->name . ' | ' . $exception->getMessage());
        }

        return null;
    }

    protected function isProductModalAjaxRequest()
    {
        return Tools::getIsset('ajax')
            && Tools::getValue('ajax')
            && Tools::getValue('action') === 'EverblockProductModalFile'
            && Tools::getValue('configure') === $this->name;
    }

    /**
     * Builds the modal file name. The extension is imposed by the caller, which resolved it
     * from the real content of the file: it is never taken from the client supplied name.
     *
     * @param string $originalName Client supplied name, used for the readable slug only
     * @param string $extension Server resolved extension
     */
    protected function sanitizeModalFileName($originalName, $extension)
    {
        return EverblockUploadGuard::buildSafeFileName(
            (string) $originalName,
            (string) $extension,
            'modal-file'
        );
    }

    /**
     * Validates then stores a product modal file and returns its path relative to img/cms/,
     * or null when the file must be refused.
     *
     * /img/cms/everblockmodal/ is served by the web server, so the whitelist has to be decided
     * from the file content: sanitising the name is not enough ("shell.php" stays "shell.php").
     *
     * @param bool $isUpload True for a genuine PHP upload, false for a locally created temp file
     */
    protected function storeModalFile($productId, $sourcePath, $originalName, $isUpload)
    {
        $extension = EverblockUploadGuard::resolveSafeExtension(
            (string) $sourcePath,
            (string) $originalName,
            EverblockUploadGuard::PROFILE_MODAL
        );

        if ($extension === null) {
            return null;
        }

        $targetDir = $this->ensureModalDirectory((int) $productId);
        $fileName = $this->sanitizeModalFileName($originalName, $extension);
        $destination = $targetDir . $fileName;

        if ($isUpload) {
            $stored = move_uploaded_file((string) $sourcePath, $destination);
        } else {
            // rename() fails across filesystems, hence the copy fallback.
            $stored = @rename((string) $sourcePath, $destination)
                || @copy((string) $sourcePath, $destination);
        }

        if (!$stored) {
            return null;
        }

        @chmod($destination, 0644);

        return 'everblockmodal/' . (int) $productId . '/' . $fileName;
    }

    /**
     * Same as storeModalFile() for the base64 variant used by the product form: the payload is
     * written to a temporary file first so it goes through exactly the same content validation.
     */
    protected function storeModalFilePayload($productId, $payload, $originalName)
    {
        $decoded = base64_decode(str_replace([' ', "\r", "\n", "\t"], '', (string) $payload), true);
        if ($decoded === false || $decoded === '') {
            return null;
        }

        $tmpFile = tempnam(_PS_TMP_IMG_DIR_, 'everblockmodal');
        if ($tmpFile === false) {
            return null;
        }

        if (file_put_contents($tmpFile, $decoded) === false) {
            @unlink($tmpFile);

            return null;
        }

        $stored = $this->storeModalFile($productId, $tmpFile, $originalName, false);

        if (file_exists($tmpFile)) {
            @unlink($tmpFile);
        }

        return $stored;
    }

    /**
     * Removes a previously stored modal file, unless the new file took the very same path.
     */
    protected function deleteModalFile($relativePath, $keepPath = null)
    {
        $relativePath = (string) $relativePath;
        if ($relativePath === '' || $relativePath === (string) $keepPath) {
            return;
        }

        $oldFile = _PS_IMG_DIR_ . 'cms/' . $relativePath;
        if (file_exists($oldFile)) {
            @unlink($oldFile);
            $this->cleanupModalDirectory(dirname($oldFile));
        }
    }

    protected function ensureModalDirectory($productId)
    {
        $baseDir = _PS_IMG_DIR_ . 'cms/everblockmodal/';
        if (!is_dir($baseDir) && !@mkdir($baseDir, 0755, true)) {
            throw new Exception($this->l('Unable to create modal directory.'));
        }

        // Secondary Apache hardening; the content whitelist is the actual protection.
        EverblockUploadGuard::protectDirectory($baseDir);

        $productDir = $baseDir . (int) $productId . '/';
        if (!is_dir($productDir) && !@mkdir($productDir, 0755, true)) {
            throw new Exception($this->l('Unable to create product modal directory.'));
        }

        return $productDir;
    }

    protected function isPreviewableModalFile($path)
    {
        $extension = Tools::strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $previewableExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif'];

        return $extension !== '' && in_array($extension, $previewableExtensions, true);
    }

    protected function buildTimestampedUrl($url, $timestamp)
    {
        if (!$url) {
            return '';
        }

        $separator = (strpos($url, '?') === false) ? '?' : '&';

        return $url . $separator . 't=' . (int) $timestamp;
    }

    protected function cleanupModalDirectory($path)
    {
        $path = rtrim((string) $path, '/');
        $baseDir = rtrim(_PS_IMG_DIR_ . 'cms/everblockmodal', '/');

        if ($path === '' || $path === $baseDir) {
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $handle = opendir($path);
        if ($handle === false) {
            return;
        }

        $isEmpty = true;
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $isEmpty = false;
            break;
        }
        closedir($handle);

        if ($isEmpty) {
            @rmdir($path);
        }
    }

    protected function ajaxProcessProductModalFile()
    {
        $this->context->controller->ajax = true;
        header('Content-Type: application/json');

        $target = (string) Tools::getValue('target', 'modal');
        $target = $target === 'button' ? 'button' : 'modal';
        $fileField = $target === 'button' ? 'everblock_modal_button_file' : 'everblock_modal_file';
        $fileProperty = $target === 'button' ? 'button_file' : 'file';
        $targetLabel = $target === 'button' ? $this->l('Button file') : $this->l('Modal file');

        $response = [
            'success' => false,
            'message' => $this->l('An unexpected error occurred.'),
            'file_url' => '',
            'file_name' => '',
            'file_display_name' => '',
            'file_preview_url' => '',
            'file_timestamp' => null,
            'is_image' => false,
        ];

        try {
            $productId = (int) Tools::getValue('id_product');
            if ($productId <= 0) {
                $response['message'] = $this->l('Missing product identifier.');
                die(json_encode($response));
            }

            $shopId = (int) $this->context->shop->id;
            $modal = EverblockModal::getByProductId($productId, $shopId);
            if (!is_array($modal->content)) {
                $modal->content = [];
            }
            if (!is_array($modal->button_label)) {
                $modal->button_label = [];
            }

            if ((int) Tools::getValue('delete')) {
                if (!empty($modal->{$fileProperty})) {
                    $oldFile = _PS_IMG_DIR_ . 'cms/' . $modal->{$fileProperty};
                    if (file_exists($oldFile)) {
                        @unlink($oldFile);
                        $this->cleanupModalDirectory(dirname($oldFile));
                    }
                    $modal->{$fileProperty} = '';
                    if (!Validate::isLoadedObject($modal)) {
                        $languages = Language::getLanguages(true);
                        foreach ($languages as $language) {
                            $modal->content[$language['id_lang']] = $modal->content[$language['id_lang']] ?? '';
                            $modal->button_label[$language['id_lang']] = $modal->button_label[$language['id_lang']] ?? '';
                        }
                    }
                    $modal->save();
                }

                $response['success'] = true;
                $response['message'] = sprintf($this->l('%s removed successfully.'), $targetLabel);
                die(json_encode($response));
            }

            if (!isset($_FILES[$fileField]) || !is_uploaded_file($_FILES[$fileField]['tmp_name'])) {
                $response['message'] = $this->l('No file received.');
                die(json_encode($response));
            }

            $uploadedFile = $_FILES[$fileField];
            if (!empty($uploadedFile['error']) && $uploadedFile['error'] !== UPLOAD_ERR_OK) {
                $response['message'] = $this->l('Unable to upload the file.');
                die(json_encode($response));
            }

            // Validate the content BEFORE removing the current file, so a refused upload does
            // not destroy the file already in place.
            $storedFile = $this->storeModalFile(
                $productId,
                $uploadedFile['tmp_name'],
                $uploadedFile['name'],
                true
            );

            if ($storedFile === null) {
                $response['message'] = $this->l('This file type is not allowed. Use an image, an SVG, a video or a PDF file.');
                die(json_encode($response));
            }

            $this->deleteModalFile($modal->{$fileProperty}, $storedFile);

            if (!Validate::isLoadedObject($modal)) {
                $languages = Language::getLanguages(true);
                foreach ($languages as $language) {
                    $modal->content[$language['id_lang']] = $modal->content[$language['id_lang']] ?? '';
                    $modal->button_label[$language['id_lang']] = $modal->button_label[$language['id_lang']] ?? '';
                }
            }

            $modal->{$fileProperty} = $storedFile;
            $modal->id_product = $productId;
            $modal->id_shop = $shopId;
            $modal->save();

            $destinationPath = _PS_IMG_DIR_ . 'cms/' . $storedFile;

            $response['success'] = true;
            $response['message'] = sprintf($this->l('%s uploaded successfully.'), $targetLabel);
            $response['file_url'] = $this->context->link->getBaseLink() . 'img/cms/' . $modal->{$fileProperty};
            $response['file_name'] = basename($modal->{$fileProperty});
            $response['file_display_name'] = preg_replace('/[\r\n]+/', '', basename($uploadedFile['name']));

            $timestamp = @filemtime($destinationPath);
            if (!$timestamp) {
                $timestamp = time();
            }

            $response['file_timestamp'] = $timestamp;
            $response['is_image'] = $this->isPreviewableModalFile($destinationPath);
            if ($response['is_image']) {
                $response['file_preview_url'] = $this->buildTimestampedUrl($response['file_url'], $timestamp);
            }
        } catch (Exception $exception) {
            PrestaShopLogger::addLog($this->name . ' | ' . $exception->getMessage());
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $exception->getMessage()
            );
            $response['message'] = $this->l('An unexpected error occurred during upload.');
        }

        die(json_encode($response));
    }

    protected function getConfigFormValues()
    {
        $idShop = (int) Context::getContext()->shop->id;
        $custom_css = Tools::file_get_contents(
            _PS_MODULE_DIR_ . '/' . $this->name . '/views/css/custom' . $idShop . '.css'
        );
        $custom_js = Tools::file_get_contents(
            _PS_MODULE_DIR_ . '/' . $this->name . '/views/js/custom' . $idShop . '.js'
        );
        $filePath = _PS_MODULE_DIR_ . $this->name . '/views/js/header-scripts-' . $this->context->shop->id . '.js';
        if (file_exists($filePath) && filesize($filePath) > 0) {
            $headerScripts = file_get_contents($filePath);
        } else {
            $headerScripts = '';
        }
        $bannedFeatures = json_decode(Configuration::get('EVERPS_FEATURES_AS_FLAGS'), true);
        if (!is_array($bannedFeatures)) {
            $bannedFeatures = [];
        }
        $bannedFeaturesColors = [];
        foreach ($bannedFeatures as $bannedFeature) {
            $featureId = (int) $bannedFeature;
            $bannedFeaturesColors[
                'EVERPS_FEATURE_COLOR_' . $featureId
            ] = Configuration::get('EVERPS_FEATURE_COLOR_' . $featureId);

            $bannedFeaturesColors[
                'EVERPS_FEATURE_TEXTCOLOR_' . $featureId
            ] = Configuration::get('EVERPS_FEATURE_TEXTCOLOR_' . $featureId);
        }
        $configData = [
            'EVEROPTIONS_POSITION' => Configuration::get('EVEROPTIONS_POSITION'),
            'EVEROPTIONS_TITLE' => $this->getConfigInMultipleLangs('EVEROPTIONS_TITLE'),
            'EVERBLOCK_MAINTENANCE_PSSWD' => '',
            'EVERINSTA_ACCESS_TOKEN' => Configuration::get('EVERINSTA_ACCESS_TOKEN'),
            'EVERINSTA_LINK' => Configuration::get('EVERINSTA_LINK'),
            'EVERINSTA_SHOW_CAPTION' => Configuration::get('EVERINSTA_SHOW_CAPTION'),
            'EVERWP_API_URL' => Configuration::get('EVERWP_API_URL'),
            'EVERWP_BLOG_URL' => Configuration::get('EVERWP_BLOG_URL'),
            'EVERWP_POST_NBR' => Configuration::get('EVERWP_POST_NBR'),
            'EVERWP_POSTS_BG_IMAGE' => Configuration::get('EVERWP_POSTS_BG_IMAGE'),
            'EVERBLOCK_GOOGLE_API_KEY' => Configuration::get('EVERBLOCK_GOOGLE_API_KEY'),
            'EVERBLOCK_GOOGLE_PLACE_ID' => Configuration::get('EVERBLOCK_GOOGLE_PLACE_ID'),
            'EVERBLOCK_GOOGLE_REVIEWS_LIMIT' => Configuration::get('EVERBLOCK_GOOGLE_REVIEWS_LIMIT'),
            'EVERBLOCK_GOOGLE_REVIEWS_MIN_RATING' => Configuration::get('EVERBLOCK_GOOGLE_REVIEWS_MIN_RATING'),
            'EVERBLOCK_GOOGLE_REVIEWS_SORT' => Configuration::get('EVERBLOCK_GOOGLE_REVIEWS_SORT'),
            'EVERBLOCK_GOOGLE_REVIEWS_SHOW_RATING' => Configuration::get('EVERBLOCK_GOOGLE_REVIEWS_SHOW_RATING'),
            'EVERBLOCK_GOOGLE_REVIEWS_SHOW_AVATAR' => Configuration::get('EVERBLOCK_GOOGLE_REVIEWS_SHOW_AVATAR'),
            'EVERBLOCK_GOOGLE_REVIEWS_SHOW_CTA' => Configuration::get('EVERBLOCK_GOOGLE_REVIEWS_SHOW_CTA'),
            'EVERBLOCK_GOOGLE_REVIEWS_CTA_LABEL' => Configuration::get('EVERBLOCK_GOOGLE_REVIEWS_CTA_LABEL'),
            'EVERBLOCK_GOOGLE_REVIEWS_CTA_URL' => Configuration::get('EVERBLOCK_GOOGLE_REVIEWS_CTA_URL'),
            'EVERBLOCK_GMAP_KEY' => Configuration::get('EVERBLOCK_GMAP_KEY'),
            'EVERBLOCK_MARKER_ICON' => Configuration::get('EVERBLOCK_MARKER_ICON'),
            'EVERBLOCK_STORELOCATOR_TOGGLE' => Configuration::get('EVERBLOCK_STORELOCATOR_TOGGLE'),
            'EVERBLOCK_USE_OBF' => Configuration::get('EVERBLOCK_USE_OBF'),
            'EVERBLOCK_SOLDOUT_FLAG' => Configuration::get('EVERBLOCK_SOLDOUT_FLAG'),
            'EVER_SOLDOUT_COLOR' => Configuration::get('EVER_SOLDOUT_COLOR'),
            'EVER_SOLDOUT_TEXTCOLOR' => Configuration::get('EVER_SOLDOUT_TEXTCOLOR'),
            'EVERBLOCK_PAGES_BASE_URL' => Configuration::get('EVERBLOCK_PAGES_BASE_URL') ?: 'guide',
            'EVERBLOCK_PAGES_PER_PAGE' => Configuration::get('EVERBLOCK_PAGES_PER_PAGE') ?: 9,
            'EVERPSCSS' => $custom_css,
            'EVERPSJS' => $custom_js,
            'EVERPSCSS_LINKS' => Configuration::get('EVERPSCSS_LINKS'),
            'EVERPSJS_LINKS' => Configuration::get('EVERPSJS_LINKS'),
            'EVERPS_HEADER_SCRIPTS' => $headerScripts,
            'EVERPS_FEATURES_AS_FLAGS[]' => json_decode(Configuration::get('EVERPS_FEATURES_AS_FLAGS')),
            'EVERPS_DUMMY_NBR' => Configuration::get('EVERPS_DUMMY_NBR'),
            'EVERPSCSS_P_LLOREM_NUMBER' => Configuration::get('EVERPSCSS_P_LLOREM_NUMBER'),
            'EVERPSCSS_S_LLOREM_NUMBER' => Configuration::get('EVERPSCSS_S_LLOREM_NUMBER'),
            'EVERBLOCK_TINYMCE' => Configuration::get('EVERBLOCK_TINYMCE'),
            'EVERPS_OLD_URL' => '',
            'EVERPS_NEW_URL' => '',
            'EVER_TAB_CONTENT' => $this->getConfigInMultipleLangs('EVER_TAB_CONTENT'),
            'EVER_TAB_TITLE' => $this->getConfigInMultipleLangs('EVER_TAB_TITLE'),
            'EVERPS_TAB_NB' => Configuration::get('EVERPS_TAB_NB'),
            'EVERBLOCK_REVISION_LIMIT' => $this->getRevisionSettingValue('EVERBLOCK_REVISION_LIMIT'),
            'EVERBLOCK_REVISION_DELETED_DAYS' => $this->getRevisionSettingValue('EVERBLOCK_REVISION_DELETED_DAYS'),
            'EVERPS_FLAG_NB' => Configuration::get('EVERPS_FLAG_NB'),
            'TABS_FILE' => '',
        ];
        foreach (array_keys(EverblockTools::FORM_SETTING_DEFAULTS) as $formSetting) {
            $configData[$formSetting] = $this->getFormSettingValue($formSetting);
        }
        $stores = Store::getStores((int) $this->context->language->id);
        $holidays = EverblockTools::getFrenchHolidays((int) date('Y'));
        foreach ($stores as $store) {
            foreach ($holidays as $date) {
                $hoursKey = 'EVERBLOCK_HOLIDAY_HOURS_' . (int) $store['id_store'] . '_' . $date;
                $configData[$hoursKey] = Configuration::get($hoursKey);
            }
        }
        $configData = array_merge($configData, $bannedFeaturesColors);
        return $configData;
    }

    protected function getModuleStatistics(): array
    {
        $idShop = (int) $this->context->shop->id;
        $stats = [
            'blocks_total' => $this->countTableRecords('everblock', 'id_shop = ' . $idShop),
            'blocks_active' => $this->countTableRecords('everblock', 'id_shop = ' . $idShop . ' AND active = 1'),
            'shortcodes' => $this->countTableRecords('everblock_shortcode', 'id_shop = ' . $idShop),
            'pages' => $this->countTableRecords('everblock_page', 'id_shop = ' . $idShop),
            'tabs' => $this->countTableRecords('everblock_tabs', 'id_shop = ' . $idShop),
            'flags' => $this->countTableRecords('everblock_flags', 'id_shop = ' . $idShop),
            'modals' => $this->countTableRecords('everblock_modal', 'id_shop = ' . $idShop),
        ];

        return $stats;
    }

    protected function countTableRecords(string $table, string $whereClause = ''): int
    {
        if (!$this->moduleTableExists($table)) {
            return 0;
        }

        $db = Db::getInstance(_PS_USE_SQL_SLAVE_);
        $sql = sprintf(
            'SELECT COUNT(*) FROM `%s`',
            bqSQL(_DB_PREFIX_ . $table)
        );
        if ($whereClause !== '') {
            $sql .= ' WHERE ' . $whereClause;
        }

        return (int) $db->getValue($sql);
    }

    protected function moduleTableExists(string $table): bool
    {
        $tableName = _DB_PREFIX_ . $table;
        $db = Db::getInstance(_PS_USE_SQL_SLAVE_);
        $pattern = str_replace(['_', '%'], ['\\_', '\\%'], pSQL($tableName));
        $sql = sprintf("SHOW TABLES LIKE '%s'", $pattern);
        $result = $db->executeS($sql);

        return !empty($result);
    }

    public function postValidation()
    {
        if (Tools::isSubmit('submit' . $this->name . 'Module')) {
            if (Tools::getValue('EVERPSCSS_P_LLOREM_NUMBER')
                && !Validate::isInt(Tools::getValue('EVERPSCSS_P_LLOREM_NUMBER'))
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Llorem paragraph number" is not valid'
                );
            }
            if (Tools::getValue('EVERPSCSS_S_LLOREM_NUMBER')
                && !Validate::isInt(Tools::getValue('EVERPSCSS_S_LLOREM_NUMBER'))
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Llorem sentences per paragraphs number" is not valid'
                );
            }
            if (!Tools::getValue('EVERPS_TAB_NB')
                || !Validate::isInt(Tools::getValue('EVERPS_TAB_NB'))
                || (int) Tools::getValue('EVERPS_TAB_NB') < 1
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Number of tabs" is not valid'
                );
            }
            if (Tools::getIsset('EVERBLOCK_REVISION_LIMIT')
                && trim((string) Tools::getValue('EVERBLOCK_REVISION_LIMIT')) !== ''
                && !Validate::isUnsignedInt(Tools::getValue('EVERBLOCK_REVISION_LIMIT'))
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Versions kept per block" must be an integer greater than or equal to 0'
                );
            }
            if (Tools::getIsset('EVERBLOCK_REVISION_DELETED_DAYS')
                && trim((string) Tools::getValue('EVERBLOCK_REVISION_DELETED_DAYS')) !== ''
                && !Validate::isUnsignedInt(Tools::getValue('EVERBLOCK_REVISION_DELETED_DAYS'))
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Days to keep deleted block history" must be an integer greater than or equal to 0'
                );
            }
            $formSettingErrors = [
                'EVERBLOCK_FORM_STORE' => $this->l('Error : The field "Keep form submissions in the back office" must be an integer greater than or equal to 0'),
                'EVERBLOCK_FORM_RETENTION_DAYS' => $this->l('Error : The field "Days to keep stored form submissions" must be an integer greater than or equal to 0'),
                'EVERBLOCK_FORM_HONEYPOT' => $this->l('Error : The field "Hidden trap field against bots" must be an integer greater than or equal to 0'),
                'EVERBLOCK_FORM_MIN_DELAY' => $this->l('Error : The field "Refuse forms sent too quickly" must be an integer greater than or equal to 0'),
                'EVERBLOCK_FORM_MIN_DELAY_SECONDS' => $this->l('Error : The field "Minimum seconds between the display and the sending of a form" must be an integer greater than or equal to 0'),
                'EVERBLOCK_FORM_RATE_LIMIT' => $this->l('Error : The field "Limit the number of sendings per IP address" must be an integer greater than or equal to 0'),
                'EVERBLOCK_FORM_RATE_LIMIT_MAX' => $this->l('Error : The field "Maximum sendings per IP address in the window" must be an integer greater than or equal to 0'),
                'EVERBLOCK_FORM_RATE_LIMIT_WINDOW' => $this->l('Error : The field "Rate limit window in seconds" must be an integer greater than or equal to 0'),
            ];
            foreach ($formSettingErrors as $formSetting => $formSettingError) {
                if (Tools::getIsset($formSetting)
                    && trim((string) Tools::getValue($formSetting)) !== ''
                    && !Validate::isUnsignedInt(Tools::getValue($formSetting))
                ) {
                    $this->postErrors[] = $formSettingError;
                }
            }
            if (Tools::getValue('EVERBLOCK_TINYMCE')
                && !Validate::isBool(Tools::getValue('EVERBLOCK_TINYMCE'))
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Extends TinyMCE" is not valid'
                );
            }
            if (Tools::getValue('EVERBLOCK_SOLDOUT_FLAG')
                && !Validate::isBool(Tools::getValue('EVERBLOCK_SOLDOUT_FLAG'))
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Show Sold out flag" is not valid'
                );
            }
            if (Tools::getValue('EVERWP_POST_NBR')
                && !Validate::isUnsignedInt(Tools::getValue('EVERWP_POST_NBR'))
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Number of blog posts" is not valid'
                );
            }
            $blogUrl = Tools::getValue('EVERWP_BLOG_URL');
            if (!empty($blogUrl)
                && !Validate::isUrl($blogUrl)
                && (strpos($blogUrl, '/') !== 0)
            ) {
                $this->postErrors[] = $this->l(
                    'Error : The field "Blog URL" must be a valid URL or start with /'
                );
            }
            if (Tools::getValue('EVERPS_FEATURES_AS_FLAGS')
                && !Validate::isArrayWithIds(Tools::getValue('EVERPS_FEATURES_AS_FLAGS'))
            ) {
                $this->postErrors[] = $this->l('Error: selected features are not valid');
            }
            if (Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_LIMIT')
                && (!Validate::isUnsignedInt(Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_LIMIT'))
                || (int) Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_LIMIT') < 1)
            ) {
                $this->postErrors[] = $this->l('Error: the field "Maximum number of reviews" is not valid');
            }
            $minRatingValue = Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_MIN_RATING');
            if ($minRatingValue !== '' && $minRatingValue !== null) {
                if (!is_numeric($minRatingValue)) {
                    $this->postErrors[] = $this->l('Error: the field "Minimum rating to display" must be a number');
                } elseif ((float) $minRatingValue < 0 || (float) $minRatingValue > 5) {
                    $this->postErrors[] = $this->l('Error: the field "Minimum rating to display" must be between 0 and 5');
                }
            }
            $sortValue = Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_SORT');
            if ($sortValue && !in_array($sortValue, ['most_relevant', 'newest'], true)) {
                $this->postErrors[] = $this->l('Error: the field "Reviews sort order" is not valid');
            }
            $boolFields = [
                'EVERBLOCK_GOOGLE_REVIEWS_SHOW_RATING',
                'EVERBLOCK_GOOGLE_REVIEWS_SHOW_AVATAR',
                'EVERBLOCK_GOOGLE_REVIEWS_SHOW_CTA',
            ];
            foreach ($boolFields as $boolField) {
                $value = Tools::getValue($boolField);
                if ($value !== '' && $value !== null && !Validate::isBool($value)) {
                    $this->postErrors[] = $this->l('Error: one of the Google reviews display options is not valid');
                    break;
                }
            }
            if (Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_CTA_URL')
                && !Validate::isUrl(Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_CTA_URL'))
            ) {
                $this->postErrors[] = $this->l('Error: the field "CTA link override" must be a valid URL');
            }
        }
    }

    protected function postProcess()
    {
        $idShop = (int) Context::getContext()->shop->id;
        $custom_css = _PS_MODULE_DIR_ . $this->name . '/views/css/custom' . $idShop . '.css';
        $custom_js = _PS_MODULE_DIR_ . $this->name . '/views/js/custom' . $idShop . '.js';
        // Compressed
        $compressedCss = _PS_MODULE_DIR_ . $this->name . '/views/css/custom-compressed' . $idShop . '.css';
        $cssCode = Tools::getValue('EVERPSCSS');
        $jsCode = Tools::getValue('EVERPSJS');
        // Compress CSS code
        $compressedCssCode = $this->compressCSSCode(
            $cssCode
        );
        // Create CSS file if need
        if (!is_file($custom_css)) {
            $handle_css = fopen(
                $custom_css,
                'w+'
            );
            fclose($handle_css);
        }
        if (!is_file($compressedCss)) {
            $handle_css = fopen(
                $compressedCss,
                'w+'
            );
            fclose($handle_css);
        }
        // Create JS file if need
        if (!is_file($custom_js)) {
            $handle_js = fopen(
                $custom_js,
                'w+'
            );
            fclose($handle_js);
        }
        $tabTitle = [];
        $tabContent = [];
        foreach (Language::getLanguages(false) as $lang) {
            $tabTitle[$lang['id_lang']] = (Tools::getValue(
                'EVER_TAB_TITLE_' . $lang['id_lang']
            ))
            ? Tools::getValue(
                'EVER_TAB_TITLE_' . $lang['id_lang']
            ) : '';
            $tabContent[$lang['id_lang']] = (Tools::getValue(
                'EVER_TAB_CONTENT_' . $lang['id_lang']
            ))
            ? Tools::getValue(
                'EVER_TAB_CONTENT_' . $lang['id_lang']
            ) : '';
        }
        Configuration::updateValue(
            'EVER_TAB_CATS',
            json_encode(Tools::getValue('EVER_TAB_CATS')),
            true
        );
        Configuration::updateValue(
            'EVER_TAB_TITLE',
            $tabTitle,
            true
        );
        Configuration::updateValue(
            'EVER_TAB_CONTENT',
            $tabContent,
            true
        );
        Configuration::updateValue(
            'EVERBLOCK_LOAD_FRONT_CSS',
            Tools::getValue('EVERBLOCK_LOAD_FRONT_CSS')
        );
        Configuration::updateValue(
            'EVERBLOCK_USE_OBF',
            Tools::getValue('EVERBLOCK_USE_OBF')
        );
        file_put_contents(
            $custom_css,
            $cssCode
        );
        file_put_contents(
            $custom_js,
            $jsCode
        );
        file_put_contents(
            $compressedCss,
            $compressedCssCode
        );
        Configuration::updateValue(
            'EVEROPTIONS_POSITION',
            Tools::getValue('EVEROPTIONS_POSITION')
        );
        $formTitle = [];
        foreach (Language::getLanguages(false) as $lang) {
            $formTitle[$lang['id_lang']] = (
                Tools::getValue('EVEROPTIONS_TITLE_' . $lang['id_lang'])
            ) ? Tools::getValue(
                'EVEROPTIONS_TITLE_' . $lang['id_lang']
            ) : '';
        }
        $headerScripts = Tools::getValue('EVERPS_HEADER_SCRIPTS');
        $filePath = _PS_MODULE_DIR_ . $this->name . '/views/js/header-scripts-' . $this->context->shop->id . '.js';
        file_put_contents($filePath, $headerScripts);
        $bannedFeatures = Tools::getValue('EVERPS_FEATURES_AS_FLAGS');
        Configuration::updateValue(
            'EVERPS_FEATURES_AS_FLAGS',
            json_encode($bannedFeatures),
            true
        );

        if (!empty($bannedFeatures)) {
            foreach ($bannedFeatures as $bannedFeature) {
                $featureId = (int) $bannedFeature;

                // Couleur de fond
                $bgColorKey = 'EVERPS_FEATURE_COLOR_' . $featureId;
                $bgColorValue = Tools::getValue($bgColorKey);
                Configuration::updateValue($bgColorKey, $bgColorValue);

                // Couleur du texte
                $textColorKey = 'EVERPS_FEATURE_TEXTCOLOR_' . $featureId;
                $textColorValue = Tools::getValue($textColorKey);
                Configuration::updateValue($textColorKey, $textColorValue);
            }
        }
        Configuration::updateValue(
            'EVEROPTIONS_TITLE',
            $formTitle,
            true
        );
        // Maintenance password: hashed, an empty field keeps the current one.
        if (Tools::getValue('EVERBLOCK_MAINTENANCE_PSSWD_CLEAR')) {
            Configuration::updateValue('EVERBLOCK_MAINTENANCE_PSSWD', '');
        } elseif ((string) Tools::getValue('EVERBLOCK_MAINTENANCE_PSSWD') !== '') {
            Configuration::updateValue(
                'EVERBLOCK_MAINTENANCE_PSSWD',
                password_hash((string) Tools::getValue('EVERBLOCK_MAINTENANCE_PSSWD'), PASSWORD_DEFAULT)
            );
        }
        Configuration::updateValue(
            'EVERINSTA_ACCESS_TOKEN',
            Tools::getValue('EVERINSTA_ACCESS_TOKEN')
        );
        // Auto refresh Instagram token
        if (Tools::getValue('EVERINSTA_ACCESS_TOKEN')) {
            EverblockTools::refreshInstagramToken();
        }
        Configuration::updateValue(
            'EVERINSTA_LINK',
            Tools::getValue('EVERINSTA_LINK')
        );
        Configuration::updateValue(
            'EVERINSTA_SHOW_CAPTION',
            Tools::getValue('EVERINSTA_SHOW_CAPTION')
        );
        Configuration::updateValue(
            'EVERWP_API_URL',
            Tools::getValue('EVERWP_API_URL')
        );
        $blogUrl = trim((string) Tools::getValue('EVERWP_BLOG_URL'));
        if ($blogUrl === '') {
            $blogUrl = '/blog';
        }
        Configuration::updateValue(
            'EVERWP_BLOG_URL',
            $blogUrl
        );
        Configuration::updateValue(
            'EVERWP_POST_NBR',
            Tools::getValue('EVERWP_POST_NBR')
        );
        $pagesBaseUrl = trim((string) Tools::getValue('EVERBLOCK_PAGES_BASE_URL'));
        if ($pagesBaseUrl === '') {
            $pagesBaseUrl = 'guide';
        }
        Configuration::updateValue(
            'EVERBLOCK_PAGES_BASE_URL',
            EverblockTools::linkRewrite($pagesBaseUrl)
        );
        $pagesPerPage = (int) Tools::getValue('EVERBLOCK_PAGES_PER_PAGE');
        if ($pagesPerPage <= 0) {
            $pagesPerPage = 9;
        }
        Configuration::updateValue(
            'EVERBLOCK_PAGES_PER_PAGE',
            $pagesPerPage
        );
        $googleReviewsLimit = (int) Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_LIMIT');
        if ($googleReviewsLimit <= 0) {
            $googleReviewsLimit = 5;
        }
        $googleReviewsMinRating = Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_MIN_RATING');
        if ($googleReviewsMinRating === '' || $googleReviewsMinRating === null) {
            $googleReviewsMinRating = 0;
        }
        $googleReviewsMinRating = (float) $googleReviewsMinRating;
        if ($googleReviewsMinRating < 0) {
            $googleReviewsMinRating = 0;
        }
        if ($googleReviewsMinRating > 5) {
            $googleReviewsMinRating = 5;
        }
        $googleReviewsSort = Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_SORT');
        if (!in_array($googleReviewsSort, ['newest', 'most_relevant'], true)) {
            $googleReviewsSort = 'most_relevant';
        }
        $googleReviewsShowRating = Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_SHOW_RATING');
        $googleReviewsShowRating = in_array((string) $googleReviewsShowRating, ['1', 'true', 'on'], true) ? 1 : 0;
        $googleReviewsShowAvatar = Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_SHOW_AVATAR');
        $googleReviewsShowAvatar = in_array((string) $googleReviewsShowAvatar, ['1', 'true', 'on'], true) ? 1 : 0;
        $googleReviewsShowCta = Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_SHOW_CTA');
        $googleReviewsShowCta = in_array((string) $googleReviewsShowCta, ['1', 'true', 'on'], true) ? 1 : 0;
        $googleReviewsCtaLabel = trim((string) Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_CTA_LABEL'));
        $googleReviewsCtaUrl = trim((string) Tools::getValue('EVERBLOCK_GOOGLE_REVIEWS_CTA_URL'));
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_API_KEY',
            Tools::getValue('EVERBLOCK_GOOGLE_API_KEY')
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_PLACE_ID',
            Tools::getValue('EVERBLOCK_GOOGLE_PLACE_ID')
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_REVIEWS_LIMIT',
            $googleReviewsLimit
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_REVIEWS_MIN_RATING',
            $googleReviewsMinRating
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_REVIEWS_SORT',
            $googleReviewsSort
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_REVIEWS_SHOW_RATING',
            $googleReviewsShowRating
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_REVIEWS_SHOW_AVATAR',
            $googleReviewsShowAvatar
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_REVIEWS_SHOW_CTA',
            $googleReviewsShowCta
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_REVIEWS_CTA_LABEL',
            $googleReviewsCtaLabel
        );
        Configuration::updateValue(
            'EVERBLOCK_GOOGLE_REVIEWS_CTA_URL',
            $googleReviewsCtaUrl
        );
        EverblockCache::cacheDropByPattern('everblock_google_reviews_');
        Configuration::updateValue(
            'EVERBLOCK_GMAP_KEY',
            Tools::getValue('EVERBLOCK_GMAP_KEY')
        );
        Configuration::updateValue(
            'EVERBLOCK_STORELOCATOR_TOGGLE',
            Tools::getValue('EVERBLOCK_STORELOCATOR_TOGGLE')
        );
        if (isset($_FILES['EVERBLOCK_MARKER_ICON'])
            && isset($_FILES['EVERBLOCK_MARKER_ICON']['tmp_name'])
            && !empty($_FILES['EVERBLOCK_MARKER_ICON']['tmp_name'])
        ) {
            $filename = $_FILES['EVERBLOCK_MARKER_ICON']['name'];
            // The extension is resolved from the content: the document must really parse as an
            // SVG, whatever the client supplied name says.
            $extension = EverblockUploadGuard::resolveSafeExtension(
                (string) $_FILES['EVERBLOCK_MARKER_ICON']['tmp_name'],
                (string) $filename,
                EverblockUploadGuard::PROFILE_VECTOR
            );
            if ($extension !== 'svg') {
                $this->postErrors[] = $this->l('Marker icon must be a valid SVG file.');
            } elseif (!($tmpName = tempnam(_PS_TMP_IMG_DIR_, 'PS'))
                || !move_uploaded_file($_FILES['EVERBLOCK_MARKER_ICON']['tmp_name'], $tmpName)
            ) {
                $this->postErrors[] = $this->l('Error while uploading marker icon.');
            } else {
                $dest = _PS_MODULE_DIR_ . $this->name . '/views/img/store-locator-marker.svg';
                copy($tmpName, $dest);
                @unlink($tmpName);
                Configuration::updateValue('EVERBLOCK_MARKER_ICON', 'store-locator-marker.svg');
            }
        }
        if (isset($_FILES['EVERWP_POSTS_BG_IMAGE'])
            && isset($_FILES['EVERWP_POSTS_BG_IMAGE']['tmp_name'])
            && !empty($_FILES['EVERWP_POSTS_BG_IMAGE']['tmp_name'])
        ) {
            $filename = $_FILES['EVERWP_POSTS_BG_IMAGE']['name'];
            // The destination extension comes from the real image content, not from the name.
            $extension = EverblockUploadGuard::resolveSafeExtension(
                (string) $_FILES['EVERWP_POSTS_BG_IMAGE']['tmp_name'],
                (string) $filename,
                EverblockUploadGuard::PROFILE_IMAGE
            );
            if ($extension === null) {
                $this->postErrors[] = $this->l('WordPress background image must be a valid JPG, PNG, WEBP, GIF or AVIF image.');
            } elseif (!($tmpName = tempnam(_PS_TMP_IMG_DIR_, 'PS'))
                || !move_uploaded_file($_FILES['EVERWP_POSTS_BG_IMAGE']['tmp_name'], $tmpName)
            ) {
                $this->postErrors[] = $this->l('Error while uploading WordPress background image.');
            } else {
                $previous = Configuration::get('EVERWP_POSTS_BG_IMAGE');
                if ($previous) {
                    $previousPath = _PS_MODULE_DIR_ . $this->name . '/views/img/' . $previous;
                    if (file_exists($previousPath)) {
                        @unlink($previousPath);
                    }
                }
                $safeName = 'wp-posts-bg-' . time() . '.' . $extension;
                $dest = _PS_MODULE_DIR_ . $this->name . '/views/img/' . $safeName;
                copy($tmpName, $dest);
                @unlink($tmpName);
                $webpUrl = EverblockTools::convertToWebP($dest);
                if ($webpUrl) {
                    $webpPath = parse_url($webpUrl, PHP_URL_PATH);
                    $safeName = $webpPath ? basename($webpPath) : basename($webpUrl);
                }
                Configuration::updateValue('EVERWP_POSTS_BG_IMAGE', $safeName);
            }
        }
        $stores = Store::getStores((int) $this->context->language->id);
        $holidays = EverblockTools::getFrenchHolidays((int) date('Y'));
        foreach ($stores as $store) {
            foreach ($holidays as $date) {
                $hoursKey = 'EVERBLOCK_HOLIDAY_HOURS_' . (int) $store['id_store'] . '_' . $date;
                Configuration::updateValue($hoursKey, Tools::getValue($hoursKey));
            }
        }
        Configuration::updateValue(
            'EVERPSCSS_LINKS',
            Tools::getValue('EVERPSCSS_LINKS')
        );
        Configuration::updateValue(
            'EVERPSJS_LINKS',
            Tools::getValue('EVERPSJS_LINKS')
        );
        Configuration::updateValue(
            'EVERPS_DUMMY_NBR',
            Tools::getValue('EVERPS_DUMMY_NBR')
        );
        Configuration::updateValue(
            'EVERPSCSS_P_LLOREM_NUMBER',
            Tools::getValue('EVERPSCSS_P_LLOREM_NUMBER')
        );
        Configuration::updateValue(
            'EVERPSCSS_S_LLOREM_NUMBER',
            Tools::getValue('EVERPSCSS_S_LLOREM_NUMBER')
        );
        Configuration::updateValue(
            'EVERBLOCK_TINYMCE',
            Tools::getValue('EVERBLOCK_TINYMCE')
        );
        Configuration::updateValue(
            'EVERBLOCK_SOLDOUT_FLAG',
            Tools::getValue('EVERBLOCK_SOLDOUT_FLAG')
        );
        Configuration::updateValue(
            'EVER_SOLDOUT_COLOR',
            Tools::getValue('EVER_SOLDOUT_COLOR')
        );
        Configuration::updateValue(
            'EVER_SOLDOUT_TEXTCOLOR',
            Tools::getValue('EVER_SOLDOUT_TEXTCOLOR')
        );
        Configuration::updateValue(
            'EVERPS_TAB_NB',
            Tools::getValue('EVERPS_TAB_NB')
        );
        foreach (self::REVISION_SETTING_DEFAULTS as $revisionSetting => $revisionDefault) {
            if (Tools::getIsset($revisionSetting)) {
                // An emptied field restores the default instead of meaning 0 (unlimited).
                $submitted = trim((string) Tools::getValue($revisionSetting));
                Configuration::updateValue($revisionSetting, $submitted === '' ? $revisionDefault : max(0, (int) $submitted));
            }
        }
        foreach (EverblockTools::FORM_SETTING_DEFAULTS as $formSetting => $formDefault) {
            if (Tools::getIsset($formSetting)) {
                // An emptied field restores the default instead of meaning 0 (keep forever, no delay...).
                $submitted = trim((string) Tools::getValue($formSetting));
                if ($submitted === '') {
                    $value = $formDefault;
                } elseif (in_array($formSetting, self::FORM_SWITCH_SETTINGS, true)) {
                    $value = (int) ((int) $submitted > 0);
                } else {
                    $value = max(0, (int) $submitted);
                }
                Configuration::updateValue($formSetting, $value);
            }
        }
        Configuration::updateValue(
            'EVERPS_FLAG_NB',
            Tools::getValue('EVERPS_FLAG_NB')
        );
        $cacheId = $this->name . 'NeedProductFlagsHook_' . $idShop;
        EverblockCache::cacheDrop($cacheId);
        $this->updateProductFlagsHook();
        $stores = EverblockTools::getStoreLocatorData();
        $filename = 'store-locator-' . $idShop . '.js';
        $filePath = _PS_MODULE_DIR_ . $this->name . '/views/js/' . $filename;
        if (!empty($stores) && Tools::getValue('EVERBLOCK_GMAP_KEY')) {
            $markers = [];
            $context = Context::getContext();
            $markerIcon = Configuration::get('EVERBLOCK_MARKER_ICON');
            foreach ($stores as $store) {
                $storeId = isset($store['id']) ? (int) $store['id'] : (int) $store['id_store'];
                if (!empty($store['is_open'])) {
                    $status = sprintf($this->l('Open today until %s'), $store['open_until']);
                } elseif (!empty($store['opens_at'])) {
                    $status = sprintf($this->l('Open today at %s'), $store['opens_at']);
                } else {
                    $status = $this->l('Closed');
                }
                $marker = [
                    'id' => $storeId,
                    'lat' => $store['latitude'],
                    'lng' => $store['longitude'],
                    'title' => $store['name'],
                    'address1' => $store['address1'],
                    'address2' => $store['address2'],
                    'postcode' => $store['postcode'],
                    'city' => $store['city'],
                    'phone' => $store['phone'],
                    'img' => $context->link->getBaseLink(null, null) . 'img/st/' . $storeId . '.jpg',
                    'status' => $status,
                    'cms_link' => $store['cms_link'],
                    'directions_label' => $this->l('Get directions'),
                    'hours_label' => $this->l('See hours'),
                ];
                if ($markerIcon) {
                    $marker['icon'] = $context->link->getBaseLink(null, null) . 'modules/' . $this->name . '/views/img/' . $markerIcon;
                }
                $markers[] = $marker;
            }
            $gmapScript = EverblockTools::generateGoogleMapScript($markers);
            if ($gmapScript) {
                file_put_contents($filePath, $gmapScript);
            }
        } elseif (file_exists($filePath)) {
            unlink($filePath);
        }
        $this->generateFeatureFlagsCssFile();
        $this->generateSoldOutFlagCssFile();
        $this->postSuccess[] = $this->l('All settings have been saved');
    }

    protected function generateFeatureFlagsCssFile()
    {
        $idShop = (int) Context::getContext()->shop->id;
        $filePath = _PS_MODULE_DIR_ . $this->name . '/views/css/feature-flags-' . $idShop . '.css';
        if (file_exists($filePath)) {
            unlink($filePath);
        }
        $bannedFeatures = Configuration::get('EVERPS_FEATURES_AS_FLAGS');
        if (!$bannedFeatures) {
            return;
        }

        $bannedFeatures = json_decode($bannedFeatures, true);
        if (!is_array($bannedFeatures) || empty($bannedFeatures)) {
            return;
        }

        $css = "/* Auto-generated feature flags CSS */\n";

        foreach ($bannedFeatures as $featureId) {
            $featureId = (int) $featureId;
            $bgColor = Configuration::get('EVERPS_FEATURE_COLOR_' . $featureId);
            $textColor = Configuration::get('EVERPS_FEATURE_TEXTCOLOR_' . $featureId);

            // Skip if both values are empty
            if (empty($bgColor) && empty($textColor)) {
                continue;
            }

            // Exemple de classe : .feature-flag-12
            $css .= sprintf(
                ".ever_feature_flag_%d {\n%s%s}\n",
                $featureId,
                $bgColor ? "  background-color: {$bgColor}!important;\n" : '',
                $textColor ? "  color: {$textColor}!important;\n" : ''
            );
        }

        // Écriture dans le fichier si on a généré quelque chose
        if (trim($css) !== '') {
            file_put_contents($filePath, $css);
        }
    }

    protected function generateSoldOutFlagCssFile()
    {
        $idShop = (int) Context::getContext()->shop->id;
        $filePath = _PS_MODULE_DIR_ . $this->name . '/views/css/outofstock-flag-' . $idShop . '.css';
        if (file_exists($filePath)) {
            unlink($filePath);
        }
        $bgColor = Configuration::get('EVER_SOLDOUT_COLOR');
        $textColor = Configuration::get('EVER_SOLDOUT_TEXTCOLOR');

        if (empty($bgColor) && empty($textColor)) {
            return;
        }

        $css = "/* Auto-generated sold out flag CSS */\n";
        $css .= ".product-flags .out_of_stock {\n";
        if ($bgColor) {
            $css .= "  background-color: {$bgColor}!important;\n";
        }
        if ($textColor) {
            $css .= "  color: {$textColor}!important;\n";
        }
        $css .= "}\n";

        file_put_contents($filePath, $css);
    }

    protected function emptyAllCache()
    {
        EverblockCache::clearAllModuleCache();
        $this->postSuccess[] = $this->l('Everblock cache has been cleared');
    }

    /**
     * psgdpr lists the modules that manage consent: nothing to render here.
     */
    public function hookRegisterGDPRConsent(): string
    {
        return '';
    }

    /**
     * psgdpr erasure request: deletes the stored form submissions containing the customer's address.
     *
     * @param array|string $customer
     */
    public function hookActionDeleteGDPRCustomer($customer)
    {
        return $this->gdprBridge()->delete($customer);
    }

    /**
     * psgdpr export request: the stored form submissions containing the customer's address.
     *
     * @param array|string $customer
     */
    public function hookActionExportGDPRData($customer)
    {
        return $this->gdprBridge()->export($customer);
    }

    private function gdprBridge(): GdprBridge
    {
        return new GdprBridge(new SubmissionRepository(
            RepositoryProvider::connection(),
            RepositoryProvider::databasePrefix()
        ));
    }

    public function hookActionAdminControllerSetMedia()
    {
        $controller = Tools::getValue('controller');
        $isModuleConfiguration = Tools::getValue('configure') === $this->name;
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $isSymfonyContentForm = (bool) preg_match('#/(?:modules/)?everblock/(blocks|pages|shortcodes)/(new|[0-9]+/edit)#', $requestUri);
        $isSymfonyEverblockAdmin = strpos($requestUri, '/modules/everblock/') !== false
            || (bool) preg_match('#/everblock/(blocks|pages|shortcodes|hooks|configuration|clear-cache)#', $requestUri);
        $moduleControllers = [
            'AdminEverBlock',
            'AdminEverBlockConfiguration',
            'AdminEverBlockHook',
            'AdminEverBlockShortcode',
            'AdminEverBlockShortcodeDocumentation',
            'AdminEverBlockPage',
        ];
        $this->context->controller->addCss($this->_path . 'views/css/ever.css');
        if ($controller === 'AdminProducts') {
            $this->context->controller->addJs($this->_path . 'views/js/product-modal.js');
        }

        if (Tools::getValue('id_' . $this->name)
            || Tools::getIsset('add' . $this->name)
            || $isModuleConfiguration
            || $isSymfonyEverblockAdmin
            || in_array($controller, $moduleControllers, true)
        ) {
            $this->context->controller->addCSS(
                'https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.58.1/codemirror.min.css',
                'all'
            );
            $this->context->controller->addCSS(
                'https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.58.1/theme/dracula.min.css',
                'all'
            );
            $this->context->controller->addJS(
                'https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.58.1/codemirror.min.js'
            );
            $this->context->controller->addJS(
                'https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.58.1/mode/javascript/javascript.min.js'
            );
            $this->context->controller->addJs($this->_path . 'views/js/admin.js');
            if ((bool) Configuration::get('EVERBLOCK_TINYMCE') === true
                && !$isModuleConfiguration
                && ($isSymfonyContentForm || Tools::getValue('id_' . $this->name) || Tools::getIsset('add' . $this->name))
            ) {
                $this->context->controller->addJs(__PS_BASE_URI__ . 'js/tiny_mce/tinymce.min.js');
                $this->context->controller->addJs(__PS_BASE_URI__ . 'js/admin/tinymce.inc.js');
                $this->context->controller->addJs($this->_path . 'views/js/adminTinyMce.js');
            }
        }
    }


    public function hookActionCmsPageFormBuilderModifier($params)
    {
        /** @var FormBuilderInterface $formBuilder */
        $formBuilder = $params['form_builder'];
        $idCms = (int) $params['id'];

        $stores = Store::getStores((int) Context::getContext()->language->id);
        $choices = [];
        $selectedStoreId = null;

        foreach ($stores as $store) {
            $choices[$store['name']] = (int) $store['id_store'];

            // Vérifie si ce store est lié à cette page CMS
            $cmsLinked = (int) Configuration::get('QCD_ASSOCIATED_CMS_PAGE_ID_STORE_' . $store['id_store']);
            if ($cmsLinked === $idCms) {
                $selectedStoreId = (int) $store['id_store'];
            }
        }
        $formBuilder->add('qcd_associated_store', \Symfony\Component\Form\Extension\Core\Type\ChoiceType::class, [
            'label' => $this->l('Associate with store'),
            'required' => false,
            'choices' => $choices,
            'placeholder' => $this->l('Select a store'),
            'data' => $selectedStoreId,
            'attr' => [
                'class' => 'form-select',
            ],
        ]);
    }

    public function hookActionObjectCmsUpdateAfter($params)
    {
        /** @var CMS $cms */
        $cms = $params['object'];
        $cmsPage = Tools::getValue('cms_page');

        if (!empty($cmsPage['qcd_associated_store'])) {
            $id_store = (int) $cmsPage['qcd_associated_store'];
            Configuration::updateValue(
                'QCD_ASSOCIATED_CMS_PAGE_ID_STORE_' . $id_store,
                (int) $cms->id,
                false, // id_lang
                $this->context->shop->id // id_shop
            );
        }
    }

    public function hookActionOutputHTMLBefore($params)
    {
        // POST only: a password in a query string ends up in access logs, proxies and Referer.
        if (isset($_POST['evermaintenancepassword']) && is_string($_POST['evermaintenancepassword'])
            && $_POST['evermaintenancepassword'] !== ''
        ) {
            $this->processMaintenancePassword((string) $_POST['evermaintenancepassword']);
        }
        $txt = $params['html'];
        if (!EverblockTools::hasShortcodeToken($txt)) {
            return $txt;
        }
        try {
            $context = Context::getContext();
            // @Todo : move to EverblockShortcodes
            $txt = EverblockTools::renderShortcodes($txt, $context, $this);
            $params['html'] = $txt;
            return $params['html'];
        } catch (Exception $e) {
            PrestaShopLogger::addLog(
                'Ever Block hookActionOutputHTMLBefore : ' . $e->getMessage()
            );
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $e->getMessage()
            );
            return $params['html'];
        }
    }

    /** Failed maintenance password attempts allowed per IP and per window. */
    public const MAINTENANCE_MAX_ATTEMPTS = 5;
    public const MAINTENANCE_ATTEMPT_WINDOW = 900;

    /**
     * Grants maintenance access to the visitor IP when the password matches.
     *
     * Hardening: constant time comparison of a hashed password (legacy plain values are migrated
     * on first success), attempts throttled per IP, and no whitelisting when the IP is clearly
     * a reverse proxy / CDN address (that would open the maintenance to every visitor).
     */
    protected function processMaintenancePassword(string $submitted): void
    {
        $userIp = (string) Tools::getRemoteAddr();
        if ($userIp === '' || $this->isMaintenanceThrottled($userIp)) {
            return;
        }
        if (!$this->checkMaintenancePassword($submitted)) {
            $this->recordMaintenanceFailure($userIp);

            return;
        }
        $forwarded = !empty($_SERVER['HTTP_X_FORWARDED_FOR']) || !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
            || !empty($_SERVER['HTTP_X_REAL_IP']);
        if ($forwarded && isset($_SERVER['REMOTE_ADDR']) && $userIp === (string) $_SERVER['REMOTE_ADDR']) {
            // The request went through a proxy PrestaShop does not unwrap: whitelisting this
            // address would whitelist the proxy itself.
            PrestaShopLogger::addLog(
                'Ever Block maintenance: valid password but the visitor IP could not be told apart from a proxy address (' . $userIp . '), access not granted.',
                2
            );

            return;
        }
        $ips = (string) Configuration::get('PS_MAINTENANCE_IP');
        $ipsArray = $ips !== '' ? array_map('trim', explode(',', $ips)) : [];
        if (!in_array($userIp, $ipsArray, true)) {
            $ipsArray[] = $userIp;
            Configuration::updateValue('PS_MAINTENANCE_IP', implode(',', $ipsArray));
            PrestaShopLogger::addLog('Ever Block maintenance: IP ' . $userIp . ' added to the maintenance whitelist with the maintenance password.', 1);
        }
        Tools::redirect(Tools::getHttpHost(true) . __PS_BASE_URI__);
    }

    protected function checkMaintenancePassword(string $submitted): bool
    {
        $stored = (string) Configuration::get('EVERBLOCK_MAINTENANCE_PSSWD');
        if ($stored === '' || $submitted === '') {
            return false;
        }
        $info = password_get_info($stored);
        if (!empty($info['algo'])) {
            return password_verify($submitted, $stored);
        }
        // Value saved in clear text by a previous version: compare in constant time, then hash it.
        if (hash_equals($stored, $submitted)) {
            Configuration::updateValue('EVERBLOCK_MAINTENANCE_PSSWD', password_hash($submitted, PASSWORD_DEFAULT));

            return true;
        }

        return false;
    }

    /**
     * @return array<string, array{0: int, 1: int}> ip hash => [failures, window start]
     */
    protected function getMaintenanceFailures(): array
    {
        $failures = json_decode((string) Configuration::getGlobalValue('EVERBLOCK_MAINTENANCE_FAILS'), true);
        if (!is_array($failures)) {
            return [];
        }
        $now = time();

        return array_filter($failures, static function ($entry) use ($now) {
            return is_array($entry) && isset($entry[1]) && ($now - (int) $entry[1]) < self::MAINTENANCE_ATTEMPT_WINDOW;
        });
    }

    protected function isMaintenanceThrottled(string $ip): bool
    {
        $failures = $this->getMaintenanceFailures();
        $key = hash('sha256', $ip);

        return isset($failures[$key]) && (int) $failures[$key][0] >= self::MAINTENANCE_MAX_ATTEMPTS;
    }

    protected function recordMaintenanceFailure(string $ip): void
    {
        $failures = $this->getMaintenanceFailures();
        $key = hash('sha256', $ip);
        if (isset($failures[$key])) {
            $failures[$key][0] = (int) $failures[$key][0] + 1;
        } else {
            $failures[$key] = [1, time()];
        }
        // Bounded storage: keep the most recent entries only.
        if (count($failures) > 500) {
            $failures = array_slice($failures, -500, null, true);
        }
        Configuration::updateGlobalValue('EVERBLOCK_MAINTENANCE_FAILS', json_encode($failures));
    }

    public function hookDisplayMaintenance($params)
    {
        if (Configuration::get('EVERBLOCK_MAINTENANCE_PSSWD')) {
            return $this->display(__FILE__, 'views/templates/hook/maintenance.tpl');
        }
    }

    public function hookDisplayWrapperTop()
    {
        return;
    }

    public function hookDisplayWrapperBottom()
    {
        return;
    }

    public function hookActionCheckoutRender($params)
    {
        $stepTitle = $this->getConfigInMultipleLangs('EVEROPTIONS_TITLE');
        if (!$stepTitle[$this->context->language->id]
            || empty($stepTitle[$this->context->language->id])
        ) {
            return;
        }
        $translator = Context::getContext()->getTranslator();

        /** @var CheckoutProcess $process */
        $process = $params['checkoutProcess'];
        $steps = $process->getSteps();

        $everStep = new EverblockCheckoutStep(
            $this->context,
            $translator,
            $this
        );
        $everStep->setCheckoutProcess($process);
        switch ((int) Configuration::get('EVEROPTIONS_POSITION')) {
            case 1:
                $newSteps = [
                    $steps[0],
                    $everStep,
                    $steps[1],
                    $steps[2],
                    $steps[3]
                ];
                break;

            case 2:
                $newSteps = [
                    $steps[0],
                    $steps[1],
                    $everStep,
                    $steps[2],
                    $steps[3]
                ];
                break;

            case 3:
                $newSteps = [
                    $steps[0],
                    $steps[1],
                    $steps[2],
                    $everStep,
                    $steps[3]
                ];
                break;

            default:
                $newSteps = [
                    $steps[0],
                    $everStep,
                    $steps[1],
                    $steps[2],
                    $steps[3]
                ];
                break;
        }
        $process->setSteps($newSteps);
    }

    public function hookDisplayOrderConfirmation($params)
    {
        try {
            $order = $params['order'];
            $checkoutSessionData = $this->getCartSessionDatas(
                $order->id_cart
            );
            if (isset($checkoutSessionData) && $checkoutSessionData) {
                $checkoutSessionData = json_decode(json_encode($checkoutSessionData), true);
                if (!$checkoutSessionData) {
                    return;
                }
                $hiddenKeys = [
                    'hidden',
                    'everHide',
                    'submitCustomStep',
                    'controller',
                ];
                if (is_array($checkoutSessionData)) {
                    foreach ($checkoutSessionData as $key => $value) {
                        if (in_array($key, $hiddenKeys)) {
                            unset($checkoutSessionData[$key]);
                        }
                        if (empty($value)) {
                            unset($checkoutSessionData[$key]);
                        }
                    }
                    $this->context->smarty->assign(array(
                        'checkoutSessionData' => $checkoutSessionData,
                    ));
                    return $this->display(__FILE__, 'views/templates/hook/orderconfirmation.tpl');
                }
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog($this->name . ' | ' . $e->getMessage());
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $e->getMessage()
            );
        }
    }

    public function hookDisplayAdminOrder($params)
    {
        try {
            $order = new Order((int) $params['id_order']);
            $checkoutSessionData = $this->getCartSessionDatas(
                $order->id_cart
            );
            if (isset($checkoutSessionData) && $checkoutSessionData) {
                $checkoutSessionData = json_decode(json_encode($checkoutSessionData), true);
                if (is_array($checkoutSessionData) && !empty($checkoutSessionData)) {
                    $this->context->smarty->assign(array(
                        'checkoutSessionData' => $checkoutSessionData,
                    ));
                    return $this->display(__FILE__, 'views/templates/hook/orderconfirmation.tpl');
                }
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog($this->name . ' | ' . $e->getMessage());
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $e->getMessage()
            );
        }
    }

    public function hookDisplayPDFDeliverySlip($params)
    {
        return $this->hookDisplayPDFInvoice($params);
    }

    public function hookDisplayPDFInvoice($params)
    {
        try {
            $order = new Order((int) $params['object']->id_order);
            $checkoutSessionData = $this->getCartSessionDatas(
                $order->id_cart
            );
            if (isset($checkoutSessionData) && $checkoutSessionData) {
                $checkoutSessionData = json_decode(json_encode($checkoutSessionData), true);
                $hiddenKeys = [
                    'hidden',
                    'everHide',
                    'submitCustomStep',
                    'controller',
                ];
                if (is_array($checkoutSessionData) && !empty($checkoutSessionData)) {
                    foreach ($checkoutSessionData as $key => $value) {
                        if (in_array($key, $hiddenKeys)) {
                            unset($checkoutSessionData[$key]);
                        }
                        if (empty($value)) {
                            unset($checkoutSessionData[$key]);
                        }
                    }
                    $this->context->smarty->assign(array(
                        'checkoutSessionData' => $checkoutSessionData,
                    ));
                    return $this->display(__FILE__, 'views/templates/hook/pdf.tpl');
                }
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog($this->name . ' | ' . $e->getMessage());
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $e->getMessage()
            );
        }
    }

    public function hookActionEmailAddAfterContent($params)
    {
        try {
            $context = Context::getContext();
            $languageId = $params['id_lang'];
            $lang = new Language(
                (int) $languageId
            );
            $context->language = $lang;
            $params['template_txt'] = EverblockTools::renderShortcodes($params['template_txt'], $context, $this);
            $params['template_html'] = EverblockTools::renderShortcodes($params['template_html'], $context, $this);
            return $params;
        } catch (Exception $e) {
            PrestaShopLogger::addLog($this->name . ' | ' . $e->getMessage());
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $e->getMessage()
            );
        }
    }

    public static function getCartSessionDatas($idCart)
    {
        $sql = new DbQuery();
        $sql->select('checkout_session_data');
        $sql->from(
            'cart'
        );
        $sql->where(
            'id_cart = ' . (int) $idCart
        );
        $res =  Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue($sql);
        if (!$res) {
            return;
        }
        $checkout_session_data = json_decode(
            $res
        );
        foreach ($checkout_session_data as $key => $value) {
            if ($key == 'ever-checkout-step') {
                return $value->everdata;
            }
        }
        return false;
    }

    public function hookDisplayAdminProductsExtra($params)
    {
        if (!$params['id_product']) {
            return;
        }

        $productId = (int) $params['id_product'];
        $shopId = (int) $this->context->shop->id;
        $tabsNumber = max((int) Configuration::get('EVERPS_TAB_NB'), 1);
        $flagsNumber = max((int) Configuration::get('EVERPS_FLAG_NB'), 1);

        $everpstabs = EverblockTabsClass::getByIdProductInAdmin($productId, $shopId);
        $everpsflags = EverblockFlagsClass::getByIdProductInAdmin($productId, $shopId);

        $tabsData = [];
        $flagsData = [];
        for ($i = 1; $i <= $tabsNumber; $i++) {
            foreach ($everpstabs as $everpstab) {
                if (Validate::isLoadedObject($everpstab)
                    && $everpstab->id_tab == $i
                ) {
                    $tabsData[$i] = $everpstab;
                    break;
                }
            }

            if (!array_key_exists($i, $tabsData)) {
                $tabsData[$i] = null;
            }
        }

        for ($i = 1; $i <= $flagsNumber; $i++) {
            foreach ($everpsflags as $everpsflag) {
                if (Validate::isLoadedObject($everpsflag)
                    && $everpsflag->id_flag == $i
                ) {
                    $flagsData[$i] = $everpsflag;
                    break;
                }
            }

            if (!array_key_exists($i, $flagsData)) {
                $flagsData[$i] = null;
            }
        }

        $everAjaxUrl = Context::getContext()->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name, 'token' => Tools::getAdminTokenLite('AdminModules')]);

        $assigns = [
            'tabsData' => $tabsData,
            'flagsData' => $flagsData,
            'default_language' => $this->context->employee->id_lang,
            'ever_languages' => Language::getLanguages(false),
            'ever_ajax_url' => $everAjaxUrl,
            'ever_product_id' => $productId,
            'tabsRange' => range(1, $tabsNumber),
            'flagsRange' => range(1, $flagsNumber),
        ];

        return $this->renderAdminTwig('product_tab.html.twig', $assigns);
    }

    public function hookDisplayAdminProductsMainStepLeftColumnBottom($params)
    {
        if (empty($params['id_product'])) {
            return;
        }
        $modal = EverblockModal::getByProductId(
            (int) $params['id_product'],
            (int) $this->context->shop->id
        );
        $fileUrl = '';
        $fileName = '';
        $filePreviewUrl = '';
        $fileTimestamp = null;
        $fileIsImage = false;
        $buttonFileUrl = '';
        $buttonFileName = '';
        $buttonFilePreviewUrl = '';
        $buttonFileTimestamp = null;
        $buttonFileIsImage = false;
        if (!empty($modal->file)) {
            $fileUrl = $this->context->link->getBaseLink() . 'img/cms/' . $modal->file;
            $fileName = basename($modal->file);
            $absolutePath = _PS_IMG_DIR_ . 'cms/' . $modal->file;
            if (file_exists($absolutePath)) {
                $fileTimestamp = (int) @filemtime($absolutePath);
                if (!$fileTimestamp) {
                    $fileTimestamp = time();
                }
                $fileIsImage = $this->isPreviewableModalFile($absolutePath);
                if ($fileIsImage) {
                    $filePreviewUrl = $this->buildTimestampedUrl($fileUrl, $fileTimestamp);
                }
            }
        }
        if (!empty($modal->button_file)) {
            $buttonFileUrl = $this->context->link->getBaseLink() . 'img/cms/' . $modal->button_file;
            $buttonFileName = basename($modal->button_file);
            $absolutePath = _PS_IMG_DIR_ . 'cms/' . $modal->button_file;
            if (file_exists($absolutePath)) {
                $buttonFileTimestamp = (int) @filemtime($absolutePath);
                if (!$buttonFileTimestamp) {
                    $buttonFileTimestamp = time();
                }
                $buttonFileIsImage = $this->isPreviewableModalFile($absolutePath);
                if ($buttonFileIsImage) {
                    $buttonFilePreviewUrl = $this->buildTimestampedUrl($buttonFileUrl, $buttonFileTimestamp);
                }
            }
        }
        $everAjaxUrl = Context::getContext()->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name]);

        return $this->renderAdminTwig('product_modal.html.twig', [
            'modal' => $modal,
            'modal_file_url' => $fileUrl,
            'modal_file_name' => $fileName,
            'modal_file_preview_url' => $filePreviewUrl,
            'modal_file_timestamp' => $fileTimestamp,
            'modal_file_is_image' => $fileIsImage,
            'modal_button_file_url' => $buttonFileUrl,
            'modal_button_file_name' => $buttonFileName,
            'modal_button_file_preview_url' => $buttonFilePreviewUrl,
            'modal_button_file_timestamp' => $buttonFileTimestamp,
            'modal_button_file_is_image' => $buttonFileIsImage,
            'ever_languages' => Language::getLanguages(false),
            'ever_ajax_url' => $everAjaxUrl,
            'ever_product_id' => (int) $params['id_product'],
        ]);
    }

    public function hookActionObjectEverBlockClassDeleteAfter($params)
    {
        $this->clearBlockObjectCacheFromHook($params);
    }

    public function hookActionObjectEverBlockClassUpdateAfter($params)
    {
        $this->clearBlockObjectCacheFromHook($params);
    }

    private function clearBlockObjectCacheFromHook(array $params): void
    {
        $object = $params['object'] ?? null;
        $blockId = is_object($object) && isset($object->id) ? (int) $object->id : null;
        $shopId = is_object($object) && isset($object->id_shop) ? (int) $object->id_shop : (int) $this->context->shop->id;
        $hookId = is_object($object) && isset($object->id_hook) ? (int) $object->id_hook : 0;

        EverBlockClass::clearCache($blockId, $shopId, Language::getLanguages(false), $hookId > 0 ? [$hookId] : []);
    }

    public function hookActionObjectEverBlockFlagsDeleteAfter($params)
    {
        $cachePattern = $this->name . 'EverblockFlagsClass_getByIdProduct_';
        EverblockCache::cacheDropByPattern($cachePattern);
        EverblockCache::cacheDropByPattern('everblockFlags_');
        $cachePattern = 'EverBlockFlags_getBlocks_';
        EverblockCache::cacheDropByPattern($cachePattern);
        $cacheId = $this->name . 'NeedProductFlagsHook_' . (int) $this->context->shop->id;
        EverblockCache::cacheDrop($cacheId);
        $this->updateProductFlagsHook();
    }

    public function hookActionObjectEverBlockFlagsUpdateAfter($params)
    {
        $cachePattern = $this->name . 'EverblockFlagsClass_getByIdProduct_';
        EverblockCache::cacheDropByPattern($cachePattern);
        EverblockCache::cacheDropByPattern('everblockFlags_');
        $cacheId = $this->name . 'NeedProductFlagsHook_' . (int) $this->context->shop->id;
        EverblockCache::cacheDrop($cacheId);
        $this->updateProductFlagsHook();
    }

    /**
     * Tells whether the current request actually carries the fields of our
     * product panel (tabs, flags, modal).
     *
     * hookActionObjectProductUpdateAfter reads those fields with
     * Tools::getValue() and writes the result back unconditionally, so an
     * absent panel used to be indistinguishable from a panel submitted empty.
     */
    protected function hasSubmittedProductPanel(): bool
    {
        $keys = array_merge(array_keys($_POST), array_keys($_GET));
        foreach ($keys as $key) {
            $key = (string) $key;
            if (strncmp($key, 'everblock_', 10) === 0
                || strncmp($key, 'everflag_', 9) === 0
            ) {
                return true;
            }
            if (preg_match('/^\d+_ever(block|flag)_/', $key) === 1) {
                return true;
            }
        }

        return false;
    }

    public function hookActionObjectProductUpdateAfter($params)
    {
        if (php_sapi_name() == 'cli') {
            return;
        }
        $controllerTypes = ['admin', 'moduleadmin'];
        $context = Context::getContext();
        if (!is_object($context->controller) || !in_array($context->controller->controller_type ?? '', $controllerTypes, true)) {
            return;
        }
        // Never overwrite stored data when our own product panel was not submitted:
        // a bulk action, a quick edit, a stock update or a failed render of the
        // panel would otherwise blank every tab and flag.
        if (!$this->hasSubmittedProductPanel()) {
            return;
        }
        try {
            // Traitement des tabs
            $tabsNumber = (int) Configuration::get('EVERPS_TAB_NB');
            if ($tabsNumber < 1) {
                $tabsNumber = 1;
                Configuration::updateValue('EVERPS_TAB_NB', 1);
            }
            $tabsRange = range(1, $tabsNumber);
            foreach ($tabsRange as $tab) {
                $everpstabs = EverblockTabsClass::getByIdProductIdTab(
                    (int) $params['object']->id,
                    (int) $context->shop->id,
                    (int) $tab
                );
                foreach (Language::getLanguages(true) as $language) {
                    $tabTitle = Tools::getValue((int) $tab . '_everblock_title_' . $language['id_lang']);
                    if ($tabTitle && !Validate::isCleanHtml($tabTitle)) {
                        // HTML refusé : la langue garde sa valeur précédente, l'employé est prévenu.
                        $this->reportProductPanelError($this->l('Title is not valid'));
                        continue;
                    } else {
                        $everpstabs->title[$language['id_lang']] = $tabTitle;
                    }

                    $tabContent = Tools::getValue((int) $tab . '_everblock_content_' . $language['id_lang']);
                    if ($tabContent && !Validate::isCleanHtml($tabContent)) {
                        // HTML refusé : la langue garde sa valeur précédente, l'employé est prévenu.
                        $this->reportProductPanelError($this->l('Content is not valid'));
                        continue;
                    } else {
                        $everpstabs->content[$language['id_lang']] = $tabContent;
                    }
                }
                $everpstabs->id_tab = (int) $tab;
                $everpstabs->id_product = (int) $params['object']->id;
                $everpstabs->id_shop = (int) $context->shop->id;
                // Emplacement vide : aucune ligne (supprimée si elle existait).
                if (EverblockTools::isEmptyLocalized([$everpstabs->title, $everpstabs->content])) {
                    $everpstabs->delete();
                } else {
                    $everpstabs->save();
                }
            }

            // Traitement des flags
            $flagsNumber = (int) Configuration::get('EVERPS_FLAG_NB');
            if ($flagsNumber < 1) {
                $flagsNumber = 1;
                Configuration::updateValue('EVERPS_FLAG_NB', 1);
            }
            $flagsRange = range(1, $flagsNumber);
            foreach ($flagsRange as $flag) {
                $everpsflags = EverblockFlagsClass::getByIdProductIdFlag(
                    (int) $params['object']->id,
                    (int) $context->shop->id,
                    (int) $flag
                );
                foreach (Language::getLanguages(true) as $language) {
                    $flagTitle = Tools::getValue((int) $flag . '_everflag_title_' . $language['id_lang']);
                    if ($flagTitle && !Validate::isCleanHtml($flagTitle)) {
                        // HTML refusé : la langue garde sa valeur précédente, l'employé est prévenu.
                        $this->reportProductPanelError($this->l('Title is not valid'));
                        continue;
                    } else {
                        $everpsflags->title[$language['id_lang']] = $flagTitle;
                    }

                    $flagContent = Tools::getValue((int) $flag . '_everflag_content_' . $language['id_lang']);
                    if ($flagContent && !Validate::isCleanHtml($flagContent)) {
                        // HTML refusé : la langue garde sa valeur précédente, l'employé est prévenu.
                        $this->reportProductPanelError($this->l('Content is not valid'));
                        continue;
                    } else {
                        $everpsflags->content[$language['id_lang']] = $flagContent;
                    }
                }
                $everpsflags->id_flag = (int) $flag;
                $everpsflags->id_product = (int) $params['object']->id;
                $everpsflags->id_shop = (int) $context->shop->id;
                if (EverblockTools::isEmptyLocalized([$everpsflags->title, $everpsflags->content])) {
                    $everpsflags->delete();
                } else {
                    $everpsflags->save();
                }
            }

            EverblockCache::cacheDropByPattern('everblockFlags_');

            // Modal management
            $modal = EverblockModal::getByProductId(
                (int) $params['object']->id,
                (int) $context->shop->id
            );
            if (!is_array($modal->content)) {
                $modal->content = [];
            }
            if (!is_array($modal->button_label)) {
                $modal->button_label = [];
            }
            foreach (Language::getLanguages(true) as $language) {
                $content = Tools::getValue('everblock_modal_content_' . $language['id_lang']);
                if ($content && !Validate::isCleanHtml($content)) {
                    // HTML refusé : la langue garde sa valeur précédente, l'employé est prévenu.
                    $this->reportProductPanelError($this->l('Content is not valid'));
                    continue;
                }
                $modal->content[$language['id_lang']] = $content;

                $buttonLabel = Tools::getValue('everblock_modal_button_label_' . $language['id_lang']);
                if ($buttonLabel && !Validate::isCleanHtml($buttonLabel)) {
                    // HTML refusé : la langue garde sa valeur précédente, l'employé est prévenu.
                    $this->reportProductPanelError($this->l('Button label is not valid'));
                    continue;
                }
                $modal->button_label[$language['id_lang']] = $buttonLabel;
            }
            if (Tools::getValue('everblock_modal_file_delete')) {
                if (!empty($modal->file)) {
                    $oldFile = _PS_IMG_DIR_ . 'cms/' . $modal->file;
                    if (file_exists($oldFile)) {
                        @unlink($oldFile);
                    }
                    $modal->file = '';
                }
            }
            if (Tools::getValue('everblock_modal_button_file_delete')) {
                if (!empty($modal->button_file)) {
                    $oldFile = _PS_IMG_DIR_ . 'cms/' . $modal->button_file;
                    if (file_exists($oldFile)) {
                        @unlink($oldFile);
                        $this->cleanupModalDirectory(dirname($oldFile));
                    }
                    $modal->button_file = '';
                }
            }
            $modalFilePayload = Tools::getValue('everblock_modal_file_payload');
            $modalFileOriginalName = Tools::getValue('everblock_modal_file_name');
            if (!empty($modalFilePayload) && !empty($modalFileOriginalName)) {
                $storedFile = $this->storeModalFilePayload(
                    (int) $params['object']->id,
                    (string) $modalFilePayload,
                    (string) $modalFileOriginalName
                );
                if ($storedFile !== null) {
                    $this->deleteModalFile($modal->file, $storedFile);
                    $modal->file = $storedFile;
                }
            } elseif (isset($_FILES['everblock_modal_file']) && is_uploaded_file($_FILES['everblock_modal_file']['tmp_name'])) {
                $storedFile = $this->storeModalFile(
                    (int) $params['object']->id,
                    $_FILES['everblock_modal_file']['tmp_name'],
                    $_FILES['everblock_modal_file']['name'],
                    true
                );
                if ($storedFile !== null) {
                    $this->deleteModalFile($modal->file, $storedFile);
                    $modal->file = $storedFile;
                }
            }
            $buttonFilePayload = Tools::getValue('everblock_modal_button_file_payload');
            $buttonFileOriginalName = Tools::getValue('everblock_modal_button_file_name');
            if (!empty($buttonFilePayload) && !empty($buttonFileOriginalName)) {
                $storedFile = $this->storeModalFilePayload(
                    (int) $params['object']->id,
                    (string) $buttonFilePayload,
                    (string) $buttonFileOriginalName
                );
                if ($storedFile !== null) {
                    $this->deleteModalFile($modal->button_file, $storedFile);
                    $modal->button_file = $storedFile;
                }
            } elseif (isset($_FILES['everblock_modal_button_file']) && is_uploaded_file($_FILES['everblock_modal_button_file']['tmp_name'])) {
                $storedFile = $this->storeModalFile(
                    (int) $params['object']->id,
                    $_FILES['everblock_modal_button_file']['tmp_name'],
                    $_FILES['everblock_modal_button_file']['name'],
                    true
                );
                if ($storedFile !== null) {
                    $this->deleteModalFile($modal->button_file, $storedFile);
                    $modal->button_file = $storedFile;
                }
            }
            $modal->id_product = (int) $params['object']->id;
            $modal->id_shop = (int) $context->shop->id;
            $modal->save();
        } catch (Exception $e) {
            PrestaShopLogger::addLog($this->name . ' | ' . $e->getMessage());
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $e->getMessage()
            );
        }
    }

    /**
     * Erreur du panneau Ever Block de la fiche produit : message flash dans le BO (fiche Symfony),
     * journal sinon. Ne coupe jamais l'enregistrement du produit.
     */
    protected function reportProductPanelError(string $message): void
    {
        $message = $this->l('Ever Block') . ' : ' . $message . ' ' . $this->l('The previous value has been kept.');
        PrestaShopLogger::addLog($this->name . ' | ' . $message, 2);
        try {
            $container = \PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance();
            $session = $container ? $container->get('request_stack')->getSession() : null;
            if ($session && method_exists($session, 'getFlashBag')) {
                $session->getFlashBag()->add('error', $message);
            }
        } catch (\Throwable $e) {
            // pas de session (CLI, webservice) : le journal suffit
        }
    }

    public function hookActionObjectProductAddAfter($params)
    {
        $this->hookActionObjectProductUpdateAfter($params);
    }

    /**
     * Produit supprimé : ses onglets, flags et modale disparaissent dans toutes les boutiques, avec
     * les fichiers de la modale. Quelle que soit l'origine de la suppression (BO, import,
     * webservice, console, MCP) : ces données ne servent plus à rien sans le produit.
     */
    public function hookActionObjectProductDeleteAfter($params)
    {
        $productId = isset($params['object']) && is_object($params['object']) ? (int) $params['object']->id : 0;
        if ($productId <= 0) {
            return;
        }

        try {
            $db = Db::getInstance();
            foreach ([
                ['everblock_tabs', 'id_everblock_tabs'],
                ['everblock_flags', 'id_everblock_flags'],
                ['everblock_modal', 'id_everblock_modal'],
            ] as [$table, $key]) {
                $rows = $db->executeS(
                    'SELECT * FROM `' . _DB_PREFIX_ . $table . '` WHERE `id_product` = ' . $productId
                ) ?: [];
                if ($rows === []) {
                    continue;
                }
                $ids = array_map(static fn (array $row): int => (int) $row[$key], $rows);
                $db->delete($table . '_lang', '`' . $key . '` IN (' . implode(',', $ids) . ')');
                $db->delete($table, '`' . $key . '` IN (' . implode(',', $ids) . ')');

                if ($table === 'everblock_modal') {
                    foreach ($rows as $row) {
                        $this->deleteModalFile($row['file'] ?? '');
                        $this->deleteModalFile($row['button_file'] ?? '');
                    }
                    $this->cleanupModalDirectory(_PS_IMG_DIR_ . 'cms/everblockmodal/' . $productId);
                }
            }

            EverblockCache::cacheDropByPattern($this->name . 'EverblockFlagsClass_getByIdProduct_');
        } catch (Exception $e) {
            PrestaShopLogger::addLog($this->name . ' | product ' . $productId . ' cleanup: ' . $e->getMessage(), 2);
        }
    }

    public function hookActionProductFlagsModifier($params)
    {
        try {
            $productId = (int) $params['product']['id_product'];
            $shopId = (int) Context::getContext()->shop->id;
            $languageId = (int) Context::getContext()->language->id;
            // Flags du produit : une requête par listing pour savoir quels produits en ont, puis
            // une requête jointe pour ceux-là seulement (tout est en cache persistant).
            foreach ($this->getProductFlagRows($productId, $shopId, $languageId) as $row) {
                $params['flags']['custom-flag-' . (int) $row['id_flag']] = [
                    'type' => 'custom-flag ' . (int) $row['id_flag'],
                    'label' => strip_tags((string) $row['content']),
                    'module' => $this->name,
                ];
            }
            // Product features as flags
            $bannedFeatures = $this->getFeaturesAsFlags();
            $features = !empty($bannedFeatures) ? $this->getFeatures($productId) : [];
            if (!empty($features)) {
                foreach ($features as $feature) {
                    if (in_array($feature['id_feature'], $bannedFeatures)) {
                        $params['flags'][] = array(
                            'type' => 'ever_feature_flag_' . $feature['id_feature'],
                            'label' => $feature['value'],
                            'module' => $this->name,
                            'style' => 'style="background-color:' . Configuration::get('EVERPS_FEATURE_COLOR_' . $feature['id_feature']) . ';color:#fff;"'
                        );
                    }
                }
            }
            if (Configuration::get('EVERBLOCK_SOLDOUT_FLAG')) {
                $qty = StockAvailable::getQuantityAvailableByProduct($productId, 0, $shopId);
                $allowOos = StockAvailable::outOfStock($productId, $shopId);
                if ($allowOos == 2) {
                    $allowOos = (int) Configuration::get('PS_ORDER_OUT_OF_STOCK');
                }
                if ($qty <= 0 && !$allowOos) {
                    $params['flags']['everblock_soldout'] = [
                        'type' => 'out_of_stock',
                        'label' => $this->l('Sold out'),
                        'module' => $this->name,
                    ];
                }
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Error on hookActionProductFlagsModifier : ' . $e->getMessage());
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $e->getMessage()
            );
            return false;
        }
    }

    /**
     * Flags renseignés (titre et contenu) d'un produit, en lignes simples.
     *
     * @return list<array{id_flag: int|string, content: string}>
     */
    protected function getProductFlagRows(int $productId, int $shopId, int $langId): array
    {
        $listKey = 'everblockFlags_products_' . $shopId . '_' . $langId;
        if (!EverblockCache::isCacheStored($listKey)) {
            $ids = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS(
                'SELECT DISTINCT f.id_product FROM `' . _DB_PREFIX_ . 'everblock_flags` f
                 INNER JOIN `' . _DB_PREFIX_ . 'everblock_flags_lang` fl
                    ON fl.id_everblock_flags = f.id_everblock_flags AND fl.id_lang = ' . $langId . '
                 WHERE f.id_shop = ' . $shopId . ' AND fl.title <> "" AND fl.content <> ""'
            ) ?: [];
            EverblockCache::cacheStore($listKey, array_fill_keys(array_map(static fn (array $r): int => (int) $r['id_product'], $ids), 1));
        }
        $withFlags = (array) EverblockCache::cacheRetrieve($listKey);
        if (!isset($withFlags[$productId])) {
            return [];
        }

        $key = 'everblockFlags_product_' . $productId . '_' . $shopId . '_' . $langId;
        if (!EverblockCache::isCacheStored($key)) {
            $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS(
                'SELECT f.id_flag, fl.content FROM `' . _DB_PREFIX_ . 'everblock_flags` f
                 INNER JOIN `' . _DB_PREFIX_ . 'everblock_flags_lang` fl
                    ON fl.id_everblock_flags = f.id_everblock_flags AND fl.id_lang = ' . $langId . '
                 WHERE f.id_product = ' . $productId . ' AND f.id_shop = ' . $shopId . '
                    AND fl.title <> "" AND fl.content <> ""
                 ORDER BY f.id_flag'
            ) ?: [];
            EverblockCache::cacheStore($key, array_values($rows));
        }

        return (array) EverblockCache::cacheRetrieve($key);
    }

    protected function getFeatures($productId)
    {
        $cacheId = $this->name . '_getFeatures_' . (int) $productId;
        if (!EverblockCache::isCacheStored($cacheId)) {
            $sql = 'SELECT fp.id_feature, fv.value
                    FROM ' . _DB_PREFIX_ . 'feature_product fp
                    JOIN ' . _DB_PREFIX_ . 'feature_value_lang fv ON fp.id_feature_value = fv.id_feature_value
                    WHERE fp.id_product = ' . (int) $productId . '
                    AND fv.id_lang = ' . (int) $this->context->language->id;
            $result = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql);
            EverblockCache::cacheStore($cacheId, $result);
            return $result;
        }
        return EverblockCache::cacheRetrieve($cacheId);
    }

    protected function getFeaturesAsFlags()
    {
        $cacheId = $this->name . '_getFeaturesAsFlags_' . (int) $this->context->shop->id;
        if (!EverblockCache::isCacheStored($cacheId)) {
            $bannedFeatures = Configuration::get('EVERPS_FEATURES_AS_FLAGS');
            if (!$bannedFeatures) {
                $bannedFeatures = [];
            } else {
                $bannedFeatures = json_decode($bannedFeatures);
            }
            EverblockCache::cacheStore($cacheId, $bannedFeatures);
            return $bannedFeatures;
        }
        return EverblockCache::cacheRetrieve($cacheId);
    }

    public function hookDisplayProductExtraContent($params)
    {
        $context = Context::getContext();
        $tab = [];
        $product = new Product(
            (int) $params['product']->id,
            false,
            (int) $context->language->id,
            (int) $context->shop->id
        );
        // Specific product tab
        $everpstabs = EverblockTabsClass::getByIdProduct(
            (int) $product->id,
            (int) $context->shop->id,
            (int) $context->language->id
        );
        foreach ($everpstabs as $everpstab) {
            if (Validate::isLoadedObject($everpstab)) {
                $title = $everpstab->title;
                $content = $this->renderQcdBuilderTargetField(
                    'everblock_product_tab',
                    (int) $product->id,
                    'tab_' . (int) $everpstab->id_tab . '_content',
                    (string) $everpstab->content,
                    (int) $context->shop->id,
                    (int) $context->language->id
                );
                if (!empty($title) || !empty($content)) {
                    $tab[] = (new PrestaShop\PrestaShop\Core\Product\ProductExtraContent())
                        ->setTitle($title)
                        ->setContent($content);
                }
            }
        }
        // Global tab
        $titleLangs = $this->getConfigInMultipleLangs('EVER_TAB_TITLE');
        $title = $titleLangs[
            (int) $context->language->id
        ];
        $contentLangs = $this->getConfigInMultipleLangs('EVER_TAB_CONTENT');
        $content = $contentLangs[
            (int) $context->language->id
        ];
        $content = $this->renderQcdBuilderTargetField(
            'everblock_global_tab',
            (int) $context->shop->id,
            'content',
            (string) $content,
            (int) $context->shop->id,
            (int) $context->language->id
        );
        if (!empty($title) && !empty($content)) {
            $tab[] = (new PrestaShop\PrestaShop\Core\Product\ProductExtraContent())
                ->setTitle($title)
                ->setContent($content);
        }

        if (count($tab) > 0) {
            return $tab;
        }
        return false;
    }

    public function hookDisplayAdminCustomers($params)
    {
        if (isset($params['id_customer']) && $params['id_customer']) {
            $customerId = (int) $params['id_customer'];
        } else {
            $order = new Order((int) $params['id_order']);
            $customerId = (int) $order->id_customer;
        }
        $customer = new Customer(
            $customerId
        );
        if (!Validate::isLoadedObject($customer)) {
            return '';
        }

        // Building the link must never be able to blank the whole panel: a hardening feature that
        // breaks a back office page is worse than the hardening is worth. Any failure is logged
        // and the card is rendered without its login button instead.
        $loginLink = $this->getEverloginBackOfficeUrl($customer, 'AdminCustomers');

        return $this->renderAdminTwig('customer_connect.html.twig', [
            'login_customer' => $customer,
            'lastname' => $customer->lastname,
            'firstname' => $customer->firstname,
            'login_link' => $loginLink,
            $this->name . '_dir' => $this->_path . 'views/img/',
            'base_uri' => __PS_BASE_URI__,
        ]);
    }

    /**
     * Back office URL that mints a fresh "log in as this customer" link and redirects to it.
     *
     * The button points at admin_everblock_customer_login rather than at the front office URL, so
     * the signed token is created when the employee clicks: nothing expirable sits in the back
     * office HTML, and no token is generated for a button nobody presses.
     */
    protected function getEverloginBackOfficeUrl(Customer $customer, string $legacyController): string
    {
        // Two routes for one action: each is declared on the legacy controller of the page holding
        // the button, so the native ACL of that page is what gates it.
        $route = $legacyController === 'AdminOrders'
            ? 'admin_everblock_order_customer_login'
            : 'admin_everblock_customer_login';

        try {
            // Same call as Twig's path(): the router service, with an absolute PATH. This is the
            // generator the native grid row actions use, and the only one observed to include the
            // admin directory. Link::getAdminLink() asks for an ABSOLUTE_URL and produced a URL
            // without it, which sent the click to the front office.
            $container = SymfonyContainer::getInstance();
            if ($container !== null) {
                $url = (string) $container->get('router')->generate(
                    $route,
                    ['customerId' => (int) $customer->id]
                );

                if ($url !== '') {
                    return $url;
                }
            }

            $link = new Link();

            return (string) $link->getAdminLink(
                $legacyController,
                true,
                [
                    'route' => $route,
                    'customerId' => (int) $customer->id,
                ]
            );
        } catch (Throwable $exception) {
            PrestaShopLogger::addLog(
                $this->name . ' | unable to build the everlogin link for customer #'
                . (int) $customer->id . ': ' . $exception->getMessage(),
                3
            );

            return '';
        }
    }

    /**
     * Signed, short lived and employee scoped parameters of a "log in as this customer" link.
     *
     * @return array<string, int|string>
     */
    protected function getEverloginLinkParameters(Customer $customer): array
    {
        $employeeId = 0;
        if (isset($this->context->employee) && $this->context->employee) {
            $employeeId = (int) $this->context->employee->id;
        }

        // No ever_id_cart: controllers/front/everlogin.php never reads it, and computing it
        // costs a Cart::lastNoneOrderedCart() query on every render.
        return EverblockCustomerLoginToken::buildLinkParameters(
            (int) $customer->id,
            $employeeId
        );
    }

    /**
     * Front office URL that logs the current employee in as the given customer.
     *
     * Public so the back office controller can build a fresh link when the employee clicks the
     * "Log in as this customer" action of the Customers grid.
     */
    public function getEverloginUrl(Customer $customer): string
    {
        $link = new Link();

        return (string) $link->getModuleLink(
            $this->name,
            'everlogin',
            $this->getEverloginLinkParameters($customer)
        );
    }

    /**
     * Adds a "Log in as this customer" row action to the Customers grid.
     *
     * The action points at a back office route rather than at the front office URL: the signed
     * token is then minted when the employee clicks, so it never sits in the grid HTML of every
     * row (and no token is generated for rows nobody clicks).
     *
     * @param array<string, mixed> $params
     */
    public function hookActionCustomerGridDefinitionModifier(array $params)
    {
        $this->addEverloginRowAction($params, 'admin_everblock_customer_login');
    }

    /**
     * Adds the same "Log in as this customer" row action to the Orders grid.
     *
     * The route is declared on AdminOrders, so an employee holding the Orders permission can use
     * it exactly like the "Connect to customer account" button of the order page. The order grid
     * rows carry id_customer, which is the parameter the route expects.
     *
     * @param array<string, mixed> $params
     */
    public function hookActionOrderGridDefinitionModifier(array $params)
    {
        $this->addEverloginRowAction($params, 'admin_everblock_order_customer_login');
    }

    /**
     * Shared implementation of the "Log in as this customer" grid row action.
     *
     * @param array<string, mixed> $params
     */
    protected function addEverloginRowAction(array $params, string $route): void
    {
        if (!isset($params['definition'])) {
            return;
        }

        $definition = $params['definition'];
        if (!method_exists($definition, 'getColumns') || !class_exists(LinkRowAction::class)) {
            return;
        }

        try {
            foreach ($definition->getColumns() as $column) {
                if ($column->getId() !== 'actions') {
                    continue;
                }

                $options = $column->getOptions();
                if (!isset($options['actions']) || !is_object($options['actions'])) {
                    continue;
                }

                $options['actions']->add(
                    (new LinkRowAction('everblock_customer_login'))
                        ->setName($this->l('Log in as this customer'))
                        ->setIcon('login')
                        ->setOptions([
                            'route' => $route,
                            'route_param_name' => 'customerId',
                            'route_param_field' => 'id_customer',
                            'target' => '_blank',
                        ])
                );

                break;
            }
        } catch (Throwable $exception) {
            // Never break a back office grid because of an extra row action.
            PrestaShopLogger::addLog(
                $this->name . ' | unable to add the everlogin row action (' . $route . '): '
                . $exception->getMessage(),
                3
            );
        }
    }

    /**
     * Add buttons to main buttons bar
     */
    public function hookActionGetAdminOrderButtons(array $params)
    {
        $order = new Order(
            (int) $params['id_order']
        );
        if (Validate::isLoadedObject($order)) {
            $customer = new Customer((int) $order->id_customer);
            if (!Validate::isLoadedObject($customer)) {
                return;
            }
            // Same rule as hookDisplayAdminCustomers: never break the order page because the
            // link could not be built, and mint the signed token only when the button is clicked.
            $connectLink = $this->getEverloginBackOfficeUrl($customer, 'AdminOrders');
            if ($connectLink === '') {
                return;
            }
            if (version_compare(_PS_VERSION_, '8.0', '<')) {
                /** @var PrestaShopBundle\Controller\Admin\Sell\Order\ActionsBarButtonsCollection $bar */
                $bar = $params['actions_bar_buttons_collection'];
                $bar->add(
                    new PrestaShopBundle\Controller\Admin\Sell\Order\ActionsBarButton(
                        'btn-info',
                        ['href' => $connectLink, 'target' => '_blank'],
                        $this->l('Connect to customer account')
                    )
                );
            } else {
                /** @var PrestaShop\PrestaShop\Core\Action\ActionsBarButtonsCollection $bar */
                $bar = $params['actions_bar_buttons_collection'];
                $bar->add(
                    new PrestaShop\PrestaShop\Core\Action\ActionsBarButton(
                        'btn-info',
                        ['href' => $connectLink, 'target' => '_blank'],
                        $this->l('Connect to customer account')
                    )
                );
            }
        }
    }

    public function hookActionCustomerLogoutBefore($params)
    {
        if ($this->context->cookie->__isset('everlogin')) {
            $this->context->cookie->__unset('everlogin');
        }
    }

    public function everHook($method, $args)
    {
        $position = isset($args[0]['position']) ? (int) $args[0]['position'] : null;
        $context = Context::getContext();
        $id_hook = (int) Hook::getIdByName(lcfirst(str_replace('hook', '', $method)));
        $hookName = lcfirst(str_replace('hook', '', $method));
        $idObj = 0;
        if (Tools::getValue('id_product')) {
            $idObj = (int) Tools::getValue('id_product');
        }
        if (Tools::getValue('id_category')) {
            $idObj = (int) Tools::getValue('id_category');
        }
        if (Tools::getValue('id_manufacturer')) {
            $idObj = (int) Tools::getValue('id_manufacturer');
        }
        if (Tools::getValue('id_supplier')) {
            $idObj = (int) Tools::getValue('id_supplier');
        }
        if (Tools::getValue('id_cms')) {
            $idObj = (int) Tools::getValue('id_cms');
        }
        $everblock = EverblockClass::getBlocks(
            (int) $id_hook,
            (int) $context->language->id,
            (int) $context->shop->id
        );
        $isPreview = isset($args[0]['everblock_preview']) && (bool) $args[0]['everblock_preview'];
        if ($isPreview && ($args[0]['everblock_preview_block'] ?? null) instanceof EverBlockClass) {
            // Preview of a draft or of an old revision: that state replaces the stored row.
            $everblock = $this->withPreviewedBlock(
                (array) $everblock,
                $args[0]['everblock_preview_block'],
                (int) $id_hook,
                (int) $context->language->id
            );
        }
        $isBypassed = in_array($method, $this->bypassedControllers, true);
        // Shared with controllers/front/modal.php so both apply the very same rule.
        $customerGroups = EverBlockClass::resolveCustomerGroups($context);
        $currentBlock = [];
        $visibleBlocks = [];
        $visibleCacheIds = [];

        foreach ($everblock as $block) {
            if ((bool) $block['modal'] === true
                && (bool) EverblockTools::isBot() === true
            ) {
                continue;
            }
            if (Validate::isInt($position) && (int) $block['position'] != (int) $position) {
                continue;
            }
            // Check device
            if ((int) $block['device'] > 0
                && (int) $context->getDevice() != (int) $block['device']
            ) {
                continue;
            }
            if ((bool) $block['only_home'] === true
                && Tools::getValue('controller') != 'index'
            ) {
                continue;
            }
            // Only category management
            if ((bool) $block['only_category'] === true
                && Tools::getValue('controller') != 'category'
            ) {
                continue;
            }
            // Only manufacturer management
            if ((bool) $block['only_manufacturer'] === true
                && Tools::getValue('controller') != 'manufacturer'
            ) {
                continue;
            }
            // Only supplier management
            if ((bool) $block['only_supplier'] === true
                && Tools::getValue('controller') != 'supplier'
            ) {
                continue;
            }
            // Only CMS category management
            if ((bool) $block['only_cms_category'] === true
                && !Tools::getValue('id_cms_category')
            ) {
                continue;
            }
            $continue = false;
            // Only category pages
            if ((bool) $block['only_category'] === true
                && Tools::getValue('controller') === 'category'
            ) {
                $categories = json_decode($block['categories']);
                $continue = !is_array($categories) || !in_array((int) Tools::getValue('id_category'), $categories);
            }
            // Only manufacturer pages
            if ((bool) $block['only_manufacturer'] === true
                && Tools::getValue('controller') === 'manufacturer'
            ) {
                $manufacturers = json_decode($block['manufacturers']);
                $continue = !is_array($manufacturers) || !in_array((int) Tools::getValue('id_manufacturer'), $manufacturers);
            }
            // Only supplier pages
            if ((bool) $block['only_supplier'] === true
                && Tools::getValue('controller') === 'supplier'
            ) {
                $suppliers = json_decode($block['suppliers']);
                $continue = !is_array($suppliers) || !in_array((int) Tools::getValue('id_supplier'), $suppliers);
            }
            // Only CMS category pages
            if ((bool) $block['only_cms_category'] === true
                && Tools::getValue('controller') === 'cms'
                && Tools::getValue('id_cms_category')
            ) {
                $cms_categories = json_decode($block['cms_categories']);
                $continue = !is_array($cms_categories) || !in_array((int) Tools::getValue('id_cms_category'), $cms_categories);
            }
            // Only products pages with specific category
            if (
                Tools::getValue('id_product')
                && Tools::getValue('controller') === 'product'
                && (bool) $block['only_category_product'] === true
            ) {
                $product = new Product((int) Tools::getValue('id_product'));
                $categories = json_decode($block['categories']);
                $defaultCategory = (int) $product->id_category_default;
                if ($categories && is_array($categories)) {
                    $continue = !in_array($defaultCategory, $categories);
                }
            }
            if ((bool) $continue === true) {
                continue;
            }
            // Date start and date end management, shared with controllers/front/modal.php
            if (!EverBlockClass::isWithinPublicationDates(
                $block['date_start'] ?? null,
                $block['date_end'] ?? null
            )) {
                continue;
            }
            // Customer group restriction, shared with controllers/front/modal.php
            if (!EverBlockClass::isAllowedForGroups($block['groups'] ?? null, $customerGroups)) {
                continue;
            }

            $visibleBlocks[] = $block;
            $visibleCacheIds[] = $this->buildBlockRenderCacheId($block, $method, $hookName, $context, $idObj, $position);
        }

        if (!$isPreview && !empty($visibleCacheIds)) {
            $cachedHtml = '';
            $allBlocksCached = true;
            foreach ($visibleCacheIds as $cacheId) {
                if (!EverblockCache::isCacheStored($cacheId)) {
                    $allBlocksCached = false;
                    break;
                }
                $cachedHtml .= (string) EverblockCache::cacheRetrieve($cacheId);
            }

            if ($allBlocksCached) {
                return $cachedHtml;
            }
        }

        foreach ($visibleBlocks as $index => $block) {
            if ((bool) $block['obfuscate_link'] === true) {
                $block['content'] = EverblockTools::obfuscateText(
                    $block['content']
                );
            }
            if ((bool) $block['lazyload'] === true) {
                $block['content'] = EverblockTools::addLazyLoadToImages(
                    $block['content']
                );
            }
            if ($isBypassed) {
                $block['content'] = strip_tags($block['content']);
            }
            $block['content'] = $this->renderQcdBuilderTargetField(
                'everblock',
                (int) $block['id_everblock'],
                'content',
                (string) $block['content'],
                (int) $context->shop->id,
                (int) $context->language->id
            );
            $currentBlock[] = [
                'block' => $block,
                '_everblock_cache_id' => $visibleCacheIds[$index] ?? null,
            ];
        }

        Hook::exec(
            'actionRenderBlockBefore',
            [
                'everhook' => trim($method),
                $this->name => &$currentBlock,
                'args' => $args,
            ]
        );

        return $this->renderCachedBlockItems($currentBlock, $method, $hookName, $args, $context, $idObj, $position, $isPreview, $isBypassed);
    }

    /**
     * @param array<int, array<string, mixed>> $rows blocks of the hook, as returned by EverBlockClass::getBlocks()
     *
     * @return array<int, array<string, mixed>>
     */
    private function withPreviewedBlock(array $rows, EverBlockClass $previewed, int $idHook, int $idLang): array
    {
        $previewedId = (int) ($previewed->id_everblock ?? $previewed->id);
        $rows = array_values(array_filter($rows, static function ($row) use ($previewedId) {
            return (int) ($row['id_everblock'] ?? 0) !== $previewedId;
        }));
        if ((int) $previewed->id_hook === $idHook) {
            $rows[] = $previewed->toRenderRow($idLang);
            usort($rows, static function ($a, $b) {
                return (int) $a['position'] <=> (int) $b['position'];
            });
        }

        return $rows;
    }

    private function renderCachedBlockItems(array $items, string $method, string $hookName, array $args, Context $context, int $idObj, ?int $position, bool $isPreview, bool $isBypassed): string
    {
        $html = '';
        foreach ($items as $item) {
            if (!isset($item['block'])) {
                continue;
            }
            if (!is_array($item['block'])) {
                $html .= $this->renderBlockItems([$item], $method, $args, $isBypassed);
                continue;
            }

            $cacheId = isset($item['_everblock_cache_id']) && is_string($item['_everblock_cache_id'])
                ? $item['_everblock_cache_id']
                : $this->buildBlockRenderCacheId($item['block'], $method, $hookName, $context, $idObj, $position);
            if ($isPreview || !EverblockCache::isCacheStored($cacheId)) {
                $rendered = $this->renderBlockItems([$item], $method, $args, $isBypassed);
                if (!$isPreview) {
                    EverblockCache::cacheStore($cacheId, $rendered);
                }
                $html .= $rendered;
                continue;
            }

            $html .= (string) EverblockCache::cacheRetrieve($cacheId);
        }

        return $html;
    }

    private function renderBlockItems(array $items, string $method, array $args, bool $isBypassed): string
    {
        $this->context->smarty->assign([
            'everhook' => trim($method),
            $this->name => $items,
            'args' => $args,
            'is_bypassed' => $isBypassed,
        ]);

        return $this->display(__FILE__, $this->name . '.tpl');
    }

    private function buildBlockRenderCacheId(array $block, string $method, string $hookName, Context $context, int $idObj, ?int $position): string
    {
        $blockId = (int) ($block['id_everblock'] ?? 0);
        $fingerprintSource = json_encode($block);
        if (!is_string($fingerprintSource)) {
            $fingerprintSource = serialize($block);
        }

        return str_replace('|', '-', implode('-', [
            $this->name,
            'block',
            $blockId,
            'id_hook',
            (int) ($block['id_hook'] ?? 0),
            'version',
            EverblockCache::getObjectCacheVersion('block', $blockId),
            'controller',
            trim((string) Tools::getValue('controller')),
            'method',
            trim($method),
            'hookName',
            trim($hookName),
            'idObj',
            (int) $idObj,
            'idLang',
            (int) $context->language->id,
            'idShop',
            (int) $context->shop->id,
            'idCurrency',
            (int) $context->currency->id,
            'device',
            (int) $context->getDevice(),
            'position',
            $position === null ? 'all' : (int) $position,
            'hash',
            md5($fingerprintSource),
        ]));
    }

    public function hookDisplayHeader()
    {

        if (Tools::getValue('eac')
            && Validate::isInt(Tools::getValue('eac'))
        ) {
            EverblockTools::addToCartByUrl(
                $this->context,
                (int) Tools::getValue('id_product'),
                (int) Tools::getValue('id_product_attribute'),
                (int) Tools::getValue('qty')
            );
        }
        // Pas d'écriture du cookie « viewed » ici : un Set-Cookie sur chaque fiche produit gêne le
        // cache HTTP (Varnish). Les derniers produits vus relèvent d'un module dédié
        // (qcdviewedproducts, en AJAX) ; [recently_viewed] lit ce cookie s'il est alimenté.
        // Google Shopping hack
        $modelId = (int) Tools::getValue('model_id');
        if ($modelId) {
            $modelAttributeId = (int) Tools::getValue('model_attribute_id');

            $product = new Product($modelId, true, $this->context->language->id);
            if (Validate::isLoadedObject($product)) {
                $presentedProducts = EverblockTools::everPresentProducts(
                    [$product->id],
                    $this->context
                );
                $presentedProduct = reset($presentedProducts);

                // Injection de la bonne combinaison si précisée
                if (!empty($modelAttributeId) && isset($presentedProduct['combinations'])) {
                    foreach ($presentedProduct['combinations'] as $comb) {
                        if ((int) $comb['id_product_attribute'] === $modelAttributeId) {
                            $presentedProduct['id_product_attribute'] = $modelAttributeId;
                            $presentedProduct['combination'] = $comb;
                            // Important si tu veux forcer l'affichage correct de prix/image
                            $presentedProduct['price'] = $comb['price'];
                            $presentedProduct['price_amount'] = $comb['price_amount'];
                            if (!empty($comb['images'][0])) {
                                $presentedProduct['cover'] = $comb['images'][0]; // remplace l'image principale si nécessaire
                            }
                            break;
                        }
                    }
                }

                $this->context->smarty->assign('ever_model', $presentedProduct);
            }
        }

        $idShop = (int) $this->context->shop->id;
        if ((bool) EverblockCache::getModuleConfiguration('EVERBLOCK_LOAD_FRONT_CSS') === true) {
            $this->context->controller->registerStylesheet(
                'module-' . $this->name . '-css',
                'modules/' . $this->name . '/views/css/' . $this->name . '.css',
                ['media' => 'all', 'priority' => 200]
            );
        }
        $flagsCssFile = _PS_MODULE_DIR_ . $this->name . '/views/css/feature-flags-' . $idShop . '.css';
        if (file_exists($flagsCssFile) && filesize($flagsCssFile) > 0) {
            $this->context->controller->registerStylesheet(
                'module-' . $this->name . '-feature-flags-css',
                'modules/' . $this->name . '/views/css/feature-flags-' . $idShop . '.css',
                ['media' => 'all', 'priority' => 200]
            );
        }
        $soldoutCssFile = _PS_MODULE_DIR_ . $this->name . '/views/css/outofstock-flag-' . $idShop . '.css';
        if (file_exists($soldoutCssFile) && filesize($soldoutCssFile) > 0) {
            $this->context->controller->registerStylesheet(
                'module-' . $this->name . '-soldout-flag-css',
                'modules/' . $this->name . '/views/css/outofstock-flag-' . $idShop . '.css',
                ['media' => 'all', 'priority' => 200]
            );
        }
        $this->context->controller->registerJavascript(
            'module-' . $this->name . '-loader-js',
            'modules/' . $this->name . '/views/js/' . $this->name . '-loader.js',
            ['position' => 'bottom', 'priority' => 200, 'version' => $this->version]
        );
        if ((bool) EverblockCache::getModuleConfiguration('EVERBLOCK_USE_OBF') === true) {
            $this->context->controller->registerJavascript(
                'module-' . $this->name . '-obf-js',
                'modules/' . $this->name . '/views/js/' . $this->name . '-obfuscation.js',
                ['position' => 'bottom', 'priority' => 200]
            );
        }
        $compressedCss = _PS_MODULE_DIR_ . '/' . $this->name . '/views/css/custom-compressed' . $idShop . '.css';
        $customJs = _PS_MODULE_DIR_ . '/' . $this->name . '/views/js/custom' . $idShop . '.js';
        if (file_exists($compressedCss) && filesize($compressedCss) > 0) {
            $this->context->controller->registerStylesheet(
                'module-' . $this->name . '-custom-compressed-css',
                'modules/' . $this->name . '/views/css/custom-compressed' . $idShop . '.css',
                ['media' => 'all', 'priority' => 200]
            );
        }
        if (file_exists($customJs) && filesize($customJs) > 0) {
            $this->context->controller->registerJavascript(
                'module-' . $this->name . '-compressed-js',
                'modules/' . $this->name . '/views/js/custom' . $idShop . '.js',
                ['position' => 'bottom', 'priority' => 200]
            );
        }
        $externalJs = EverblockCache::getModuleConfiguration('EVERPSJS_LINKS');
        $jsLinksArray = [];
        if ($externalJs) {
            $jsLinksArray = explode("\n", $externalJs);
            foreach ($jsLinksArray as $key => $value) {
                $this->context->controller->registerJavascript(
                    'module-' . $this->name . '-custom-' . (int) $key . '-js',
                    $value,
                    ['server' => 'remote', 'position' => 'bottom', 'priority' => 200]
                );
            }
        }
        $externalCss = EverblockCache::getModuleConfiguration('EVERPSCSS_LINKS');
        $cssLinksArray = [];
        if ($externalCss) {
            $cssLinksArray = explode("\n", $externalCss);
            foreach ($cssLinksArray as $key => $value) {
                $this->context->controller->registerStylesheet(
                    'module-' . $this->name . '-custom-' . (int) $key . '-js',
                    $value,
                    ['server' => 'remote', 'media' => 'all', 'priority' => 200]
                );
            }
        }
        // Do not show GMAP api KEY on Everblock cache
        $apiKey = Configuration::get('EVERBLOCK_GMAP_KEY');
        if ($apiKey && Tools::getValue('controller') == 'cms') {
            $filename = 'store-locator-' . $idShop . '.js';
            $filePath = _PS_MODULE_DIR_ . $this->name . '/views/js/' . $filename;
            if (file_exists($filePath) && filesize($filePath) > 0) {
                $this->context->controller->registerJavascript(
                    'module-' . $this->name . '-custom-gmap-js',
                    'https://maps.googleapis.com/maps/api/js?key=' . $apiKey . '&libraries=places,geometry',
                    ['server' => 'remote', 'position' => 'bottom', 'priority' => 300, 'attributes' => 'defer']
                );
                $this->context->controller->registerJavascript(
                    'module-' . $this->name . '-shop-map-js',
                    'modules/' . $this->name . '/views/js/' . $filename,
                    ['server' => 'local', 'position' => 'bottom', 'priority' => 400, 'attributes' => 'defer']
                );
            }
        }
        $contactLink = base64_encode(
            $this->context->link->getModuleLink(
                $this->name,
                'contact'
            )
        );
        $modalLink = base64_encode(
            $this->context->link->getModuleLink(
                $this->name,
                'modal'
            )
        );
        $employeeLogged = false;
        if (isset($this->context->employee) && $this->context->employee) {
            if (method_exists($this->context->employee, 'isLoggedBack')) {
                $employeeLogged = (bool) $this->context->employee->isLoggedBack();
            }
            if (!$employeeLogged && (int) $this->context->employee->id > 0) {
                $employeeLogged = true;
            }
        }
        $this->context->smarty->assign('everblock_is_employee', $employeeLogged);

        Media::addJsDef([
            'evercontact_link' => $contactLink,
            'evermodal_link' => $modalLink,
            'everblock_token' => Tools::getToken(),
            'everblock_is_employee' => $employeeLogged,
            'everblock_js_base_url' => $this->_path . 'views/js/',
            'everblock_js_version' => $this->version,
        ]);
        $filePath = _PS_MODULE_DIR_ . $this->name . '/views/js/header-scripts-' . $this->context->shop->id . '.js';
        if (file_exists($filePath) && filesize($filePath) > 0) {
            return PHP_EOL . file_get_contents($filePath) . PHP_EOL;
        }
    }

    public function hookDisplayContentWrapperTop()
    {
        return $this->display(__FILE__, 'views/templates/hook/displayEverModel.tpl');
    }

    protected function compressCSSCode($css)
    {
        // Supprime les commentaires
        $css = preg_replace('!/\*[^*]*\*+([^/][^*]*\*+)*/!', '', $css);
        // Supprime les espaces inutiles
        $css = str_replace(["\r\n", "\r", "\n", "\t", '  ', '    ', '    '], '', $css);
        // Remplace les séparateurs de déclarations par des points-virgules
        $css = str_replace(';}', '}', $css);
        // Supprime les espaces inutiles entre les propriétés et les valeurs
        $css = preg_replace('/[\s]*:[\s]*(.*?)[\s]*;/', ':$1;', $css);
        return $css;
    }

    public function getConfigInMultipleLangs($key, $idShopGroup = null, $idShop = null): array
    {
        $resultsArray = [];
        foreach (Language::getIDs() as $idLang) {
            $resultsArray[$idLang] = Configuration::get($key, $idLang, $idShopGroup, $idShop);
        }
        return $resultsArray;
    }

    protected function secureModuleFolder()
    {
        $moduleName = $this->name;
        $moduleAuthor = $this->author;
        $indexContent = Tools::getDefaultIndexContent();
        // Utiliser le chemin du module actuel comme point de départ
        $moduleDir = $this->getLocalPath();
        // Fonction récursive pour ajouter le fichier index.php
        static::addIndexFileRecursively($moduleDir, $indexContent);
    }

    /**
     * Ajoute le fichier index.php récursivement dans tous les répertoires et sous-répertoires
     *
     * @param string $dir Le répertoire de départ
     * @param string $indexContent Le contenu à ajouter dans le fichier index.php
     */
    protected function addIndexFileRecursively($dir, $indexContent)
    {
        // Vérifier si le fichier index.php existe, sinon le créer
        $indexPath = $dir . '/index.php';
        if (!file_exists($indexPath)) {
            file_put_contents($indexPath, $indexContent);
        }
        // Parcourir le répertoire pour trouver des sous-répertoires et appliquer la fonction récursivement
        $files = new DirectoryIterator($dir);
        foreach ($files as $file) {
            if ($file->isDot()) {
                continue;
            }
            if ($file->isDir()) {
                $this->addIndexFileRecursively(
                    $file->getPathname(),
                    $indexContent
                );
            }
        }
    }

    protected function uploadTabsFile()
    {
        /* upload the file */
        if (isset($_FILES['TABS_FILE'])
            && isset($_FILES['TABS_FILE']['tmp_name'])
            && !empty($_FILES['TABS_FILE']['tmp_name'])
        ) {
            $filename = $_FILES['TABS_FILE']['name'];
            // Must really be an OOXML spreadsheet, not just a file named .xlsx.
            $ext = EverblockUploadGuard::resolveSafeExtension(
                (string) $_FILES['TABS_FILE']['tmp_name'],
                (string) $filename,
                EverblockUploadGuard::PROFILE_SPREADSHEET
            );
            if ($ext !== 'xlsx') {
                $this->postErrors[] = $this->l('Error : File is not valid.');
                return false;
            }
            if (!($tmp_name = tempnam(_PS_TMP_IMG_DIR_, 'PS'))
                || !move_uploaded_file($_FILES['TABS_FILE']['tmp_name'], $tmp_name)
            ) {
                return false;
            }

            copy($tmp_name, _PS_MODULE_DIR_ . $this->name . '/input/tabs.xlsx');
            $this->processTabsFile();
            $this->postSuccess[] = $this->l('File has been imported');
        }
    }

    protected function processTabsFile()
    {
        $tabsFile = _PS_MODULE_DIR_ . $this->name . '/input/tabs.xlsx';
        if (!file_exists($tabsFile)) {
            return;
        }
        $file = new ImportFile($tabsFile);
        $lines = $file->getLines();
        $headers = $file->getHeaders();
        foreach ($lines as $line) {
            $this->updateProductTabs($line);
        }
        unlink($tabsFile);
    }

    protected function updateProductTabs($line)
    {
        if (!isset($line['id_product'])
            || empty($line['id_product'])
        ) {
            $this->postErrors[] = $this->l('Missing id_product column');
            return;
        }
        $product = new Product(
            (int) $line['id_product']
        );
        if (!Validate::isLoadedObject($product)) {
            $this->postErrors[] = $this->l('Product not valid');
            return;
        }
        if (isset($line['id_shop'])
            && !empty($line['id_shop'])
        ) {
            $id_shop = $line['id_shop'];
        } else {
            $id_shop = (int) $this->context->shop->id;
        }
        if (!isset($line['id_tab'])
            || empty($line['id_tab'])
        ) {
            $this->postErrors[] = $this->l('Missing id_tab column');
            return;
        }
        try {
            $tab = EverblockTabsClass::getByIdProductIdTab(
                (int) $line['id_product'],
                (int) $id_shop,
                (int) $line['id_tab']
            );
            $tab->id_tab = (int) $line['id_tab'];
            $tab->id_product = (int) $line['id_product'];
            $tab->id_shop = (int) $id_shop;
            foreach (Language::getLanguages(false, $id_shop) as $lang) {
                $titleKey = 'title_' . $lang['iso_code'];
                $contentKey = 'content_' . $lang['iso_code'];
                // Vérifier et assigner le titre s'il existe et n'est pas vide
                if (isset($line[$titleKey]) && !empty($line[$titleKey])) {
                    $tab->title[(int) $lang['id_lang']] = $line[$titleKey];
                }
                // Vérifier et assigner le contenu s'il existe et n'est pas vide
                if (isset($line[$contentKey]) && !empty($line[$contentKey])) {
                    $tab->content[(int) $lang['id_lang']] = $line[$contentKey];
                }
            }
            $tab->save();
            EverblockCache::clearAllModuleCache();
        } catch (Exception $e) {
            PrestaShopLogger::addLog($this->name . ' | ' . $e->getMessage());
            EverblockTools::setLog(
                $this->name . date('y-m-d'),
                $e->getMessage()
            );
        }
    }

    public function hookDisplayReassurance($params)
    {
        if (!isset($this->context->controller) || !is_object($this->context->controller)) {
            return;
        }

        if (!class_exists('ProductController') || !($this->context->controller instanceof ProductController)) {
            return;
        }

        $idProduct = (int) Tools::getValue('id_product');
        if (!$idProduct
            && property_exists($this->context->controller, 'product')
            && isset($this->context->controller->product->id)
        ) {
            $idProduct = (int) $this->context->controller->product->id;
        }

        if ($idProduct <= 0) {
            return;
        }

        $modal = EverblockModal::getByProductId(
            $idProduct,
            (int) $this->context->shop->id
        );

        // Vérifie si objet chargé
        if (!Validate::isLoadedObject($modal)) {
            return;
        }
        $idLang = (int) $this->context->language->id;

        // Cas 1 : contenu texte dispo
        $modalContent = $modal->getContent($idLang);
        $hasContent = $modalContent !== '';

        // Cas 2 : fichier image dispo
        $hasFile = !empty($modal->file);

        if (!$hasContent && !$hasFile) {
            return;
        }

        $buttonLabel = $modal->getButtonLabel($idLang);

        $buttonFileUrl = '';
        if (!empty($modal->button_file)) {
            $buttonFileUrl = $this->context->link->getBaseLink() . 'img/cms/' . $modal->button_file;
        }

        $this->smarty->assign([
            'everblock_modal_id' => (int) $modal->id_everblock_modal,
            'everblock_modal_file' => $modal->file,
            'everblock_modal_content' => $this->renderQcdBuilderTargetField(
                'everblock_product_modal',
                $idProduct,
                'content',
                $modalContent,
                (int) $this->context->shop->id,
                $idLang
            ),
            'everblock_modal_button_label' => $buttonLabel,
            'everblock_modal_button_file_url' => $buttonFileUrl,
        ]);

        return $this->fetch('module:everblock/views/templates/hook/modal.tpl');
    }

    public function encrypt($data)
    {
        if (method_exists('Tools', 'encrypt')) {
            return Tools::encrypt($data);
        }

        if (method_exists('Tools', 'hash')) {
            return Tools::hash($data);
        }

        return hash('sha256', (string) $data);
    }

    public function hookModuleRoutes($params)
    {

        $base = Configuration::get('EVERBLOCK_PAGES_BASE_URL') ?: 'guide';
        $base = EverblockTools::linkRewrite((string) $base);

        return [
            'module-everblock-pages' => [
                'controller' => 'pages',
                'rule' => $base,
                'keywords' => [],
                'params' => [
                    'fc' => 'module',
                    'module' => $this->name,
                ],
            ],
            'module-everblock-page' => [
                'controller' => 'page',
                'rule' => $base . '/{id_everblock_page}-{rewrite}',
                'keywords' => [
                    'id_everblock_page' => ['regexp' => '[0-9]+', 'param' => 'id_everblock_page'],
                    'rewrite' => ['regexp' => '[_a-zA-Z0-9\pL-]+', 'param' => 'rewrite'],
                ],
                'params' => [
                    'fc' => 'module',
                    'module' => $this->name,
                ],
            ],
        ];
    }

    public function isUsingNewTranslationSystem()
    {
        return true;
    }

    /**
     * Greffe MCP : outils de src/Mcp/EverblockMcpTools.php, publiés par ps_mcp_server
     * (serveur officiel PrestaShop) ou QCD MCP Server, qui lisent tous deux ces attributs.
     */
    public function isMcpCompliant(): bool
    {
        return true;
    }
}
