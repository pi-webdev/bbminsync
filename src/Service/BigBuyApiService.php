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

namespace Bbminsync\Service;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Bbminsync\Logger\FileLogger;
use Configuration;
use Context;
use Language;

class BigBuyApiService
{
    private $apiKey;
    private $apiUrl;
    private $langIso;
    private $logger;

    public function __construct(string $apiKey, string $environment, string $langIso, FileLogger $logger)
    {
        $this->apiKey = $apiKey;
        $this->logger = $logger;
        $this->langIso = $langIso;
        $this->apiUrl = ($environment === 'sandbox')
            ? 'https://api.sandbox.bigbuy.eu'
            : 'https://api.bigbuy.eu';

        $this->logger->info(
            sprintf(
                'BigBuyApiService initialized for URL: %s with lang: %s',
                $this->apiUrl,
                $this->langIso
            ),
            FileLogger::LOG_TYPE_API
        );
    }

    public function testConnection(): bool
    {
        if (empty($this->apiKey)) return false;
        return $this->getShippingCarriers() !== null;
    }
    
    // --- ПУБЛИЧНЫЕ МЕТОДЫ ДЛЯ РАБОТЫ С API ---

    public function getTaxonomies(?string $isoCode = null, bool $firstLevelOnly = false): ?array
    {
        $params = ['isoCode' => $isoCode ?? $this->langIso];
        if ($firstLevelOnly) {
            $params['firstLevel'] = 'true';
        }
        return $this->makeRequest('GET', '/rest/catalog/taxonomies.json', $params);
    }

    public function getShippingCarriers(): ?array
    {
        return $this->makeRequest('GET', '/rest/shipping/carriers.json');
    }

    public function checkOrder(array $payload): ?array
    {
        return $this->makeRequest('POST', '/rest/order/check.json', $payload);
    }

    public function getShippingOptions(array $payload): ?array
    {
        return $this->makeRequest('POST', '/rest/shipping/orders.json', $payload);
    }

    public function createOrder(array $payload): ?array
    {
        return $this->makeRequest('POST', '/rest/order/create.json', $payload);
    }

    public function getProductInformationAllLangs(int $productId): ?array
    {
        $endpoint = str_replace(['{id}', '{format}'], [$productId, 'json'], '/rest/catalog/productinformationalllanguages/{id}.{format}');
        return $this->makeRequest('GET', $endpoint);
    }

    public function getProductsByCategory(int $categoryId): ?array
    {
        $endpoint = '/rest/catalog/products.json';
        $params = ['parentTaxonomy' => $categoryId];
        return $this->makeRequest('GET', $endpoint, $params);
    }

    public function getProductStockById(int $productId): ?array
    {
        $endpoint = str_replace(['{id}', '{format}'], [$productId, 'json'], '/rest/catalog/productstockbyhandlingdays/{id}.{format}');
        return $this->makeRequest('GET', $endpoint);
    }

    public function getProductImagesById(int $productId): ?array
    {
        $endpoint = str_replace(['{id}', '{format}'], [$productId, 'json'], '/rest/catalog/productimages/{id}.{format}');
        return $this->makeRequest('GET', $endpoint);
    }

    // ... (Добавьте сюда другие публичные методы API по мере необходимости)

    /**
     * Универсальный метод для выполнения запросов к API BigBuy.
     */
    private function makeRequest(string $method, string $endpoint, ?array $params = []): ?array
    {
        $url = $this->apiUrl . $endpoint;
        $method = strtoupper($method);

        if ($method === 'GET' && !empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        $this->logger->debug("makeRequest: Final URL for cURL: {$url}", FileLogger::LOG_TYPE_API);
        $ch = curl_init($url);

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ];

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        if ($method === 'POST' && !empty($params)) {
            $jsonPayload = json_encode($params);
            $this->logger->debug("makeRequest: POST Payload: " . $jsonPayload, FileLogger::LOG_TYPE_API);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
        }

        $responseBody = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $this->logger->info("Response HTTP Status Code: {$httpCode}", FileLogger::LOG_TYPE_API);

        if ($curlError) {
            $this->logger->error("cURL Error for {$method} {$url}: " . $curlError, FileLogger::LOG_TYPE_API);
            return null;
        }
        
        $decodedBody = json_decode($responseBody, true);

        // For 2xx codes, everything is fine.
        if ($httpCode >= 200 && $httpCode < 300) {
            return $decodedBody;
        }
        
        // For 4xx client errors, the body contains useful error messages. Return it.
        if ($httpCode >= 400 && $httpCode < 500) {
            $this->logger->error("Request failed with HTTP code {$httpCode}. Body: " . $responseBody, FileLogger::LOG_TYPE_API);
            return $decodedBody;
        }

        // For other errors (5xx, etc.), log and return null.
        $this->logger->error("Request failed with HTTP code {$httpCode}. Body: " . $responseBody, FileLogger::LOG_TYPE_API);
        return null;
    }
}
