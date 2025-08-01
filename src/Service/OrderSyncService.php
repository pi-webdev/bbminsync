<?php
namespace Bbminsync\Service;

use Bbminsync\Logger\FileLogger;
use Bbminsync\Service\BigBuyApiService;
use Order;
use Validate;
use Address;
use Country;
use Carrier;
use Customer;
use Language;

class OrderSyncService
{
    private $bigBuyApiService;
    private $logger;

    public function __construct(BigBuyApiService $bigBuyApiService, FileLogger $logger)
    {
        $this->bigBuyApiService = $bigBuyApiService;
        $this->logger = $logger;
    }

    public function syncOrder(Order $order): bool
    {
        $this->logger->info("Starting sync for Order ID: {$order->id}");

        $payload = $this->buildOrderPayload($order);
        if ($payload === null) {
            $this->logger->error("Failed to build payload for Order ID: {$order->id}");
            return false;
        }

        // Step 1: Check the order with BigBuy (Dry Run)
        $this->logger->info("Step 1: Checking order with BigBuy for PS Order ID {$order->id}.");
        $checkResponse = $this->bigBuyApiService->checkOrder($payload);

        // A successful response MUST contain the 'total' key. Any other response is a failure.
        $bigbuyTotal = isset($checkResponse['total']) ? (float)$checkResponse['total'] : null;

        if ($bigbuyTotal === null) {
            $error = json_encode($checkResponse); // Log the entire response on failure
            $this->logger->error("Order check failed for PS Order ID {$order->id}. BigBuy response did not contain 'total'. Response: " . $error);
            return false;
        }

        $this->logger->info("Order check successful. Response: " . json_encode($checkResponse));

        // Step 2: Verify totals
        $this->logger->info("Step 2: Verifying totals for PS Order ID {$order->id}.");
        $prestashopTotal = (float)$order->total_paid;
        
        if (abs($prestashopTotal - $bigbuyTotal) > 0.01) {
            $this->logger->error(
                "Order total mismatch for PS Order ID {$order->id}. PrestaShop Total: {$prestashopTotal}, BigBuy Total: {$bigbuyTotal}. Halting sync."
            );
            return false;
        }

        $this->logger->info("Totals match. PrestaShop: {$prestashopTotal}, BigBuy: {$bigbuyTotal}.");

        // Step 3: Create the order for real
        $this->logger->info("Step 3: Creating order in BigBuy for PS Order ID {$order->id}.");
        $createResponse = $this->bigBuyApiService->createOrder($payload);

        if ($createResponse === null || !empty($createResponse['errors']) || isset($createResponse['code'])) {
            $error = json_encode($createResponse);
            $this->logger->error("Order creation failed for PS Order ID {$order->id}. Error: " . $error);
            return false;
        }

        $this->logger->info("Successfully created order in BigBuy for PS Order ID: {$order->id}. Response: " . json_encode($createResponse));
        return true;
    }

    private function buildOrderPayload(Order $order): ?array
    {
        $shippingAddress = new Address($order->id_address_delivery);
        $invoiceAddress = new Address($order->id_address_invoice);
        $shippingCountry = new Country($shippingAddress->id_country);
        $invoiceCountry = new Country($invoiceAddress->id_country);
        $carrier = new Carrier($order->id_carrier);
        $customer = new Customer($order->id_customer);

        if (!Validate::isLoadedObject($shippingAddress) || !Validate::isLoadedObject($invoiceAddress) || !Validate::isLoadedObject($shippingCountry) || !Validate::isLoadedObject($invoiceCountry) || !Validate::isLoadedObject($carrier) || !Validate::isLoadedObject($customer)) {
            $this->logger->error("Could not load all required objects (Address, Country, etc.) for Order ID: {$order->id}");
            return null;
        }

        // Sanitize data
        preg_match('/\d+/', $shippingAddress->postcode, $shippingMatches);
        $shippingPostcode = $shippingMatches[0] ?? '';
        preg_match('/\d+/', $invoiceAddress->postcode, $invoiceMatches);
        $invoicePostcode = $invoiceMatches[0] ?? '';
        
        $shippingPhone = !empty($shippingAddress->phone_mobile) ? $shippingAddress->phone_mobile : $shippingAddress->phone;
        $invoicePhone = !empty($invoiceAddress->phone_mobile) ? $invoiceAddress->phone_mobile : $invoiceAddress->phone;

        // Map payment method
        $paymentMethod = strtolower($order->payment);
        if (strpos($paymentMethod, 'bank') !== false || strpos($paymentMethod, 'wire') !== false) {
            $paymentMethod = 'bankwire';
        }

        $products = [];
        foreach ($order->getProducts() as $product) {
            $products[] = [
                'reference' => $product['product_reference'],
                'quantity' => (int)$product['product_quantity'],
            ];
        }

        $orderData = [
            'internalReference' => (string)$order->id,
            'language' => Language::getIsoById($order->id_lang),
            'paymentMethod' => $paymentMethod,
            'carriers' => [
                ['name' => $carrier->name]
            ],
            'shippingAddress' => [
                'firstName' => $shippingAddress->firstname,
                'lastName' => $shippingAddress->lastname,
                'country' => $shippingCountry->iso_code,
                'postcode' => $shippingPostcode,
                'town' => $shippingAddress->city,
                'address' => $shippingAddress->address1 . ($shippingAddress->address2 ? ' ' . $shippingAddress->address2 : ''),
                'phone' => $shippingPhone,
                'email' => $customer->email,
            ],
            'invoiceAddress' => [
                'firstName' => $invoiceAddress->firstname,
                'lastName' => $invoiceAddress->lastname,
                'country' => $invoiceCountry->iso_code,
                'postcode' => $invoicePostcode,
                'town' => $invoiceAddress->city,
                'address' => $invoiceAddress->address1 . ($invoiceAddress->address2 ? ' ' . $invoiceAddress->address2 : ''),
                'phone' => $invoicePhone,
                'email' => $customer->email,
            ],
            'products' => $products,
        ];

        return ['order' => $orderData];
    }

    public function validateOrderTotal(\Cart $cart, \Order $order): bool
    {
        $this->logger->info("Starting validation for Cart ID: {$cart->id}");

        $payload = $this->buildCartPayload($cart, $order);
        if ($payload === null) {
            $this->logger->error("Failed to build payload for Cart ID: {$cart->id}");
            return false;
        }

        $checkResponse = $this->bigBuyApiService->checkOrder($payload);
        $bigbuyTotal = isset($checkResponse['total']) ? (float)$checkResponse['total'] : null;

        if ($bigbuyTotal === null) {
            $error = json_encode($checkResponse);
            $this->logger->error("Order check failed for Cart ID {$cart->id}. BigBuy response did not contain 'total'. Response: " . $error);
            return false;
        }

        $prestashopTotal = (float)$cart->getOrderTotal(true, \Cart::BOTH);

        if (abs($prestashopTotal - $bigbuyTotal) > 0.01) {
            $this->logger->error(
                "Order total mismatch for Cart ID {$cart->id}. PrestaShop Total: {$prestashopTotal}, BigBuy Total: {$bigbuyTotal}."
            );
            return false;
        }

        $this->logger->info("Cart validation successful. PrestaShop Total: {$prestashopTotal}, BigBuy Total: {$bigbuyTotal}.");
        return true;
    }

    private function buildCartPayload(\Cart $cart, \Order $order): ?array
    {
        $shippingAddress = new Address($cart->id_address_delivery);
        $invoiceAddress = new Address($cart->id_address_invoice);
        $shippingCountry = new Country($shippingAddress->id_country);
        $invoiceCountry = new Country($invoiceAddress->id_country);
        $carrier = new Carrier($cart->id_carrier);
        $customer = new Customer($cart->id_customer);

        if (!Validate::isLoadedObject($shippingAddress) || !Validate::isLoadedObject($invoiceAddress) || !Validate::isLoadedObject($shippingCountry) || !Validate::isLoadedObject($invoiceCountry) || !Validate::isLoadedObject($carrier) || !Validate::isLoadedObject($customer)) {
            $this->logger->error("Could not load all required objects for Cart ID: {$cart->id}");
            return null;
        }

        preg_match('/\d+/', $shippingAddress->postcode, $shippingMatches);
        $shippingPostcode = $shippingMatches[0] ?? '';
        preg_match('/\d+/', $invoiceAddress->postcode, $invoiceMatches);
        $invoicePostcode = $invoiceMatches[0] ?? '';
        
        $shippingPhone = !empty($shippingAddress->phone_mobile) ? $shippingAddress->phone_mobile : $shippingAddress->phone;
        $invoicePhone = !empty($invoiceAddress->phone_mobile) ? $invoiceAddress->phone_mobile : $invoiceAddress->phone;

        $paymentMethod = strtolower($order->payment);
        if (strpos($paymentMethod, 'bank') !== false || strpos($paymentMethod, 'wire') !== false) {
            $paymentMethod = 'bankwire';
        }

        $products = [];
        foreach ($cart->getProducts() as $product) {
            $products[] = [
                'reference' => $product['reference'],
                'quantity' => (int)$product['quantity'],
            ];
        }

        $orderData = [
            'language' => Language::getIsoById($cart->id_lang),
            'paymentMethod' => $paymentMethod,
            'carriers' => [
                ['name' => $carrier->name]
            ],
            'shippingAddress' => [
                'firstName' => $shippingAddress->firstname,
                'lastName' => $shippingAddress->lastname,
                'country' => $shippingCountry->iso_code,
                'postcode' => $shippingPostcode,
                'town' => $shippingAddress->city,
                'address' => $shippingAddress->address1 . ($shippingAddress->address2 ? ' ' . $shippingAddress->address2 : ''),
                'phone' => $shippingPhone,
                'email' => $customer->email,
            ],
            'invoiceAddress' => [
                'firstName' => $invoiceAddress->firstname,
                'lastName' => $invoiceAddress->lastname,
                'country' => $invoiceCountry->iso_code,
                'postcode' => $invoicePostcode,
                'town' => $invoiceAddress->city,
                'address' => $invoiceAddress->address1 . ($invoiceAddress->address2 ? ' ' . $invoiceAddress->address2 : ''),
                'phone' => $invoicePhone,
                'email' => $customer->email,
            ],
            'products' => $products,
        ];

        return ['order' => $orderData];
    }
}
