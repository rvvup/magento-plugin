<?php
declare(strict_types=1);

namespace Rvvup\Payments\Gateway\Command;

use Exception;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\InvoiceRepository;
use Magento\Sales\Model\Order\Payment;
use Psr\Log\LoggerInterface;
use Rvvup\Payments\Gateway\Method;
use Rvvup\Payments\Model\SdkProxy;
use Rvvup\Payments\Service\Cache;

class VoidPayment implements CommandInterface
{
    /** @var SdkProxy */
    private $sdkProxy;

    /** @var InvoiceRepository */
    private $invoiceRepository;

    /**
     * @var LoggerInterface|RvvupLog
     */
    private $logger;

    /** @var Cache */
    private $cache;

    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /**
     * @param SdkProxy $sdkProxy
     * @param InvoiceRepository $invoiceRepository
     * @param Cache $cache
     * @param OrderRepositoryInterface $orderRepository
     * @param LoggerInterface $logger
     */
    public function __construct(
        SdkProxy $sdkProxy,
        InvoiceRepository $invoiceRepository,
        Cache $cache,
        OrderRepositoryInterface $orderRepository,
        LoggerInterface $logger
    ) {
        $this->sdkProxy = $sdkProxy;
        $this->invoiceRepository = $invoiceRepository;
        $this->cache = $cache;
        $this->orderRepository = $orderRepository;
        $this->logger = $logger;
    }

    /**
     * @param array $commandSubject
     * @return void
     * @throws LocalizedException
     */
    public function execute(array $commandSubject)
    {
        try {
            $payment = $commandSubject['payment']->getPayment();
            $order = $payment->getOrder();

            list($rvvupOrderId, $paymentId) = $this->getRvvupData($payment);
            if ($paymentId) {
                $this->sdkProxy->voidPayment($rvvupOrderId, $paymentId);
                $payment->setAdditionalInformation(Method::PAYMENT_VOIDED, true);
            }

            $orderState = $order->getState();
            if ($rvvupOrderId && $orderState) {
                $this->cache->clear($rvvupOrderId, $orderState);
            }

            if (strpos((string)$payment->getMethod(), Method::PAYMENT_TITLE_PREFIX) === 0) {
                $this->closeOrderAfterVoid($order);
            }

            $this->disableOnlineRefunds($order);
        } catch (Exception $e) {
            $this->logger->error($e->getMessage());
            throw new LocalizedException(__('Something went wrong when trying to void a Rvvup payment'));
        }
    }

    /**
     * An order with no invoice has not been captured, so nothing is left to reconcile and it is cancelled.
     * An invoiced order has been captured: the payment is voided but refunding the order with a credit memo
     * is left to the merchant (Magento can't cancel an invoiced order), so only a note is added.
     *
     * @param Order $order
     * @return void
     */
    private function closeOrderAfterVoid(Order $order): void
    {
        if ($order->hasInvoices()) {
            $order->addCommentToStatusHistory(
                __(
                    'The payment was voided but the order had already been captured, so it has not been cancelled '
                    . 'or refunded in Magento. Create a credit memo to refund the order; it closes once it is '
                    . 'fully refunded.'
                )
            );
            $this->orderRepository->save($order);
            return;
        }

        if (!$order->canCancel()) {
            return;
        }

        try {
            $order->cancel();
        } catch (Exception $e) {
            // The payment is already voided at Rvvup, so don't fail the void: leave a note for the merchant instead.
            $this->logger->error($e->getMessage());
            $order->addCommentToStatusHistory(
                __('The payment was voided but the order could not be cancelled automatically. Cancel it manually.')
            );
        }
        $this->orderRepository->save($order);
    }

    /**
     * @param Payment $payment
     * @return array
     */
    private function getRvvupData(Payment $payment)
    {
        $rvvupOrderId = $payment->getAdditionalInformation(Method::ORDER_ID);
        if ($rvvupOrderId) {
            $rvvupOrder = $this->sdkProxy->getOrder($rvvupOrderId);
        }
        $paymentId = $rvvupOrder['payments'][0]['id'] ?? null;
        return [$rvvupOrderId, $paymentId];
    }

    /**
     * @param OrderInterface $order
     * @return void
     */
    private function disableOnlineRefunds(OrderInterface $order)
    {
        foreach ($order->getInvoiceCollection()->getItems() as $invoice) {
            if ($invoice->getTransactionId()) {
                $invoice->setTransactionId(null);
                $this->invoiceRepository->save($invoice);
            }
        }
    }
}
