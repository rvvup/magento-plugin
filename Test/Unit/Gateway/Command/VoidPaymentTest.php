<?php

declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Gateway\Command;

use Magento\Framework\Data\Collection;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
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

    /** @var VoidPayment */
    private $command;

    protected function setUp(): void
    {
        $this->sdkProxy = $this->createMock(SdkProxy::class);
        $this->sdkProxy->method('getOrder')->with('OR01')->willReturn(['payments' => [['id' => 'PA01']]]);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);

        $config = $this->createMock(OrderConfig::class);
        $config->method('getStateDefaultStatus')->willReturnMap([
            [Order::STATE_PROCESSING, Order::STATE_PROCESSING],
            [Order::STATE_CANCELED, Order::STATE_CANCELED],
        ]);

        $this->command = new VoidPayment(
            $this->sdkProxy,
            $this->createMock(InvoiceRepository::class),
            $this->createMock(Cache::class),
            [Order::STATE_COMPLETE, Order::STATE_PROCESSING],
            $this->orderRepository,
            $config,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testVoidingAnRvvupCardPaymentCancelsTheOrder(): void
    {
        $order = $this->anOrder(Order::STATE_PROCESSING);
        $this->sdkProxy->expects($this->once())->method('voidPayment')->with('OR01', 'PA01');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->command->execute(['payment' => $this->aPaymentDataObject('rvvup_CARD', $order)]);

        $this->assertSame(Order::STATE_CANCELED, $order->getState());
        $this->assertSame(Order::STATE_CANCELED, $order->getStatus());
    }

    /**
     * @dataProvider sharedCommandMethodProvider
     */
    public function testVoidingOtherRvvupMethodsThatShareTheCommandCancelsTheOrder(string $method): void
    {
        $order = $this->anOrder(Order::STATE_COMPLETE);
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->command->execute(['payment' => $this->aPaymentDataObject($method, $order)]);

        $this->assertSame(Order::STATE_CANCELED, $order->getState());
        $this->assertSame(Order::STATE_CANCELED, $order->getStatus());
    }

    public static function sharedCommandMethodProvider(): array
    {
        return [
            'payment link' => ['rvvup_payment-link'],
            'virtual terminal' => ['rvvup_virtual-terminal'],
        ];
    }

    public function testVoidingAnOrderWhoseStatusIsNotCancellableLeavesItUnchanged(): void
    {
        $order = $this->anOrder(Order::STATE_CLOSED);
        $this->sdkProxy->expects($this->once())->method('voidPayment')->with('OR01', 'PA01');
        $this->orderRepository->expects($this->never())->method('save');

        $this->command->execute(['payment' => $this->aPaymentDataObject('rvvup_CARD', $order)]);

        $this->assertSame(Order::STATE_CLOSED, $order->getState());
        $this->assertSame(Order::STATE_CLOSED, $order->getStatus());
    }

    /**
     * @param string $state
     * @return Order|MockObject
     */
    private function anOrder(string $state): MockObject
    {
        $invoices = $this->createMock(Collection::class);
        $invoices->method('getItems')->willReturn([]);

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getInvoiceCollection'])
            ->getMock();
        $order->method('getInvoiceCollection')->willReturn($invoices);
        $order->setState($state)->setStatus($state);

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
