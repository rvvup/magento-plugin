<?php declare(strict_types=1);

namespace Rvvup\Payments\Model\Payment;

use Rvvup\Payments\Gateway\Method;

/**
 * The names the REST API and the browser SDK use for a payment method, which differ from the names the
 * GraphQL API (and so the Magento payment method codes, e.g. rvvup_YAPILY) use for pay by bank.
 */
class RestPaymentMethodName
{
    /**
     * Pay by bank is named YAPILY by GraphQL (and by this plugin's payment method code).
     */
    public const PAY_BY_BANK_GATEWAY_NAME = 'YAPILY';

    /**
     * Pay by bank is named PAY_BY_BANK by the REST API and the browser SDK.
     */
    public const PAY_BY_BANK = 'PAY_BY_BANK';

    /**
     * Get the REST API / browser SDK name for a Magento payment method code (e.g. rvvup_YAPILY) or a GraphQL
     * method name (e.g. YAPILY).
     *
     * @param string $methodCodeOrName
     * @return string
     */
    public static function fromCode(string $methodCodeOrName): string
    {
        $name = str_replace(Method::PAYMENT_TITLE_PREFIX, '', $methodCodeOrName);

        if (strtoupper($name) === self::PAY_BY_BANK_GATEWAY_NAME) {
            return self::PAY_BY_BANK;
        }

        return $name;
    }
}
