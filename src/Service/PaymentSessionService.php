<?php

namespace Rvvup\Payments\Service;

use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlFactory;
use Magento\Framework\UrlInterface;
use Magento\Framework\Validator\Exception;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Api\Data\CartItemInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote\Payment;
use Rvvup\Api\Model\AddressInput;
use Rvvup\Api\Model\CustomerInput;
use Rvvup\Api\Model\ItemInput;
use Rvvup\Api\Model\ItemRestriction;
use Rvvup\Api\Model\MoneyInput;
use Rvvup\Api\Model\PaymentSessionCreateInput;
use Rvvup\Api\Model\PaymentType;
use Rvvup\Payments\Model\Payment\RestPaymentMethodName;
use Rvvup\Payments\Model\Payment\SavedTokenDataBuilder;
use Rvvup\Payments\Model\Payment\VaultDataBuilder;
use Rvvup\ApiException;
use Rvvup\Payments\Controller\Redirect\In;
use Rvvup\Payments\Gateway\Method;
use Rvvup\Payments\Model\Data\PaymentSession;

class PaymentSessionService
{
    /**
     * @var QuotePreparationService
     */
    private $quotePreparationService;

    /**
     * @var Payment
     */
    private $paymentResource;

    /** @var ApiProvider */
    private $apiProvider;

    /** @var UrlFactory */
    protected $urlFactory;

    /** @var TaxRateCalculator */
    private $taxRateCalculator;

    /** @var VaultDataBuilder */
    private $vaultDataBuilder;

    /** @var SavedTokenDataBuilder */
    private $savedTokenDataBuilder;

    /** @var RestPaymentMethodName */
    private $restPaymentMethodName;

    /**
     * @param QuotePreparationService $quotePreparationService
     * @param Payment $paymentResource
     * @param ApiProvider $apiProvider
     * @param UrlFactory $urlFactory
     * @param TaxRateCalculator $taxRateCalculator
     * @param VaultDataBuilder $vaultDataBuilder
     * @param SavedTokenDataBuilder $savedTokenDataBuilder
     * @param RestPaymentMethodName $restPaymentMethodName
     */
    public function __construct(
        QuotePreparationService     $quotePreparationService,
        Payment                     $paymentResource,
        ApiProvider $apiProvider,
        UrlFactory $urlFactory,
        TaxRateCalculator $taxRateCalculator,
        VaultDataBuilder $vaultDataBuilder,
        SavedTokenDataBuilder $savedTokenDataBuilder,
        RestPaymentMethodName $restPaymentMethodName
    ) {
        $this->quotePreparationService = $quotePreparationService;
        $this->paymentResource = $paymentResource;
        $this->apiProvider = $apiProvider;
        $this->urlFactory = $urlFactory;
        $this->taxRateCalculator = $taxRateCalculator;
        $this->vaultDataBuilder = $vaultDataBuilder;
        $this->savedTokenDataBuilder = $savedTokenDataBuilder;
        $this->restPaymentMethodName = $restPaymentMethodName;
    }

    /**
     * @param Quote $quote
     * @param string $checkoutId
     * @param string $paymentType
     * @return PaymentSession
     * @throws AlreadyExistsException
     * @throws Exception
     * @throws LocalizedException
     * @throws ApiException
     */
    public function create(
        Quote $quote,
        string $checkoutId,
        string $paymentType = PaymentType::STANDARD
    ): PaymentSession {
        $this->quotePreparationService->validate($quote);
        $quote = $this->quotePreparationService->prepare($quote);

        $storeId = (string)$quote->getStoreId();

        $paymentSessionInput = $this->buildPaymentSession($checkoutId, $quote, $paymentType);

        try {
            $result = $this->apiProvider->getSdk($storeId)
                ->paymentSessions()
                ->create($checkoutId, $paymentSessionInput);
        } catch (ApiException $e) {
            if ($paymentSessionInput->getSavedTokenId() !== null
                && $this->savedTokenDataBuilder->isTokenRejection($e)
            ) {
                // Missing, revoked and expired tokens all mean the same to the shopper.
                throw new LocalizedException($this->savedTokenDataBuilder->getUnusableMessage(), $e);
            }
            throw $e;
        }

        $payment = $quote->getPayment();
        $payment->setAdditionalInformation(Method::ORDER_ID, $result['id']);
        $payment->setAdditionalInformation(Method::PAYMENT_ID, $result['payments'][0]['id']);
        $payment->setAdditionalInformation(Method::TRANSACTION_ID, $result['id']);

        $this->paymentResource->save($payment);

        $paymentSession = new PaymentSession();
        $paymentSession->setPaymentSessionId($result["id"]);
        $url = $this->urlFactory->create();
        $url->setQueryParam(In::PARAM_RVVUP_ORDER_ID, $result["id"]);
        $paymentSession->setRedirectUrl($url->getUrl('rvvup/redirect/in'));
        return $paymentSession;
    }

    /**
     * @param float $amount
     * @param string $currency
     * @return MoneyInput
     */
    private function buildAmount(float $amount, string $currency): MoneyInput
    {
        return (new MoneyInput())
            ->setAmount(number_format($amount, 2, '.', ''))
            ->setCurrency($currency);
    }

    /**
     * @param Quote $quote
     * @return array
     */
    private function buildItems(Quote $quote): array
    {
        $items = $quote->getAllVisibleItems();
        $currency = $quote->getQuoteCurrencyCode();
        $returnItems = [];

        /** @var CartItemInterface $item */
        foreach ($items as $item) {
            $quantity = number_format($item->getQty(), 0, '.', '');
            $tax = $item->getPriceInclTax() - $item->getPrice();
            $itemData = new ItemInput();
            $itemData
                ->setSku($item->getSku())
                ->setName($item->getName())
                ->setPrice($this->buildAmount($item->getPrice(), $currency))
                ->setPriceWithTax($this->buildAmount($item->getPriceInclTax(), $currency))
                ->setQuantity($quantity)
                ->setTotal($this->buildAmount($item->getRowTotal(), $currency));

            if ($tax > 0) {
                $itemData->setTax($this->buildAmount($tax, $currency));
            }
            $product = $item->getProduct();

            if ($product !== null) {
                $taxRate = $this->taxRateCalculator->getItemTaxRate($quote, $product);
                if ($taxRate !== null) {
                    $itemData->setTaxRate($taxRate);
                }

                $itemData->setRestriction(
                    $product->getData('rvvup_restricted') ? ItemRestriction::RESTRICTED : ItemRestriction::ALLOWED
                );
            }

            $returnItems[] = $itemData;
        }

        return $returnItems;
    }

    /**
     * @param Quote $quote
     * @return array|null
     */
    private function buildCustomer(Quote $quote): ?CustomerInput
    {
        $billingAddress = $quote->getBillingAddress();

        if ($billingAddress->getFirstname() !== null || $billingAddress->getLastname() !== null) {
            $email = $billingAddress->getEmail() ?: $quote->getCustomerEmail();
            return (new CustomerInput())
                ->setGivenName($billingAddress->getFirstname())
                ->setSurname($billingAddress->getLastname())
                ->setPhoneNumber($billingAddress->getTelephone())
                ->setEmail($email);
        }
        return (new CustomerInput())
            ->setGivenName($quote->getCustomerFirstName())
            ->setSurname($quote->getCustomerLastName())
            ->setEmail($quote->getCustomerEmail());
    }

    /**
     * @param AddressInterface $address
     * @return AddressInput
     */
    private function buildAddress(AddressInterface $address): AddressInput
    {
        $line2 = $address->getStreetLine(2);
        $state = $address->getRegionCode();
        $company = $address->getCompany();

        $addressInput = new AddressInput();
        $addressInput
            ->setName($address->getName())
            ->setPhoneNumber($address->getTelephone())
            ->setLine1($address->getStreetLine(1))
            ->setCity($address->getCity())
            ->setPostcode($address->getPostcode())
            ->setCountryCode($address->getCountryId());

        if (!empty($company)) {
            $addressInput->setCompany($company);
        }
        if (!empty($line2)) {
            $addressInput->setCompany($line2);
        }
        if (!empty($state)) {
            $addressInput->setState($state);
        }
        return $addressInput;
    }

    /**
     * The Rvvup checkout captures a pay by bank payment itself, and only returns the shopper to the store once it has
     * succeeded, so the order is complete on return. The plugin captures the payments of the other methods.
     *
     * @param string $method
     * @return string
     */
    private function getAutomaticCaptureType(string $method): string
    {
        return $method === RestPaymentMethodName::PAY_BY_BANK ? 'AUTOMATIC_CHECKOUT' : 'AUTOMATIC_PLUGIN';
    }

    /**
     * Pay by bank leaves the store page for the bank and comes back through the Rvvup checkout, so its payment must
     * be of the CHECKOUT type for Rvvup to return the shopper to the checkout's success, pending and cancel URLs. A
     * STANDARD payment is returned to the order's own store URL, which a payment session does not have.
     *
     * @param string $method
     * @param string $paymentType
     * @return string
     */
    private function getPaymentType(string $method, string $paymentType): string
    {
        return $method === RestPaymentMethodName::PAY_BY_BANK ? PaymentType::CHECKOUT : $paymentType;
    }

    /**
     * @param string $checkoutId
     * @param Quote $quote
     * @param string $paymentType
     * @return PaymentSessionCreateInput
     */
    private function buildPaymentSession(
        string $checkoutId,
        Quote $quote,
        string $paymentType
    ): PaymentSessionCreateInput {
        $discountTotal = $quote->getBaseSubtotal() - $quote->getBaseSubtotalWithDiscount();
        $taxTotal = $quote->getTotals()['tax']->getValue();
        $taxTotal = is_float($taxTotal) ? $taxTotal : 0.0;
        $currency = $quote->getQuoteCurrencyCode();
        $payment = $quote->getPayment();
        $method = $this->restPaymentMethodName->fromCode((string) $quote->getPayment()->getMethod());
        $captureType = $payment->getMethodInstance()->getCaptureType();

        if ($captureType != 'MANUAL') {
            $captureType = $this->getAutomaticCaptureType($method);
        }
        $paymentSessionInput = new PaymentSessionCreateInput();
        $secureBaseUrl = $quote->getStore()->getBaseUrl(
            UrlInterface::URL_TYPE_WEB,
            true
        );
        $paymentSessionInput
            ->setSessionKey("$checkoutId." . $quote->getReservedOrderId())
            ->setExternalReference($quote->getReservedOrderId())
            ->setTotal($this->buildAmount($quote->getGrandTotal(), $currency))
            ->setItems($this->buildItems($quote))
            ->setCustomer($this->buildCustomer($quote))
            ->setBillingAddress($this->buildAddress($quote->getBillingAddress()))
            ->setRequiresShipping(!$quote->getIsVirtual())
            ->setPaymentMethod($method)
            ->setPaymentCaptureType($captureType)
            ->setPaymentType($this->getPaymentType($method, $paymentType))
            ->setMetadata([
                "domain" => $secureBaseUrl
            ]);

        if ($discountTotal > 0) {
            $paymentSessionInput->setDiscountTotal($this->buildAmount($discountTotal, $currency));
        }
        if ($taxTotal > 0) {
            $paymentSessionInput->setTaxTotal($this->buildAmount($taxTotal, $currency));
        }
        if ($paymentSessionInput->getRequiresShipping() === true) {
            $paymentSessionInput->setShippingAddress($this->buildAddress($quote->getShippingAddress()));
            $shippingAmount = (float)$quote->getShippingAddress()->getShippingAmount();
            $shippingDiscount = (float)$quote->getShippingAddress()->getShippingDiscountAmount();
            $netShipping = max(0.0, $shippingAmount - $shippingDiscount);
            if ($netShipping > 0) {
                $paymentSessionInput->setShippingTotal($this->buildAmount($netShipping, $currency));
            }
        }

        $customerId = (int) $quote->getCustomerId();

        if (!$this->savedTokenDataBuilder->build(
            $paymentSessionInput,
            $payment,
            $customerId,
            $checkoutId,
            (string) $quote->getReservedOrderId()
        )) {
            $this->vaultDataBuilder->build($paymentSessionInput, $payment, $customerId);
        }

        return $paymentSessionInput;
    }
}
