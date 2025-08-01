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

namespace Bbminsync\Repository;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Db; // Класс PrestaShop для работы с БД
use DbQuery; // Класс PrestaShop для построения запросов

class MappingRepository
{
    const TABLE_NAME = 'bbminsync_mapping'; // Без префикса, Db::getInstance() добавит его

    const ENTITY_TYPE_CATEGORY = 'category';
    const ENTITY_TYPE_PRODUCT = 'product';
    // Можно добавить другие типы, если понадобится (например, manufacturer, order)

    private $db;

    public function __construct(Db $dbInstance = null)
    {
        $this->db = $dbInstance ?: Db::getInstance();
    }

    /**
     * Создает или обновляет запись о маппинге.
     * Если маппинг для id_prestashop или id_bigbuy уже существует, он будет обновлен.
     *
     * @param string $entityType Тип сущности ('category' или 'product').
     * @param int $idPrestaShop ID сущности в PrestaShop.
     * @param string $idBigBuy ID сущности в BigBuy (может быть строкой, как SKU или уникальный ID).
     * @return bool True в случае успеха, false в случае ошибки.
     */
    public function createOrUpdateMapping($entityType, $idPrestaShop, $idBigBuy)
    {
        if (empty($entityType) || empty($idPrestaShop) || empty($idBigBuy)) {
            return false;
        }

        $idPrestaShop = (int)$idPrestaShop;

        // Проверяем, существует ли уже маппинг по id_prestashop или id_bigbuy
        $existingMappingId = $this->getMappingId($entityType, $idPrestaShop, $idBigBuy);

        $data = [
            'entity_type' => pSQL($entityType),
            'id_prestashop' => $idPrestaShop,
            'id_bigbuy' => pSQL($idBigBuy),
            'date_upd' => date('Y-m-d H:i:s'),
        ];

        if ($existingMappingId) {
            // Обновляем существующую запись
            return $this->db->update(
                self::TABLE_NAME,
                $data,
                '`id_mapping` = ' . (int)$existingMappingId
            );
        } else {
            // Создаем новую запись
            $data['date_add'] = date('Y-m-d H:i:s');
            return $this->db->insert(self::TABLE_NAME, $data);
        }
    }

    /**
     * Находит ID существующего маппинга.
     * Проверяет по id_prestashop ИЛИ по id_bigbuy для данного типа сущности.
     *
     * @param string $entityType
     * @param int $idPrestaShop
     * @param string $idBigBuy
     * @return int|false ID маппинга или false, если не найден.
     */
    private function getMappingId($entityType, $idPrestaShop, $idBigBuy)
    {
        $query = new DbQuery();
        $query->select('`id_mapping`');
        $query->from(self::TABLE_NAME);
        $query->where('`entity_type` = \'' . pSQL($entityType) . '\'');
        $query->where('(`id_prestashop` = ' . (int)$idPrestaShop . ' OR `id_bigbuy` = \'' . pSQL($idBigBuy) . '\')');
        // Уникальные индексы в БД должны предотвратить ситуацию, когда находятся несколько записей,
        // но запрос может вернуть одну, если, например, id_prestashop от одного маппинга, а id_bigbuy от другого.
        // Для createOrUpdate это нормально, т.к. мы хотим "слить" их, если так получилось (хотя не должно).
        // При более строгой логике, нужно было бы искать сначала по id_prestashop, потом по id_bigbuy.
        // Но так как у нас UNIQUE (entity_type, id_prestashop) и UNIQUE (entity_type, id_bigbuy),
        // то если находятся записи, то они должны быть консистентны или это ошибка данных.

        $result = $this->db->getValue($query);
        return $result ? (int)$result : false;
    }


    /**
     * Получает ID PrestaShop по ID BigBuy и типу сущности.
     *
     * @param string $entityType Тип сущности.
     * @param string $idBigBuy ID сущности в BigBuy.
     * @return int|false ID сущности в PrestaShop или false, если не найдено.
     */
    public function getIdPrestaShop($entityType, $idBigBuy)
    {
        if (empty($entityType) || empty($idBigBuy)) {
            return false;
        }

        $query = new DbQuery();
        $query->select('`id_prestashop`');
        $query->from(self::TABLE_NAME);
        $query->where('`entity_type` = \'' . pSQL($entityType) . '\'');
        $query->where('`id_bigbuy` = \'' . pSQL($idBigBuy) . '\'');

        $result = $this->db->getValue($query);
        return $result ? (int)$result : false;
    }

    /**
     * Получает ID BigBuy по ID PrestaShop и типу сущности.
     *
     * @param string $entityType Тип сущности.
     * @param int $idPrestaShop ID сущности в PrestaShop.
     * @return string|false ID сущности в BigBuy или false, если не найдено.
     */
    public function getIdBigBuy($entityType, $idPrestaShop)
    {
        if (empty($entityType) || empty($idPrestaShop)) {
            return false;
        }

        $query = new DbQuery();
        $query->select('`id_bigbuy`');
        $query->from(self::TABLE_NAME);
        $query->where('`entity_type` = \'' . pSQL($entityType) . '\'');
        $query->where('`id_prestashop` = ' . (int)$idPrestaShop);

        $result = $this->db->getValue($query);
        return $result ? (string)$result : false;
    }

    /**
     * Удаляет маппинг по ID PrestaShop.
     *
     * @param string $entityType
     * @param int $idPrestaShop
     * @return bool
     */
    public function deleteMappingByPrestaShopId($entityType, $idPrestaShop)
    {
        if (empty($entityType) || empty($idPrestaShop)) {
            return false;
        }
        return $this->db->delete(
            self::TABLE_NAME,
            '`entity_type` = \'' . pSQL($entityType) . '\' AND `id_prestashop` = ' . (int)$idPrestaShop
        );
    }

    /**
     * Удаляет маппинг по ID BigBuy.
     *
     * @param string $entityType
     * @param string $idBigBuy
     * @return bool
     */
    public function deleteMappingByBigBuyId($entityType, $idBigBuy)
    {
        if (empty($entityType) || empty($idBigBuy)) {
            return false;
        }
        return $this->db->delete(
            self::TABLE_NAME,
            '`entity_type` = \'' . pSQL($entityType) . '\' AND `id_bigbuy` = \'' . pSQL($idBigBuy) . '\''
        );
    }

    /**
     * Получает все смапленные ID PrestaShop для заданного типа сущности.
     * Может быть полезно для получения списка всех синхронизированных категорий/товаров.
     *
     * @param string $entityType
     * @return array Массив ID PrestaShop.
     */
    public function getAllMappedPrestaShopIds($entityType)
    {
        if (empty($entityType)) {
            return [];
        }
        $query = new DbQuery();
        $query->select('`id_prestashop`');
        $query->from(self::TABLE_NAME);
        $query->where('`entity_type` = \'' . pSQL($entityType) . '\'');

        $results = $this->db->executeS($query);
        if (!$results) {
            return [];
        }
        return array_map('intval', array_column($results, 'id_prestashop'));
    }

    /**
     * Получает все смапленные ID BigBuy для заданного типа сущности.
     *
     * @param string $entityType
     * @return array Массив ID BigBuy.
     */
    public function getAllMappedBigBuyIds($entityType)
    {
        if (empty($entityType)) {
            return [];
        }
        $query = new DbQuery();
        $query->select('`id_bigbuy`');
        $query->from(self::TABLE_NAME);
        $query->where('`entity_type` = \'' . pSQL($entityType) . '\'');

        $results = $this->db->executeS($query);
        if (!$results) {
            return [];
        }
        return array_column($results, 'id_bigbuy');
    }
}