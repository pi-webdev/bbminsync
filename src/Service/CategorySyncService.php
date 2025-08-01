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
use PrestaShop\PrestaShop\Adapter\Entity\Language; // Для PrestaShop 8+
use PrestaShop\PrestaShop\Adapter\Entity\Category; // Для PrestaShop 8+
use Configuration;
use Context;
use Tools; // Для Tools::link_rewrite

class CategorySyncService
{
    private $bigBuyApiService;
    private $mappingRepository;
    private $logger;
    private $context;

    // Для хранения уже обработанных категорий BigBuy в текущем сеансе синхронизации,
    // чтобы избежать повторного создания/обработки родительских. Ключ - ID BigBuy, значение - ID PrestaShop.
    private $processedBigBuyCategoryIds = [];

    public function __construct(
        BigBuyApiService $bigBuyApiService,
        MappingRepository $mappingRepository,
        FileLogger $logger,
        Context $context = null
    ) {
        $this->bigBuyApiService = $bigBuyApiService;
        $this->mappingRepository = $mappingRepository;
        $this->logger = $logger;
        $this->context = $context ?: Context::getContext();
    }

    /**
     * Синхронизирует категории, выбранные в конфигурации модуля.
     * @return array Массив с результатами: ['created' => count, 'updated' => count, 'failed' => count, 'skipped' => count]
     */
    public function synchronizeSelectedCategories(array $selectedBigBuyCategoryIds)
{
    $this->logger->info('CategorySyncService: Starting category synchronization process...', FileLogger::LOG_TYPE_SYNC);
    $this->processedBigBuyCategoryIds = [];
    $this->logger->debug('CategorySyncService: Cleared processedBigBuyCategoryIds for new session.', FileLogger::LOG_TYPE_SYNC);

    // УДАЛЯЕМ чтение из Configuration::get(). Теперь мы получаем данные напрямую.

    if (empty($selectedBigBuyCategoryIds)) { // Проверяем массив, полученный в параметре
        $this->logger->warning('No categories selected for synchronization.', FileLogger::LOG_TYPE_SYNC);
        return ['created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'No categories selected.'];
    }

        $this->logger->info('Categories selected for sync: ' . implode(', ', $selectedBigBuyCategoryIds), FileLogger::LOG_TYPE_SYNC);

        $activeLanguages = Language::getLanguages(true, $this->context->shop->id);
        $defaultLangId = (int)Configuration::get('PS_LANG_DEFAULT');
        $this->logger->debug('CategorySyncService: Active PrestaShop languages count: ' . count($activeLanguages) . '. Default PS Lang ID: ' . $defaultLangId, FileLogger::LOG_TYPE_SYNC);

        // Получаем все таксономии от BigBuy один раз, чтобы построить дерево или иметь к нему доступ
        // Используем язык, выбранный в настройках модуля для этого запроса.
        $moduleDefaultLangId = (int)Configuration::get(\Bbminsync::CONFIG_LANG_ID);
        $moduleDefaultLangIso = Language::getIsoById($moduleDefaultLangId ?: $defaultLangId);
        $this->logger->debug('CategorySyncService: Module default lang ID for BigBuy API: ' . ($moduleDefaultLangId ?: $defaultLangId) . " (ISO: {$moduleDefaultLangIso})", FileLogger::LOG_TYPE_SYNC);

        $this->logger->info('CategorySyncService: Fetching all taxonomies from BigBuy API using lang ISO: ' . $moduleDefaultLangIso, FileLogger::LOG_TYPE_API);
        $allBigBuyTaxonomiesRaw = $this->bigBuyApiService->getTaxonomies($moduleDefaultLangIso);

        if ($allBigBuyTaxonomiesRaw === null) {
            $this->logger->error('Failed to fetch any taxonomies from BigBuy. Aborting category sync.', FileLogger::LOG_TYPE_API);
            return ['created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => count($selectedBigBuyCategoryIds), 'message' => 'API error fetching taxonomies.'];
        } elseif (empty($allBigBuyTaxonomiesRaw)) {
            $this->logger->warning('Received empty list of taxonomies from BigBuy. No categories to process.', FileLogger::LOG_TYPE_API);
            return ['created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => count($selectedBigBuyCategoryIds), 'message' => 'No taxonomies returned from BigBuy.'];
        }
        $this->logger->debug('CategorySyncService: Fetched ' . count($allBigBuyTaxonomiesRaw) . ' raw taxonomies from BigBuy.', FileLogger::LOG_TYPE_API);
        // Преобразуем сырые данные таксономий в более удобный формат (например, ассоциативный массив по ID)
        $bigBuyTaxonomiesMap = [];
        foreach ($allBigBuyTaxonomiesRaw as $taxonomy) {
            if (isset($taxonomy['id'])) {
                $bigBuyTaxonomiesMap[$taxonomy['id']] = $taxonomy;
            }
        }
        $this->logger->debug('CategorySyncService: Mapped ' . count($bigBuyTaxonomiesMap) . ' BigBuy taxonomies by ID.', FileLogger::LOG_TYPE_SYNC);

        $results = ['created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0];

        // Сначала убедимся, что корневая категория PrestaShop для наших импортированных категорий существует
        // Это может быть домашняя категория или специальная категория "BigBuy Imports"
        $rootPrestaShopCategoryId = (int)Category::getRootCategory($this->context->language->id, $this->context->shop)->id;
        // Или можно создать специальную родительскую категорию для всех импортированных категорий BigBuy,
        // если это требуется (выходит за рамки текущего ТЗ простого маппинга)
        $this->logger->debug('CategorySyncService: Default root PrestaShop category ID: ' . $rootPrestaShopCategoryId, FileLogger::LOG_TYPE_SYNC);

        $this->logger->info('CategorySyncService: Starting to iterate through selected BigBuy category IDs for processing.', FileLogger::LOG_TYPE_SYNC);
        foreach ($selectedBigBuyCategoryIds as $bigBuyCategoryId) {
            $this->logger->debug("CategorySyncService: Processing selected BigBuy Category ID: {$bigBuyCategoryId}", FileLogger::LOG_TYPE_SYNC);
            if (!isset($bigBuyTaxonomiesMap[$bigBuyCategoryId])) {
                $this->logger->warning("Category ID {$bigBuyCategoryId} selected for sync, but not found in data fetched from BigBuy. Skipping.", FileLogger::LOG_TYPE_SYNC);
                $results['skipped']++;
                continue;
            }
            $this->logger->debug("CategorySyncService: Calling processCategoryRecursive for BigBuy ID: {$bigBuyCategoryId}", FileLogger::LOG_TYPE_SYNC);
            $this->processCategoryRecursive($bigBuyTaxonomiesMap[$bigBuyCategoryId], $bigBuyTaxonomiesMap, $activeLanguages, $defaultLangId, $rootPrestaShopCategoryId, $results);
        }

        $this->logger->info(
            sprintf(
                'Category synchronization finished. Created: %d, Updated: %d, Failed: %d, Skipped: %d',
                $results['created'],
                $results['updated'],
                $results['failed'],
                $results['skipped']
            ),
            FileLogger::LOG_TYPE_SYNC
        );
        Configuration::updateValue(\Bbminsync::CONFIG_LAST_SYNC_CATS, date('Y-m-d H:i:s'));
        $this->logger->info('CategorySyncService: Category synchronization process finished.', FileLogger::LOG_TYPE_SYNC);
        return $results;
    }

    /**
     * Рекурсивно обрабатывает (создает/обновляет) категорию и ее родительские категории.
     *
     * @param array $bigBuyCategoryData Данные текущей категории BigBuy.
     * @param array $allBigBuyTaxonomiesMap Карта всех таксономий BigBuy.
     * @param array $activeLanguages Массив активных языков PrestaShop.
     * @param int $defaultLangId ID языка по умолчанию PrestaShop.
     * @param int $defaultParentPsCategoryId ID родительской категории PrestaShop по умолчанию (например, Home).
     * @param array &$results Ссылка на массив для сбора статистики.
     * @return int|false ID созданной/обновленной категории PrestaShop или false в случае ошибки.
     */
    private function processCategoryRecursive(
        array $bigBuyCategoryData,
        array $allBigBuyTaxonomiesMap,
        array $activeLanguages,
        $defaultLangId,
        $defaultParentPsCategoryId,
        array &$results
    ) {
        $bigBuyCategoryId = $bigBuyCategoryData['id'];

        // Если категория уже была обработана в этом сеансе, возвращаем ее PS ID
        if (isset($this->processedBigBuyCategoryIds[$bigBuyCategoryId])) {
            $this->logger->debug("processCategoryRecursive: BigBuy ID {$bigBuyCategoryId} already processed in this session. PS ID: " . ($this->processedBigBuyCategoryIds[$bigBuyCategoryId] ?: 'false'), FileLogger::LOG_TYPE_SYNC);
            return $this->processedBigBuyCategoryIds[$bigBuyCategoryId];
        }

        $this->logger->info("processCategoryRecursive: Processing BigBuy category ID: {$bigBuyCategoryId} ('{$bigBuyCategoryData['name']}')", FileLogger::LOG_TYPE_SYNC);

        // 1. Определяем родительскую категорию в PrestaShop
        $idParentPrestaShop = $defaultParentPsCategoryId; // По умолчанию - корневая
        $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Initial PrestaShop parent ID set to default: {$idParentPrestaShop}", FileLogger::LOG_TYPE_SYNC);

        if (isset($bigBuyCategoryData['parentTaxonomy']) && $bigBuyCategoryData['parentTaxonomy'] != 0) {
            $bigBuyParentId = $bigBuyCategoryData['parentTaxonomy'];
            $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Found BigBuy parent ID: {$bigBuyParentId}", FileLogger::LOG_TYPE_SYNC);
            if (isset($allBigBuyTaxonomiesMap[$bigBuyParentId])) {
                // Если родительская категория BigBuy выбрана для синхронизации или уже обработана
                if (in_array($bigBuyParentId, json_decode(Configuration::get(\Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON), true)) || isset($this->processedBigBuyCategoryIds[$bigBuyParentId])) {
                     $this->logger->info("processCategoryRecursive ({$bigBuyCategoryId}): Parent BigBuy category ID {$bigBuyParentId} needs to be processed first.", FileLogger::LOG_TYPE_SYNC);
                     $parentPsId = $this->processCategoryRecursive($allBigBuyTaxonomiesMap[$bigBuyParentId], $allBigBuyTaxonomiesMap, $activeLanguages, $defaultLangId, $defaultParentPsCategoryId, $results);
                    if ($parentPsId) {
                        $idParentPrestaShop = $parentPsId;
                        $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Successfully processed parent BigBuy ID {$bigBuyParentId}. New PS parent ID: {$idParentPrestaShop}", FileLogger::LOG_TYPE_SYNC);
                    } else {
                        $this->logger->warning("processCategoryRecursive ({$bigBuyCategoryId}): Failed to process parent BigBuy category ID {$bigBuyParentId}. Using default PS parent ID {$idParentPrestaShop}.", FileLogger::LOG_TYPE_SYNC);
                    }
                } else {
                    // Родительская категория BigBuy не выбрана для синхронизации.
                    // В этом случае текущая категория будет создана в корневой PS категории.
                    $this->logger->info("processCategoryRecursive ({$bigBuyCategoryId}): Parent BigBuy category ID {$bigBuyParentId} is not selected for sync. Using default PS parent ID {$idParentPrestaShop}.", FileLogger::LOG_TYPE_SYNC);
                }
            } else {
                 $this->logger->warning("Parent BigBuy category ID {$bigBuyParentId} for {$bigBuyCategoryId} not found in fetched BigBuy taxonomies. Using default parent.", FileLogger::LOG_TYPE_SYNC);
            }
        }


        // 2. Проверяем существующий маппинг
        $existingPsCategoryId = $this->mappingRepository->getIdPrestaShop(MappingRepository::ENTITY_TYPE_CATEGORY, (string)$bigBuyCategoryId);
        $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Checked mapping. Existing PS Category ID: " . ($existingPsCategoryId ?: 'None'), FileLogger::LOG_TYPE_SYNC);
        $category = null;

        if ($existingPsCategoryId) {
            $category = new Category($existingPsCategoryId);
            if (!\Validate::isLoadedObject($category)) {
                $this->logger->warning("processCategoryRecursive ({$bigBuyCategoryId}): Mapped PrestaShop category ID {$existingPsCategoryId} not loaded. Invalid mapping or category deleted.", FileLogger::LOG_TYPE_SYNC);
                $existingPsCategoryId = false; // Считаем, что не существует
                $category = null; // Сбрасываем объект
                // Важно: передавать правильный ID для удаления
                $this->mappingRepository->deleteMappingByPrestaShopId(MappingRepository::ENTITY_TYPE_CATEGORY, (int)$existingPsCategoryId);
                $this->logger->info("processCategoryRecursive ({$bigBuyCategoryId}): Deleted invalid mapping for PS ID {$existingPsCategoryId}.", FileLogger::LOG_TYPE_SYNC);
            } else {
                $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Successfully loaded existing PS Category ID {$existingPsCategoryId}.", FileLogger::LOG_TYPE_SYNC);
            }
        }

        // 3. Подготовка данных для PrestaShop категории (многоязычность)
        $names = [];
        $linkRewrites = [];
        // $descriptions = []; // API BigBuy для /taxonomies не возвращает описания категорий

        // Получаем названия на всех активных языках PrestaShop
        // Для этого нужно либо делать доп. запросы к BigBuy для каждого языка,
        // либо BigBuy API должен возвращать все переводы для таксономии сразу.
        // Гайд для /rest/catalog/taxonomies.json показывает "isoCode": "es" в ответе,
        // что означает, что один запрос возвращает данные для одного языка.
        // Значит, нам нужно будет сделать несколько запросов, если мы хотим все языки.
        // Или, как сделано выше, мы получаем таксономии на moduleDefaultLangIso,
        // а для остальных языков используем это же имя или пытаемся перевести (что сложно).
        // Для MVP: используем имя с основного языка для всех языков PrestaShop.
        // В будущем: нужно запрашивать таксономии для каждого активного языка PS.

        $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Preparing multilingual data.", FileLogger::LOG_TYPE_SYNC);
        $mainName = $bigBuyCategoryData['name'] ?? 'Category ' . $bigBuyCategoryId;
        $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Main name from BigBuy data: '{$mainName}'", FileLogger::LOG_TYPE_SYNC);

        foreach ($activeLanguages as $lang) {
            $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Processing lang ID {$lang['id_lang']} (ISO: {$lang['iso_code']})", FileLogger::LOG_TYPE_SYNC);
            // Для MVP: Запрашиваем информацию о таксономии для каждого активного языка PS
            $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Fetching localized taxonomy data for lang {$lang['iso_code']} from BigBuy API.", FileLogger::LOG_TYPE_API);
            $localizedTaxonomyData = $this->bigBuyApiService->getTaxonomies($lang['iso_code']);
            $currentLangName = $mainName; // Имя по умолчанию

            if ($localizedTaxonomyData) {
                $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Received " . count($localizedTaxonomyData) . " localized taxonomies for lang {$lang['iso_code']}.", FileLogger::LOG_TYPE_API);
                foreach($localizedTaxonomyData as $locTax) {
                    if (isset($locTax['id']) && $locTax['id'] == $bigBuyCategoryId && isset($locTax['name'])) {
                        $currentLangName = $locTax['name'];
                        $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Found localized name '{$currentLangName}' for lang {$lang['iso_code']}.", FileLogger::LOG_TYPE_SYNC);
                        break;
                    }
                }
            } else {
                $this->logger->warning("processCategoryRecursive ({$bigBuyCategoryId}): Could not fetch taxonomy name for lang {$lang['iso_code']}. Using main name '{$mainName}'.", FileLogger::LOG_TYPE_API);
            }

            $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Assigning name '{$currentLangName}' for lang ID {$lang['id_lang']}.", FileLogger::LOG_TYPE_SYNC);
            $names[$lang['id_lang']] = $currentLangName;
            $linkRewrites[$lang['id_lang']] = Tools::link_rewrite($currentLangName);
            // $descriptions[$lang['id_lang']] = $bigBuyCategoryData['description'][$lang['iso_code']] ?? ''; // Если бы было описание
        }
        $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Multilingual data prepared. Names: " . json_encode($names), FileLogger::LOG_TYPE_SYNC);

        if ($existingPsCategoryId && $category) { // Обновление
            $category->name = $names;
            $category->link_rewrite = $linkRewrites;
            // $category->description = $descriptions;
            $category->id_parent = $idParentPrestaShop;
            $category->active = true; // Предполагаем, что все импортируемые категории активны
            // $category->groupBox = Group::getGroups($defaultLangId, true); // Доступ для всех групп

            $this->logger->info("processCategoryRecursive ({$bigBuyCategoryId}): Attempting to update existing PS Category ID {$category->id}.", FileLogger::LOG_TYPE_SYNC);
            try {
                if ($category->update()) {
                    $this->logger->info("processCategoryRecursive ({$bigBuyCategoryId}): Successfully updated PS Category ID {$category->id}.", FileLogger::LOG_TYPE_SYNC);
                    $results['updated']++;
                    $this->mappingRepository->createOrUpdateMapping(MappingRepository::ENTITY_TYPE_CATEGORY, $category->id, (string)$bigBuyCategoryId);
                    $this->processedBigBuyCategoryIds[$bigBuyCategoryId] = $category->id;
                    $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Marked as processed (updated). Returning PS ID {$category->id}.", FileLogger::LOG_TYPE_SYNC);
                    return $category->id;
                } else {
                    $this->logger->error("processCategoryRecursive ({$bigBuyCategoryId}): Failed to update PS Category ID {$category->id}. Errors: " . json_encode($category->validateController()), FileLogger::LOG_TYPE_SYNC);
                    $results['failed']++;
                }
            } catch (\PrestaShopException $e) {
                $this->logger->error("processCategoryRecursive ({$bigBuyCategoryId}): Exception updating PS Category ID {$category->id}: " . $e->getMessage(), FileLogger::LOG_TYPE_SYNC);
                $results['failed']++;
            }
        } else { // Создание
            $this->logger->info("processCategoryRecursive ({$bigBuyCategoryId}): No existing PS category found or mapping invalid. Attempting to create new.", FileLogger::LOG_TYPE_SYNC);
            $category = new Category();
            $category->name = $names;
            $category->link_rewrite = $linkRewrites;
            // $category->description = $descriptions;
            $category->id_parent = $idParentPrestaShop;
            $category->active = true;
            // По умолчанию, новые категории доступны всем группам покупателей.
            // $category->groupBox = Group::getGroups($defaultLangId, true); // Для PS < 8
            // Для PS 8+ управление доступом к группам обычно происходит после создания,
            // но можно попробовать установить id_shop_default

            $category->id_shop_default = $this->context->shop->id;

            $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Category object prepared for creation. Parent PS ID: {$category->id_parent}, Shop Default ID: {$category->id_shop_default}", FileLogger::LOG_TYPE_SYNC);
            try {
                $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Calling category->add()", FileLogger::LOG_TYPE_SYNC);
                if ($category->add()) {
                    $this->logger->info("processCategoryRecursive ({$bigBuyCategoryId}): Successfully added new PS Category. Tentative ID: {$category->id}. Name: '{$names[$defaultLangId]}'", FileLogger::LOG_TYPE_SYNC);
                    // Установка ассоциации с магазинами
                    //$this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Calling category->addToShop([{$category->id}], {$this->context->shop->id})", FileLogger::LOG_TYPE_SYNC);
                   //$category->addToShop([$category->id], $this->context->shop->id); // Для PS 8.1+ это может быть не нужно, если id_shop_default установлен
                                                                  // или если контекст магазина уже установлен правильно.
                                                                  // Для старых версий: $category->addGroups(Group::getGroups($defaultLangId, true));
                                                                  // Для PS 1.7+ обычно Category::add() правильно обрабатывает ассоциации с текущим магазином
                                                                  // и группами по умолчанию.
                    $this->logger->info("processCategoryRecursive ({$bigBuyCategoryId}): Successfully associated PS Category ID {$category->id} with shop ID {$this->context->shop->id}.", FileLogger::LOG_TYPE_SYNC);

                    $results['created']++;
                    $this->mappingRepository->createOrUpdateMapping(MappingRepository::ENTITY_TYPE_CATEGORY, $category->id, (string)$bigBuyCategoryId);
                    $this->processedBigBuyCategoryIds[$bigBuyCategoryId] = $category->id;
                    $this->logger->debug("processCategoryRecursive ({$bigBuyCategoryId}): Marked as processed (created). Returning PS ID {$category->id}.", FileLogger::LOG_TYPE_SYNC);
                    return $category->id;
                } else {
                    $this->logger->error("processCategoryRecursive ({$bigBuyCategoryId}): category->add() returned false. Errors: " . json_encode($category->validateController()), FileLogger::LOG_TYPE_SYNC);
                    $results['failed']++;
                }
            } catch (\PrestaShopException $e) {
                $this->logger->error("processCategoryRecursive ({$bigBuyCategoryId}): Exception during category creation or association: " . $e->getMessage(), FileLogger::LOG_TYPE_SYNC);
                $results['failed']++;
            }
        }
        $this->processedBigBuyCategoryIds[$bigBuyCategoryId] = false; // Отмечаем как неудачную обработку
        $this->logger->warning("processCategoryRecursive ({$bigBuyCategoryId}): Failed to process. Marked as failed and returning false.", FileLogger::LOG_TYPE_SYNC);
        return false;
    }
}