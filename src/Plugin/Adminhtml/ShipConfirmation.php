<?php

declare(strict_types=1);

namespace Rvvup\Payments\Plugin\Adminhtml;

use Magento\Framework\Escaper;
use Magento\Framework\View\LayoutInterface;
use Magento\Sales\Block\Adminhtml\Order\View;
use Rvvup\Payments\Gateway\Method;

/**
 * Warns the merchant, using a confirmation on the order's Ship button, that the order's Rvvup payment was voided.
 * Shipping stays possible: the merchant can confirm and carry on.
 */
class ShipConfirmation
{
    private const SHIP_BUTTON_ID = 'order_ship';

    /** @var Escaper */
    private $escaper;

    /**
     * @param Escaper $escaper
     */
    public function __construct(Escaper $escaper)
    {
        $this->escaper = $escaper;
    }

    /**
     * @param View $subject
     * @param LayoutInterface $layout
     * @return null
     */
    public function beforeSetLayout(View $subject, LayoutInterface $layout)
    {
        $order = $subject->getOrder();
        $payment = $order ? $order->getPayment() : null;
        if (!$payment
            || strpos((string)$payment->getMethod(), Method::PAYMENT_TITLE_PREFIX) !== 0
            || !$payment->getAdditionalInformation(Method::PAYMENT_VOIDED)
            || !$order->canShip()
        ) {
            return null;
        }

        $message = __(
            'The payment for this order was voided, so no funds will be collected for it. '
            . 'Do you want to ship it anyway?'
        );

        $subject->updateButton(
            self::SHIP_BUTTON_ID,
            'onclick',
            sprintf(
                "confirmSetLocation('%s', '%s')",
                $this->escaper->escapeJs((string)$message),
                $this->escaper->escapeJs($subject->getShipUrl())
            )
        );

        return null;
    }
}
