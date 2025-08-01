<?php
/**
* 2007-2025 Piunoff.eu
*
* NOTICE OF LICENSE
*
*Licensed under the Open Software License version 3.0
*
*  @author    Deniss Piunoff <deniss@piunoff.eu>
*  @copyright 2007-2025 Piunoff.eu
*  @license   https://opensource.org/license/osl-3-0-php Licensed under the Open Software License version 3.0
*  @link      https://www.piunoff.eu
*/

if (!defined('_PS_VERSION_')) {
    exit;
}

// Подключаем автозагрузчик Composer
 require_once __DIR__ . '/vendor/autoload.php';

// Используем неймспейсы для наших сервисов, если они будут в /src
//use PrestaShop\PrestaShop\Core\Module\WidgetInterface; // Пример, если модуль будет выводить что-то на фронт
use Bbminsync\Service\BigBuyApiService;
use Bbminsync\Repository\MappingRepository;
use Bbminsync\Logger\FileLogger;
use Bbminsync\Service\OrderSyncService;
use PrestaShop\PrestaShop\Adapter\Entity\Tools;
use PrestaShop\PrestaShop\Adapter\Entity\Configuration;
use PrestaShop\PrestaShop\Adapter\Entity\Tab;
use PrestaShop\PrestaShop\Adapter\Entity\Language;
use PrestaShop\PrestaShop\Adapter\Entity\Carrier;
use PrestaShop\PrestaShop\Adapter\Entity\Order;
use PrestaShop\PrestaShop\Adapter\Entity\Cart;
use PrestaShop\PrestaShop\Adapter\Entity\Validate;
use PrestaShop\PrestaShop\Adapter\Entity\Address;
use PrestaShop\PrestaShop\Adapter\Entity\Country;
use PrestaShop\PrestaShop\Adapter\Entity\Customer;

class Bbminsync extends CarrierModule
{
     // --- КОНСТАНТЫ ---
    // Основные настройки
    const CONFIG_ENVIRONMENT = 'BBMINSYNC_ENVIRONMENT';
    const ENV_SANDBOX = 'sandbox';
    const ENV_PRODUCTION = 'production';
    const CONFIG_API_KEY = 'BBMINSYNC_API_KEY';
    const CONFIG_LANG_ID = 'BBMINSYNC_LANG_ID';

    // Настройки синхронизации
    const CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON = 'BBMINSYNC_SEL_BB_CAT_IDS_JSON'; // ID категорий BigBuy для создания/синхронизации в PS
    const CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON = 'BBMINSYNC_PROD_IMP_CAT_IDS_JSON'; // ID категорий BigBuy для импорта товаров
    const CONFIG_PRODUCT_FIELDS_JSON = 'BBMINSYNC_PRODUCT_FIELDS_JSON'; // JSON с настройками полей товара

    // CRON и Статус
    const CONFIG_CRON_TOKEN = 'BBMINSYNC_CRON_TOKEN';
    const CONFIG_LAST_SYNC_CATS = 'BBMINSYNC_LAST_SYNC_CATS';
    const CONFIG_LAST_SYNC_PRODS = 'BBMINSYNC_LAST_SYNC_PRODS';
    // --- КОНЕЦ КОНСТАНТ ---

    protected $config_form = false;
    public $id_carrier;
    private $logger;
    private $deliveryLogger;
    private $orderSyncLogger;
    private $serviceInstances = [];
    public function __construct()
    {
        $this->name = 'bbminsync';
        $this->tab = 'migration_tools';
        $this->version = '1.2.0';
        $this->author = 'Deniss Pi';
        $this->need_instance = 1; 

        /**
         * Set $this->bootstrap to true if your module is compliant with bootstrap (PrestaShop 1.6)
         */
        $this->bootstrap = true; // Для использования HelperForm и стандартных стилей PS

        parent::__construct();

        $this->displayName = $this->l('BigBuy Minimal Sync');
        $this->description = $this->l('Imports categories and products from BigBuy API and sends orders to BigBuy.');

        $this->ps_versions_compliancy = array('min' => '8.0.0', 'max' => _PS_VERSION_);

        $this->logger = new FileLogger('sync.log');
        $this->deliveryLogger = new FileLogger('delivery_service.log');
        $this->orderSyncLogger = new FileLogger('order_sync.log');
    }
    /**
     * Устанавливает Таб для контроллера модуля в админ-панели.
     *
     * @param string $controllerClassName Имя класса контроллера (без 'Controller')
     * @param string $tabDisplayName Отображаемое имя для Таба
     * @param string $parentControllerClassName Класс родительского Таба (по умолчанию 'AdminModules' - раздел "Модули")
     * @return bool True в случае успеха, false в случае ошибки.
     */
        private function installAdminTab(): bool
    {
        $controllerClassName = 'AdminBbminsyncConfig';
        $tabDisplayName = $this->l('BBMinsync');
        $parentControllerClassName = 'AdminModules'; // Класс родительского Таба по умолчанию

        $tab = new Tab();
        $tab->active = 1;
        $tab->class_name = $controllerClassName; 
        $tab->name = array();
        foreach (Language::getLanguages(true) as $lang) {
            $tab->name[$lang['id_lang']] = $tabDisplayName;
        }

        $parentId = (int)Tab::getIdFromClassName($parentControllerClassName);
        if (!$parentId) {
            $parentId = (int)Tab::getIdFromClassName('CONFIGURE'); 
            if (isset($this->logger) && $this->logger instanceof FileLogger) {
                $this->logger->info("Parent tab '{$parentControllerClassName}' not found, trying 'CONFIGURE'. Parent ID set to: {$parentId}", FileLogger::LOG_TYPE_SYNC);
            }
        }
        if (!$parentId && $parentControllerClassName !== 'CONFIGURE') { // Если и CONFIGURE не помог, или не был основной целью
            if (isset($this->logger) && $this->logger instanceof FileLogger) {
                $this->logger->warning("Could not find a suitable parent tab ('{$parentControllerClassName}' or 'CONFIGURE') for controller '{$controllerClassName}'. Setting parent to 0 (root).", FileLogger::LOG_TYPE_SYNC);
            }
            $parentId = 0;
        }
        $tab->id_parent = $parentId;
        $tab->module = $this->name;

        if (!$tab->add()) {
            $this->_errors[] = sprintf($this->l('Failed to install tab: %s'), $tabDisplayName);
            return false;
        }
        if (isset($this->logger) && $this->logger instanceof FileLogger) {
            $this->logger->info("Admin tab '{$tabDisplayName}' for controller '{$controllerClassName}' installed successfully under parent ID {$parentId}.", FileLogger::LOG_TYPE_SYNC);
        }
        return true;
    }

    private function uninstallAdminTab(): bool
    {
        $controllerClassName = 'AdminBbminsyncConfig'; // Локальная переменная
        $id_tab = (int)Tab::getIdFromClassName($controllerClassName); // Используем локальную переменную

        if ($id_tab) {
            $tab = new Tab($id_tab);
            if (Validate::isLoadedObject($tab)) { 
                if (!$tab->delete()) {
                    $this->_errors[] = sprintf($this->l('Failed to uninstall tab for controller: %s'), $controllerClassName); // Используем локальную переменную
                    return false;
                }
                if (isset($this->logger) && $this->logger instanceof FileLogger) {
                    $this->logger->info("Admin tab for controller '{$controllerClassName}' uninstalled successfully.", FileLogger::LOG_TYPE_SYNC);
                }
            }
        }
        return true;
    }


    // /modules/bbminsync/bbminsync.php
    public function getOrderShippingCost($cart, $shipping_cost)
    {
        $this->deliveryLogger->info("--- getOrderShippingCost ---");
        static $shippingOptionsCache = null;

        try {
            if (!Validate::isLoadedObject($cart)) {
                return false;
            }

            if ($shippingOptionsCache === null || !isset($shippingOptionsCache['cart_id']) || $shippingOptionsCache['cart_id'] !== $cart->id) {
                $this->deliveryLogger->info("Cache is empty or cart has changed. Calling getShippingOptionsFromApi for Cart ID: {$cart->id}");
                $deliveryService = $this->getService('delivery');
                if (!$deliveryService) {
                    return false;
                }
                $apiOptions = $deliveryService->getShippingOptionsFromApi($cart);
                
                $shippingOptionsCache = ['cart_id' => $cart->id, 'options' => []];
                foreach ($apiOptions as $option) {
                    if (isset($option['shippingService']['serviceName'])) {
                        $shippingOptionsCache['options'][$option['shippingService']['serviceName']] = $option;
                    }
                }
                $this->deliveryLogger->info("Cached " . count($shippingOptionsCache['options']) . " shipping options.");
            }

            $carrier = new Carrier((int)$this->id_carrier);
            if (!Validate::isLoadedObject($carrier)) {
                return false;
            }

            if (isset($shippingOptionsCache['options'][$carrier->name])) {
                $cost = (float)$shippingOptionsCache['options'][$carrier->name]['cost'];
                $this->deliveryLogger->info("Found cost for carrier '{$carrier->name}': {$cost}");
                return $cost + $shipping_cost;
            }

            return false;
        } catch (\Exception $e) {
            $this->deliveryLogger->error("Exception in getOrderShippingCost: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Этот метод вызывается PrestaShop для перевозчиков модуля.
     * $params обычно является объектом Cart.
     */
    public function getOrderShippingCostExternal($params) 
    {
        // В большинстве случаев $params УЖЕ является объектом Cart для этого конкретного метода.
        // Но для надежности можно добавить проверку.
        if ($params instanceof Cart) {
            $cart = $params;
        } elseif (is_array($params) && isset($params['cart']) && $params['cart'] instanceof Cart) {
            // Иногда PrestaShop может передавать массив, где ключ 'cart' содержит объект Cart
            $cart = $params['cart'];
        } else {
            // Если не удалось определить корзину, возвращаем false
            $this->logger->error("getOrderShippingCostExternal: Could not determine Cart object from params.", FileLogger::LOG_TYPE_SYNC);
            return false;
        }

        // Теперь вызываем ваш основной метод getOrderShippingCost с объектом Cart
        return $this->getOrderShippingCost($cart, 0);
    }

    /**
     * Don't forget to create update methods if needed:
     * http://doc.prestashop.com/display/PS16/Enabling+the+Auto-Update
     */
    public function install()
    {
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        $sql_file = dirname(__FILE__).'/sql/install.sql';
        if (!$this->loadSQLFile($sql_file)) {
            $this->_errors[] = $this->l('Error executing SQL install script.');
            return false;
        }

        if (!parent::install() ||
            !$this->registerHook('actionValidateOrder') ||
            !$this->registerHook('actionOrderStatusPostUpdate')
        ) {
            $this->uninstall();
            return false;
        }

       if (!$this->installAdminTab('AdminBbminsyncConfig', $this->l('BBMinsync Configuration'), 'AdminModules')) {
            // $this->_errors уже будет содержать сообщение из installAdminTab
            $this->uninstall(); // Попытка полного отката, если таб не установился
            return false;
        }

        // Установка значений конфигурации по умолчанию
        Configuration::updateValue(self::CONFIG_API_KEY, '');
        Configuration::updateValue(self::CONFIG_LANG_ID, (int)Configuration::get('PS_LANG_DEFAULT'));
        Configuration::updateValue(self::CONFIG_ENVIRONMENT, self::ENV_SANDBOX); // По умолчанию sandbox
        // Новые значения
        Configuration::updateValue(self::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON, json_encode([]));
        Configuration::updateValue(self::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON, json_encode([]));
        Configuration::updateValue(self::CONFIG_PRODUCT_FIELDS_JSON, json_encode($this->getDefaultProductFieldsSelection())); // Используем новое имя константы
        // CRON Token
        if (!Configuration::get(self::CONFIG_CRON_TOKEN)) { // Проверяем еще раз на всякий случай
             Configuration::updateValue(self::CONFIG_CRON_TOKEN, Tools::passwdGen(32));
        }
        // Очистка статусов синхронизации при установке
        Configuration::deleteByName(self::CONFIG_LAST_SYNC_CATS);
        Configuration::deleteByName(self::CONFIG_LAST_SYNC_PRODS);
        //Тест перевозчики
        Configuration::updateValue('BBMINSYNC_TEST_CARRIER_ID', 6);

        return true;
    }

    public function uninstall()
    {
         if (!$this->uninstallAdminTab('AdminBbminsyncConfig')) {
            // Можно логировать ошибку, но обычно удаление продолжается
             $this->logger->warning("Could not fully uninstall admin tab for AdminBbminsyncConfig during module uninstall.", FileLogger::LOG_TYPE_SYNC);
        }
        $sql_file = dirname(__FILE__).'/sql/uninstall.sql';
        $this->loadSQLFile($sql_file); // Игнорируем результат при удалении

        // Удаление всех значений конфигурации
        $configKeys = [
            self::CONFIG_API_KEY,
            self::CONFIG_LANG_ID,
            self::CONFIG_ENVIRONMENT,
            self::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON, // Новое
            self::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON, // Новое
            self::CONFIG_PRODUCT_FIELDS_JSON,         // Новое/переименованное
            self::CONFIG_LAST_SYNC_CATS,
            self::CONFIG_LAST_SYNC_PRODS,
            self::CONFIG_CRON_TOKEN,
            'BBMINSYNC_TEST_CARRIER_ID'
        ];
        foreach ($configKeys as $key) {
            Configuration::deleteByName($key);
        }

        //Удаление директории для логов
       //$this->rrmdir(_PS_MODULE_DIR_ . $this->name . '/logs');

        // Затем вызываем parent::uninstall()
        if (!parent::uninstall()) {
            return false;
        }

        return true;
    }

    public function hookActionValidateOrder($params)
    {
        $this->logger->info('--- hookActionValidateOrder ---');
        $cart = $params['cart'];
        $order = $params['order'];

        $carrier = new Carrier($order->id_carrier);
        if ($carrier->external_module_name !== $this->name) {
            return;
        }

        $orderSyncService = $this->getService('order_sync');
        if ($orderSyncService) {
            $isValid = $orderSyncService->validateOrderTotal($cart, $order);
            if (!$isValid) {
                $this->context->controller->errors[] = $this->l('The total amount of your order has changed. Please review your cart and try again.');
                // This will stop the order process
                $this->orderSyncLogger->error("Order validation failed for cart ID: {$cart->id}");
                return false;
            }
        }
    }

    public function hookActionOrderStatusPostUpdate($params)
    {
        $this->logger->info('--- hookActionOrderStatusPostUpdate ---');
        $triggerStatusId = (int)Configuration::get('PS_OS_PAYMENT');

        if ((int)$params['newOrderStatus']->id === $triggerStatusId) {
            $order = new Order((int)$params['id_order']);
            if (!Validate::isLoadedObject($order)) {
                return;
            }

            $carrier = new Carrier($order->id_carrier);
            if ($carrier->external_module_name !== $this->name) {
                $this->logger->info("Order sync skipped: Carrier '{$carrier->name}' is not a BigBuy carrier.");
                return;
            }

            $this->logger->info("Order ID: {$order->id} has reached trigger status. Attempting to sync with BigBuy.");
            $orderSyncService = $this->getService('order_sync');
            if ($orderSyncService) {
                $orderSyncService->syncOrder($order);
            }
        }
    }

    private function getService($serviceName)
    {
        if (!isset($this->serviceInstances[$serviceName])) {
            $apiKey = Configuration::get(self::CONFIG_API_KEY);
            $environment = Configuration::get(self::CONFIG_ENVIRONMENT, null, null, $this->context->shop->id) ?: 'sandbox';
            $langId = (int)Configuration::get(self::CONFIG_LANG_ID, null, null, $this->context->shop->id) ?: $this->context->language->id;
            $langIso = Language::getIsoById($langId);

            if (empty($apiKey)) {
                return null;
            }

            $apiService = new \Bbminsync\Service\BigBuyApiService($apiKey, $environment, $langIso, $this->logger);

            switch ($serviceName) {
                case 'delivery':
                    $this->serviceInstances[$serviceName] = new \Bbminsync\Service\DeliveryService($apiService, $this->deliveryLogger, $this);
                    break;
                case 'order_sync':
                    $this->serviceInstances[$serviceName] = new \Bbminsync\Service\OrderSyncService($apiService, $this->orderSyncLogger);
                    break;
            }
        }
        return $this->serviceInstances[$serviceName] ?? null;
    }

    public function hookActionCarrierUpdate($params)
    {
        // Пока что просто логируем, если есть изменения в перевозчиках
        if ($this->logger && isset($params['carrier'])) {
            $this->logger->info("Carrier updated: ID " . $params['carrier']->id, FileLogger::LOG_TYPE_SYNC);
        }
    }
    /**
     * Возвращает массив полей товара, выбранных по умолчанию для синхронизации.
     */
    // В файле bbminsync/bbminsync.php
// Соответственно, в AdminBbminsyncConfigController::getProductFieldsInputsDefinition
// ключи будут 'weights' и 'sizes'.
// ProductSyncService при 'weights' = true будет синхронизировать поле weight.
// ProductSyncService при 'sizes' = true будет синхронизировать поля width, height, depth.
    public function getDefaultProductFieldsSelection(): array
    {
        return [
            'name' => true,
            'short_description' => true,
            'long_description' => true,
            'quantity' => true,      // Qty
            'price' => true,         // Использует wholesalePrice
            'condition' => true,
            'images' => true,        // image
            'manufacturer_name' => true, // manufacturer
            'reference' => true,     // sku
            'ean13' => true,
            'weights' => true,      // weights (управляет полем weight)
            'sizes' => true,        // sizes (управляет полями width, height, depth)
        ];
    }

    /**
     * Загрузка SQL файла
     */
    public function loadSQLFile($sql_file)
    {
        $sql_content = Tools::file_get_contents($sql_file);
        if (empty($sql_content)) {
            return false;
        }
        $sql_content = str_replace('PREFIX_', _DB_PREFIX_, $sql_content);
        $sql_requests = preg_split("/;\s*(\r\n|\r|\n)/", $sql_content);

        $result = true;
        foreach ($sql_requests as $request) {
            if (!empty(trim($request))) {
                $result &= Db::getInstance()->execute(trim($request));
            }
        }
        return $result;
    }

    /**
     * Загружает страницу конфигурации модуля.
     * @return string HTML-код страницы конфигурации
     */
    public function getContent(): string
    {
        // Перенаправление на наш Symfony контроллер (рекомендуемый способ для PS 1.7.4+)
        // Для PS 8+ это стандартный способ создания страниц конфигурации
        // Tools::redirectAdmin($this->context->link->getAdminLink('AdminBbminsyncConfig'));

        // Или классический способ для более ранних версий или если не используем Symfony-контроллер
        // (но ТЗ указывает на AdminBbminsyncConfigController.php, который является классическим AdminController)
        Tools::redirectAdmin(
            $this->context->link->getAdminLink('AdminBbminsyncConfig', true, [], ['configure' => $this->name])
        );
        return '';
    }


}