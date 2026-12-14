<?php declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\ViewModel;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Rvvup\Api\Model\Checkout;
use Rvvup\Api\Model\CheckoutCreateInput;
use Rvvup\Payments\Api\PaymentMethodsAssetsGetInterface;
use Rvvup\Payments\Api\PaymentMethodsSettingsGetInterface;
use Rvvup\Payments\Model\Config\RvvupConfigurationInterface;
use Rvvup\Payments\Model\ConfigInterface;
use Rvvup\Payments\Service\ApiProvider;
use Rvvup\Sdk\Rest\Checkouts;
use Rvvup\Sdk\Rest\RvvupClient;
use Rvvup\Payments\ViewModel\Assets;

class AssetsTest extends TestCase
{
    private const CHECKOUT_PAGE = 'checkout_index_index';
    private const CATALOG_PRODUCT_PAGE = 'catalog_product_view';
    private const CART_PAGE = 'checkout_cart_index';

    public function testReturnsShouldCreateCheckoutAsTrueForTheInlineCardMethodOnTheCheckoutPage(): void
    {
        $assets = $this->buildAssets(self::CHECKOUT_PAGE, [
            'rvvup_card' => ['flow' => 'INLINE'],
        ]);

        $this->assertTrue($assets->shouldCreateCheckout());
    }

    public function testReturnsShouldCreateCheckoutAsFalseForAHostedCardMethod(): void
    {
        $assets = $this->buildAssets(self::CHECKOUT_PAGE, [
            'rvvup_card' => ['flow' => 'HOSTED'],
        ]);

        $this->assertFalse($assets->shouldCreateCheckout());
    }

    public function testReturnsShouldCreateCheckoutAsFalseForTheInlineCardMethodOnCatalogAndCartPages(): void
    {
        $onCatalogPage = $this->buildAssets(self::CATALOG_PRODUCT_PAGE, [
            'rvvup_card' => ['flow' => 'INLINE'],
        ]);

        $onCartPage = $this->buildAssets(self::CART_PAGE, [
            'rvvup_card' => ['flow' => 'INLINE'],
        ]);

        $this->assertFalse($onCatalogPage->shouldCreateCheckout());
        $this->assertFalse($onCartPage->shouldCreateCheckout());
    }

    public function testStillReturnsShouldCreateCheckoutAsTrueForApplePayExpressOnProductAndCartPages(): void
    {
        $settings = [
            'rvvup_apple_pay' => ['checkout' => ['express' => ['enabled' => true]]],
        ];

        $onCatalogPage = $this->buildAssets(self::CATALOG_PRODUCT_PAGE, $settings);
        $onCartPage = $this->buildAssets(self::CART_PAGE, $settings);

        $this->assertTrue($onCatalogPage->shouldCreateCheckout());
        $this->assertTrue($onCartPage->shouldCreateCheckout());
    }

    public function testStillReturnsShouldCreateCheckoutAsTrueForApplePayInline(): void
    {
        $assets = $this->buildAssets(self::CATALOG_PRODUCT_PAGE, [
            'rvvup_apple_pay' => ['applePayFlow' => 'INLINE'],
        ]);

        $this->assertTrue($assets->shouldCreateCheckout());
    }

    public function testReturnsShouldCreateCheckoutAsFalseWhenNoInlineOrExpressMethodIsAvailable(): void
    {
        $assets = $this->buildAssets(self::CHECKOUT_PAGE, []);

        $this->assertFalse($assets->shouldCreateCheckout());
    }

    public function testReturnsShouldCreateCheckoutAsTrueForPayByBankOnTheCheckoutPage(): void
    {
        $assets = $this->buildAssets(self::CHECKOUT_PAGE, [
            'rvvup_yapily' => ['name' => 'YAPILY'],
        ]);

        $this->assertTrue($assets->shouldCreateCheckout());
    }

    public function testReturnsShouldCreateCheckoutAsFalseForPayByBankOnCatalogAndCartPages(): void
    {
        $settings = ['rvvup_yapily' => ['name' => 'YAPILY']];

        $this->assertFalse($this->buildAssets(self::CATALOG_PRODUCT_PAGE, $settings)->shouldCreateCheckout());
        $this->assertFalse($this->buildAssets(self::CART_PAGE, $settings)->shouldCreateCheckout());
    }

    public function testItCreatesTheCheckoutWithTheReturnUrlsWhenPayByBankIsAvailable(): void
    {
        $input = $this->captureCreatedCheckoutInput(self::CHECKOUT_PAGE, [
            'rvvup_yapily' => ['name' => 'YAPILY'],
        ]);

        $this->assertSame('https://shop.test/rvvup/redirect/in', $input->getSuccessUrl());
        $this->assertSame('https://shop.test/rvvup/redirect/in', $input->getPendingUrl());
        $this->assertSame('https://shop.test/rvvup/redirect/in?payment-status=CANCELLED', $input->getCancelUrl());
    }

    public function testItCreatesTheCheckoutWithoutReturnUrlsWhenPayByBankIsNotAvailable(): void
    {
        $input = $this->captureCreatedCheckoutInput(self::CHECKOUT_PAGE, [
            'rvvup_card' => ['flow' => 'INLINE'],
        ]);

        $this->assertNull($input->getSuccessUrl());
        $this->assertNull($input->getPendingUrl());
        $this->assertNull($input->getCancelUrl());
    }

    public function testItReturnsNullForTheCoreSdkUrlWhenTheJwtIsNotConfigured(): void
    {
        $assets = $this->buildAssets(self::CHECKOUT_PAGE, []);

        $this->assertNull($assets->getCoreSdkUrl());
    }

    public function testItReturnsNullForThePublishableKeyWhenTheJwtIsNotConfigured(): void
    {
        $assets = $this->buildAssets(self::CHECKOUT_PAGE, []);

        $this->assertNull($assets->getPublishableKey());
    }

    public function testItNeverExposesCardScriptAssetsToThePage(): void
    {
        $assets = $this->buildAssets(self::CHECKOUT_PAGE, [], [
            'rvvup_card' => [
                'card' => ['assetType' => 'script', 'url' => 'https://cdn.eu.trustpayments.com/js/latest/st.js'],
            ],
            'rvvup_paypal' => [
                'paypal' => ['assetType' => 'script', 'url' => 'https://www.paypal.com/sdk/js'],
            ],
        ]);

        $scripts = $assets->getPaymentMethodsScriptAssets();

        $this->assertArrayNotHasKey('rvvup_card', $scripts);
        $this->assertArrayHasKey('rvvup_paypal', $scripts);
    }

    public function testItCreatesTheCheckoutForTheInlineCardMethodOnThirdPartyCheckoutPages(): void
    {
        $assets = $this->buildAssets(
            'firecheckout_index_index',
            ['rvvup_card' => ['flow' => 'INLINE']],
            [],
            ['checkout_index_index', 'firecheckout_index_index']
        );

        $this->assertTrue($assets->shouldCreateCheckout());
    }

    public function testItDoesNotCreateTheCheckoutOnCheckoutPagesThatAreNotConfigured(): void
    {
        $assets = $this->buildAssets(
            'onestepcheckout_index_index',
            ['rvvup_card' => ['flow' => 'INLINE']],
            [],
            ['checkout_index_index']
        );

        $this->assertFalse($assets->shouldCreateCheckout());
    }

    public function testItUsesTheTimeBoundedLookupsOutsideTheCheckoutPage(): void
    {
        $storefrontSettings = ['rvvup_paypal' => ['source' => 'storefront']];
        $storefrontAssets = [
            'rvvup_paypal' => ['paypal' => ['assetType' => 'script', 'url' => 'https://example.test/storefront.js']],
        ];

        $assets = $this->buildAssets(
            self::CATALOG_PRODUCT_PAGE,
            ['rvvup_paypal' => ['source' => 'default']],
            [
                'rvvup_paypal' => ['paypal' => ['assetType' => 'script', 'url' => 'https://example.test/default.js']],
            ],
            ['checkout_index_index'],
            $this->createSettingsGet($storefrontSettings),
            $this->createAssetsGet($storefrontAssets)
        );

        $scripts = $assets->getPaymentMethodsScriptAssets();

        $this->assertSame(
            'https://example.test/storefront.js',
            $scripts['rvvup_paypal']['paypal']['url']
        );
    }

    public function testItNeverUsesTheTimeBoundedLookupsOnTheCheckoutPage(): void
    {
        $storefrontSettingsGet = $this->createMock(PaymentMethodsSettingsGetInterface::class);
        $storefrontSettingsGet->expects($this->never())->method('execute');

        $storefrontAssetsGet = $this->createMock(PaymentMethodsAssetsGetInterface::class);
        $storefrontAssetsGet->expects($this->never())->method('execute');

        $assets = $this->buildAssets(
            self::CHECKOUT_PAGE,
            ['rvvup_paypal' => ['source' => 'default']],
            [
                'rvvup_paypal' => ['paypal' => ['assetType' => 'script', 'url' => 'https://example.test/default.js']],
            ],
            ['checkout_index_index'],
            $storefrontSettingsGet,
            $storefrontAssetsGet
        );

        $scripts = $assets->getPaymentMethodsScriptAssets();

        $this->assertSame('https://example.test/default.js', $scripts['rvvup_paypal']['paypal']['url']);
        $this->assertFalse($assets->shouldCreateCheckout());
    }

    public function testItNeverUsesTheTimeBoundedLookupsOnACheckoutPageThatIsNotConfigured(): void
    {
        $storefrontSettingsGet = $this->createMock(PaymentMethodsSettingsGetInterface::class);
        $storefrontSettingsGet->expects($this->never())->method('execute');

        $storefrontAssetsGet = $this->createMock(PaymentMethodsAssetsGetInterface::class);
        $storefrontAssetsGet->expects($this->never())->method('execute');

        $assets = $this->buildAssets(
            'acme_onepage_checkout_index',
            ['rvvup_paypal' => ['source' => 'default']],
            [
                'rvvup_paypal' => ['paypal' => ['assetType' => 'script', 'url' => 'https://example.test/default.js']],
            ],
            ['checkout_index_index'],
            $storefrontSettingsGet,
            $storefrontAssetsGet
        );

        $scripts = $assets->getPaymentMethodsScriptAssets();

        $this->assertSame('https://example.test/default.js', $scripts['rvvup_paypal']['paypal']['url']);
    }

    public function testItUsesTheTimeBoundedLookupsOnTheCartPageEvenThoughItsActionNameMentionsCheckout(): void
    {
        $assets = $this->buildAssets(
            self::CART_PAGE,
            [],
            [
                'rvvup_paypal' => ['paypal' => ['assetType' => 'script', 'url' => 'https://example.test/default.js']],
            ],
            ['checkout_index_index'],
            $this->createSettingsGet([]),
            $this->createAssetsGet([
                'rvvup_paypal' => [
                    'paypal' => ['assetType' => 'script', 'url' => 'https://example.test/storefront.js'],
                ],
            ])
        );

        $scripts = $assets->getPaymentMethodsScriptAssets();

        $this->assertSame('https://example.test/storefront.js', $scripts['rvvup_paypal']['paypal']['url']);
    }

    public function testItFallsBackToTheDefaultLookupsWhenNoTimeBoundedOnesAreWired(): void
    {
        $assets = $this->buildAssets(
            self::CATALOG_PRODUCT_PAGE,
            [],
            ['rvvup_paypal' => ['paypal' => ['assetType' => 'script', 'url' => 'https://example.test/default.js']]]
        );

        $scripts = $assets->getPaymentMethodsScriptAssets();

        $this->assertSame('https://example.test/default.js', $scripts['rvvup_paypal']['paypal']['url']);
    }

    private function createSettingsGet(array $settings): PaymentMethodsSettingsGetInterface
    {
        $mock = $this->createMock(PaymentMethodsSettingsGetInterface::class);
        $mock->method('execute')->willReturn($settings);

        return $mock;
    }

    private function createAssetsGet(array $assets): PaymentMethodsAssetsGetInterface
    {
        $mock = $this->createMock(PaymentMethodsAssetsGetInterface::class);
        $mock->method('execute')->willReturn($assets);

        return $mock;
    }

    private function captureCreatedCheckoutInput(string $fullActionName, array $settings): CheckoutCreateInput
    {
        $captured = null;

        $checkoutsMock = $this->createMock(Checkouts::class);
        $checkoutsMock->method('create')->willReturnCallback(
            function (CheckoutCreateInput $input) use (&$captured): Checkout {
                $captured = $input;

                return (new Checkout())->setId('checkout-id')->setToken('checkout-token');
            }
        );

        $clientMock = $this->createMock(RvvupClient::class);
        $clientMock->method('checkouts')->willReturn($checkoutsMock);

        $apiProviderMock = $this->createMock(ApiProvider::class);
        $apiProviderMock->method('getSdk')->willReturn($clientMock);

        $this->buildAssets($fullActionName, $settings, [], ['checkout_index_index'], null, null, $apiProviderMock)
            ->getRvvupParametersJsObject();

        $this->assertInstanceOf(CheckoutCreateInput::class, $captured);

        return $captured;
    }

    private function buildAssets(
        string $fullActionName,
        array $settings,
        array $methodAssets = [],
        array $checkoutPageFullActionNames = ['checkout_index_index'],
        ?PaymentMethodsSettingsGetInterface $storefrontSettingsGet = null,
        ?PaymentMethodsAssetsGetInterface $storefrontAssetsGet = null,
        ?ApiProvider $apiProvider = null
    ): Assets {
        $serializerMock = $this->createMock(SerializerInterface::class);
        $serializerMock->method('serialize')->willReturnCallback(static function ($data): string {
            return json_encode($data);
        });

        $configMock = $this->createMock(ConfigInterface::class);
        $configMock->method('isActive')->willReturn(true);

        $paymentMethodsAssetsGetMock = $this->createMock(PaymentMethodsAssetsGetInterface::class);
        $paymentMethodsAssetsGetMock->method('execute')->willReturn($methodAssets);

        $paymentMethodsSettingsGetMock = $this->createMock(PaymentMethodsSettingsGetInterface::class);
        $paymentMethodsSettingsGetMock->method('execute')->willReturn($settings);

        $currencyMock = $this->createMock(Currency::class);
        $currencyMock->method('getCode')->willReturn('GBP');

        $storeMock = $this->createMock(Store::class);
        $storeMock->method('getId')->willReturn(1);
        $storeMock->method('getCurrentCurrency')->willReturn($currencyMock);
        $storeMock->method('getBaseUrl')->willReturn('https://shop.test/');

        $storeManagerMock = $this->createMock(StoreManagerInterface::class);
        $storeManagerMock->method('getStore')->willReturn($storeMock);

        $loggerMock = $this->createMock(LoggerInterface::class);
        $apiProviderMock = $apiProvider ?? $this->createMock(ApiProvider::class);
        $rvvupConfigurationMock = $this->createMock(RvvupConfigurationInterface::class);

        $requestMock = $this->createMock(Http::class);
        $requestMock->method('getFullActionName')->willReturn($fullActionName);

        return new Assets(
            $serializerMock,
            $configMock,
            $paymentMethodsAssetsGetMock,
            $paymentMethodsSettingsGetMock,
            $storeManagerMock,
            $loggerMock,
            $apiProviderMock,
            $rvvupConfigurationMock,
            $requestMock,
            $checkoutPageFullActionNames,
            $storefrontSettingsGet,
            $storefrontAssetsGet
        );
    }
}
