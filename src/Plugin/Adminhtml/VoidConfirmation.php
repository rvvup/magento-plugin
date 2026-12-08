<?php

declare(strict_types=1);

namespace Rvvup\Payments\Plugin\Adminhtml;

use Magento\Framework\Escaper;
use Magento\Framework\View\LayoutInterface;
use Magento\Sales\Block\Adminhtml\Order\View;
use Rvvup\Payments\Gateway\Method;

/**
 * Warns the merchant what voiding a Rvvup payment does to the order, using the confirmation on the order's Void button.
 */
class VoidConfirmation
{
    private const VOID_BUTTON_ID = 'void_payment';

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
        if (!$payment || strpos((string)$payment->getMethod(), Method::PAYMENT_TITLE_PREFIX) !== 0) {
            return null;
        }

        if ($order->hasInvoices()) {
            $message = __(
                'This order has already been captured. Voiding the payment will not cancel the order or '
                . 'refund it in Magento: you will need to cancel the order and create a credit memo yourself. '
                . 'Do you want to void the payment?'
            );
        } elseif ($order->canCancel()) {
            $message = __(
                'This payment has not been captured. Voiding the payment will also cancel the order. '
                . 'Do you want to void the payment?'
            );
        } else {
            return null;
        }

        $subject->updateButton(
            self::VOID_BUTTON_ID,
            'onclick',
            sprintf(
                "confirmSetLocation('%s', '%s')",
                $this->escaper->escapeJs((string)$message),
                $this->escaper->escapeJs($subject->getVoidPaymentUrl())
            )
        );

        return null;
    }
}
