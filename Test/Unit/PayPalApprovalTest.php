<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdobePayments\Test\Unit;

use KramKit\CheckoutAdobePayments\Model\PayPalApproval;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\PaymentServicesBase\Model\Config as ServicesConfig;
use Magento\PaymentServicesPaypal\Api\PaymentOrderManagementInterface;
use Magento\PaymentServicesPaypal\Api\PaymentSdkManagementInterface;
use Magento\PaymentServicesPaypal\Cron\SyncOrderPaymentStatus;
use Magento\PaymentServicesPaypal\Model\Api\Data\PaymentOrder;
use Magento\PaymentServicesPaypal\Model\Api\Data\PaymentOrderDetails;
use Magento\PaymentServicesPaypal\Model\Config as PayPalConfig;
use Magento\PaymentServicesPaypal\Model\OrderService;
use Magento\PaymentServicesPaypal\Model\Payment\PaymentManagement;
use Magento\PaymentServicesPaypal\Model\Provider\OrdersWithPaymentReview;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Cart\Currency;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

class PayPalApprovalTest extends TestCase
{
    private const METHOD = 'payment_services_paypal_smart_buttons';
    private const CART = 82;
    private const STORE = 3;
    private const PAYPAL = '86275924BK909242H';
    private const ADOBE = 'mp-order-acc23';

    private PayPalApproval $provider;
    private Quote $quote;
    private Payment $payment;
    private MockObject $config;
    private MockObject $sdk;
    private MockObject $orders;
    private MockObject $services;
    private string $mode = 'sandbox';

    protected function setUp(): void
    {
        $this->payment = (new ReflectionClass(Payment::class))->newInstanceWithoutConstructor();
        $this->payment->setMethod(self::METHOD);
        $this->quote = new class ($this->payment) extends Quote {
            public function __construct(private readonly Payment $testPayment)
            {
            }

            public function getPayment(): Payment
            {
                return $this->testPayment;
            }
        };
        $this->quote->setId(self::CART)->setStoreId(self::STORE)->setIsActive(true);
        $this->quote->setBaseGrandTotal('42.38')->setGrandTotal('42.38');
        $currency = (new ReflectionClass(Currency::class))->newInstanceWithoutConstructor();
        $this->quote->setCurrency($currency->setBaseCurrencyCode('USD')->setQuoteCurrencyCode('USD'));

        $this->services = $this->createMock(ServicesConfig::class);
        $modules = $this->createMock(ModuleManager::class);
        $modules->method('isEnabled')->with(self::stringStartsWith('Magento_PaymentServices'))->willReturn(true);
        $this->services->method('getEnvironmentType')->with(self::STORE)->willReturnCallback(fn () => $this->mode);
        $this->config = $this->createMock(PayPalConfig::class);
        $this->config->method('isLocationEnabled')->with('checkout', self::STORE)->willReturn(true);
        $this->config->method('isFundingSourceEnabledByName')->with('paypal', self::STORE)->willReturn(true);
        $this->config->method('getPaymentIntent')->with(self::METHOD, self::STORE)->willReturn('authorize');
        $this->sdk = $this->createMock(PaymentSdkManagementInterface::class);
        $this->orders = $this->createMock(PaymentOrderManagementInterface::class);
        $quotes = $this->createMock(CartRepositoryInterface::class);
        $quotes->method('getActive')->with(self::CART)->willReturn($this->quote);
        $this->provider = new PayPalApproval(
            $modules,
            $this->services,
            $this->config,
            $this->sdk,
            $this->orders,
            $quotes,
            $this->createStub(DeploymentConfig::class)
        );
    }

    public function testApprovedOrderUsesNativeReferencesAndOnlyPublishesBrowserSettings(): void
    {
        $this->quote->setCustomerId(14);
        $state = $this->start();
        self::assertSame(self::PAYPAL, $state['public']['orderId']);
        self::assertSame(
            'https://www.paypal.com/sdk/js?client-id=example&currency=USD&intent=authorize&commit=true&components=buttons',
            $state['public']['sdkUrl']
        );
        self::assertSame([
            'data-partner-attribution-id' => 'ExamplePartner',
            'data-client-token' => 'sdk-client-token',
            'data-namespace' => 'kramkitAdobePayPal',
        ], $state['public']['sdkAttributes']);
        self::assertSame(self::ADOBE, $state['private']['adobe']);
        self::assertSame('42.38', $state['private']['amount']);
        self::assertSame('USD', $state['private']['currency']);
        self::assertStringNotContainsString(self::ADOBE, json_encode($state['public'], JSON_THROW_ON_ERROR));

        $this->lookup($this->approved());
        self::assertSame(
            ['payments_order_id' => self::ADOBE, 'payment_source' => 'paypal'],
            $this->provider->additionalData($this->quote, self::METHOD, $state['private'], ['order_id' => self::PAYPAL])
        );
        self::assertSame(self::PAYPAL, $this->payment->getAdditionalInformation('paypal_order_id'));
    }

    #[DataProvider('invalidInputs')]
    public function testBrowserDataCannotSelectAnOrderOrAmount(array $input): void
    {
        $state = $this->start();
        $this->orders->expects(self::never())->method('get');
        $this->expectException(LocalizedException::class);
        $this->provider->additionalData($this->quote, self::METHOD, $state['private'], $input);
    }

    public static function invalidInputs(): array
    {
        return [
            'missing' => [[]],
            'different order' => [['order_id' => 'OTHER-ORDER']],
            'amount supplied by browser' => [['order_id' => self::PAYPAL, 'amount' => '0.01']],
            'array instead of order ID' => [['order_id' => [self::PAYPAL]]],
        ];
    }

    #[DataProvider('invalidOrderDetails')]
    public function testNativeLookupMustConfirmApprovalOfTheSameOrder(array $changed): void
    {
        $state = $this->start();
        $this->lookup($this->approved()->addData($changed));
        $this->expectException(LocalizedException::class);
        $this->provider->additionalData($this->quote, self::METHOD, $state['private'], ['order_id' => self::PAYPAL]);
    }

    public static function invalidOrderDetails(): array
    {
        return [
            'unapproved' => [['status' => 'CREATED']],
            'already captured' => [['status' => 'COMPLETED']],
            'different PayPal order' => [['id' => 'OTHER']],
            'different Adobe order' => [['mp_order_id' => 'other']],
            'different amount when present' => [['amount' => '43.00']],
            'different currency when present' => [['currency_code' => 'EUR']],
        ];
    }

    public function testChangingTheQuoteTotalInvalidatesApproval(): void
    {
        $state = $this->start();
        $this->quote->setBaseGrandTotal('42.39')->setGrandTotal('42.39');

        $this->orders->expects(self::never())->method('get');
        $this->expectException(LocalizedException::class);
        $this->provider->additionalData($this->quote, self::METHOD, $state['private'], ['order_id' => self::PAYPAL]);
    }

    public function testReplacingNativeQuotePaymentInvalidatesApproval(): void
    {
        $state = $this->start();
        $this->payment->setAdditionalInformation('paypal_order_amount', '42.39');

        $this->orders->expects(self::never())->method('get');
        $this->expectException(LocalizedException::class);
        $this->provider->additionalData($this->quote, self::METHOD, $state['private'], ['order_id' => self::PAYPAL]);
    }

    public function testReassignedQuoteCannotReuseApproval(): void
    {
        $state = $this->start();
        $this->quote->setCustomerId(14);

        $this->orders->expects(self::never())->method('get');
        $this->expectException(LocalizedException::class);
        $this->provider->additionalData($this->quote, self::METHOD, $state['private'], ['order_id' => self::PAYPAL]);
    }

    public function testUnsupportedSdkUrlStopsBeforeTransactionCreation(): void
    {
        $this->configureConnector();
        $this->configureSdk('https://www.paypal.com.example.invalid/sdk/js?client-id=example');
        $this->orders->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        $this->provider->start($this->quote, self::METHOD);
    }

    public function testInvalidNativeCreateAmountStopsApproval(): void
    {
        $this->configureConnector();
        $this->configureSdk();
        $this->mockCreation('42.39');
        $this->expectException(LocalizedException::class);
        $this->provider->start($this->quote, self::METHOD);
    }

    public function testEligibilityExcludesAppSwitchAndConvertedQuoteCurrency(): void
    {
        $this->configureConnector();
        $this->sdk->expects(self::never())->method('getParams');
        $this->orders->expects(self::never())->method('create');
        $this->config->method('getAppSwitch')->with(self::STORE)->willReturn(true);
        self::assertFalse($this->provider->available(self::METHOD, self::STORE));
        self::assertFalse($this->provider->available('payment_services_paypal_hosted_fields', self::STORE));
        $this->quote->getCurrency()->setQuoteCurrencyCode('EUR');
        self::assertFalse($this->provider->supports($this->quote, self::METHOD));
    }

    public function testInvalidEnvironmentStopsBeforeCheckingConnectorOrCreatingOrder(): void
    {
        $this->mode = '';
        $this->services->expects(self::never())->method('isConfigured');
        $this->sdk->expects(self::never())->method('getParams');
        $this->orders->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        $this->provider->start($this->quote, self::METHOD);
    }

    public function testUsesProductionConnectorAndRejectsAnEnvironmentChangeAfterCreation(): void
    {
        $this->mode = 'production';
        $state = $this->start();
        self::assertSame('production', $state['private']['mode']);
        $this->mode = 'sandbox';

        $this->orders->expects(self::never())->method('get');
        $this->expectException(LocalizedException::class);
        $this->provider->additionalData($this->quote, self::METHOD, $state['private'], ['order_id' => self::PAYPAL]);
    }

    public function testChangingMethodLeavesOnlyUnrelatedQuoteData(): void
    {
        $this->start();
        $this->payment->setAdditionalInformation('store_setting', 'preserve');
        self::assertFalse($this->provider->discard($this->quote, 'another_method'));
        self::assertTrue($this->provider->discard($this->quote, self::METHOD));
        self::assertSame(['store_setting' => 'preserve'], $this->payment->getAdditionalInformation());
        self::assertFalse($this->provider->discard($this->quote, self::METHOD));
    }

    public function testNativeCronReconcilesPendingWalletCaptureWithoutAnotherGatewayPayment(): void
    {
        $approval = $this->start();
        $this->lookup($this->approved());
        $approvedData = $this->provider->additionalData(
            $this->quote,
            self::METHOD,
            $approval['private'],
            ['order_id' => self::PAYPAL]
        );

        $captureId = 'TEST-CAPTURE';
        $invoice = $this->createPartialMock(Order\Invoice::class, ['pay']);
        $invoice->setBaseGrandTotal(42.38);
        $invoice->expects(self::once())->method('pay')->willReturnSelf();
        $payment = $this->createPartialMock(Order\Payment::class, ['_getInvoiceForTransactionId', 'getMethodInstance']);
        $payment->setMethod(self::METHOD);
        $payment->setAdditionalInformation($approvedData + $this->payment->getAdditionalInformation());
        $payment->setAdditionalInformation('pending_txn_id', $captureId);
        $payment->setLastTransId($captureId);
        $payment->setIsTransactionPending(true);
        $payment->expects(self::once())->method('_getInvoiceForTransactionId')->with($captureId)->willReturn($invoice);
        $payment->expects(self::never())->method('getMethodInstance');

        $order = $this->createPartialMock(Order::class, [
            'getPayment', 'getInvoiceCollection', 'getConfig', 'addStatusHistoryComment',
        ]);
        $order->setStoreId(self::STORE)->setState(Order::STATE_PAYMENT_REVIEW);
        $orderConfig = $this->createStub(Order\Config::class);
        $orderConfig->method('getStateDefaultStatus')->willReturn('processing');
        $order->method('getConfig')->willReturn($orderConfig);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getInvoiceCollection')->willReturn([$invoice]);
        $order->expects(self::once())->method('addStatusHistoryComment');
        $payment->setOrder($order);

        $service = $this->createMock(OrderService::class);
        $service->expects(self::never())->method('create');
        $service->expects(self::exactly(2))->method('get')->with((string)self::STORE, self::PAYPAL)
            ->willReturnCallback(static function () use ($captureId): array {
                static $statuses = ['PENDING', 'COMPLETED'];
                $purchaseUnit = ['payments' => ['captures' => [
                    ['id' => 'UNRELATED-CAPTURE', 'status' => 'COMPLETED'],
                    ['id' => $captureId, 'status' => array_shift($statuses)],
                ]]];
                return ['paypal-order' => ['purchase_units' => [$purchaseUnit]]];
            });
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->expects(self::exactly(2))->method('save')->with($order)->willReturnArgument(0);
        $reviewOrders = $this->createStub(OrdersWithPaymentReview::class);
        $reviewOrders->method('get')->willReturnCallback(static fn (): array =>
            $order->getState() === Order::STATE_PAYMENT_REVIEW ? [$order] : []);
        $this->config->method('isAsyncPaymentStatusUpdatesEnabled')->willReturn(true);
        $cron = new SyncOrderPaymentStatus(
            $repository,
            $reviewOrders,
            new PaymentManagement($service),
            $this->config,
            new NullLogger()
        );

        $cron->execute();
        self::assertSame(Order::STATE_PAYMENT_REVIEW, $order->getState());
        self::assertTrue($payment->getIsTransactionPending());
        $cron->execute();
        self::assertSame(1, $payment->getAdditionalInformation('refresh_attempt_count'));

        $payment->setAdditionalInformation('last_refresh_attempt', 1);
        $cron->execute();
        self::assertSame(Order::STATE_PROCESSING, $order->getState());
        self::assertFalse($payment->getIsTransactionPending());
        self::assertTrue($payment->getIsTransactionApproved());
        self::assertSame(42.38, $payment->getBaseAmountPaidOnline());

        $payment->setAdditionalInformation('last_refresh_attempt', 1);
        $cron->execute();
        self::assertSame(2, $payment->getAdditionalInformation('refresh_attempt_count'));
    }

    private function start(): array
    {
        $this->configureConnector();
        $this->configureSdk();
        $this->mockCreation();
        return $this->provider->start($this->quote, self::METHOD);
    }

    private function configureConnector(): void
    {
        $this->services->method('isConfigured')->willReturnCallback(function (string $mode, int $store): bool {
            self::assertSame($this->mode, $mode);
            self::assertSame(self::STORE, $store);
            return true;
        });
    }

    private function configureSdk(string $url = 'https://www.paypal.com/sdk/js?client-id=example&currency=USD'): void
    {
        $this->sdk->expects(self::once())->method('getParams')->with('CHECKOUT', self::STORE, self::METHOD)
            ->willReturn([['code' => self::METHOD, 'params' => [
                ['name' => 'src', 'value' => $url],
                ['name' => 'data-partner-attribution-id', 'value' => 'ExamplePartner'],
                ['name' => 'data-client-token', 'value' => 'sdk-client-token'],
                ['name' => 'data-expires-in', 'value' => '3600'],
            ]]]);
    }

    private function mockCreation(string $amount = '42.38'): void
    {
        $this->orders->expects(self::once())->method('create')
            ->with(self::METHOD, 'paypal', self::CART, 'CHECKOUT', false, $this->quote->getCustomerId())
            ->willReturnCallback(function () use ($amount): PaymentOrder {
                $this->quote->setReservedOrderId('00000043');
                $this->payment->setAdditionalInformation([
                    'paypal_order_id' => self::PAYPAL,
                    'payments_order_id' => self::ADOBE,
                    'paypal_order_amount' => '42.38',
                    'payments_mode' => $this->mode,
                    'location' => 'CHECKOUT',
                    'payment_source' => 'paypal',
                ]);
                return (new PaymentOrder())
                    ->setId(self::PAYPAL)
                    ->setMpOrderId(self::ADOBE)
                    ->setStatus('CREATED')
                    ->setAmount((float)$amount)
                    ->setCurrencyCode('USD');
            });
    }

    private function lookup(PaymentOrderDetails $details): void
    {
        $this->orders->expects(self::once())->method('get')
            ->with(self::CART, self::PAYPAL, $this->quote->getCustomerId())->willReturn($details);
    }

    private function approved(): PaymentOrderDetails
    {
        return (new PaymentOrderDetails())->setId(self::PAYPAL)->setMpOrderId(self::ADOBE)->setStatus('APPROVED');
    }
}
