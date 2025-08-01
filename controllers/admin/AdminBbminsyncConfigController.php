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

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

// Подключаем автозагрузчик Composer
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';


if (!defined('_PS_VERSION_')) {
    exit;
}

// Позже подключим остальные сервисы по мере необходимости в getService методах

use Bbminsync\Logger\FileLogger;
use Bbminsync\Repository\MappingRepository;
use Bbminsync\Service\BigBuyApiService;
use Bbminsync\Service\CategorySyncService;
use Bbminsync\Service\ProductSyncService;
use Bbminsync\Form\ConfigurationFormHandler;
use Bbminsync\Form\ConfigurationFormProvider;
// PrestaShop классы будут доступны через \ или глобальное пространство имен

class AdminBbminsyncConfigController extends ModuleAdminController
{
    /** @var \Bbminsync $module */
    public $module;
    private $logger;
    // Свойства для хранения экземпляров сервисов, чтобы не создавать их каждый раз (ленивая загрузка)
    private $bigBuyApiServiceInstance = null;
    private $mappingRepositoryInstance = null;
    private $categorySyncServiceInstance = null;
    private $productSyncServiceInstance = null;
    private $deliveryServiceInstance = null;
    private $formHandler = null;
    private $formProvider = null;

    public function __construct()
    {
        $this->bootstrap = true;
        $this->table = 'configuration';
        $this->className = 'Configuration';
        $this->identifier = 'id_configuration';
        // $this->context = Context::getContext(); // Уже доступен

        parent::__construct(); // Вызов родительского конструктора

        // Теперь $this->module должен быть доступен
        $initialLogPath = _PS_MODULE_DIR_ . ($this->module->name ?? 'bbminsync_unknown') . '/logs/';
        if (!is_dir($initialLogPath)) {
            @mkdir($initialLogPath, 0775, true);
        }
        

        // Инициализация реального логгера
        if (class_exists('Bbminsync\Logger\FileLogger')) {
            $this->logger = new FileLogger(_PS_MODULE_DIR_ . $this->module->name . '/logs/');
        } else {
            $this->warnings[] = $this->l('Logger service could not be initialized. Logging will be unavailable.');
            $this->logger = new class { // Заглушка, если FileLogger не загрузился
                public function info($m, $t = null) { error_log("Logger (stub): INFO - $m"); }
                public function error($m, $t = null) { error_log("Logger (stub): ERROR - $m"); }
                public function warning($m, $t = null) { error_log("Logger (stub): WARNING - $m"); }
                public function debug($m, $t = null) { error_log("Logger (stub): DEBUG - $m"); }
                public function getLogContent($t = null, $l = 0) { return 'Real Logger service is unavailable.'; }
                public function clearLog($t = null) { error_log("Logger (stub): clearLog called for $t"); }
            };
        }
        $this->getLogger()->info('AdminBbminsyncConfigController: __construct finished.', FileLogger::LOG_TYPE_SYNC);

    }

    // --- Вспомогательные методы для получения экземпляров сервисов ---

    /**
     * @return FileLogger
     */
    private function getLogger()
    {
        // Логгер уже инициализирован в конструкторе
        return $this->logger;
    }

    /**
     * Получает экземпляр провайдера форм.
     * @return ConfigurationFormProvider|null
     */
    private function getFormProvider()
    {
     if ($this->formProvider === null) {
         $this->getLogger()->debug('AdminBbminsyncConfigController: Initializing ConfigurationFormProvider.', FileLogger::LOG_TYPE_SYNC);
         $providerPath = _PS_MODULE_DIR_ . $this->module->name . '/src/Form/ConfigurationFormProvider.php';

         // 1. Убедимся, что файл существует физически
         if (!file_exists($providerPath)) {
             $this->errors[] = $this->l('ConfigurationFormProvider file not found at path: ') . $providerPath;
             $this->getLogger()->error('ConfigurationFormProvider file not found at path: ' . $providerPath, FileLogger::LOG_TYPE_SYNC);
             return null;
         }

         // 2. Попробуем подключить файл
         //equire_once $providerPath;

         // 3. Проверим, определен ли класс ПОСЛЕ подключения
         if (!class_exists('Bbminsync\Form\ConfigurationFormProvider')) {
              // Если файл подключен, но класс не найден, возможные причины:
              // - Опечатка в namespace или имени класса ВНУТРИ файла ConfigurationFormProvider.php
              // - Синтаксическая ошибка ВНУТРИ файла ConfigurationFormProvider.php (проверьте лог ошибок PHP!)
              // - Проблемы с кешем OPcache (редко, но возможно)
              $this->errors[] = $this->l('ConfigurationFormProvider class definition not found after including the file.');
              $this->getLogger()->error('ConfigurationFormProvider class definition not found after including the file. Check namespace/classname inside the file and PHP error logs.', FileLogger::LOG_TYPE_SYNC);
              return null;
         }

         // 4. Создаем экземпляр
         try {
             if (!($this->module instanceof \Bbminsync)) {
                  $this->getLogger()->error('Controller $this->module is not an instance of Bbminsync.', FileLogger::LOG_TYPE_SYNC);
                  $this->errors[] = $this->l('Invalid module instance provided to Form Provider.');
                  return null;
             }
             $this->formProvider = new \Bbminsync\Form\ConfigurationFormProvider($this->module, $this->context->link);
             $this->getLogger()->debug('ConfigurationFormProvider instance created successfully.');
         } catch (\Throwable $e) {
              $this->errors[] = $this->l('Error initializing ConfigurationFormProvider: ') . $e->getMessage();
              $this->getLogger()->error('Error initializing ConfigurationFormProvider: ' . $e->getMessage() . ' Trace: ' . $e->getTraceAsString(), FileLogger::LOG_TYPE_SYNC);
              return null;
         }
     } else { $this->getLogger()->debug('AdminBbminsyncConfigController: Returning existing ConfigurationFormProvider instance.', FileLogger::LOG_TYPE_SYNC); }
      return $this->formProvider;
    }

    /**
     * Формирует HTML для информации о CRON
     * @return string
     */
    protected function getCronInfoHtml(): string
    {
        // Формируем URL к скрипту cron.php
        // Tools::getShopDomainSsl() получает домен магазина с https://
        // __PS_BASE_URI__ - базовый URI установки PrestaShop (например, '/')
        $cron_script_url = \Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . 'modules/' . $this->module->name . '/cron.php';
        // Получаем токен из конфигурации
        $cron_token = Configuration::get(\Bbminsync::CONFIG_CRON_TOKEN);

        if (empty($cron_token)) {
             // Если токен по какой-то причине отсутствует
             $full_cron_url_html = '<span class="text-warning">' . $this->l('CRON token not generated yet. Please ensure the module is installed correctly or try re-installing.', 'adminbbminsyncconfigcontroller') . '</span>';
        } else {
            $full_cron_url = $cron_script_url . '?token=' . $cron_token;
            // Экранируем URL для безопасного вывода в HTML
            $full_cron_url_html = '<code>' . htmlspecialchars($full_cron_url, ENT_QUOTES, 'UTF-8') . '</code>';
        }

        // Генерируем HTML блока
        $html = '<div class="alert alert-info">';
        $html .= '<h4><i class="icon-time"></i> ' . $this->l('CRON Job Setup', 'adminbbminsyncconfigcontroller') . '</h4>';
        $html .= '<p>' . $this->l('To enable automatic synchronization, set up a CRON job on your server to call the following URL periodically (e.g., daily for categories/products, more often for stock updates - check BigBuy recommendations):', 'adminbbminsyncconfigcontroller') . '</p>';
        $html .= '<p>' . $full_cron_url_html . '</p>'; // Выводим URL или предупреждение
        $html .= '<p><strong>' . $this->l('Important:', 'adminbbminsyncconfigcontroller') . '</strong> ' . $this->l('Keep this token secret. If you suspect it is compromised, you can reset it by disabling and re-enabling the module.', 'adminbbminsyncconfigcontroller') . '</p>';
        // Добавим пример команды для wget
        if (!empty($cron_token)) { // Показываем пример, только если токен есть
            $html .= '<p>' . $this->l('Example CRON command using wget (run every hour):', 'adminbbminsyncconfigcontroller') . '<br>';
            $html .= '<code>0 * * * * /usr/bin/wget -O - -q -t 1 "' . htmlspecialchars($cron_script_url . '?token=' . $cron_token, ENT_QUOTES, 'UTF-8') . '" > /dev/null 2>&1</code>';
            $html .= '<br><small>' . $this->l('(Adjust frequency `0 * * * *` according to your needs and BigBuy recommendations.)', 'adminbbminsyncconfigcontroller') . '</small></p>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * @return MappingRepository|null
     */
    private function getMappingRepository()
    {
        if ($this->mappingRepositoryInstance === null) {
            $this->getLogger()->debug('AdminBbminsyncConfigController: Initializing MappingRepository.', FileLogger::LOG_TYPE_SYNC);
            if (!class_exists('Bbminsync\Repository\MappingRepository')) {
                require_once _PS_MODULE_DIR_ . $this->module->name . '/src/Repository/MappingRepository.php';
            }
            if (class_exists('Bbminsync\Repository\MappingRepository')) {
                $this->mappingRepositoryInstance = new MappingRepository(\Db::getInstance());
            } else {
                $this->errors[] = $this->l('MappingRepository service class not found.');
                $this->getLogger()->error('MappingRepository class not found.', FileLogger::LOG_TYPE_SYNC);
            }
        } else { $this->getLogger()->debug('AdminBbminsyncConfigController: Returning existing MappingRepository instance.', FileLogger::LOG_TYPE_SYNC); }
        return $this->mappingRepositoryInstance;
    }

    /**
     * @return BigBuyApiService|null
     */
    private function getBigBuyApiService()
    {
        if ($this->bigBuyApiServiceInstance === null) {
            $apiKey = Configuration::get(Bbminsync::CONFIG_API_KEY);
            $environment = Configuration::get(Bbminsync::CONFIG_ENVIRONMENT, Bbminsync::ENV_SANDBOX);
            $langId = (int)Configuration::get(Bbminsync::CONFIG_LANG_ID, $this->context->language->id);
            $langIso = \Language::getIsoById($langId);
    
            // --> ТОЧКА ПРОВЕРКИ 1: Есть ли эти значения?
            $this->getLogger()->debug(
                "getBigBuyApiService: API Key='" . substr((string)$apiKey, 0, 5) . "...', Env='{$environment}', LangISO='{$langIso}'",
                FileLogger::LOG_TYPE_API
            );
    
            if (empty($apiKey) || empty($environment) || empty($langIso)) {
                $this->getLogger()->warning('BigBuy API Service cannot be initialized: missing configuration (API Key, Environment, or Language ISO).', FileLogger::LOG_TYPE_API);
                // $this->errors[] будет установлено в месте вызова, если это критично
                return null; // <--- Если одна из настроек отсутствует, сервис не будет создан
            }
    
            // Проверяем существование класса и подключаем, если нужно
            if (!class_exists('Bbminsync\Service\BigBuyApiService')) {
                $apiServicePath = _PS_MODULE_DIR_ . $this->module->name . '/src/Service/BigBuyApiService.php';
                if (file_exists($apiServicePath)) {
                    require_once $apiServicePath;
                } else {
                     $this->getLogger()->error('BigBuyApiService class file not found at: ' . $apiServicePath, FileLogger::LOG_TYPE_API);
                     $this->errors[] = $this->l('BigBuyApiService class file not found.');
                     return null;
                }
            }
            
            if (class_exists('Bbminsync\Service\BigBuyApiService')) {
                $this->bigBuyApiServiceInstance = new BigBuyApiService($apiKey, $environment, $langIso, $this->getLogger());
                $this->getLogger()->debug('BigBuyApiService instance CREATED.', FileLogger::LOG_TYPE_API);
            } else {
                $this->errors[] = $this->l('BigBuyApiService class could not be loaded.'); // Сообщение для UI
                $this->getLogger()->error('BigBuyApiService class still not found after require_once attempt.', FileLogger::LOG_TYPE_API);
                return null; // Класс не загружен
            }
        }
        return $this->bigBuyApiServiceInstance;
    }

    /**
     * @return CategorySyncService|null
     */
    private function getCategorySyncService()
    {
        if ($this->categorySyncServiceInstance === null) {
            $this->getLogger()->debug('AdminBbminsyncConfigController: Initializing CategorySyncService.', FileLogger::LOG_TYPE_SYNC);
            $apiService = $this->getBigBuyApiService();
            $mappingRepo = $this->getMappingRepository();

            if (!$apiService || !$mappingRepo) {
                $this->errors[] = $this->l('Cannot initialize Category Sync Service due to missing dependencies (API Service or Mapping Repository).');
                $this->getLogger()->error('CategorySyncService: Dependencies missing.', FileLogger::LOG_TYPE_SYNC);
                return null;
            }
            if (!class_exists('Bbminsync\Service\CategorySyncService')) {
                require_once _PS_MODULE_DIR_ . $this->module->name . '/src/Service/CategorySyncService.php';
            }
            if (class_exists('Bbminsync\Service\CategorySyncService')) {
                $this->categorySyncServiceInstance = new CategorySyncService($apiService, $mappingRepo, $this->getLogger(), $this->context);
            } else {
                $this->errors[] = $this->l('CategorySyncService class not found.');
                $this->getLogger()->error('CategorySyncService class not found.', FileLogger::LOG_TYPE_SYNC);
            }
        } else { $this->getLogger()->debug('AdminBbminsyncConfigController: Returning existing CategorySyncService instance.', FileLogger::LOG_TYPE_SYNC); }
        return $this->categorySyncServiceInstance;
    }

    /**
     * @return ProductSyncService|null
     */
    private function getProductSyncService()
    {
        if ($this->productSyncServiceInstance === null) {
            $this->getLogger()->debug('AdminBbminsyncConfigController: Initializing ProductSyncService.', FileLogger::LOG_TYPE_SYNC);
            $apiService = $this->getBigBuyApiService();
            $mappingRepo = $this->getMappingRepository();

            // Проверяем существование зависимостей и подключаем, если нужно
            if (!$apiService || !$mappingRepo) {
                $this->errors[] = $this->l('Cannot initialize Product Sync Service due to missing dependencies (API Service or Mapping Repository).');
                 $this->getLogger()->error('ProductSyncService: Dependencies missing.', FileLogger::LOG_TYPE_SYNC);
                return null;
            }
            // Проверяем существование класса и подключаем, если нужно
            if (!class_exists('Bbminsync\Service\ProductSyncService')) {
                require_once _PS_MODULE_DIR_ . $this->module->name . '/src/Service/ProductSyncService.php';
            }

            // Если кл��сс найден, создаем экземпляр и сохраняем его
            if (class_exists('Bbminsync\Service\ProductSyncService')) {
                $this->productSyncServiceInstance = new ProductSyncService(
                    $apiService, 
                    $mappingRepo, 
                    $this->getLogger(), 
                    $this->context,
                    $this->module);
                    $this->getLogger()->debug('ProductSyncService instance CREATED.', FileLogger::LOG_TYPE_SYNC);
            } else {
                $this->errors[] = $this->l('ProductSyncService class not found.');
                $this->getLogger()->error('ProductSyncService class not found.', FileLogger::LOG_TYPE_SYNC);
            }
        } else { $this->getLogger()->debug('AdminBbminsyncConfigController: Returning existing ProductSyncService instance.', FileLogger::LOG_TYPE_SYNC); }
          return $this->productSyncServiceInstance;
    }

    private function getDeliveryService()
    {
        if ($this->deliveryServiceInstance === null) {
            $this->getLogger()->debug('AdminBbminsyncConfigController: Initializing DeliveryService.', FileLogger::LOG_TYPE_SYNC);
            $apiService = $this->getBigBuyApiService();

            if (!$apiService) {
                $this->errors[] = $this->l('Cannot initialize Delivery Service due to missing API Service.');
                $this->getLogger()->error('DeliveryService: API Service dependency missing.', FileLogger::LOG_TYPE_SYNC);
                return null;
            }
            if (!class_exists('Bbminsync\Service\DeliveryService')) {
                require_once _PS_MODULE_DIR_ . $this->module->name . '/src/Service/DeliveryService.php';
            }
            if (class_exists('Bbminsync\Service\DeliveryService')) {
                $this->deliveryServiceInstance = new \Bbminsync\Service\DeliveryService($apiService, $this->getLogger(), $this->module);
            } else {
                $this->errors[] = $this->l('DeliveryService class not found.');
                $this->getLogger()->error('DeliveryService class not found.', FileLogger::LOG_TYPE_SYNC);
            }
        }
        return $this->deliveryServiceInstance;
    }

    private function syncCarriersAfterSettingsUpdate()
    {
        $this->getLogger()->info('Attempting to sync carriers after settings update.');
        $deliveryService = $this->getDeliveryService();
        if ($deliveryService) {
            $result = $deliveryService->syncCarriersFromApi();
            if ($result === true) {
                $this->confirmations[] = $this->l('Carriers synchronized successfully.');
            } elseif (is_array($result) && !empty($result['errors'])) {
                $this->errors = array_merge($this->errors, $result['errors']);
            }
        } else {
            $this->errors[] = $this->l('Delivery Service is not available to sync carriers.');
        }
    }

    /**
     * Получает текущие значения для формы основных настроек.
     * @return array
     */
    private function getGeneralSettingsValues(): array
    {
        return [
            \Bbminsync::CONFIG_ENVIRONMENT => Configuration::get(\Bbminsync::CONFIG_ENVIRONMENT, \Bbminsync::ENV_SANDBOX),
            \Bbminsync::CONFIG_API_KEY => Configuration::get(\Bbminsync::CONFIG_API_KEY),
            \Bbminsync::CONFIG_LANG_ID => Configuration::get(\Bbminsync::CONFIG_LANG_ID, $this->context->language->id),
        ];
    }

    /**
     * Получает текущие значения для формы управления категориями.
     * @return array
     */
    private function getCategoryManagementValues(): array
    {
        $selectedCats = json_decode(Configuration::get(\Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON, '[]'), true);
        // Убедимся, что это массив, даже если JSON некорректен или null
        if (!is_array($selectedCats)) {
            $selectedCats = [];
        }
        return [
            // Для multiple select HelperForm ожидает имя ключа с '[]'
            \Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON . '[]' => $selectedCats,
        ];
    }

    /**
     * Получает текущие значения для формы настроек импорта товаров.
     * @return array
     */
    private function getProductImportSettingsValues(): array
    {
        $selectedProdCats = json_decode(Configuration::get(\Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON, '[]'), true);
         // Убедимся, что это массив
        if (!is_array($selectedProdCats)) {
            $selectedProdCats = [];
        }
        $values = [
             // Ключ для multiple select должен содержать '[]'
            \Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON . '[]' => $selectedProdCats,
        ];

        // Получаем значения для чекбоксов фильтра полей товара
        $product_fields_config = json_decode(Configuration::get(\Bbminsync::CONFIG_PRODUCT_FIELDS_JSON, '{}'), true);
        if (!is_array($product_fields_config) || empty($product_fields_config)) {
             // Используем значения по умолчанию из модуля, если конфигурация еще не сохранена
             if ($this->module && method_exists($this->module, 'getDefaultProductFieldsSelection')) {
                 $product_fields_config = $this->module->getDefaultProductFieldsSelection();
             } else {
                 $product_fields_config = []; // Запасной вариант, если модуль/метод недоступен
                 $this->getLogger()->warning('Could not load default product field selection for form values.', FileLogger::LOG_TYPE_SYNC);
             }
        }

        // Заполняем значения для каждого чекбокса на основе сохраненной конфигурации или значений по умолчанию
        foreach ($this->getProductFieldsInputsDefinition() as $field_def) {
            $formFieldName = $field_def['name']; // например, BBMINSYNC_PRODUCT_FIELDS_JSON_name
            $key_in_config = str_replace(\Bbminsync::CONFIG_PRODUCT_FIELDS_JSON . '_', '', $formFieldName);
            // HelperForm ожидает boolean значения для switch/checkbox
            $values[$formFieldName] = isset($product_fields_config[$key_in_config]) ? (bool)$product_fields_config[$key_in_config] : false;
        }
        return $values;
    }

    // Обновленный getProductFieldsInputsDefinition() (согласно последнему ТЗ "weights" и "sizes")
    protected function getProductFieldsInputsDefinition()
    {
        $fields_map = [
            'name' => $this->l('name'),
            'short_description' => $this->l('short description'),
            'long_description' => $this->l('long description'),
            'quantity' => $this->l('Qty'),
            'price' => $this->l('price'), // Будет использоваться wholesalePrice
            'condition' => $this->l('condition'),
            'images' => $this->l('image'),
            'manufacturer_name' => $this->l('manufacturer'),
            'reference' => $this->l('sku'),
            'ean13' => $this->l('ean13'),
            'weights' => $this->l('weights'), // Ключ 'weights'
            'sizes' => $this->l('sizes'),     // Ключ 'sizes' (управляет width, height, depth)
        ];
        // ... (остальная часть метода для генерации input-ов)
        $inputs = [];
        foreach ($fields_map as $key => $label) {
            $inputs[] = [
                'type' => 'switch',
                'label' => $label,
                'name' => Bbminsync::CONFIG_PRODUCT_FIELDS_JSON . '_' . $key,
                'is_bool' => true,
                'values' => [['id' => 'active_on', 'value' => 1, 'label' => $this->l('Yes')], ['id' => 'active_off', 'value' => 0, 'label' => $this->l('No')]],
            ];
        }
        return $inputs;
    }

    /**
     * Получает экземпляр хендлера форм.
     * @return ConfigurationFormHandler|null
     */
    private function getFormHandler()
    {
        if ($this->formHandler === null) {
            $this->getLogger()->debug('AdminBbminsyncConfigController: Initializing ConfigurationFormHandler.', FileLogger::LOG_TYPE_SYNC);
             if (!class_exists('Bbminsync\Form\ConfigurationFormHandler')) {
                // Повторная проверка на случай, если автозагрузка не сработала при первом require
                 $this->errors[] = $this->l('ConfigurationFormHandler class not found.');
                 $this->getLogger()->error('ConfigurationFormHandler class not found.', FileLogger::LOG_TYPE_SYNC);
                 return null;
            }
            // Передаем зависимости: логгер и экземпляр модуля
            $this->formHandler = new ConfigurationFormHandler($this->getLogger(), $this->module);
        } else { $this->getLogger()->debug('AdminBbminsyncConfigController: Returning existing ConfigurationFormHandler instance.', FileLogger::LOG_TYPE_SYNC); }
        return $this->formHandler;
    }

     /**
     * Создает и базово настраивает экземпляр HelperForm.
     * @return HelperForm
     */
    private function createHelperForm()
    {
        $helper = new \HelperForm(); // Используем класс PrestaShop HelperForm
        $helper->show_toolbar = false; // Не показывать стандартный тулбар HelperForm
        $helper->table = $this->table; // Таблица 'configuration' (ожидается HelperForm)
        $helper->module = $this->module; // Связываем хелпер с текущим экземпляром модуля
        $helper->default_form_language = $this->context->language->id; // Язык формы по умолчанию
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0); // Разрешить язык сотрудника?

        $helper->identifier = $this->identifier; // Идентификатор для формы ('id_configuration')
        // $helper->submit_action будет установлен индивидуально перед вызовом generateForm()
        $helper->currentIndex = $this->context->link->getAdminLink('AdminBbminsyncConfig', false); // Базовый URL для отправки формы
        $helper->token = \Tools::getAdminTokenLite('AdminBbminsyncConfig'); // Токен безопасности

        // Переменные шаблона по умолчанию для хелпера
        $helper->tpl_vars = [
            'languages' => $this->context->controller->getLanguages(), // Список языков для мультиязычных полей (если будут)
            'id_language' => $this->context->language->id, // Текущий язык админки
            // 'fields_value' будет установлен индивидуально перед вызовом generateForm()
        ];

        return $helper;
    }
    
    public function postProcess()
    {
        $this->getLogger()->info('AdminBbminsyncConfigController: Entering postProcess.', FileLogger::LOG_TYPE_SYNC);
        $actionInvoked = false;
        $redirect = true;
        $handler = $this->getFormHandler();
        $result = null; // Результат работы хендлера

        if (!$handler) {
            // Если хендлер не создался, показываем ошибку и ничего не делаем
            // Ошибка уже должна быть в $this->errors и залогирована getFormHandler()
            $this->getLogger()->error('AdminBbminsyncConfigController: FormHandler is null, exiting postProcess.', FileLogger::LOG_TYPE_SYNC);
            return;
        }

        if (\Tools::isSubmit('submitModuleSettings')) {
            $this->getLogger()->info('AdminBbminsyncConfigController: Processing submitModuleSettings.', FileLogger::LOG_TYPE_SYNC);
            // Собираем данные формы из POST
            $formData = $this->getFormDataFromRequest([
                \Bbminsync::CONFIG_ENVIRONMENT,
                \Bbminsync::CONFIG_API_KEY,
                \Bbminsync::CONFIG_LANG_ID
            ]);
            // Передаем API сервис для проверки ключа
            $apiService = $this->getBigBuyApiService(); // Получаем текущий или null
            $result = $handler->handleModuleSettings($formData, $apiService);
            if ($result['success']) {
                $this->syncCarriersAfterSettingsUpdate();
            }
            $actionInvoked = true;

        } elseif (\Tools::isSubmit('submitSyncCategories')) {
            $this->getLogger()->info('AdminBbminsyncConfigController: Processing submitSyncCategories.', FileLogger::LOG_TYPE_SYNC);
            $formData = $this->getFormDataFromRequest([
                \Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON // HelperForm отправит это как массив
            ]);
             // Передаем сервис синхронизации категорий
            $categorySyncService = $this->getCategorySyncService();
            $result = $handler->handleSyncCategories($formData, $categorySyncService);
            $actionInvoked = true;
            $redirect = false; // Не перенаправляем после синхронизации

        } elseif (\Tools::isSubmit('submitSaveProductConfig')) {
            $this->getLogger()->info('AdminBbminsyncConfigController: Processing submitSaveProductConfig.', FileLogger::LOG_TYPE_SYNC);
             // Получаем все возможные ключи для полей товара + ключ для категорий
            $productFieldsKeys = array_map(function($fieldDef){ return $fieldDef['name']; }, $this->getProductFieldsInputsDefinition());
            $formKeys = array_merge([ \Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON ], $productFieldsKeys);
            $formData = $this->getFormDataFromRequest($formKeys, true); // true - разрешить отсутствующие ключи (для чекбоксов)

            $result = $handler->handleSaveProductConfig($formData, $this->getProductFieldsInputsDefinition());
            $actionInvoked = true;

        } elseif (\Tools::getValue('action') == 'syncProductsNow') { // GET Action
            $this->getLogger()->info('AdminBbminsyncConfigController: Processing action=syncProductsNow.', FileLogger::LOG_TYPE_SYNC);
            // Эта логика остаётся в контроллере, т.к. это GET-запрос без данных формы
            $this->processSyncProductsAction(); // Вызываем старый метод контроллера
            $actionInvoked = true;
            $redirect = false;

        } elseif (\Tools::getValue('action') == 'clearLogs') { // GET Action
             $this->getLogger()->info('AdminBbminsyncConfigController: Processing action=clearLogs.', FileLogger::LOG_TYPE_SYNC);
             // Эта логика остаётся в контроллере
            $this->processClearLogsAction();
            $actionInvoked = true;
        }

        // Обработка результата от хендлера (если он был вызван)
        if ($result !== null) {
            if (!empty($result['errors'])) {
                $this->getLogger()->warning('AdminBbminsyncConfigController: FormHandler returned errors: ' . implode('; ', $result['errors']), FileLogger::LOG_TYPE_SYNC);
                $this->errors = array_merge($this->errors, $result['errors']);
            }
            if (!empty($result['confirmations'])) {
                $this->getLogger()->info('AdminBbminsyncConfigController: FormHandler returned confirmations: ' . implode('; ', $result['confirmations']), FileLogger::LOG_TYPE_SYNC);
                // В PrestaShop 8+ свойство $this->confirmations устарело.
                // Нужно использовать $this->flashMessageManager->addSuccess('Message');
                // Или по-старому для совместимости:
                if (property_exists($this, 'confirmations') && is_array($this->confirmations)) {
                    $this->confirmations = array_merge($this->confirmations, $result['confirmations']);
                } else { // Для PS 8+ используем flash сообщения
                    foreach ($result['confirmations'] as $conf) {
                         try {
                           // Проверяем наличие метода перед вызовом для совместимости
                           if (method_exists($this, 'addFlash')) { // Используется в Symfony контроллерах
                                $this->addFlash('success', $conf);
                           } elseif(isset($this->context->controller) && method_exists($this->context->controller, 'confirmations')) {
                               // Попробуем добавить в массив confirmations контекста, если он есть
                               $this->context->controller->confirmations[] = $conf;
                           }
                           // Альтернативно, можно просто не показывать confirmations, если метод не найден
                         } catch (\Throwable $th) {
                              // Игнорируем ошибку добавления flash сообщения
                         }
                    }
                }
            }
            // Если хендлер вернул ошибку, не перенаправляем
            if (!$result['success']) {
                $redirect = false;
            }
        }


        if ($actionInvoked && empty($this->errors) && $redirect) {
             // Перенаправление только если не было ошибок и не было действия, требующего остаться
              $this->getLogger()->info('AdminBbminsyncConfigController: Action processed successfully, redirecting.', FileLogger::LOG_TYPE_SYNC);
              \Tools::redirectAdmin($this->context->link->getAdminLink('AdminBbminsyncConfig').'&conf=6'); // conf=6 (сохранено)
        } elseif ($actionInvoked && !empty($this->errors)) {
            // Не перенаправляем, ошибки будут показаны
            $this->getLogger()->warning('AdminBbminsyncConfigController: Action processed with errors, not redirecting.', FileLogger::LOG_TYPE_SYNC);
        }
        // parent::postProcess(); // Не нужен
        $this->getLogger()->info('AdminBbminsyncConfigController: postProcess finished.', FileLogger::LOG_TYPE_SYNC);
    }

    /**
     * Вспомогательный метод для извлечения данных формы из запроса.
     * @param array $keys Ключи для извлечения.
     * @param bool $allowMissing Разрешить отсутствующие ключи (для чекбоксов).
     * @return array
     */
    private function getFormDataFromRequest(array $keys, $allowMissing = false): array
    {
        $data = [];
        foreach ($keys as $key) {
            $value = \Tools::getValue($key); // Tools::getValue получает из POST или GET
            // Обработка имен с '[]' для мультиселектов
            $cleanKey = str_replace('[]', '', $key);

            if ($value !== false || $allowMissing) {
                 // Для мультиселектов Tools::getValue вернет массив, если данные пришли
                 // Если имя поля содержит '[]', сохраняем его без '[]' для удобства в хендлере
                 if(strpos($key, '[]') !== false) {
                     $data[$cleanKey] = is_array($value) ? $value : [];
                 } else {
                     $data[$cleanKey] = $value;
                 }
            } else {
                // Если ключ обязателен и отсутствует (и $allowMissing = false)
                // Можно добавить ошибку здесь или положиться на валидацию в хендлере
                 $data[$cleanKey] = null; // Или значение по умолчанию
            }
        }
        return $data;
    }

    protected function processModuleSettings() 
    {
        Configuration::updateValue(Bbminsync::CONFIG_ENVIRONMENT, \Tools::getValue(Bbminsync::CONFIG_ENVIRONMENT));
        $apiKey = \Tools::getValue(Bbminsync::CONFIG_API_KEY);

        if (empty($apiKey)) {
            $this->errors[] = $this->l('API Key is required.');
        } else {
            // Попытка проверить соединение с API при сохранении ключа
            $tempApiService = null;
            if (!class_exists('Bbminsync\Service\BigBuyApiService')) { // Убедимся, что класс загружен
                 require_once _PS_MODULE_DIR_ . $this->module->name . '/src/Service/BigBuyApiService.php';
            }
            if (class_exists('Bbminsync\Service\BigBuyApiService')) {
                 $tempApiService = new BigBuyApiService(
                    $apiKey,
                    \Tools::getValue(Bbminsync::CONFIG_ENVIRONMENT),
                    \Language::getIsoById((int)\Tools::getValue(Bbminsync::CONFIG_LANG_ID, $this->context->language->id)),
                    $this->getLogger()
                );
            }

            if ($tempApiService && !$tempApiService->testConnection()) {
                $this->errors[] = $this->l('Failed to connect to BigBuy API with the provided key or settings. Please check and try again.');
                $this->getLogger()->error('API Connection Test Failed during settings save.', FileLogger::LOG_TYPE_API);
            } else if ($tempApiService) {
                 Configuration::updateValue(Bbminsync::CONFIG_API_KEY, $apiKey);
                 $this->getLogger()->info('API Key seems valid and saved.', FileLogger::LOG_TYPE_API);
            } else {
                 $this->errors[] = $this->l('Could not initialize BigBuy API Service for connection test.');
            }
        }
        Configuration::updateValue(Bbminsync::CONFIG_LANG_ID, (int)\Tools::getValue(Bbminsync::CONFIG_LANG_ID));

        if (empty($this->errors)) {
            $this->confirmations[] = $this->l('Module settings saved successfully.'); // Используем confirmations для успеха
            $this->getLogger()->info('Module settings saved.');
        } else {
             $this->getLogger()->error('Error saving module settings: ' . implode('; ', $this->errors));
        }
    }

    protected function processSyncCategoriesAction() 
    {
        // Сначала сохраняем выбор категорий
        $selectedCategories = \Tools::getValue(Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON, []);
        if (!is_array($selectedCategories)) $selectedCategories = [];
        Configuration::updateValue(Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON, json_encode(array_map('intval', $selectedCategories)));
        $this->getLogger()->info('Category selection for sync saved: ' . json_encode($selectedCategories), FileLogger::LOG_TYPE_SYNC);

        // Затем запускаем синхронизацию
        $categorySyncService = $this->getCategorySyncService();
        if ($categorySyncService) {
            $this->getLogger()->info('Calling CategorySyncService->synchronizeSelectedCategories()', FileLogger::LOG_TYPE_SYNC);
            $result = $categorySyncService->synchronizeSelectedCategories();
            // Обработка результата
            if (isset($result['failed']) && $result['failed'] > 0) {
                $this->errors[] = sprintf($this->l('Category synchronization completed with %d failures. Check logs.'), $result['failed']);
            } else {
                 $this->confirmations[] = sprintf($this->l('Category synchronization completed. Created: %d, Updated: %d.'), $result['created'] ?? 0, $result['updated'] ?? 0);
            }
             $this->getLogger()->info('Category sync result: '.json_encode($result), FileLogger::LOG_TYPE_SYNC);
         } else {
            $this->errors[] = $this->l('Category Sync Service is unavailable.');
        }
    }

    protected function processSaveProductConfig() 
    {
        $productImportCategories = \Tools::getValue(Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON, []);
        if (!is_array($productImportCategories)) $productImportCategories = [];
        Configuration::updateValue(Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON, json_encode(array_map('intval', $productImportCategories)));

        $product_fields_to_save = [];
        foreach ($this->getProductFieldsInputsDefinition() as $field_input) {
            $key_in_config = str_replace(Bbminsync::CONFIG_PRODUCT_FIELDS_JSON . '_', '', $field_input['name']);
            $product_fields_to_save[$key_in_config] = (bool)\Tools::getValue($field_input['name']);
        }
        Configuration::updateValue(Bbminsync::CONFIG_PRODUCT_FIELDS_JSON, json_encode($product_fields_to_save));

        $this->confirmations[] = $this->l('Product import configuration saved.');
        $this->getLogger()->info('Product import configuration (categories and fields) saved.');
    }

    protected function processSyncProductsAction()
    {
        $productSyncService = $this->getProductSyncService();
        if ($productSyncService) {
            // ... (логика вызова сервиса и обработки результата как раньше) ...
            $this->getLogger()->info('Calling ProductSyncService->synchronizeSelectedProducts()', FileLogger::LOG_TYPE_SYNC);
            $result = $productSyncService->synchronizeSelectedProducts();
            if (isset($result['failed']) && $result['failed'] > 0) {
                $this->errors[] = sprintf($this->l('Product synchronization completed with %d failures. Check logs.'), $result['failed']);
            } else {
                 $this->confirmations[] = sprintf($this->l('Product synchronization completed. Created: %d, Updated: %d.'), $result['created'] ?? 0, $result['updated'] ?? 0);
            }
            $this->getLogger()->info('Product sync result: '.json_encode($result), FileLogger::LOG_TYPE_SYNC);

        } else {
            $this->errors[] = $this->l('Product Sync Service is unavailable.');
        }
    }

    protected function processClearLogsAction()
    {
        $this->getLogger()->clearLog(FileLogger::LOG_TYPE_SYNC);
        $this->getLogger()->clearLog(FileLogger::LOG_TYPE_API);
        $this->confirmations[] = $this->l('Logs cleared successfully.');
        $this->getLogger()->info('Logs cleared by admin.');
    }

    protected function getBigBuyCategoriesOptions($forProductImport = false)
    {
        // Сообщение по умолчанию, если что-то пойдет не так
        $defaultOptionsMessage = $forProductImport ? 
                                 $this->l('No categories are ready for product import. Sync in "Category Settings" first.') : 
                                 $this->l('API not configured or error loading categories');
        $defaultOptions = [['id_category_bigbuy' => '', 'name' => $defaultOptionsMessage]];
        
        $apiService = $this->getBigBuyApiService();
    
        if (!$apiService) {
            $this->getLogger()->error('getBigBuyCategoriesOptions: BigBuyApiService is not available. API Key, Environment or Language might be missing in config.', FileLogger::LOG_TYPE_API);
            return $defaultOptions;
        }
    
        $this->getLogger()->debug("getBigBuyCategoriesOptions: Called. ForProductImport: " . ($forProductImport ? 'Yes' : 'No'), FileLogger::LOG_TYPE_SYNC);
    
        $rawTaxonomiesToProcess = null; 
        $mappedAndReadyBigBuyIds = []; // Инициализируем здесь, чтобы переменная всегда была определена
    
        if ($forProductImport) {
            // --- ЛОГИКА ДЛЯ СЕЛЕКТОРА ТОВАРОВ (отображаем только выбранные и смапленные категории) ---
            $this->getLogger()->debug('getBigBuyCategoriesOptions (forProductImport=true): Preparing list of mapped and ready categories.', FileLogger::LOG_TYPE_SYNC);
    
            $selectedForCreationJson = Configuration::get(\Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON);
            $initialBigBuyIds = json_decode($selectedForCreationJson, true);
    
            if (empty($initialBigBuyIds) || !is_array($initialBigBuyIds)) {
                $this->getLogger()->warning('getBigBuyCategoriesOptions (forProductImport=true): No categories configured in "Category Settings" to use as a base for product import selection.', FileLogger::LOG_TYPE_SYNC);
                return [['id_category_bigbuy' => '', 'name' => $this->l('Please select and sync categories in "Category Settings" first.')]];
            }
            $this->getLogger()->debug('getBigBuyCategoriesOptions (forProductImport=true): Initial BigBuy IDs from config: [' . implode(', ', $initialBigBuyIds) . ']', FileLogger::LOG_TYPE_SYNC);
    
            $mappingRepo = $this->getMappingRepository();
            if ($mappingRepo) {
                foreach ($initialBigBuyIds as $bbId) {
                    $bbId = (int)$bbId;
                    $psId = $mappingRepo->getIdPrestaShop(MappingRepository::ENTITY_TYPE_CATEGORY, (string)$bbId);
                    $this->getLogger()->debug("getBigBuyCategoriesOptions (forProductImport=true): Checking BB ID {$bbId}. Found PS ID via mapping: " . ($psId ?: 'None'), FileLogger::LOG_TYPE_SYNC);
                    if ($psId) {
                        $categoryCheck = new \Category($psId, $this->context->language->id, $this->context->shop->id);
                        $isValidObject = \Validate::isLoadedObject($categoryCheck);
                        $this->getLogger()->debug("getBigBuyCategoriesOptions (forProductImport=true): PS Category ID {$psId} for BB ID {$bbId} - Validate::isLoadedObject: " . ($isValidObject ? 'Yes' : 'No'), FileLogger::LOG_TYPE_SYNC);
                        if ($isValidObject) {
                            $mappedAndReadyBigBuyIds[] = $bbId;
                        }
                    }
                }
            } else {
                $this->getLogger()->error('getBigBuyCategoriesOptions (forProductImport=true): MappingRepository unavailable.', FileLogger::LOG_TYPE_SYNC);
                return $defaultOptions;
            }
    
            if (empty($mappedAndReadyBigBuyIds)) {
                $this->getLogger()->warning('getBigBuyCategoriesOptions (forProductImport=true): No categories from "Category Settings" are currently mapped to existing PS categories.', FileLogger::LOG_TYPE_SYNC);
                return [['id_category_bigbuy' => '', 'name' => $this->l('No categories are ready for product import. Ensure they are synced and exist in PrestaShop.')]];
            }
            $this->getLogger()->debug('getBigBuyCategoriesOptions (forProductImport=true): Mapped and ready BigBuy IDs: [' . implode(', ', $mappedAndReadyBigBuyIds) . ']', FileLogger::LOG_TYPE_SYNC);
    
            $allTaxonomiesFromApi = $apiService->getTaxonomies(null, false);
            $this->getLogger()->debug('getBigBuyCategoriesOptions (forProductImport=true): API call for ALL taxonomies returned: ' . (is_array($allTaxonomiesFromApi) ? count($allTaxonomiesFromApi) . ' items' : gettype($allTaxonomiesFromApi)), FileLogger::LOG_TYPE_API);
    
            if ($allTaxonomiesFromApi && is_array($allTaxonomiesFromApi)) {
                $relevantTaxonomies = [];
                $foundIdsInApiList = []; // Для отладки
                foreach ($allTaxonomiesFromApi as $tax) {
                    if (isset($tax['id']) && in_array((int)$tax['id'], $mappedAndReadyBigBuyIds, true)) {
                        $relevantTaxonomies[] = $tax;
                        $foundIdsInApiList[] = (int)$tax['id'];
                    }
                }
                $this->getLogger()->debug('getBigBuyCategoriesOptions (forProductImport=true): Found ' . count($relevantTaxonomies) . ' relevant taxonomies. IDs found in API list: [' . implode(', ', $foundIdsInApiList) . ']', FileLogger::LOG_TYPE_SYNC);
                $rawTaxonomiesToProcess = $relevantTaxonomies;
    
                if (empty($rawTaxonomiesToProcess)) {
                     $this->getLogger()->warning('getBigBuyCategoriesOptions (forProductImport=true): None of the mapped BigBuy IDs (' . implode(', ', $mappedAndReadyBigBuyIds) . ') were found in the full taxonomy list from API, or the list was empty.', FileLogger::LOG_TYPE_SYNC);
                     return [['id_category_bigbuy' => '', 'name' => $this->l('Data for mapped categories not found in BigBuy.')]];
                }
            } else {
                $this->getLogger()->error('getBigBuyCategoriesOptions (forProductImport=true): Failed to get $allTaxonomiesFromApi (full list). API call returned: ' . gettype($allTaxonomiesFromApi), FileLogger::LOG_TYPE_API);
                $rawTaxonomiesToProcess = null;
            }
    
        } else {
            // --- ЛОГИКА ДЛЯ СЕЛЕКТОРА КАТЕГОРИЙ ("Category Settings") ---
            $this->getLogger()->debug('getBigBuyCategoriesOptions (forProductImport=false): Fetching all taxonomies.', FileLogger::LOG_TYPE_API);
            $rawTaxonomiesToProcess = $apiService->getTaxonomies(null, false);
            $this->getLogger()->debug('getBigBuyCategoriesOptions (forProductImport=false): API call for all taxonomies returned: ' . (is_array($rawTaxonomiesToProcess) ? count($rawTaxonomiesToProcess) . ' items' : gettype($rawTaxonomiesToProcess)), FileLogger::LOG_TYPE_API);
        }
    
        // Логируем $rawTaxonomiesToProcess ПЕРЕД тем, как он используется дальше для построения дерева
        $this->getLogger()->debug('getBigBuyCategoriesOptions: $rawTaxonomiesToProcess ready for tree building: ' . (is_array($rawTaxonomiesToProcess) ? count($rawTaxonomiesToProcess) . ' items' : gettype($rawTaxonomiesToProcess)), FileLogger::LOG_TYPE_SYNC);
        if (is_array($rawTaxonomiesToProcess) && count($rawTaxonomiesToProcess) > 0 && count($rawTaxonomiesToProcess) < 20) { // Логируем небольшой сэмпл
            $this->getLogger()->debug('getBigBuyCategoriesOptions: Sample $rawTaxonomiesToProcess: ' . json_encode(array_slice($rawTaxonomiesToProcess, 0, 10)), FileLogger::LOG_TYPE_SYNC);
        }
    
    
    // --- Общий код для построения дерева опций из $rawTaxonomiesToProcess ---
    if ($rawTaxonomiesToProcess && is_array($rawTaxonomiesToProcess)) {
        $formattedOptions = [];
        $taxonomiesById = [];       // Карта: ID_BigBuy => [данные категории]
        $childrenMap = [];          // Карта: Parent_ID_BigBuy => [массив ID дочерних категорий]

        foreach ($rawTaxonomiesToProcess as $tax) {
            if (!isset($tax['id']) || !isset($tax['name'])) {
                $this->getLogger()->warning('getBigBuyCategoriesOptions: Skipping invalid taxonomy entry (missing id or name) during map build: ' . json_encode($tax), FileLogger::LOG_TYPE_API);
                continue;
            }
            $id = (int)$tax['id'];
            // parentTaxonomy может отсутствовать или быть null для корневых категорий BigBuy,
            // которые не имеют родителя в общем дереве BigBuy (например, "Категории первого уровня").
            // Если parentTaxonomy = 0, это также часто означает корневой элемент.
            $parentId = isset($tax['parentTaxonomy']) ? (int)$tax['parentTaxonomy'] : 0;
            
            $taxonomiesById[$id] = $tax; // Сохраняем все данные таксономии
            $childrenMap[$parentId][] = $id;
        }
        
        $this->getLogger()->debug('getBigBuyCategoriesOptions: Built maps for tree. taxonomiesById count: ' . count($taxonomiesById) . '. childrenMap has ' . count($childrenMap) . ' parent entries. Root (0) children: ' . (isset($childrenMap[0]) ? count($childrenMap[0]) : '0'), FileLogger::LOG_TYPE_SYNC);

        // Вспомогательная функция для получения "хлебных крошек" (пути) для категории
        // Она будет использовать $taxonomiesById, которая содержит ТОЛЬКО категории из $rawTaxonomiesToProcess
        $getCategoryBreadcrumb = function($categoryId, $maxDepth = 3) use (&$taxonomiesById, &$getCategoryBreadcrumb) : string {
            if (!isset($taxonomiesById[$categoryId]) || $maxDepth <= 0) {
                return $taxonomiesById[$categoryId]['name'] ?? 'Unknown'; // Возвращаем имя текущей, если достигли глубины или родителя нет в наборе
            }
        
            $currentCategory = $taxonomiesById[$categoryId];
            $currentName = $currentCategory['name'] ?? 'Unnamed';
            $parentId = isset($currentCategory['parentTaxonomy']) ? (int)$currentCategory['parentTaxonomy'] : 0;
        
            if ($parentId != 0 && isset($taxonomiesById[$parentId])) {
                // Рекурсивно получаем путь родителя и добавляем текущее имя
                return $getCategoryBreadcrumb($parentId, $maxDepth - 1) . ' > ' . $currentName;
            } else {
                // Это корневой элемент в текущем наборе $taxonomiesById или достигли предела глубины для пути
                return $currentName;
            }
        };


        // Рекурсивная функция для построения дерева опций
        $buildOptionsTreeRecursive = function ($currentParentId, $level) use (
            &$formattedOptions, 
            &$taxonomiesById, 
            &$childrenMap, 
            &$buildOptionsTreeRecursive,
            &$getCategoryBreadcrumb // Передаем функцию для хлебных крошек
        ) {
            if (!isset($childrenMap[$currentParentId])) {
                return; 
            }
            
            $childrenIds = $childrenMap[$currentParentId];
            usort($childrenIds, function ($id_a, $id_b) use (&$taxonomiesById) {
                $name_a = $taxonomiesById[$id_a]['name'] ?? '';
                $name_b = $taxonomiesById[$id_b]['name'] ?? '';
                return strcmp((string)$name_a, (string)$name_b);
            });

            foreach ($childrenIds as $childId) {
                if (!isset($taxonomiesById[$childId])) {
                     $this->getLogger()->warning("buildOptionsTreeRecursive: Data for child ID {$childId} (parent {$currentParentId}) not found in taxonomiesById map. Skipping.", FileLogger::LOG_TYPE_SYNC);
                     continue;
                }
                
                $tax = $taxonomiesById[$childId];
                $prefix = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', $level); // Отступ для визуальной иерархии
                
                // Формируем отображаемое имя: Отступ + Полный Путь > Имя (ID)
                // $getCategoryBreadcrumb будет строить путь на основе категорий, доступных в $taxonomiesById (т.е. из $rawTaxonomiesToProcess)
                $fullPathDisplayName = $getCategoryBreadcrumb($childId);
                $displayName = $prefix . $fullPathDisplayName . ' (ID: ' . $tax['id'] . ')';
                
                $this->getLogger()->debug("buildOptionsTreeRecursive: Adding option (L{$level}, P{$currentParentId}): '{$displayName}' (Original Name: '{$tax['name']}')", FileLogger::LOG_TYPE_SYNC);

                $formattedOptions[] = [
                    'id_category_bigbuy' => $tax['id'], 
                    'name' => $displayName 
                ];
                $buildOptionsTreeRecursive($childId, $level + 1);
            }
        };
        
        $this->getLogger()->debug('getBigBuyCategoriesOptions: Starting tree build from parent ID 0.', FileLogger::LOG_TYPE_SYNC);
        // Начинаем построение для элементов, у которых parentId = 0 (или чей родитель не в $taxonomiesById)
        // Сначала обработаем явные корневые (parentId = 0)
        if (isset($childrenMap[0])) {
            $buildOptionsTreeRecursive(0, 0);
        }

        // Затем обработаем "осиротевшие" ветки (актуально, если $rawTaxonomiesToProcess отфильтрован)
        // Это те, у кого parentId != 0, но этого parentId нет в $taxonomiesById (т.е. родитель не в текущем наборе)
        $processedInMainTree = array_column($formattedOptions, 'id_category_bigbuy');
        foreach ($taxonomiesById as $id => $taxData) {
            if (in_array($id, $processedInMainTree)) {
                continue; // Уже обработан в основном дереве
            }
            $parentId = isset($taxData['parentTaxonomy']) ? (int)$taxData['parentTaxonomy'] : 0;
            if ($parentId != 0 && !isset($taxonomiesById[$parentId])) {
                // Это "сирота" верхнего уровня для текущего набора
                $this->getLogger()->debug('getBigBuyCategoriesOptions: Processing orphan branch starting with ID: ' . $id, FileLogger::LOG_TYPE_SYNC);
                $fullPathDisplayName = $getCategoryBreadcrumb($id); // Получаем полный путь
                $displayName = $fullPathDisplayName . ' (ID: ' . $id . ')'; // Без префикса отступа, т.к. это "новый корень"
                $formattedOptions[] = ['id_category_bigbuy' => $id, 'name' => $displayName];
                $this->getLogger()->debug("buildOptionsTreeRecursive: Adding ORPHAN ROOT option: '{$displayName}'", FileLogger::LOG_TYPE_SYNC);
                $buildOptionsTreeRecursive($id, 1); // Строим детей этой "сироты" с level 1
            }
        }
        
        // Удаляем дубликаты, если они могли возникнуть из-за сложной логики обработки "сирот"
        // (маловероятно при текущей логике, но для безопасности)
        // $formattedOptions = array_unique($formattedOptions, SORT_REGULAR); // Не сработает для многомерных
        // Более надежный способ удаления дубликатов по 'id_category_bigbuy'
        $uniqueFormattedOptions = [];
        $tempIds = [];
        foreach ($formattedOptions as $opt) {
            if (!in_array($opt['id_category_bigbuy'], $tempIds)) {
                $uniqueFormattedOptions[] = $opt;
                $tempIds[] = $opt['id_category_bigbuy'];
            }
        }
        $formattedOptions = $uniqueFormattedOptions;
        // Сортируем итоговый список, чтобы "осиротевшие" ветки не нарушали общий порядок (опционально)
        // usort($formattedOptions, function($a, $b) { return strcmp($a['name'], $b['name']); });


        if (!empty($formattedOptions)) {
            $this->getLogger()->debug('getBigBuyCategoriesOptions: Successfully built category options tree. Total options: ' . count($formattedOptions), FileLogger::LOG_TYPE_SYNC);
            return $formattedOptions;
        } else {
            $logMsg = 'getBigBuyCategoriesOptions: Formatted category options list is empty after tree building.';
            $uiMsg = $this->l('No categories could be structured from BigBuy data.');
            if ($forProductImport) {
                 $logMsg .= ' (ForProductImport=true)';
                 $uiMsg = $this->l('No mapped and ready categories found to display.');
            } else {
                 $logMsg .= ' (ForProductImport=false)';
            }
            $this->getLogger()->warning($logMsg, FileLogger::LOG_TYPE_SYNC);
            return [['id_category_bigbuy' => '', 'name' => $uiMsg]];
        }

    } elseif ($rawTaxonomiesToProcess === []) { 
        $logMessage = 'getBigBuyCategoriesOptions: No taxonomies to display (API returned empty array or filtering resulted in empty).';
        $uiMessage = $this->l('No categories returned from BigBuy.');
        if ($forProductImport) {
            $logMessage .= ' (ForProductImport=true)';
            $uiMessage = $this->l('No categories are currently ready for product import.');
            // $initialBigBuyIds и $mappedAndReadyBigBuyIds определены только в ветке $forProductImport=true
            // Мы должны убедиться, что они доступны здесь, если хотим их использовать в логе.
            // Для простоты, я убрал их из этого лога, т.к. они могут быть не определены, если $forProductImport = false.
        } else {
            $logMessage .= ' (ForProductImport=false)';
        }
        $this->getLogger()->info($logMessage, FileLogger::LOG_TYPE_API);
        return [['id_category_bigbuy' => '', 'name' => $uiMessage]];

    } else { 
        // $rawTaxonomiesToProcess === null (ошибка получения данных от API в самом начале)
        $this->getLogger()->warning('getBigBuyCategoriesOptions: $rawTaxonomiesToProcess is null, API call likely failed or returned non-array. Using default options message.', FileLogger::LOG_TYPE_SYNC);
        // Используем $defaultOptions, определенную в самом начале метода
        return $defaultOptions; 
    }
    // Запасной return, если ни одно из условий выше не сработало
    return $defaultOptions; 
}

    public function initContent()
    {
        $this->getLogger()->info('AdminBbminsyncConfigController: Entering initContent.', FileLogger::LOG_TYPE_SYNC);
        // echo '<h1>DEBUG: Start initContent</h1>'; // Временный вывод на экран
        $this->getLogger()->debug('AdminBbminsyncConfigController: About to call parent::initContent().', FileLogger::LOG_TYPE_SYNC);
        parent::initContent();
        $this->getLogger()->debug('AdminBbminsyncConfigController: parent::initContent() finished.', FileLogger::LOG_TYPE_SYNC);

        $formProvider = $this->getFormProvider();
        $this->getLogger()->debug('AdminBbminsyncConfigController: getFormProvider() called.', FileLogger::LOG_TYPE_SYNC);

        if (!$formProvider) {
            // Ошибка уже должна быть в $this->errors
            $this->getLogger()->error('AdminBbminsyncConfigController: FormProvider is null, exiting initContent.', FileLogger::LOG_TYPE_SYNC);
            return;
        }
        $this->getLogger()->debug('AdminBbminsyncConfigController: FormProvider obtained successfully. Proceeding to generate forms.', FileLogger::LOG_TYPE_SYNC);

        $output = ''; // Собираем HTML всех форм

        // 1. Форма настроек модуля
        $this->getLogger()->debug('AdminBbminsyncConfigController: Generating Module Settings form.', FileLogger::LOG_TYPE_SYNC);
        $helperSettings = $this->createHelperForm(); // Создаем экземпляр HelperForm
        $helperSettings->submit_action = 'submitModuleSettings'; // Уникальный action
        $helperSettings->tpl_vars['fields_value'] = $this->getGeneralSettingsValues();
        $settingsFields = $formProvider->getModuleSettingsFields();
        // Динамически добавляем опции для языка
        foreach ($settingsFields['form']['input'] as $key => $input) {
            if ($input['name'] === \Bbminsync::CONFIG_LANG_ID) {
                $settingsFields['form']['input'][$key]['options'] = [
                    'query' => \Language::getLanguages(true, $this->context->shop->id),
                    'id' => 'id_lang',
                    'name' => 'name',
                ];
                break;
            }
        }
        $this->getLogger()->debug('AdminBbminsyncConfigController: Module Settings form data prepared. Generating HTML.', FileLogger::LOG_TYPE_SYNC);
        $output .= $helperSettings->generateForm([$settingsFields]);

        // 2. Форма управления категориями
        $this->getLogger()->debug('AdminBbminsyncConfigController: Generating Category Management form.', FileLogger::LOG_TYPE_SYNC);
        $helperCategories = $this->createHelperForm();
        $helperCategories->submit_action = 'submitSyncCategories';
        $helperCategories->tpl_vars['fields_value'] = $this->getCategoryManagementValues();
        $categoryFields = $formProvider->getCategoryManagementFields();
        // Динамически добавляем опции для селектора категорий
        foreach ($categoryFields['form']['input'] as $key => $input) {
            if (strpos($input['name'], \Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON) === 0) {
                $categoryFields['form']['input'][$key]['options'] = [
                    'query' => $this->getBigBuyCategoriesOptions(), // Загружаем опции
                    'id' => 'id_category_bigbuy',
                    'name' => 'name',
                ];
                break;
            }
        }
        $this->getLogger()->debug('AdminBbminsyncConfigController: Category Management form data prepared. Generating HTML.', FileLogger::LOG_TYPE_SYNC);
        $output .= $helperCategories->generateForm([$categoryFields]);

        // 3. Форма настроек импорта товаров
        $this->getLogger()->debug('AdminBbminsyncConfigController: Generating Product Import Settings form.', FileLogger::LOG_TYPE_SYNC);
        $helperProducts = $this->createHelperForm();
        $helperProducts->submit_action = 'submitSaveProductConfig';
        $helperProducts->tpl_vars['fields_value'] = $this->getProductImportSettingsValues();
        $productFieldsDefinition = $this->getProductFieldsInputsDefinition(); // Получаем чекбоксы
        $productSettingsFields = $formProvider->getProductImportSettingsFields($productFieldsDefinition);
        // Динамически добавляем опции для селектора категорий товаров
        foreach ($productSettingsFields['form']['input'] as $key => $input) {
            if (strpos($input['name'], \Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON) === 0) {
            $optionsForProductSelect = $this->getBigBuyCategoriesOptions(true);
            // входим в лог
            $this->getLogger()->debug(
                'initContent (Products Form): Options received from getBigBuyCategoriesOptions(true): ' . 
                (is_array($optionsForProductSelect) ? count($optionsForProductSelect) . ' items. First item: ' . json_encode(reset($optionsForProductSelect)) : gettype($optionsForProductSelect)),
                FileLogger::LOG_TYPE_SYNC
            );

            // Проверка, что мы получили не сообщение об ошибке по умолчанию
            if (count($optionsForProductSelect) === 1 && isset($optionsForProductSelect[0]['id_category_bigbuy']) && $optionsForProductSelect[0]['id_category_bigbuy'] === '') {
                $this->getLogger()->warning('initContent (Products Form): getBigBuyCategoriesOptions(true) returned default error/empty message. Using it as is.', FileLogger::LOG_TYPE_SYNC);
                // В этом случае $optionsForProductSelect уже содержит сообщение об ошибке
                // и мы его передадим в 'query'. HelperForm должен это отобразить.
                }
                $productSettingsFields['form']['input'][$key]['options'] = [
                    'query' => $this->getBigBuyCategoriesOptions(true), // Загружаем опции (флаг для товаров)
                    'id' => 'id_category_bigbuy',
                    'name' => 'name',
                ];
                break;
            }
        }
        $this->getLogger()->debug('AdminBbminsyncConfigController: Product Import Settings form data prepared. Generating HTML.', FileLogger::LOG_TYPE_SYNC);
        $output .= $helperProducts->generateForm([$productSettingsFields]);

        //Перевозчики
        $this->getLogger()->info("Rendering Carrier Management Form.", FileLogger::LOG_TYPE_SYNC);

    $bigBuyCarriersData = [];
    $apiService = $this->getBigBuyApiService(); 

    if (!$apiService) {
        // getBigBuyApiService уже должен был добавить ошибку в $this->errors и залогировать
        // $this->errors[] = $this->module->l('BigBuy API Service is not available.', 'AdminBbminsyncConfigController');
    } else {
        $bigBuyCarriersData = $apiService->getShippingCarriers();
        if ($bigBuyCarriersData === null) {
            $this->errors[] = $this->module->l('Could not retrieve carriers list from BigBuy. Check API logs.', 'AdminBbminsyncConfigController');
            $bigBuyCarriersData = []; 
        }
        // Сообщение о пустом списке теперь обрабатывается в buildCarriersTableHtml
    }
    
    $formProvider = $this->getFormProvider();
    if (!$formProvider) {
         $this->errors[] = $this->module->l('Form Provider is not available.', 'AdminBbminsyncConfigController');
         // Возвращаем HTML с ошибкой, если FormProvider не удалось получить
         return $this->module->displayError($this->module->l('Critical error: Form Provider service could not be loaded.', 'AdminBbminsyncConfigController'));
    }
    
    // Вызываем getCarrierManagementFields БЕЗ второго аргумента (refreshButtonHtml)
    $fieldsFormArray = $formProvider->getCarrierManagementFields($bigBuyCarriersData); 

    $helperCarriers = $this->createHelperForm(); 
    // $helper->submit_action = 'submitSomeActionForCarriers'; // Если бы были поля для сохранения
    $helperCarriers->show_toolbar = false; // Скрываем стандартную панель кнопок, так как кнопка "Refresh" встроена в HTML
    // $helper->title = $this->module->l('BigBuy Carrier Management', 'AdminBbminsyncConfigController'); // Заголовок уже есть в 'legend' формы
    $output .= $helperCarriers->generateForm($fieldsFormArray); 
        

        // 4. Форма действий и логов
        $this->getLogger()->debug('AdminBbminsyncConfigController: Generating Actions and Logs form.', FileLogger::LOG_TYPE_SYNC);
        $helperActions = $this->createHelperForm();
        $helperActions->submit_action = ''; // Нет submit
        $helperActions->token = \Tools::getAdminTokenLite('AdminBbminsyncConfig');
        // Добавляем значения для логов в tpl_vars
        $helperActions->tpl_vars['fields_value'] = [
            'sync_log_display' => htmlentities($this->getLogger()->getLogContent(FileLogger::LOG_TYPE_SYNC, 50)),
            'api_log_display' => htmlentities($this->getLogger()->getLogContent(FileLogger::LOG_TYPE_API, 50)),
        ];
        // Получаем URL для кнопок
        $syncProductsUrl = $this->context->link->getAdminLink('AdminBbminsyncConfig') . '&action=syncProductsNow&token=' . $helperActions->token;
        $clearLogsUrl = $this->context->link->getAdminLink('AdminBbminsyncConfig') . '&action=clearLogs&token=' . $helperActions->token;
        $cronInfoHtml = $this->getCronInfoHtml();
        $actionsFields = $formProvider->getActionsAndLogsFields($syncProductsUrl, $clearLogsUrl, $cronInfoHtml);
        $this->getLogger()->debug('AdminBbminsyncConfigController: Actions and Logs form data prepared. Generating HTML.', FileLogger::LOG_TYPE_SYNC);
        $output .= $helperActions->generateForm([$actionsFields]);

        $this->getLogger()->debug('AdminBbminsyncConfigController: initContent - Generated $output length: ' . Tools::strlen($output), FileLogger::LOG_TYPE_SYNC);
        if (empty($output)) {
            $this->getLogger()->warning('AdminBbminsyncConfigController: initContent - $output is empty before assigning to $this->content!', FileLogger::LOG_TYPE_SYNC);
        }


    $this->getLogger()->info('AdminBbminsyncConfigController: initContent - Assigned $output to $this->content.', FileLogger::LOG_TYPE_SYNC);
    $this->context->smarty->assign('bbminsync_module_forms', $output); // Передаем через кастомную переменную
    $this->getLogger()->info('AdminBbminsyncConfigController: initContent - Assigned $output to Smarty variable bbminsync_module_forms.', FileLogger::LOG_TYPE_SYNC);
    $this->template = 'configure.tpl'; // Используем основной шаблон конфигурации
        $this->getLogger()->info('AdminBbminsyncConfigController: initContent finished successfully.', FileLogger::LOG_TYPE_SYNC);
    }

}