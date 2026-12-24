<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdobePayments\Model;

use KramKit\Checkout\Api\InteractivePaymentInterface;
use KramKit\Checkout\Api\PaymentCleanupInterface;
use KramKit\Checkout\Api\PaymentSetupInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\PaymentServicesBase\Model\Config as ServicesConfig;
use Magento\PaymentServicesPaypal\Api\Data\PaymentOrderDetailsInterface;
use Magento\PaymentServicesPaypal\Api\PaymentOrderManagementInterface;
use Magento\PaymentServicesPaypal\Api\PaymentSdkManagementInterface;
use Magento\PaymentServicesPaypal\Model\Config as PayPalConfig;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CurrencyInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;

class PayPalApproval implements InteractivePaymentInterface, PaymentSetupInterface, PaymentCleanupInterface
{
    private const METHOD = 'payment_services_paypal_smart_buttons';
    private const LOCATION = 'CHECKOUT';
    private const FUNDING = 'paypal';

    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ServicesConfig $services,
        private readonly PayPalConfig $config,
        private readonly PaymentSdkManagementInterface $sdk,
        private readonly PaymentOrderManagementInterface $orders,
        private readonly CartRepositoryInterface $quotes,
        private readonly DeploymentConfig $deployment
    ) {
    }

    public function labels(): array
    {
        return [self::METHOD => (string)__('Adobe Payment Services PayPal')];
    }

    public function module(): string
    {
        return 'KramKit_CheckoutAdobePayments';
    }

    public function available(string $code, int $storeId): bool
    {
        return $this->setupIssue($code, $storeId) === null;
    }

    public function setupIssue(string $code, int $storeId): ?string
    {
        try {
            if ($code !== self::METHOD || $storeId <= 0 || !$this->modules->isEnabled('Magento_PaymentServicesBase')
                || !$this->modules->isEnabled('Magento_PaymentServicesPaypal')) {
                return (string)__('Complete Adobe Payment Services onboarding for this store.');
            }
            $mode = $this->services->getEnvironmentType($storeId);
            if (!in_array($mode, [ServicesConfig::SANDBOX_ENVIRONMENT, ServicesConfig::PRODUCTION_ENVIRONMENT], true)
                || !$this->services->isConfigured($mode, $storeId)) {
                return (string)__('Complete Adobe Payment Services onboarding for this store.');
            }
            if ($this->deployment->get('checkout/async') || $this->config->getAppSwitch($storeId)) {
                return (string)__('Use standard checkout for PayPal App Switch or asynchronous order placement.');
            }
            if (!$this->config->isLocationEnabled(strtolower(self::LOCATION), $storeId)
                || !$this->config->isFundingSourceEnabledByName(self::FUNDING, $storeId)) {
                return (string)__('Enable the PayPal wallet and Smart Buttons at checkout.');
            }
            return in_array($this->config->getPaymentIntent($code, $storeId), ['authorize', 'capture'], true)
                ? null : (string)__('Choose an authorization or capture action for PayPal.');
        } catch (\Exception | \TypeError) {
            return (string)__('Check the Adobe Payment Services configuration for this store.');
        }
    }

    public function supports(Quote $quote, string $code): bool
    {
        $currency = $quote->getCurrency();
        $amount = $this->amount($quote->getBaseGrandTotal());
        return $code === self::METHOD
            && $currency instanceof CurrencyInterface
            && $amount !== null
            && $amount === $this->amount($quote->getGrandTotal())
            && $currency->getBaseCurrencyCode() === $currency->getQuoteCurrencyCode()
            && preg_match('/^[A-Z]{3}$/D', (string)$currency->getBaseCurrencyCode()) === 1;
    }

    public function start(Quote $quote, string $code): array
    {
        $cartId = (int)$quote->getId();
        $storeId = (int)$quote->getStoreId();
        if ($cartId <= 0 || !$quote->getIsActive() || !$this->supports($quote, $code)
            || !$this->available($code, $storeId)
        ) {
            throw $this->unavailable();
        }

        $currency = $quote->getCurrency()->getBaseCurrencyCode();
        $amount = $this->amount($quote->getBaseGrandTotal());
        $mode = $this->services->getEnvironmentType($storeId);
        $intent = $this->config->getPaymentIntent($code, $storeId);
        $public = $this->sdkConfig($storeId, $currency, $intent);
        $customerId = (int)$quote->getCustomerId() ?: null;
        $order = $this->orders->create($code, self::FUNDING, $cartId, self::LOCATION, false, $customerId);
        $paypal = $order->getId();
        $adobe = $order->getMpOrderId();
        if (!$this->validId($paypal) || !$this->validId($adobe)
            || !in_array($order->getStatus(), ['CREATED', 'PAYER_ACTION_REQUIRED'], true)
            || $this->amount($order->getAmount()) !== $amount || $order->getCurrencyCode() !== $currency
        ) {
            throw $this->unavailable();
        }

        $stored = $this->quotes->getActive($cartId);
        $private = [
            'cart' => $cartId,
            'store' => $storeId,
            'customer' => $customerId,
            'reservation' => (string)$stored->getReservedOrderId(),
            'mode' => $mode,
            'intent' => $intent,
            'amount' => $amount,
            'currency' => $currency,
            'paypal' => $paypal,
            'adobe' => $adobe,
        ];
        if (!$this->matchesQuote($stored, $private)) {
            throw $this->unavailable();
        }

        return ['public' => $public + ['orderId' => $paypal], 'private' => $private];
    }

    public function discard(Quote $quote, string $code): bool
    {
        $payment = $quote->getPayment();
        if ($code !== self::METHOD || $payment->getMethod() !== self::METHOD
            || $payment->getAdditionalInformation('location') !== self::LOCATION
            || $payment->getAdditionalInformation('payment_source') !== self::FUNDING) {
            return false;
        }
        foreach (['payment_source', 'location', 'paypal_order_id', 'payments_order_id', 'paypal_order_amount',
            'payments_mode'] as $field) {
            $payment->unsAdditionalInformation($field);
        }
        return true;
    }

    public function additionalData(Quote $quote, string $code, array $private, array $input): array
    {
        $storeId = (int)$quote->getStoreId();
        $paypal = $private['paypal'] ?? null;
        if (array_keys($input) !== ['order_id'] || !$this->validId($paypal) || $input['order_id'] !== $paypal
            || !$this->available($code, $storeId) || !$this->matchesQuote($quote, $private)
        ) {
            throw $this->unverified();
        }

        $order = $this->orders->get((int)$quote->getId(), $paypal, $private['customer']);
        // The native read returns approval and IDs. Its creation result and
        // the saved quote payment provide the server-side amount binding.
        if (!$order instanceof PaymentOrderDetailsInterface
            || $order->getStatus() !== 'APPROVED'
            || $order->getId() !== $paypal
            || $order->getMpOrderId() !== $private['adobe']
            || ($order->getAmount() !== null && $this->amount($order->getAmount()) !== $private['amount'])
            || ($order->getCurrencyCode() !== null && $order->getCurrencyCode() !== $private['currency'])
        ) {
            throw $this->unverified();
        }

        return ['payments_order_id' => $private['adobe'], 'payment_source' => self::FUNDING];
    }

    private function matchesQuote(Quote $quote, array $binding): bool
    {
        $storeId = (int)$quote->getStoreId();
        $payment = $quote->getPayment();
        return $quote->getIsActive()
            && $this->supports($quote, self::METHOD)
            && $payment instanceof Payment
            && $payment->getMethod() === self::METHOD
            && (int)$quote->getId() === ($binding['cart'] ?? null)
            && $storeId === ($binding['store'] ?? null)
            && ((int)$quote->getCustomerId() ?: null) === ($binding['customer'] ?? null)
            && !empty($binding['reservation'])
            && (string)$quote->getReservedOrderId() === $binding['reservation']
            && in_array(
                $binding['mode'] ?? null,
                [ServicesConfig::SANDBOX_ENVIRONMENT, ServicesConfig::PRODUCTION_ENVIRONMENT],
                true
            )
            && $this->services->getEnvironmentType($storeId) === $binding['mode']
            && $this->config->getPaymentIntent(self::METHOD, $storeId) === ($binding['intent'] ?? null)
            && $quote->getCurrency()->getBaseCurrencyCode() === ($binding['currency'] ?? null)
            && $this->amount($quote->getBaseGrandTotal()) === ($binding['amount'] ?? null)
            && $this->amount($payment->getAdditionalInformation('paypal_order_amount')) === $binding['amount']
            && $payment->getAdditionalInformation('payments_mode') === $binding['mode']
            && $payment->getAdditionalInformation('location') === self::LOCATION
            && $payment->getAdditionalInformation('payment_source') === self::FUNDING
            && $payment->getAdditionalInformation('paypal_order_id') === ($binding['paypal'] ?? null)
            && $this->validId($binding['adobe'] ?? null)
            && $payment->getAdditionalInformation('payments_order_id') === $binding['adobe'];
    }

    private function sdkConfig(int $storeId, string $currency, string $intent): array
    {
        $config = $this->sdk->getParams(self::LOCATION, $storeId, self::METHOD)[0] ?? [];
        if (($config['code'] ?? null) !== self::METHOD || !is_array($config['params'] ?? null)) {
            throw $this->unavailable();
        }
        $attributes = [];
        foreach ($config['params'] as $entry) {
            $name = $entry['name'] ?? null;
            $value = $entry['value'] ?? null;
            if (in_array($name, ['src', 'data-client-token', 'data-partner-attribution-id', 'data-merchant-id'], true)
                && is_string($value) && $value !== ''
            ) {
                $attributes[$name] = $value;
            }
        }
        $url = parse_url($attributes['src'] ?? '');
        unset($attributes['src']);
        if (($url['scheme'] ?? null) !== 'https'
            || !in_array($url['host'] ?? null, ['www.paypal.com', 'sandbox.paypal.com', 'www.sandbox.paypal.com'], true)
            || ($url['path'] ?? null) !== '/sdk/js'
            || array_intersect(['user', 'pass', 'port', 'fragment'], array_keys($url))
        ) {
            throw $this->unavailable();
        }

        parse_str($url['query'] ?? '', $query);
        if (!is_string($query['client-id'] ?? null) || $query['client-id'] === ''
            || (isset($query['currency']) && $query['currency'] !== $currency)
            || (isset($query['intent']) && $query['intent'] !== $intent)
            || (isset($query['vault']) && $query['vault'] !== 'false')
        ) {
            throw $this->unavailable();
        }
        $query = array_intersect_key($query, array_flip([
            'buyer-country', 'client-id', 'disable-funding', 'enable-funding', 'integration-date', 'locale', 'merchant-id',
        ]));
        $query['currency'] = $currency;
        $query['intent'] = $intent;
        $query['commit'] = 'true';
        $query['components'] = 'buttons';
        $attributes['data-namespace'] = 'kramkitAdobePayPal';
        return [
            'sdkUrl' => 'https://' . $url['host'] . '/sdk/js?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'sdkAttributes' => $attributes,
        ];
    }

    private function amount(mixed $value): ?string
    {
        if (!is_numeric($value) || !is_finite((float)$value) || (float)$value <= 0) {
            return null;
        }
        $decimal = number_format((float)$value, 2, '.', '');
        return $decimal === '0.00' ? null : $decimal;
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    private function unavailable(): LocalizedException
    {
        return new LocalizedException(
            __('PayPal could not be started. Return to checkout to try again or choose another payment method.')
        );
    }

    private function unverified(): LocalizedException
    {
        return new LocalizedException(__('PayPal approval could not be verified. Return to checkout to try again.'));
    }
}
