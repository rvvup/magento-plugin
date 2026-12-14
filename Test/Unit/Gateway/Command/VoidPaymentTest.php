<?php

declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Gateway\Command;

use Magento\Framework\Data\Collection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\InvoiceRepository;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Rvvup\Payments\Gateway\Command\VoidPayment;
use Rvvup\Payments\Gateway\Method;
use Rvvup\Payments\Model\SdkProxy;
use Rvvup\Payments\Service\Cache;

/**
 * @covers \Rvvup\Payments\Gateway\Command\VoidPayment
 */
class VoidPaymentTest extends TestCase
{
    /** @var SdkProxy|MockObject */
    private $sdkProxy;

    /** @var OrderRepositoryInterface|MockObject */
    private $orderRepository;

    /** @var InvoiceRepository|MockObject */
    private $invoiceRepository;

    /** @var LoggerInterface|MockObject */
    private $logger;

    /** @var VoidPayment */
    private $command;

    protected function setUp(): void
    {
        $this->sdkProxy = $this->createMock(SdkProxy::class);
        $this->sdkProxy->method('getOrder')->with('OR01')->willReturn(['payments' => [['id' => 'PA01']]]);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->invoiceRepository = $this->createMock(InvoiceRepository::class);

        $this->command = new VoidPayment(
            $this->sdkProxy,
            $this->invoiceRepository,
            $this->createMock(Cache::class),
            $this->orderRepository,
            $this->logger
        );
    }

    /**
     * @dataProvider rvvupMethodProvider
     */
    public function testVoidingAnUninvoicedOrderCancelsIt(string $method): void
    {
        $order = $this->anOrder(false, true);
        $this->sdkProxy->expects($this->once())->method('voidPayment')->with('OR01', 'PA01');
        $order->expects($this->once())->method('cancel');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->command->execute(['payment' => $this->aPaymentDataObject($method, $order)]);
    }

    public static function rvvupMethodProvider(): array
    {
        return [
            'card' => ['rvvup_CARD'],
            'payment link' => ['rvvup_payment-link'],
            'virtual terminal' => ['rvvup_virtual-terminal'],
        ];
    }

    public function testVoidingAnInvoicedOrderVoidsThePaymentButLeavesTheOrderForTheMerchant(): void
    {
        $order = $this->anOrder(true, true);
        $this->sdkProxy->expects($this->once())->method('voidPayment')->with('OR01', 'PA01');
        $order->expects($this->never())->method('cancel');
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(function ($comment): bool {
                $comment = (string)$comment;

                // An invoiced order can't be cancelled in Magento: the credit memo comes first and closes it.
                return strpos($comment, 'Create a credit memo to refund the order') !== false
                    && stripos($comment, 'Cancel the order') === false;
            }));
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->command->execute(['payment' => $this->aPaymentDataObject('rvvup_CARD', $order)]);

        $this->assertSame(Order::STATE_PROCESSING, $order->getState());
        $this->assertSame(Order::STATE_PROCESSING, $order->getStatus());
    }

    public function testVoidingAnInvoicedOrderStillClearsTheInvoiceTransactionId(): void
    {
        $invoice = $this->getMockBuilder(Invoice::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTransactionId', 'setTransactionId'])
            ->getMock();
        $invoice->method('getTransactionId')->willReturn('TX01');
        $invoice->expects($this->once())->method('setTransactionId')->with(null);
        $order = $this->anOrder(true, true, [$invoice]);
        $this->invoiceRepository->expects($this->once())->method('save')->with($invoice);

        $this->command->execute(['payment' => $this->aPaymentDataObject('rvvup_CARD', $order)]);
    }

    public function testAnUninvoicedOrderThatCannotBeCancelledIsLeftUnchanged(): void
    {
        $order = $this->anOrder(false, false);
        $this->sdkProxy->expects($this->once())->method('voidPayment')->with('OR01', 'PA01');
        $order->expects($this->never())->method('cancel');
        $this->orderRepository->expects($this->never())->method('save');

        $this->command->execute(['payment' => $this->aPaymentDataObject('rvvup_CARD', $order)]);
    }

    public function testAFailedOrderCancelDoesNotFailTheVoidAndLeavesANote(): void
    {
        $order = $this->anOrder(false, true);
        $order->method('cancel')->willThrowException(new LocalizedException(__('boom')));
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(function ($comment): bool {
                return strpos((string)$comment, 'could not be cancelled automatically') !== false;
            }));
        $this->logger->expects($this->once())->method('error')->with('boom');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->command->execute(['payment' => $this->aPaymentDataObject('rvvup_CARD', $order)]);
    }

    /**
     * @dataProvider invoicedProvider
     */
    public function testAVoidedPaymentIsMarkedSoTheMerchantCanBeWarnedBeforeShipping(bool $hasInvoices): void
    {
        $order = $this->anOrder($hasInvoices, true);
        $paymentDataObject = $this->aPaymentDataObject('rvvup_CARD', $order);
        $paymentDataObject->getPayment()->expects($this->once())
            ->method('setAdditionalInformation')
            ->with(Method::PAYMENT_VOIDED, true);

        $this->command->execute(['payment' => $paymentDataObject]);
    }

    public static function invoicedProvider(): array
    {
        return [
            'captured' => [true],
            'not captured' => [false],
        ];
    }

    public function testAFailedZopaVoidDoesNotMarkThePaymentAsVoided(): void
    {
        $order = $this->anOrder(true, true);
        $this->sdkProxy->method('voidPayment')->willThrowException(new \Exception('zopa down'));
        $paymentDataObject = $this->aPaymentDataObject('rvvup_CARD', $order);
        $paymentDataObject->getPayment()->expects($this->never())->method('setAdditionalInformation');
        $this->expectException(LocalizedException::class);

        $this->command->execute(['payment' => $paymentDataObject]);
    }

    public function testAFailedZopaVoidDoesNotTouchTheOrder(): void
    {
        $order = $this->anOrder(false, true);
        $this->sdkProxy->method('voidPayment')->willThrowException(new \Exception('zopa down'));
        $order->expects($this->never())->method('cancel');
        $this->orderRepository->expects($this->never())->method('save');
        $this->expectException(LocalizedException::class);

        $this->command->execute(['payment' => $this->aPaymentDataObject('rvvup_CARD', $order)]);
    }

    /**
     * @param bool $hasInvoices
     * @param bool $canCancel
     * @param array $invoices
     * @return Order|MockObject
     */
    private function anOrder(bool $hasInvoices, bool $canCancel, array $invoices = []): MockObject
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('getItems')->willReturn($invoices);

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getInvoiceCollection', 'hasInvoices', 'canCancel', 'cancel', 'addCommentToStatusHistory'])
            ->getMock();
        $order->method('getInvoiceCollection')->willReturn($collection);
        $order->method('hasInvoices')->willReturn($hasInvoices);
        $order->method('canCancel')->willReturn($canCancel);
        $order->setState(Order::STATE_PROCESSING)->setStatus(Order::STATE_PROCESSING);

        return $order;
    }

    /**
     * @param string $method
     * @param Order $order
     * @return PaymentDataObjectInterface|MockObject
     */
    private function aPaymentDataObject(string $method, Order $order): MockObject
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getAdditionalInformation')->with(Method::ORDER_ID)->willReturn('OR01');

        $paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDataObject->method('getPayment')->willReturn($payment);

        return $paymentDataObject;
    }
}
