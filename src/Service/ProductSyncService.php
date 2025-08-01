<?php
/**
* 2007-2025 Piunoff.eu
*
* NOTICE OF LICENSE
*
*
*
*Licensed under the Open Software License version 3.0
*
*
*
*
*  @author    Deniss Piunoff <deniss@piunoff.eu>
*  @copyright 2007-2025 Piunoff.eu
*  @license   https://opensource.org/license/osl-3-0-php Licensed under the Open Software License version 3.0
*  @link      https://www.piunoff.eu
*/

namespace Bbminsync\Service;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Bbminsync\Logger\FileLogger;
use Bbminsync\Repository\MappingRepository;
// PrestaShop Core/Adapter classes - убедитесь, что неймспейсы соответствуют вашей версии PrestaShop
// Для PS 1.7+ обычно они в PrestaShop\PrestaShop\Adapter\Entity\
// Для PS 8+ могут быть и прямые классы без Adapter
use PrestaShop\PrestaShop\Adapter\Entity\Language; // или просто \Language
use PrestaShop\PrestaShop\Adapter\Entity\Product;  // или просто \Product
use PrestaShop\PrestaShop\Adapter\Entity\StockAvailable; // или просто \StockAvailable
use PrestaShop\PrestaShop\Adapter\Entity\Image; // или просто \Image
use PrestaShop\PrestaShop\Adapter\Entity\Manufacturer; // или просто \Manufacturer
// use PrestaShop\PrestaShop\Adapter\Entity\SpecificPrice; // Не используется в коде, но было в use

use Configuration;
use Context;
use Tools;
use Shop;
use Validate;
use Category; // Добавлено, т.к. используется new \Category
use Bbminsync; // Модуль
class ProductSyncService
{
    private $bigBuyApiService;
    private $mappingRepository;
    private $logger;
    private $context;
    private $productFieldsToSync;
    private $moduleInstance;

    const DEFAULT_TAX_RULE_GROUP_ID = 0;

    public function __construct(
        BigBuyApiService $bigBuyApiService,
        MappingRepository $mappingRepository,
        FileLogger $logger,
        Context $context = null, // Use direct class name
        \Bbminsync $moduleInstance
    ) {
        $this->bigBuyApiService = $bigBuyApiService;
        $this->mappingRepository = $mappingRepository;
        $this->logger = $logger;
        $this->context = $context ?: Context::getContext();
        $this->moduleInstance = $moduleInstance;
        $this->loadProductFieldsConfig();
    }

    private function loadProductFieldsConfig()
    {
        $jsonConfig = Configuration::get(\Bbminsync::CONFIG_PRODUCT_FIELDS_JSON);
        $this->productFieldsToSync = json_decode($jsonConfig, true);
        if (!is_array($this->productFieldsToSync) || empty($this->productFieldsToSync)) {
            if ($this->moduleInstance && method_exists($this->moduleInstance, 'getDefaultProductFieldsSelection')) {
                $this->productFieldsToSync = $this->moduleInstance->getDefaultProductFieldsSelection();
            } else {
                // Значения по умолчанию, если конфигурация не найдена
                $this->productFieldsToSync = [
                    'name' => true, 'price' => true, 'quantity' => true, 'images' => true, 'reference' => true,
                    'short_description' => true, 'long_description' => true, 'condition' => true,
                    'ean13' => true, 'weights' => true, 'sizes' => true, 'manufacturer_name' => true,
                ];
                $this->logger->warning('Product fields config not found or module instance/method unavailable, using hardcoded defaults in ProductSyncService.', FileLogger::LOG_TYPE_SYNC);
            }
        }
    }

    private function findFirstLevelParent(int $childCategoryId, array &$taxonomiesByIdMap): int
    {
        // Ваша существующая реализация этого метода
        $this->logger->debug("findFirstLevelParent: Attempting to find first-level parent for BB Cat ID {$childCategoryId}.", FileLogger::LOG_TYPE_SYNC);
        $currentId = $childCategoryId;
        $visited = [$currentId]; // Initialize with the starting ID
        $maxDepth = 20; // Protection against infinite loops
        $depth = 0;

        while (isset($taxonomiesByIdMap[$currentId]) && $depth < $maxDepth) {
            $categoryData = $taxonomiesByIdMap[$currentId];
            $parentId = isset($categoryData['parentTaxonomy']) ? (int)$categoryData['parentTaxonomy'] : 0;
            $categoryName = $categoryData['name'] ?? 'N/A';
            $this->logger->debug("findFirstLevelParent: Current BB Cat ID {$currentId} ('{$categoryName}'), its parentTaxonomy ID: {$parentId}.", FileLogger::LOG_TYPE_SYNC);

            if ($parentId === 0) {
                $this->logger->info("findFirstLevelParent: BB Cat ID {$currentId} ('{$categoryName}') is a first-level category (parentTaxonomy is 0).", FileLogger::LOG_TYPE_SYNC);
                return $currentId;
            }
            if (!isset($taxonomiesByIdMap[$parentId])) {
                $this->logger->warning("findFirstLevelParent: ParentTaxonomy ID {$parentId} for BB Cat ID {$currentId} not found in the provided taxonomy map. Considering {$currentId} as a first-level for API.", FileLogger::LOG_TYPE_SYNC);
                return $currentId; // Treat as root if parent is missing from map
            }
            if (in_array($parentId, $visited)) {
                $this->logger->error("findFirstLevelParent: Cycle detected for BB Cat ID {$childCategoryId}. Path: [" . implode(' -> ', $visited) . " -> {$parentId}]. Returning current ID {$currentId} as fallback.", FileLogger::LOG_TYPE_SYNC);
                return $currentId; // Break cycle
            }
            $visited[] = $parentId;
            $currentId = $parentId;
            $depth++;
        }

        if ($depth >= $maxDepth) {
             $this->logger->error("findFirstLevelParent: Exceeded max depth ({$maxDepth}) for BB Cat ID {$childCategoryId}. Path: [" . implode(' -> ', $visited) . "]. Returning last known ID: {$currentId}.", FileLogger::LOG_TYPE_SYNC);
             return $currentId; // Return last known ID before exceeding depth
        }
        // Fallback if $childCategoryId itself was not in $taxonomiesByIdMap
        $this->logger->warning("findFirstLevelParent: Could not determine first-level parent for BB Cat ID {$childCategoryId} (path ended unexpectedly or original ID not in map). Using original ID {$childCategoryId} as fallback.", FileLogger::LOG_TYPE_SYNC);
        return $childCategoryId;
    }
    
    // getAllDescendantIds - не используется в этой версии, но может быть полезен

    /**
     * Оптимизированный метод синхронизации товаров.
     * Обрабатывает каждый уникальный товар BigBuy один раз, затем связывает со всеми категориями.
     */
    public function synchronizeSelectedProducts(): array
    {
        $this->logger->info('Starting OPTIMIZED product synchronization process...', FileLogger::LOG_TYPE_SYNC);
        $this->loadProductFieldsConfig(); // Убедимся, что конфигурация полей загружена

        $productImportCatIdsJson = Configuration::get(\Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON);
        $userSelectedTargetBigBuyCategoryIds = json_decode($productImportCatIdsJson, true);

        if (empty($userSelectedTargetBigBuyCategoryIds) || !is_array($userSelectedTargetBigBuyCategoryIds)) {
            $this->logger->warning('No BigBuy categories selected for product import or invalid format.', FileLogger::LOG_TYPE_SYNC);
            return ['created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0, 'message' => $this->moduleInstance->l('No categories selected for product import.', 'productsyncservice')];
        }

        $this->logger->info('User selected Target BB Category IDs for product import: ' . implode(', ', $userSelectedTargetBigBuyCategoryIds), FileLogger::LOG_TYPE_SYNC);
        $this->logger->info('Product fields to sync: ' . json_encode($this->productFieldsToSync), FileLogger::LOG_TYPE_SYNC);

        $activeLanguages = Language::getLanguages(true, $this->context->shop->id);
        $defaultLangId = (int)Configuration::get('PS_LANG_DEFAULT');
        
        $results = ['created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0, 'message' => ''];

        $this->logger->info("ProductSync: Fetching full taxonomy tree from BigBuy...", FileLogger::LOG_TYPE_API);
        $allTaxonomiesFromApi = $this->bigBuyApiService->getTaxonomies(null, false);
        if (!$allTaxonomiesFromApi || !is_array($allTaxonomiesFromApi)) {
            $this->logger->error("ProductSync: Failed to fetch the full taxonomy tree from BigBuy. Aborting product sync.", FileLogger::LOG_TYPE_API);
            $results['message'] = $this->moduleInstance->l('Error: Could not fetch category tree from BigBuy.', 'productsyncservice');
            return $results; // Возвращаем $results, а не results без $
        }
        $taxonomiesByIdMap = [];
        foreach ($allTaxonomiesFromApi as $tax) {
            if (isset($tax['id'])) {
                $taxonomiesByIdMap[(int)$tax['id']] = $tax;
            }
        }
        $this->logger->info("ProductSync: Successfully mapped " . count($taxonomiesByIdMap) . " BigBuy taxonomies by ID.", FileLogger::LOG_TYPE_API);

        // --- Фаза 1: Группировка выбранных категорий по их родительским API-категориям ---
        $this->logger->info("Phase 1: Grouping selected categories by their API parent...", FileLogger::LOG_TYPE_SYNC);
        $parentToChildrenMap = [];
        foreach ($userSelectedTargetBigBuyCategoryIds as $targetBigBuyCategoryId) {
            $apiParentTaxonomyId = $this->findFirstLevelParent($targetBigBuyCategoryId, $taxonomiesByIdMap);
            $parentToChildrenMap[$apiParentTaxonomyId][] = $targetBigBuyCategoryId;
        }
        $this->logger->info("Phase 1: Grouped " . count($userSelectedTargetBigBuyCategoryIds) . " selections into " . count($parentToChildrenMap) . " unique API parent categories.", FileLogger::LOG_TYPE_SYNC);

        // --- Фаза 2: Агрегация данных об уникальных товарах и их категориях PS ---
        $this->logger->info("Phase 2: Aggregating unique product data and their PS category mappings...", FileLogger::LOG_TYPE_SYNC);
        $uniqueProductAggregatedData = [];

        foreach ($parentToChildrenMap as $apiParentTaxonomyId => $childBigBuyCategoryIds) {
            $apiParentTaxonomyName = $taxonomiesByIdMap[$apiParentTaxonomyId]['name'] ?? 'N/A';
            $this->logger->info("--- Aggregating for API Parent ID: {$apiParentTaxonomyId} ('{$apiParentTaxonomyName}') ---", FileLogger::LOG_TYPE_SYNC);

            // Получаем товары для родительской API-категории ОДИН РАЗ
            $productsInApiParent = $this->bigBuyApiService->getProductsByCategory($apiParentTaxonomyId);

            // Проверяем на ошибку ОДИН РАЗ
            if ($productsInApiParent === null || (is_array($productsInApiParent) && (isset($productsInApiParent['error']) || isset($productsInApiParent['code'])))) {
                $this->logger->error("ProductSync: Failed to get products for API Parent Taxonomy ID {$apiParentTaxonomyId}. API Response: " . json_encode($productsInApiParent) . ". Skipping this parent and its " . count($childBigBuyCategoryIds) . " children.", FileLogger::LOG_TYPE_API);
                continue; // Переходим к следующей родительской API-категории
            }
            if (empty($productsInApiParent)) {
                $this->logger->info("ProductSync: No products found under API Parent {$apiParentTaxonomyId}. Skipping.", FileLogger::LOG_TYPE_SYNC);
                continue;
            }
            $this->logger->debug("ProductSync: Fetched " . count($productsInApiParent) . " products for API Parent {$apiParentTaxonomyId}.", FileLogger::LOG_TYPE_API);

            // Теперь итерируем дочерние категории, которые относятся к этому родителю
            foreach ($childBigBuyCategoryIds as $targetBigBuyCategoryIdFromUser) {
                $targetBigBuyCategoryIdFromUser = (int)$targetBigBuyCategoryIdFromUser;
                $targetCategoryNameFromMap = $taxonomiesByIdMap[$targetBigBuyCategoryIdFromUser]['name'] ?? 'N/A';
                $this->logger->debug("--- Processing child selection: {$targetBigBuyCategoryIdFromUser} ('{$targetCategoryNameFromMap}') ---", FileLogger::LOG_TYPE_SYNC);

                $idPsCategoryForThisSelection = $this->mappingRepository->getIdPrestaShop(MappingRepository::ENTITY_TYPE_CATEGORY, (string)$targetBigBuyCategoryIdFromUser);
                if (!$idPsCategoryForThisSelection) {
                    $this->logger->warning("ProductSync: PS category mapping NOT FOUND for User Selected BB Category ID {$targetBigBuyCategoryIdFromUser}. Skipping product aggregation for this selection.", FileLogger::LOG_TYPE_SYNC);
                    continue;
                }
                $psCategoryCheck = new Category($idPsCategoryForThisSelection, $this->context->language->id);
                if (!Validate::isLoadedObject($psCategoryCheck)) {
                    $this->logger->warning("ProductSync: Mapped PS Category ID {$idPsCategoryForThisSelection} for BB Cat ID {$targetBigBuyCategoryIdFromUser} does NOT exist in PS. Deleting mapping. Skipping.", FileLogger::LOG_TYPE_SYNC);
                    $this->mappingRepository->deleteMappingByExternalId(MappingRepository::ENTITY_TYPE_CATEGORY, (string)$targetBigBuyCategoryIdFromUser);
                    continue;
                }
                $this->logger->debug("ProductSync: User Selected BB Cat ID {$targetBigBuyCategoryIdFromUser} maps to PS Category ID {$idPsCategoryForThisSelection} ('{$psCategoryCheck->name}').", FileLogger::LOG_TYPE_SYNC);

                $productsToConsiderForThisSelection = $productsInApiParent;

                foreach ($productsToConsiderForThisSelection as $productBaseData) {
                    if (!isset($productBaseData['id']) || !isset($productBaseData['sku'])) {
                        $this->logger->warning("ProductSync: Product base data from API missing ID or SKU. Skipping. Data: " . json_encode($productBaseData), FileLogger::LOG_TYPE_API);
                        continue;
                    }
                    $bbProductId = (string)$productBaseData['id'];
                    $bbProductSku = (string)$productBaseData['sku'];

                    if (!isset($uniqueProductAggregatedData[$bbProductId])) {
                        // Впервые видим этот товар в этом сеансе синхронизации, получаем все детали
                        $this->logger->debug("Aggregating details for new unique BB Product ID: {$bbProductId} (SKU: {$bbProductSku})", FileLogger::LOG_TYPE_SYNC);
                        
                        $textsAllLangs = [];
                        $infoAllLangsResponse = $this->bigBuyApiService->getProductInformationAllLangs($bbProductId);
                        if ($infoAllLangsResponse && is_array($infoAllLangsResponse) && !isset($infoAllLangsResponse['error'])) {
                            foreach($infoAllLangsResponse as $infoLang) {
                                 if(isset($infoLang['isoCode']) && isset($infoLang['sku']) && $infoLang['sku'] == $bbProductSku) { // Проверка SKU важна
                                    $id_lang_ps = Language::getIdByIso(Tools::strtolower(trim($infoLang['isoCode'])), true); // Пытаемся найти активный PS язык
                                    if (!$id_lang_ps && method_exists('Language', 'getLanguageByIETFCode')) { // Для более новых версий PS
                                        $langPsObject = Language::getLanguageByIETFCode(trim($infoLang['isoCode']));
                                        if ($langPsObject) $id_lang_ps = is_object($langPsObject) ? (int)$langPsObject->id : (int)($langPsObject['id_lang'] ?? 0);
                                    }
                                    if ($id_lang_ps > 0) $textsAllLangs[$id_lang_ps] = $infoLang;
                                 }
                            }
                        } else {
                             $this->logger->warning("Could not get 'all languages info' for BB Product ID {$bbProductId}. Response: " . json_encode($infoAllLangsResponse), FileLogger::LOG_TYPE_API);
                        }

                        $productStock = 0;
                        $stockItemResponse = $this->bigBuyApiService->getProductStockById($bbProductId);
                        if ($stockItemResponse && isset($stockItemResponse['stocks']) && is_array($stockItemResponse['stocks']) && !isset($stockItemResponse['error'])) {
                            foreach ($stockItemResponse['stocks'] as $s) {
                                $productStock += (int)($s['quantity'] ?? 0);
                            }
                        } else {
                            $this->logger->warning("Could not get stock for BB Product ID {$bbProductId}. Response: " . json_encode($stockItemResponse), FileLogger::LOG_TYPE_API);
                        }
                        
                        $productImagesData = [];
                        $imageItemResponse = $this->bigBuyApiService->getProductImagesById($bbProductId);
                        if ($imageItemResponse && isset($imageItemResponse['images']) && is_array($imageItemResponse['images']) && !isset($imageItemResponse['error'])) {
                            $productImagesData = $imageItemResponse['images'];
                        } else {
                             $this->logger->warning("Could not get images for BB Product ID {$bbProductId}. Response: " . json_encode($imageItemResponse), FileLogger::LOG_TYPE_API);
                        }

                        $uniqueProductAggregatedData[$bbProductId] = [
                            'baseData'        => $productBaseData,
                            'textsAllLangs'   => $textsAllLangs,
                            'stock'           => $productStock,
                            'imagesData'      => $productImagesData,
                            'sku'             => $bbProductSku, // Уже есть в $productBaseData, но дублируем для удобства
                            'psTargetCategoryIds' => []
                        ];
                    }
                    // Добавляем текущую целевую категорию PS к списку для этого товара
                    if (!in_array($idPsCategoryForThisSelection, $uniqueProductAggregatedData[$bbProductId]['psTargetCategoryIds'])) {
                        $uniqueProductAggregatedData[$bbProductId]['psTargetCategoryIds'][] = $idPsCategoryForThisSelection;
                    }
                }
            }
        }
        $this->logger->info("Phase 2 finished. Aggregated data for " . count($uniqueProductAggregatedData) . " unique products.", FileLogger::LOG_TYPE_SYNC);

        // --- Фаза 3: Обработка каждого уникального товара ---
        $this->logger->info("Phase 3: Processing " . count($uniqueProductAggregatedData) . " unique products for create/update...", FileLogger::LOG_TYPE_SYNC);
        foreach ($uniqueProductAggregatedData as $bigBuyProductId => $aggregatedData) {
            $bigBuyProductSku = $aggregatedData['sku'];
            $this->logger->info("-- Core Processing for Unique BB Product ID: {$bigBuyProductId}, SKU: {$bigBuyProductSku} --", FileLogger::LOG_TYPE_SYNC);

            if (empty($aggregatedData['psTargetCategoryIds'])) {
                $this->logger->warning("BB Product ID {$bigBuyProductId} (SKU: {$bigBuyProductSku}) has no target PS categories after aggregation. Skipping.", FileLogger::LOG_TYPE_SYNC);
                $results['skipped']++;
                continue;
            }

            // Определение основной категории PS для id_category_default.
            // Простейший вариант: первая из списка.
            $idPsPrimaryCategory = (int)$aggregatedData['psTargetCategoryIds'][0];
            $this->logger->debug("Primary PS Category for BB Product ID {$bigBuyProductId} (SKU: {$bigBuyProductSku}) set to {$idPsPrimaryCategory}.", FileLogger::LOG_TYPE_SYNC);

            // processSingleProduct вызывается ОДИН РАЗ для каждого уникального товара.
            // Он обновит $results по ссылке.
            // Ваша функция processSingleProduct уже принимает $productBaseData, $productTextsAllLangs и т.д.
            $this->processSingleProduct(
                $aggregatedData['baseData'],
                $aggregatedData['textsAllLangs'],
                $aggregatedData['stock'],
                $aggregatedData['imagesData'],
                $idPsPrimaryCategory, // Это будет $idPsCategoryTarget внутри processSingleProduct
                $activeLanguages,
                $defaultLangId,
                $results // Передается по ссылке
            );

            // После того, как processSingleProduct отработал (создал или обновил товар и маппинг),
            // нам нужно убедиться, что товар привязан ко ВСЕМ нужным категориям.
            // Сначала получим ID товара PS из маппинга (он должен быть актуальным).
            $createdOrUpdatedPsProductId = $this->mappingRepository->getIdPrestaShop(
                MappingRepository::ENTITY_TYPE_PRODUCT,
                (string)$bigBuyProductId, // Убедимся, что это строка
                $bigBuyProductSku
            );

            if ($createdOrUpdatedPsProductId) {
                $psProductInstance = new Product((int)$createdOrUpdatedPsProductId, false, null, $this->context->shop->id);
                if (Validate::isLoadedObject($psProductInstance)) {
                    $finalCategoryList = array_unique($aggregatedData['psTargetCategoryIds']);
            
                        $psProductInstance->updateCategories($finalCategoryList);
                        $this->logger->info("PS Product ID {$psProductInstance->id} (SKU: {$bigBuyProductSku}) finally associated with categories: " . implode(', ', $finalCategoryList), FileLogger::LOG_TYPE_SYNC);

                } else {
                     $this->logger->error("Failed to reload PS Product ID {$createdOrUpdatedPsProductId} (SKU: {$bigBuyProductSku}) for final category association after core processing. Product might have failed in processSingleProduct despite not incrementing 'failed' count or mapping issue.", FileLogger::LOG_TYPE_SYNC);
                     // Если processSingleProduct не вернул явный false, но товар не загружается, это проблема.
                }
            } else {
                // Это означает, что processSingleProduct не смог создать/обновить товар ИЛИ маппинг.
                // Счетчик 'failed' должен был быть уже увеличен внутри processSingleProduct.
                // Просто логируем, если это не было явной ошибкой, отмеченной ранее.
                $this->logger->warning("Could not find mapping for BB Product ID {$bigBuyProductId} (SKU: {$bigBuyProductSku}) after core processing. Cannot perform final category association. Product likely failed.", FileLogger::LOG_TYPE_SYNC);
            }
        }

        $finalMessage = sprintf(
            $this->moduleInstance->l('Product synchronization completed. Created: %d, Updated: %d, Failed: %d, Skipped: %d', 'productsyncservice'),
            $results['created'], $results['updated'], $results['failed'], $results['skipped']
        );
        $this->logger->info($finalMessage, FileLogger::LOG_TYPE_SYNC);
        Configuration::updateValue(\Bbminsync::CONFIG_LAST_SYNC_PRODS, date('Y-m-d H:i:s'));
        $results['message'] = $finalMessage;

        return $results;
    }
    
    private function processSingleProduct(
        array $productBaseData,
        array $productTextsAllLangs,
        int $productStock,
        array $productImagesData,
        int $idPsCategoryTarget,
        array $activeLanguages,
        int $defaultLangId,
        array &$results
    ) {
        // --- Начало вашего оригинального processSingleProduct ---
        // Небольшая правка: bigBuyProductId и bigBuyProductSku нужно определить из $productBaseData в самом начале
        if (!isset($productBaseData['id']) || !isset($productBaseData['sku'])) {
            $this->logger->error("processSingleProduct: Base product data is missing ID or SKU. Data: " . json_encode($productBaseData), FileLogger::LOG_TYPE_SYNC);
            $results['failed']++;
            return false; // Возвращаем false, чтобы указать на ошибку
        }
        $bigBuyProductId = (string)$productBaseData['id'];
        $bigBuyProductSku = (string)$productBaseData['sku'];

        $this->logger->debug("--- START processSingleProduct FOR SKU: {$bigBuyProductSku} (BB_ID: {$bigBuyProductId}) ---", FileLogger::LOG_TYPE_SYNC);
        // $this->logger->debug("BB Product ID: {$bigBuyProductId}", FileLogger::LOG_TYPE_SYNC); // Уже в строке выше

        // (Ваш код processSingleProduct с этого момента)
        // ...
        // ВАЖНО: В конце каждой успешной ветки (создание/обновление) не забудьте `return true;`
        // А в конце каждой ветки с ошибкой (до или после $results['failed']++) `return false;`
        // В конце метода, если ни одна из веток не выполнилась (что не должно происходить при правильной логике),
        // можно убрать $results['failed']++; return false; если все пути выхода уже обрабатывают это.
        // Я оставлю его, как было в вашем исходном коде, но обычно это признак того, что не все пути возврата определены.

        // ----- КОПИЯ ВАШЕГО processSingleProduct С МИНИМАЛЬНЫМИ ИЗМЕНЕНИЯМИ -----
        // (Я скопирую его ниже, чтобы этот блок не стал слишком длинным)
        // ----- КОНЕЦ КОПИИ ВАШЕГО processSingleProduct -----
        // Ниже идет полная копия вашего processSingleProduct с исправлением определения $bigBuyProductId/$Sku в начале
        // и возвратами true/false
        $this->logger->debug("processSingleProduct: Preparing data for PS Product (BigBuy Id: {$bigBuyProductId})", FileLogger::LOG_TYPE_SYNC);
        $psProductData = [];
        $names = []; $linkRewrites = []; $descriptions = []; $shortDescriptions = [];
        $fallbackName = $bigBuyProductSku;

        foreach ($activeLanguages as $lang) {
            $idLang = (int)$lang['id_lang'];
            $productLangInfo = $productTextsAllLangs[$idLang] ?? ($productTextsAllLangs[$defaultLangId] ?? null); // Фолбэк на язык по умолчанию, если для текущего нет данных

            $currentName = $fallbackName;
            if ($productLangInfo && isset($productLangInfo['name']) && trim($productLangInfo['name']) !== '') {
                $currentName = trim($productLangInfo['name']);
            }
            $names[$idLang] = $currentName;
            $linkRewrites[$idLang] = Tools::link_rewrite($currentName);

            $currentDescription = '';
            if ($productLangInfo && isset($productLangInfo['description'])) {
                $currentDescription = $productLangInfo['description'];
            }
            $descriptions[$idLang] = $currentDescription;
            $shortDescriptions[$idLang] = ($this->productFieldsToSync['description'] ?? false) ? Tools::substr(strip_tags($currentDescription), 0, 800) : '';
        }

        if ($this->productFieldsToSync['name'] ?? false) $psProductData['name'] = $names;
        if (isset($psProductData['name'])) $psProductData['link_rewrite'] = $linkRewrites; // link_rewrite зависит от name
        if ($this->productFieldsToSync['long_description'] ?? false) $psProductData['description'] = $descriptions;
        if ($this->productFieldsToSync['short_description'] ?? false) $psProductData['description_short'] = $shortDescriptions;

        if (($this->productFieldsToSync['price'] ?? false) && isset($productBaseData['retailPrice'])) $psProductData['price'] = (float)$productBaseData['retailPrice'];
        // SKU используется как reference, если не указано иное или reference не включен
        if (($this->productFieldsToSync['reference'] ?? true) && isset($productBaseData['sku'])) $psProductData['reference'] = $productBaseData['sku']; // reference обычно обязателен
        if (($this->productFieldsToSync['ean13'] ?? false) && isset($productBaseData['ean13'])) $psProductData['ean13'] = $productBaseData['ean13'];
        if (($this->productFieldsToSync['condition'] ?? false) && isset($productBaseData['condition'])) $psProductData['condition'] = $productBaseData['condition'];
        
        if (($this->productFieldsToSync['weights'] ?? false) && isset($productBaseData['weight'])) $psProductData['weight'] = (float)$productBaseData['weight'];
        if (($this->productFieldsToSync['sizes'] ?? false)) {
            if (isset($productBaseData['width'])) $psProductData['width'] = (float)$productBaseData['width'];
            if (isset($productBaseData['height'])) $psProductData['height'] = (float)$productBaseData['height'];
            if (isset($productBaseData['depth'])) $psProductData['depth'] = (float)$productBaseData['depth'];
        }
        
        if (($this->productFieldsToSync['manufacturer_name'] ?? false) && isset($productBaseData['manufacturer'])) {
            $manufacturerName = 'BigBuy Manufacturer ID: ' . $productBaseData['manufacturer']; // Заглушка, т.к. API BigBuy обычно дает ID, а не имя
            // Если API дает имя: $manufacturerName = $productBaseData['manufacturerName'] ?? 'Unknown Manufacturer';
            
            $id_manufacturer = Manufacturer::getIdByName($manufacturerName);
            if (!$id_manufacturer) {
                $manufacturer = new Manufacturer();
                $manufacturer->name = $manufacturerName;
                $manufacturer->active = true;
                if ($manufacturer->add()) $id_manufacturer = $manufacturer->id;
            }
            if ($id_manufacturer) $psProductData['id_manufacturer'] = (int)$id_manufacturer;
            
        }

        //$this->logger->debug("processSingleProduct: Effective PS Data for SKU {$bigBuyProductId}: " . json_encode(array_map(function($val) { return is_array($val) ? (isset($val[Context::getContext()->language->id]) ? $val[Context::getContext()->language->id] : Tools::jsonEncode($val) ) : $val; }, $psProductData)), FileLogger::LOG_TYPE_SYNC);
        
        $existingPsProductId = $this->mappingRepository->getIdPrestaShop(MappingRepository::ENTITY_TYPE_PRODUCT, $bigBuyProductId);
        $psProduct = null;

        if ($existingPsProductId) {
            $psProduct = new Product((int)$existingPsProductId, false, null, $this->context->shop->id);
            if (!Validate::isLoadedObject($psProduct)) {
                $this->logger->warning("processSingleProduct ({$bigBuyProductId}): Mapped PrestaShop product ID {$existingPsProductId} NOT FOUND during load attempt. Deleting invalid mapping.", FileLogger::LOG_TYPE_SYNC);
                $this->mappingRepository->deleteMappingbyPrestaShopId(MappingRepository::ENTITY_TYPE_PRODUCT, $bigBuyProductId); // Используйте правильный метод удаления
                $existingPsProductId = false;
                $psProduct = null;
            } else {
                $this->logger->debug("processSingleProduct ({$bigBuyProductId}): Successfully loaded existing PS Product ID {$psProduct->id} for update.", FileLogger::LOG_TYPE_SYNC);
            }
        }

        if ($existingPsProductId && Validate::isLoadedObject($psProduct)) { // Обновление
            $this->logger->info("ProductSync: Attempting to UPDATE PS Product ID {$psProduct->id} (BB SKU: {$bigBuyProductSku})", FileLogger::LOG_TYPE_SYNC);
            foreach ($psProductData as $key => $value) {
                if (property_exists($psProduct, $key) || isset($psProduct->{$key})) { // Расширенная проверка
                     $psProduct->{$key} = $value;
                }
            }
            $psProduct->id_category_default = (int)$idPsCategoryTarget; 

            try {
                if ($psProduct->update()) {
                    $this->logger->info("Updated PrestaShop product ID {$psProduct->id} (BBID: {$bigBuyProductId}).", FileLogger::LOG_TYPE_SYNC);
                    $results['updated']++;
                    $this->mappingRepository->createOrUpdateMapping(MappingRepository::ENTITY_TYPE_PRODUCT, $psProduct->id, $bigBuyProductId);
                    if (($this->productFieldsToSync['quantity'] ?? false)) StockAvailable::setQuantity((int)$psProduct->id, 0, (int)$productStock, $this->context->shop->id);
                    if (($this->productFieldsToSync['images'] ?? false) && !empty($productImagesData)) $this->processProductImages($psProduct, $productImagesData, true);
                    // Важно! Эта строка гарантирует, что товар находится хотя бы в основной категории.
                    // Вызывающий метод synchronizeSelectedProducts затем добавит остальные.
                    $psProduct->updateCategories([(int)$idPsCategoryTarget]); 
                    return true;
                } else { 
                    $this->logger->error("Failed to update PrestaShop product ID {$psProduct->id} (BBID: {$bigBuyProductId}). Errors: " . json_encode($psProduct->validateController()), FileLogger::LOG_TYPE_SYNC);
                    $results['failed']++;
                    return false;
                }
            } catch (\PrestaShopException $e) { 
                 $this->logger->error("Exception updating BB product ID {$bigBuyProductId}: " . $e->getMessage(), FileLogger::LOG_TYPE_SYNC);
                 $results['failed']++;
                 return false;
            }
        } else { // Создание
            $psProduct = new Product(null, false, null, $this->context->shop->id); // Передаем null для id и shop_id для контекста
            $this->logger->info("ProductSync: Attempting to CREATE new PS Product (BigBuy ID: {$bigBuyProductId})", FileLogger::LOG_TYPE_SYNC);
            foreach ($psProductData as $key => $value) {
                 if (property_exists($psProduct, $key) || isset($psProduct->{$key})) { // Расширенная проверка
                    $psProduct->{$key} = $value;
                }
            }
            $psProduct->id_category_default = (int)$idPsCategoryTarget;
            $psProduct->addToCategories([(int)$idPsCategoryTarget]);
            $psProduct->id_tax_rules_group = self::DEFAULT_TAX_RULE_GROUP_ID;
            $psProduct->active = ($this->productFieldsToSync['quantity'] ?? false) ? ($productStock > 0) : true;
            $psProduct->state = Product::STATE_SAVED; // STATE_SAVED = 1
            $psProduct->id_shop_default = (int)$this->context->shop->id;

            try {
                if ($psProduct->add()) {
                    //$this->associateProductToShops($psProduct); // Ассоциация с магазинами
                    $this->logger->info("Created new PrestaShop product ID {$psProduct->id} (SKU: {$bigBuyProductSku}).", FileLogger::LOG_TYPE_SYNC);
                    $results['created']++;
                    $this->mappingRepository->createOrUpdateMapping(MappingRepository::ENTITY_TYPE_PRODUCT, $psProduct->id, $bigBuyProductId);
                    if (($this->productFieldsToSync['quantity'] ?? false)) StockAvailable::setQuantity((int)$psProduct->id, 0, (int)$productStock, $this->context->shop->id);
                    if (($this->productFieldsToSync['images'] ?? false) && !empty($productImagesData)) $this->processProductImages($psProduct, $productImagesData, false);
                    return true;
                } else {
                    $this->logger->error("Failed to create PrestaShop product for SKU {$bigBuyProductSku}. Validation: ".json_encode($psProduct->validateController()), FileLogger::LOG_TYPE_SYNC);
                    $results['failed']++;
                    return false;
                }
            } catch (\PrestaShopException $e) {
                 $this->logger->error("Exception creating product SKU {$bigBuyProductSku}: " . $e->getMessage(), FileLogger::LOG_TYPE_SYNC);
                 $results['failed']++;
                 return false;
            }
        }
        // Эта строка из вашего оригинального кода. Если мы дошли сюда, значит что-то пошло не так в логике выше.
        // $results['failed']++; // Может привести к двойному подсчету ошибок, если return false не сработал выше.
        return false; // Явный возврат в случае непредвиденного провала
    }


    // Ваш метод processProductImages, я его не менял, но добавил use Image;
    private function processProductImages(Product $psProduct, array $imagesData, $deleteExisting = false)
    {
        if (!is_object($psProduct) || !$psProduct->id) {
            $this->logger->error("processProductImages: Invalid Product object or product ID missing.", FileLogger::LOG_TYPE_SYNC);
            return;
        }

        if ($deleteExisting) {
            $psProduct->deleteImages(); 
            $this->logger->info("Deleted existing images for PS Product ID {$psProduct->id}", FileLogger::LOG_TYPE_SYNC);
        }

        $coverSet = false;
        $shops = Shop::getShops(true, null, true); 

        foreach ($imagesData as $key => $imageData) {
            if (empty($imageData['url'])) {
                $this->logger->warning("processProductImages: Image data has empty URL for product ID {$psProduct->id}. Skipping.", FileLogger::LOG_TYPE_API);
                continue;
            }

            $image = new Image(); // Используем Image из use
            $image->id_product = (int)$psProduct->id;
            $image->position = Image::getHighestPosition($psProduct->id) + 1;
            $image->cover = (!$coverSet && (isset($imageData['isCover']) && ($imageData['isCover'] === true || strtolower((string)$imageData['isCover']) === 'true')));
            
            if (!$coverSet && $key == 0 && !$image->cover) {
                $image->cover = true;
            }

            try {
                if ($image->add()) {
                    $this->logger->info("processProductImages: Image object added to DB for product ID {$psProduct->id}. New Image ID: {$image->id}. Attempting to copy image.", FileLogger::LOG_TYPE_SYNC);
                    $imagePath = $image->getPathForCreation(); 

                    if ($this->copyImage($imageData['url'], $imagePath)) {
                        if (is_array($shops) && !empty($shops)) {
                            $image->associateTo($shops);
                        }
                        if ($image->cover) {
                            $coverSet = true;
                            $this->logger->info("processProductImages: Image ID {$image->id} set as cover for product ID {$psProduct->id}.", FileLogger::LOG_TYPE_SYNC);
                        }
                    } else {
                        $this->logger->error("processProductImages: Failed to copy image from {$imageData['url']} to {$imagePath} for product ID {$psProduct->id}. Deleting image object ID {$image->id}.", FileLogger::LOG_TYPE_SYNC);
                        $image->delete();
                    }
                } else {
                    $this->logger->error("processProductImages: Failed to add Image object to DB for product ID {$psProduct->id}. URL: {$imageData['url']}", FileLogger::LOG_TYPE_SYNC);
                }
            } catch (\PrestaShopException $e) {
                $this->logger->error("processProductImages: Exception during image add/copy for product ID {$psProduct->id}. URL: {$imageData['url']}. Error: " . $e->getMessage(), FileLogger::LOG_TYPE_SYNC);
            }
        }

        if (!$coverSet) {
            $currentImages = Image::getImages($this->context->language->id, (int)$psProduct->id);
            if (!empty($currentImages)) {
                $firstImage = new Image((int)$currentImages[0]['id_image']);
                if (Validate::isLoadedObject($firstImage) && !$firstImage->cover) {
                    $firstImage->cover = true;
                    if (!$firstImage->update()) { // Добавил $this->logger->warning если не удалось обновить
                         $this->logger->warning("processProductImages: Failed to update first image ID {$firstImage->id} to set as cover for product ID {$psProduct->id}.", FileLogger::LOG_TYPE_SYNC);
                    } else {
                        $this->logger->info("processProductImages: Set first image ID {$firstImage->id} as cover for product ID {$psProduct->id} as no cover was explicitly set.", FileLogger::LOG_TYPE_SYNC);
                    }
                }
            }
        }
    }
    
    // Ваш метод copyImage, я его не менял
    private function copyImage($url, $destinationPath)
    {
        $this->logger->debug("copyImage: Attempting to copy from URL '{$url}' to '{$destinationPath}'", FileLogger::LOG_TYPE_SYNC);
        
        $destinationDir = dirname($destinationPath);
        if (!is_dir($destinationDir)) {
            $this->logger->warning("copyImage: Destination directory '{$destinationDir}' does not exist. Attempting to create.", FileLogger::LOG_TYPE_SYNC);
            if (!@mkdir($destinationDir, 0775, true)) { 
                $this->logger->error("copyImage: FAILED to create destination directory '{$destinationDir}'. Check permissions.", FileLogger::LOG_TYPE_SYNC);
                return false;
            }
            $this->logger->info("copyImage: Successfully created destination directory '{$destinationDir}'.", FileLogger::LOG_TYPE_SYNC);
        }
        if (!is_writable($destinationDir)) { 
            $this->logger->error("copyImage: Destination directory '{$destinationDir}' is NOT WRITABLE. Check permissions.", FileLogger::LOG_TYPE_SYNC);
            return false;
        } else {
            $this->logger->debug("copyImage: Destination directory '{$destinationDir}' is writable.", FileLogger::LOG_TYPE_SYNC);
        }
        
        $ch = curl_init($url);
        $fp = @fopen($destinationPath, 'wb');
        if (!$fp) {
            $this->logger->error("copyImage: fopen FAILED for destination path: '{$destinationPath}'. Check path and permissions for the file itself.", FileLogger::LOG_TYPE_SYNC);
            if(is_resource($ch)) curl_close($ch); // Закрываем curl, если он был открыт
            return false;
        }

        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_HEADER, 0);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60); 
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); 
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true); 

        $success = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if(is_resource($ch)) curl_close($ch); // Всегда закрываем curl
        fclose($fp); // Всегда закрываем файл

        if (!$success || $httpCode >= 400) {
            if (file_exists($destinationPath)) @unlink($destinationPath); 
            $this->logger->error("cURL failed to download image {$url}. HTTP Code: {$httpCode}. Error: {$curlError}", FileLogger::LOG_TYPE_API);
            return false;
        }
        $this->logger->info("copyImage: Successfully copied image from {$url} to {$destinationPath}", FileLogger::LOG_TYPE_SYNC);
        return true;
    }

}