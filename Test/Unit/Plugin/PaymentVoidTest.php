<?php

declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Plugin;

use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Rvvup\Payments\Plugin\PaymentVoid;

/**
 * @covers \Rvvup\Payments\Plugin\PaymentVoid
 */
class PaymentVoidTest extends TestCase
{
    /** @var ManagerInterface|MockObject */
    private $eventManager;

    /** @var PaymentVoid */
    private $plugin;

    protected function setUp(): void
    {
        $this->eventManager = $this->createMock(ManagerInterface::class);
        $this->plugin = new PaymentVoid($this->eventManager);
    }

    public function testVoidForANonRvvupMethodPassesTheDocumentToCoreVoid(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('checkmo');
        $document = new DataObject();
        $received = null;
        $proceed = function (DataObject $doc) use (&$received, $payment) {
            $received = $doc;
            return $payment;
        };
        $this->eventManager->expects($this->never())->method('dispatch');

        $result = $this->plugin->aroundVoid($payment, $proceed, $document);

        $this->assertSame($payment, $result);
        $this->assertSame($document, $received);
    }

    public function testVoidForAnRvvupMethodDispatchesTheEventWithThePayment(): void
    {
        $payment = $this->anRvvupPayment('Pay by Card');
        $document = new DataObject();
        $this->eventManager->expects($this->once())
            ->method('dispatch')
            ->with('sales_order_payment_void', ['payment' => $payment, 'invoice' => $document]);

        $result = $this->plugin->aroundVoid($payment, $this->failingProceed(), $document);

        $this->assertSame($payment, $result);
    }

    public function testVoidForAnRvvupMethodAddsACommentNamingThePaymentMethod(): void
    {
        $comments = [];
        $payment = $this->anRvvupPayment('Pay by Card', $comments);

        $this->plugin->aroundVoid($payment, $this->failingProceed(), new DataObject());

        $this->assertSame(['Voided authorization for Pay by Card'], $comments);
    }

    /**
     * @param string $title
     * @param array $comments
     * @return Payment|MockObject
     */
    private function anRvvupPayment(string $title, array &$comments = []): MockObject
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(1);
        $order->method('addCommentToStatusHistory')->willReturnCallback(
            function ($comment) use (&$comments, $order) {
                $comments[] = (string)$comment;
                return $order;
            }
        );

        $payment = $this->createMock(Payment::class);

        $method = $this->createMock(MethodInterface::class);
        $method->method('getTitle')->willReturn($title);
        $method->expects($this->once())->method('setStore')->with(1);
        $method->expects($this->once())->method('void')->with($payment);

        $payment->method('getMethod')->willReturn('rvvup_CARD');
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getMethodInstance')->willReturn($method);

        return $payment;
    }

    private function failingProceed(): callable
    {
        return function () {
            $this->fail('Core void must not run for a Rvvup method');
        };
    }
}
