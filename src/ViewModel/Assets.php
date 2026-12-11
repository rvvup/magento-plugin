<?php

declare(strict_types=1);

namespace Rvvup\Payments\ViewModel;

use Exception;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Rvvup\Api\Model\ApplicationSource;
use Rvvup\Api\Model\Checkout;
use Rvvup\Api\Model\CheckoutCreateInput;
use Rvvup\Payments\Api\PaymentMethodsAssetsGetInterface;
use Rvvup\Payments\Api\PaymentMethodsSettingsGetInterface;
use Rvvup\Payments\Controller\Redirect\In;
use Rvvup\Payments\Gateway\Method;
use Rvvup\Payments\Model\Config\RvvupConfigurationInterface;
use Rvvup\Payments\Model\ConfigInterface;
use Rvvup\Payments\Service\ApiProvider;

class Assets implements ArgumentInterface
{
    private const CHECKOUT_PAGE_FULL_ACTION_NAME = 'checkout_index_index';

    private const CARD_METHOD_KEY = 'rvvup_card';

    /**
     * Pay by bank is named YAPILY by the GraphQL API, which the plugin's payment method settings are keyed by.
     */
    private const PAY_BY_BANK_METHOD_KEY = 'rvvup_yapily';

    /**
     * @var \Magento\Framework\Serialize\SerializerInterface
     */
    private $serializer;

    /**
     * @var \Rvvup\Payments\Model\ConfigInterface
     */
    private $config;

    /**
     * @var \Rvvup\Payments\Api\PaymentMethodsAssetsGetInterface
     */
    private $paymentMethodsAssetsGet;

    /**
     * @var \Rvvup\Payments\Api\PaymentMethodsSettingsGetInterface
     */
    private $paymentMethodsSettingsGet;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    private $storeManager;

    /**
     * Set via di.xml
     *
     * @var \Psr\Log\LoggerInterface|RvvupLog
     */
    private $logger;

    /**
     * @var \Magento\Store\Api\Data\StoreInterface|null
     */
    private $store;

    /**
     * @var string|null
     */
    private $storeCurrency;

    /**
     * @var array|null
     */
    private $settings;

    /**
     * @var ApiProvider
     */
    private $apiProvider;

    /**
     * @var RvvupConfigurationInterface
     */
    private $rvvupConfiguration;

    /**
     * @var bool|null
     */
    private $shouldCreateCheckout = null;

    /**
     * @var \Magento\Framework\App\Request\Http
     */
    private $request;

    /**
     * @var array|string[]
     */
    private $checkoutPageFullActionNames;

    /**
     * Same lookups as the default ones, but time bounded. Used on every page except checkout, where the settings and
     * scripts are required, so a slow API must be waited for.
     *
     * @var \Rvvup\Payments\Api\PaymentMethodsSettingsGetInterface|null
     */
    private $storefrontPaymentMethodsSettingsGet;

    /**
     * @var \Rvvup\Payments\Api\PaymentMethodsAssetsGetInterface|null
     */
    private $storefrontPaymentMethodsAssetsGet;

    /**
     * @param SerializerInterface $serializer
     * @param ConfigInterface $config
     * @param PaymentMethodsAssetsGetInterface $paymentMethodsAssetsGet
     * @param PaymentMethodsSettingsGetInterface $paymentMethodsSettingsGet
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface|RvvupLog $logger
     * @param ApiProvider $apiProvider
     * @param RvvupConfigurationInterface $rvvupConfiguration
     * @param Http $request
     * @param array|string[] $checkoutPageFullActionNames
     * @param PaymentMethodsSettingsGetInterface|null $storefrontPaymentMethodsSettingsGet
     * @param PaymentMethodsAssetsGetInterface|null $storefrontPaymentMethodsAssetsGet
     */
    public function __construct(
        SerializerInterface $serializer,
        ConfigInterface $config,
        PaymentMethodsAssetsGetInterface $paymentMethodsAssetsGet,
        PaymentMethodsSettingsGetInterface $paymentMethodsSettingsGet,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger,
        ApiProvider $apiProvider,
        RvvupConfigurationInterface $rvvupConfiguration,
        Http $request,
        array $checkoutPageFullActionNames = [self::CHECKOUT_PAGE_FULL_ACTION_NAME],
        ?PaymentMethodsSettingsGetInterface $storefrontPaymentMethodsSettingsGet = null,
        ?PaymentMethodsAssetsGetInterface $storefrontPaymentMethodsAssetsGet = null
    ) {
        $this->storefrontPaymentMethodsSettingsGet = $storefrontPaymentMethodsSettingsGet;
        $this->storefrontPaymentMethodsAssetsGet = $storefrontPaymentMethodsAssetsGet;
        $this->serializer = $serializer;
        $this->config = $config;
        $this->paymentMethodsAssetsGet = $paymentMethodsAssetsGet;
        $this->paymentMethodsSettingsGet = $paymentMethodsSettingsGet;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
        $this->apiProvider = $apiProvider;
        $this->rvvupConfiguration = $rvvupConfiguration;
        $this->request = $request;
        $this->checkoutPageFullActionNames = $checkoutPageFullActionNames;
    }

    /**
     * Get the script assets for the requested payment methods (all if none requested) for the current store currency.
     *
     * @param array|string[] $methodCodes
     * @return array
     */
    public function getPaymentMethodsScriptAssets(array $methodCodes = []): array
    {
        $scripts = [];

        // If module not active, return empty array.
        if (!$this->config->isActive()) {
            return $scripts;
        }

        foreach ($this->getPaymentMethodsAssets($methodCodes) as $paymentMethod => $paymentMethodsAssets) {
            if ($this->isCardScriptThatMustNotLoadInThePage($paymentMethod)) {
                continue;
            }

            $scripts[$paymentMethod] = [];

            foreach ($paymentMethodsAssets as $key => $asset) {
                if (!isset($asset['assetType']) || mb_strtolower($asset['assetType']) !== 'script') {
                    continue;
                }

                $scripts[$paymentMethod][$key] = $asset;
            }
        }

        return $scripts;
    }

    /**
     * @return string|null
     */
    public function getPublishableKey(): ?string
    {
        return $this->rvvupConfiguration->getMerchantId((string)$this->getStore()->getId());
    }

    /**
     * @return string|null
     */
    public function getCoreSdkUrl(): ?string
    {
        return $this->rvvupConfiguration->getJsSdkUrl((string)$this->getStore()->getId());
    }

    /**
     * Should we create a new checkout object, this is only currently needed for any flows that support the JS SDK flow.
     * @return bool
     */
    public function shouldCreateCheckout(): bool
    {
        if ($this->shouldCreateCheckout === null) {
            $applePayFlow = $this->getPaymentMethodsSettings()["rvvup_apple_pay"]["applePayFlow"] ?? 'HOSTED';

            $applePayExpressCheckoutEnabled =
                $this->getPaymentMethodsSettings()["rvvup_apple_pay"]["checkout"]["express"]["enabled"] ?? false;

            $this->shouldCreateCheckout = ($applePayFlow == 'INLINE')
                || $applePayExpressCheckoutEnabled
                || $this->isCardInlineFlowOnCheckoutPage()
                || $this->isPayByBankAvailableOnCheckoutPage();
        }
        return $this->shouldCreateCheckout;
    }

    /**
     * The card scripts (TrustPayments for hosted, Basis Theory for inline) are UMD bundles that
     * break RequireJS when loaded as plain script tags. The hosted flow runs them inside the
     * Rvvup iframe and the inline flow loads them through the JS SDK, so the page never needs them.
     *
     * @param string $paymentMethod
     * @return bool
     */
    private function isCardScriptThatMustNotLoadInThePage(string $paymentMethod): bool
    {
        return $paymentMethod === self::CARD_METHOD_KEY;
    }

    /**
     * Whether the card method is available with an inline flow and the current page is the checkout page.
     *
     * @return bool
     */
    private function isCardInlineFlowOnCheckoutPage(): bool
    {
        if (!in_array($this->request->getFullActionName(), $this->checkoutPageFullActionNames, true)) {
            return false;
        }

        $settings = $this->getPaymentMethodsSettings();

        if (!isset($settings[self::CARD_METHOD_KEY])) {
            return false;
        }

        return ($settings[self::CARD_METHOD_KEY]['flow'] ?? 'HOSTED') === 'INLINE';
    }

    /**
     * Whether pay by bank is available and the current page is the checkout page. Pay by bank is always driven by
     * the JS SDK, so it needs the checkout to create its payment method from.
     *
     * @return bool
     */
    private function isPayByBankAvailableOnCheckoutPage(): bool
    {
        if (!in_array($this->request->getFullActionName(), $this->checkoutPageFullActionNames, true)) {
            return false;
        }

        return isset($this->getPaymentMethodsSettings()[self::PAY_BY_BANK_METHOD_KEY]);
    }

    /**
     * Where Rvvup sends the shopper back to when a payment leaves the store page (e.g. a bank app on mobile), or
     * when it is cancelled inside the pay by bank overlay. The success and pending URLs complete the order, the
     * cancel one sends the shopper back to the checkout.
     *
     * @return array{success: string, pending: string, cancel: string}
     */
    private function getCheckoutRedirectUrls(): array
    {
        $returnUrl = rtrim($this->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB, true), '/')
            . '/rvvup/redirect/in';

        return [
            'success' => $returnUrl,
            'pending' => $returnUrl,
            'cancel' => $returnUrl . '?' . In::PARAM_PAYMENT_STATUS . '=' . Method::STATUS_CANCELLED,
        ];
    }

    /**
     * Get the serialized Rvvup Parameters object.
     *
     * @return string
     */
    public function getRvvupParametersJsObject(): string
    {
        $rvvupParameters = ['settings' => []];

        foreach ($this->getPaymentMethodsSettings() as $key => $methodSettings) {
            if (isset($methodSettings['assets'])) {
                unset($methodSettings['assets']);
            }

            $rvvupParameters['settings'][str_replace(Method::PAYMENT_TITLE_PREFIX, '', $key)] = $methodSettings;
        }

        if ($this->shouldCreateCheckout()) {
            try {

                $storeId = (string)$this->getStore()->getId();
                $checkoutInput = (new CheckoutCreateInput())->setSource(ApplicationSource::MAGENTO_CHECKOUT);
                if ($this->isPayByBankAvailableOnCheckoutPage()) {
                    // Only set for pay by bank, the other SDK methods complete on the page and redirect themselves.
                    try {
                        $redirectUrls = $this->getCheckoutRedirectUrls();
                        $checkoutInput
                            ->setSuccessUrl($redirectUrls['success'])
                            ->setPendingUrl($redirectUrls['pending'])
                            ->setCancelUrl($redirectUrls['cancel']);
                    } catch (Exception $e) {
                        $this->logger->error('Ignoring error setting the checkout redirect URLs: ' . $e->getMessage());
                    }
                }
                try {
                    $checkoutInput->setMetadata([
                        "domain" => $this->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB, true)
                    ]);
                } catch (Exception $e) {
                    $this->logger->error('Ignoring error getting base url: ' . $e->getMessage());
                }

                $result = $this->apiProvider->getSdk($storeId)->checkouts()->create($checkoutInput, null);
                $checkoutResult = $this->getCheckout($result);
                if ($checkoutResult) {
                    $rvvupParameters['checkout'] = $checkoutResult;
                }
            } catch (Exception $e) {
                $this->logger->error('Ignoring error creating checkout: ' . $e->getMessage());
            }
        }
        return $this->serializer->serialize($rvvupParameters);
    }

    /**
     * Get the generated ID for a script element by its method and index key.
     *
     * @param string $method
     * @param string $index
     * @return string
     */
    public function getScriptElementId(string $method, string $index): string
    {
        return $method . '_script_' . $index;
    }

    /**
     * Get the URL param of the script element if set & string, otherwise empty string.
     *
     * @param array $scriptData
     * @return string
     */
    public function getScriptElementSrc(array $scriptData): string
    {
        return isset($scriptData['url']) && is_string($scriptData['url']) ? $scriptData['url'] : '';
    }

    /**
     * @param array $scriptData
     * @return array
     */
    public function getScriptDataAttributes(array $scriptData): array
    {
        return empty($scriptData['attributes']) || !is_array($scriptData['attributes'])
            ? []
            : $scriptData['attributes'];
    }

    /**
     * Get the settings of all payment methods if available.
     *
     * @return array
     */
    private function getPaymentMethodsSettings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        // return empty array if we cannot get the store currency.
        if ($this->getStoreCurrency() === null) {
            return [];
        }

        $this->settings = $this->getSettingsLookup()->execute('0', $this->getStoreCurrency());

        return $this->settings;
    }

    /**
     * The time bounded settings lookup on every page except a checkout page, where the settings are required, so a
     * slow API must be waited for. Also the default one when no time bounded lookup is wired.
     *
     * @return PaymentMethodsSettingsGetInterface
     */
    private function getSettingsLookup(): PaymentMethodsSettingsGetInterface
    {
        if ($this->storefrontPaymentMethodsSettingsGet !== null && !$this->isCheckoutPage()) {
            return $this->storefrontPaymentMethodsSettingsGet;
        }

        return $this->paymentMethodsSettingsGet;
    }

    /**
     * The time bounded assets lookup on every page except a checkout page, where the scripts are required, so a
     * slow API must be waited for. Also the default one when no time bounded lookup is wired.
     *
     * @return PaymentMethodsAssetsGetInterface
     */
    private function getAssetsLookup(): PaymentMethodsAssetsGetInterface
    {
        if ($this->storefrontPaymentMethodsAssetsGet !== null && !$this->isCheckoutPage()) {
            return $this->storefrontPaymentMethodsAssetsGet;
        }

        return $this->paymentMethodsAssetsGet;
    }

    /**
     * Whether the current page is a checkout page.
     *
     * Besides the configured checkout pages, any other page whose action name mentions "checkout" counts (third party
     * checkouts such as Hyvä or other one step checkouts), except the cart, so an unknown checkout is never time
     * bounded by mistake.
     *
     * @return bool
     */
    private function isCheckoutPage(): bool
    {
        $fullActionName = (string) $this->request->getFullActionName();

        if (in_array($fullActionName, $this->checkoutPageFullActionNames, true)) {
            return true;
        }

        return stripos($fullActionName, 'checkout') !== false && strpos($fullActionName, 'checkout_cart_') !== 0;
    }

    /**
     * Get the assets of the requested (or all if none requested) payment methods if available.
     *
     * @param array|string[] $methodCodes
     * @return array
     */
    private function getPaymentMethodsAssets(array $methodCodes = []): array
    {
        // return empty array if we cannot get the store currency.
        if ($this->getStoreCurrency() === null) {
            return [];
        }

        return $this->getAssetsLookup()->execute('0', $this->getStoreCurrency(), $methodCodes);
    }

    /**
     * @return string
     */
    private function getStoreCurrency(): ?string
    {
        if ($this->storeCurrency !== null) {
            return $this->storeCurrency;
        }

        try {
            $store = $this->getStore();

            if ($store === null) {
                return $this->storeCurrency;
            }

            $this->storeCurrency = $store->getCurrentCurrency()->getCode();
        } catch (Exception $ex) {
            // Just log error.
            $this->logger->error(
                'Exception thrown when fetching current store\'s currency with message: ' . $ex->getMessage()
            );
        }

        return $this->storeCurrency;
    }

    /**
     * @return \Magento\Store\Api\Data\StoreInterface|null
     */
    private function getStore(): ?StoreInterface
    {
        if ($this->store !== null) {
            return $this->store;
        }

        try {
            $this->store = $this->storeManager->getStore();
        } catch (Exception $ex) {
            // Just log error.
            $this->logger->error('Exception thrown when fetching current store with message: ' . $ex->getMessage());
        }

        return $this->store;
    }

    /**
     * @param Checkout $checkoutResult
     * @return array|null
     */
    private function getCheckout(Checkout $checkoutResult): ?array
    {
        if (!$checkoutResult->getId() || !$checkoutResult->getToken()) {
            return null;
        }

        return ["token" => $checkoutResult->getToken(), "id" => $checkoutResult->getId()];
    }
}
