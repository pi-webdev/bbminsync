<?php
// /modules/bbminsync/src/Service/DeliveryService.php
namespace Bbminsync\Service;

use Bbminsync\Logger\FileLogger;
use PrestaShop\PrestaShop\Adapter\Entity\Carrier;
use PrestaShop\PrestaShop\Adapter\Entity\Group;
use PrestaShop\PrestaShop\Adapter\Entity\RangePrice;
use PrestaShop\PrestaShop\Adapter\Entity\RangeWeight;
use PrestaShop\PrestaShop\Adapter\Entity\Zone;
use PrestaShop\PrestaShop\Adapter\Entity\Db;
use Module;

class DeliveryService
{
    private $bigBuyApiService;
    private $logger;
    private $module;

    public function __construct(
        BigBuyApiService $bigBuyApiService,
        FileLogger $logger,
        Module $moduleInstance
    ) {
        $this->bigBuyApiService = $bigBuyApiService;
        $this->logger = $logger;
        $this->module = $moduleInstance;
    }

    public function getShippingOptionsFromApi(\Cart $cart): array
    {
        $this->logger->info('Getting shipping options for Cart ID: ' . $cart->id, FileLogger::LOG_TYPE_API);

        $address = new \Address($cart->id_address_delivery);
        if (!\Validate::isLoadedObject($address)) {
            $this->logger->warning('Address object not valid for Cart ID: ' . $cart->id, FileLogger::LOG_TYPE_API);
            return [];
        }

        $products = $cart->getProducts();
        $orderProducts = [];
        foreach ($products as $product) {
            if (!empty($product['reference'])) {
                $orderProducts[] = ['reference' => $product['reference'], 'quantity' => (int)$product['quantity']];
            }
        }

        if (empty($orderProducts)) {
            $this->logger->warning('No products with references found in Cart ID: ' . $cart->id, FileLogger::LOG_TYPE_API);
            return [];
        }

        $country = new \Country($address->id_country);
        preg_match('/\d+/', $address->postcode, $matches);
        $postcode = $matches[0] ?? '';

        $payload = [
            'order' => [
                'delivery' => [
                    'isoCountry' => $country->iso_code,
                    'postcode' => $postcode,
                ],
                'products' => $orderProducts,
            ],
        ];

        $response = $this->bigBuyApiService->getShippingOptions($payload);

        if (isset($response['shippingOptions']) && is_array($response['shippingOptions'])) {
            $this->logger->info('Received ' . count($response['shippingOptions']) . ' shipping options from API.', FileLogger::LOG_TYPE_API);
            return $response['shippingOptions'];
        }
        
        $this->logger->error('API response did not contain valid shippingOptions. Response: ' . json_encode($response), FileLogger::LOG_TYPE_API);
        return [];
    }

    public function syncCarriersFromApi(): bool
    {
        $this->logger->info('Starting carrier sync from BigBuy API.');
        $apiCarriers = $this->bigBuyApiService->getShippingCarriers();

        if (empty($apiCarriers)) {
            $this->logger->error('Could not fetch carriers from BigBuy API.');
            return false;
        }

        $this->logger->info('Successfully fetched ' . count($apiCarriers) . ' carriers from API.');

        foreach ($apiCarriers as $apiCarrier) {
            $this->createOrUpdateCarrier($apiCarrier);
        }

        return true;
    }

    private function createOrUpdateCarrier(array $apiCarrierData): void
    {
        $carrierName = $apiCarrierData['name'];
        $idPrestaShop = \Db::getInstance()->getValue('
            SELECT `id_carrier`
            FROM `' . _DB_PREFIX_ . 'carrier`
            WHERE `name` = "' . pSQL($carrierName) . '" AND `external_module_name` = "' . pSQL($this->module->name) . '"
        ');

        $isNewCarrier = (int)$idPrestaShop === 0;
        $carrier = $isNewCarrier ? new Carrier() : new Carrier((int)$idPrestaShop);

        if ($isNewCarrier) {
            $carrier->name = $carrierName;
            $carrier->is_module = true;
            $carrier->active = 1;
            $carrier->range_behavior = 1;
            $carrier->need_range = 1;
            $carrier->shipping_external = true;
            $carrier->external_module_name = $this->module->name;
            $carrier->shipping_method = Carrier::SHIPPING_METHOD_WEIGHT;
        }

        foreach (\Language::getLanguages(true) as $lang) {
            $carrier->delay[$lang['id_lang']] = $apiCarrierData['delay'] ?? $carrierName;
        }

        if ($carrier->save()) {
            $logAction = $isNewCarrier ? 'created' : 'updated';
            $this->logger->info("Successfully {$logAction} carrier '{$carrierName}' with ID {$carrier->id}.");
            
            if ($isNewCarrier) {
                $this->setupCarrierDetails($carrier);
            }
        } else {
            $this->logger->error("Failed to save carrier '{$carrierName}'.");
        }
    }

    private function setupCarrierDetails(Carrier $carrier): void
    {
        $id_carrier = (int)$carrier->id;
        $db = Db::getInstance();

        // Associate with Groups
        $groups = Group::getGroups(true);
        $db->execute('DELETE FROM `'._DB_PREFIX_.'carrier_group` WHERE `id_carrier` = '.$id_carrier);
        if (!empty($groups)) {
            $group_values = [];
            foreach ($groups as $group) {
                $group_values[] = '('.$id_carrier.','.(int)$group['id_group'].')';
            }
            $db->execute('INSERT INTO `'._DB_PREFIX_.'carrier_group` (`id_carrier`, `id_group`) VALUES '.implode(',', $group_values));
        }

        // Associate with Zones
        $zones = Zone::getZones(true);
        if (!empty($zones)) {
            foreach ($zones as $zone) {
                $db->execute('INSERT IGNORE INTO `'._DB_PREFIX_.'carrier_zone` (`id_carrier`, `id_zone`) VALUES ('.$id_carrier.','.(int)$zone['id_zone'].')');
            }
        }

        // Ranges & Delivery cost
        $id_range_price = $db->getValue('SELECT `id_range_price` FROM `'._DB_PREFIX_.'range_price` WHERE `id_carrier` = '.$id_carrier);
        if (!$id_range_price) {
            $rangePrice = new RangePrice();
            $rangePrice->id_carrier = $id_carrier;
            $rangePrice->delimiter1 = '0';
            $rangePrice->delimiter2 = '10000';
            $rangePrice->add();
        }

        $id_range_weight = $db->getValue('SELECT `id_range_weight` FROM `'._DB_PREFIX_.'range_weight` WHERE `id_carrier` = '.$id_carrier);
        if (!$id_range_weight) {
            $rangeWeight = new RangeWeight();
            $rangeWeight->id_carrier = $id_carrier;
            $rangeWeight->delimiter1 = '0';
            $rangeWeight->delimiter2 = '10000';
            $rangeWeight->add();
        }
    }
}
