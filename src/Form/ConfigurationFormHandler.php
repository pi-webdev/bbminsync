<?php
/**
* 2007-2025 Piunoff.eu
*
* NOTICE OF LICENSE
*
* @author    Deniss Piunoff <deniss@piunoff.eu>
* @copyright 2007-2025 Piunoff.eu
* @license   https://opensource.org/license/osl-3-0-php Licensed under the Open Software License version 3.0
* @link      https://www.piunoff.eu
*/

namespace Bbminsync\Form;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Bbminsync\Logger\FileLogger;
use Bbminsync\Service\BigBuyApiService;
use Bbminsync\Service\CategorySyncService;
use Configuration;

class ConfigurationFormHandler
{
    private $logger;
    private $module; // Используем единое имя свойства

    public function __construct(FileLogger $logger, \Bbminsync $module)
    {
        $this->logger = $logger;
        $this->module = $module; // Присваиваем правильное свойство
    }

    /**
     * Обрабатывает сохранение основных настроек модуля.
     */
    public function handleModuleSettings(array $formData): array
    {
        $errors = [];
        $confirmations = [];

        $apiKey = $formData[\Bbminsync::CONFIG_API_KEY] ?? null;

        if (empty($apiKey)) {
            $errors[] = $this->module->l('API Key is required.', 'configurationformhandler');
        } else {
            try {
                $environment = $formData[\Bbminsync::CONFIG_ENVIRONMENT] ?? 'sandbox';
                $langIso = \Language::getIsoById((int)($formData[\Bbminsync::CONFIG_LANG_ID] ?? \Configuration::get('PS_LANG_DEFAULT')));

                // Используем правильный, полный конструктор
                $testApiService = new BigBuyApiService($apiKey, $environment, $langIso, $this->logger);

                if ($testApiService->testConnection()) {
                    $environment = $formData[\Bbminsync::CONFIG_ENVIRONMENT] ?? 'sandbox';
                    $langId = (int)($formData[\Bbminsync::CONFIG_LANG_ID] ?? \Configuration::get('PS_LANG_DEFAULT'));

                    \Configuration::updateValue(\Bbminsync::CONFIG_API_KEY, $apiKey);
                    \Configuration::updateValue(\Bbminsync::CONFIG_ENVIRONMENT, $environment);
                    \Configuration::updateValue(\Bbminsync::CONFIG_LANG_ID, $langId);
                    
                    $confirmations[] = $this->module->l('API connection successful and settings saved.', 'configurationformhandler');
                } else {
                    $errors[] = $this->module->l('Failed to connect to BigBuy API with the provided key.', 'configurationformhandler');
                }
            } catch (\Exception $e) {
                $errors[] = $this->module->l('An error occurred while testing API connection.', 'configurationformhandler');
                $this->logger->error("Error in handleModuleSettings: " . $e->getMessage(), FileLogger::LOG_TYPE_SYNC);
            }
        }

        return ['success' => empty($errors), 'errors' => $errors, 'confirmations' => $confirmations];
    }

    /**
     * Обрабатывает сохранение и запуск синхронизации категорий.
     */
    public function handleSyncCategories(array $formData, ?CategorySyncService $categorySyncService): array
    {
        $errors = [];
        $confirmations = [];

        $selectedCategories = $formData[\Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON] ?? [];
        if (!is_array($selectedCategories)) {
            $selectedCategories = [];
        }
        $selectedCategories = array_filter(array_map('intval', $selectedCategories));

        \Configuration::updateValue(\Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON, json_encode($selectedCategories));
        $confirmations[] = $this->module->l('Category selection saved.', 'configurationformhandler');
        
        if ($categorySyncService) {
            // Передаем свежие данные напрямую, чтобы избежать проблем с кешем
            $result = $categorySyncService->synchronizeSelectedCategories($selectedCategories);
            
            if (!empty($result['failed'])) {
                $errors[] = sprintf($this->module->l('Category synchronization completed with %d failures.', 'configurationformhandler'), $result['failed']);
            }
            // Добавляем сообщен��е о результате в любом случае
            $confirmations[] = sprintf($this->module->l('Sync result: Created %d, Updated %d.', 'configurationformhandler'), $result['created'] ?? 0, $result['updated'] ?? 0);
        } else {
            $errors[] = $this->module->l('Category Sync Service is unavailable.', 'configurationformhandler');
        }

        return ['success' => empty($errors), 'errors' => $errors, 'confirmations' => $confirmations];
    }

     /**
     * Обрабатывает сохранение настроек импорта товаров.
     */
    public function handleSaveProductConfig(array $formData, array $productFieldsDefinition): array
    {
        $productImportCategories = $formData[\Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON] ?? [];
        if (!is_array($productImportCategories)) {
            $productImportCategories = [];
        }
        $productImportCategories = array_filter(array_map('intval', $productImportCategories));
        \Configuration::updateValue(\Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON, json_encode($productImportCategories));

        $product_fields_to_save = [];
        foreach ($productFieldsDefinition as $field_input) {
            $formFieldName = $field_input['name'];
            $key_in_config = str_replace(\Bbminsync::CONFIG_PRODUCT_FIELDS_JSON . '_', '', $formFieldName);
            $product_fields_to_save[$key_in_config] = isset($formData[$formFieldName]) ? (bool)$formData[$formFieldName] : false;
        }
        \Configuration::updateValue(\Bbminsync::CONFIG_PRODUCT_FIELDS_JSON, json_encode($product_fields_to_save));

        return [
            'success' => true,
            'errors' => [],
            'confirmations' => [$this->module->l('Product import configuration saved.', 'configurationformhandler')]
        ];
    }
}
