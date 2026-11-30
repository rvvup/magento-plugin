<?php

declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Plugin\Cancel;

use Magento\Framework\DataObject;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\Order\Payment as OrderPayment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Rvvup\Payments\Plugin\Cancel\Payment;

/**
 * @covers \Rvvup\Payments\Plugin\Cancel\Payment
 */
class PaymentTest extends TestCase
{
    /** @var OrderRepositoryInterface|MockObject */
    private $orderRepository;

    /** @var Payment */
    private $plugin;

    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->plugin = new Payment($this->orderRepository);
    }

    public function testVoidingAnRvvupCardOrderCancelsTheOrderStateAndStatus(): void
    {
        $order = $this->aProcessingOrder();
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $result = $this->plugin->afterVoid($this->aPayment('rvvup_CARD', $order), 'result', new DataObject());

        $this->assertSame('result', $result);
        $this->assertSame(Order::STATE_CANCELED, $order->getState());
        $this->assertSame(Order::STATE_CANCELED, $order->getStatus());
        $this->assertFalse($order->canShip(), 'A voided order must not offer Ship');
        $this->assertFalse($order->canCreditmemo(), 'A voided order must not offer Credit Memo');
        $this->assertFalse($order->canHold(), 'A voided order must not offer Hold');
    }

    /**
     * @return Order|MockObject
     */
    private function aProcessingOrder(): MockObject
    {
        $config = $this->createMock(OrderConfig::class);
        $config->method('getStateDefaultStatus')->willReturnMap([
            [Order::STATE_PROCESSING, Order::STATE_PROCESSING],
            [Order::STATE_CANCELED, Order::STATE_CANCELED],
        ]);

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfig'])
            ->getMock();
        $order->method('getConfig')->willReturn($config);
        $order->setState(Order::STATE_PROCESSING)->setStatus(Order::STATE_PROCESSING);

        return $order;
    }

    /**
     * @param string $method
     * @param Order $order
     * @return OrderPayment|MockObject
     */
    private function aPayment(string $method, Order $order): MockObject
    {
        $payment = $this->createMock(OrderPayment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getOrder')->willReturn($order);

        return $payment;
    }
}
