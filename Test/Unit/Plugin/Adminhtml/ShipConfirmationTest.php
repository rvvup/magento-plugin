<?php

declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Plugin\Adminhtml;

use Magento\Framework\Escaper;
use Magento\Framework\View\LayoutInterface;
use Magento\Sales\Block\Adminhtml\Order\View;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Rvvup\Payments\Gateway\Method;
use Rvvup\Payments\Plugin\Adminhtml\ShipConfirmation;

/**
 * @covers \Rvvup\Payments\Plugin\Adminhtml\ShipConfirmation
 */
class ShipConfirmationTest extends TestCase
{
    /** @var ShipConfirmation */
    private $plugin;

    protected function setUp(): void
    {
        $this->plugin = new ShipConfirmation(new Escaper());
    }

    public function testShippingAnOrderWithAVoidedRvvupPaymentAsksForConfirmationFirst(): void
    {
        $view = $this->aView('rvvup_CARD', true, true);
        $view->expects($this->once())
            ->method('updateButton')
            ->with('order_ship', 'onclick', $this->callback(function (string $onclick): bool {
                return strpos($onclick, 'confirmSetLocation(') === 0
                    && strpos($onclick, $this->js('payment for this order was voided')) !== false
                    && strpos($onclick, $this->js('ship it anyway')) !== false
                    && strpos($onclick, $this->js('/ship/url')) !== false;
            }));

        $this->plugin->beforeSetLayout($view, $this->createMock(LayoutInterface::class));
    }

    public function testAnRvvupOrderWhosePaymentWasNotVoidedKeepsTheDefaultShipButton(): void
    {
        $view = $this->aView('rvvup_CARD', false, true);
        $view->expects($this->never())->method('updateButton');

        $this->plugin->beforeSetLayout($view, $this->createMock(LayoutInterface::class));
    }

    public function testAnOrderThatCannotBeShippedIsLeftAlone(): void
    {
        $view = $this->aView('rvvup_CARD', true, false);
        $view->expects($this->never())->method('updateButton');

        $this->plugin->beforeSetLayout($view, $this->createMock(LayoutInterface::class));
    }

    public function testANonRvvupOrderKeepsTheDefaultShipButton(): void
    {
        $view = $this->aView('checkmo', true, true);
        $view->expects($this->never())->method('updateButton');

        $this->plugin->beforeSetLayout($view, $this->createMock(LayoutInterface::class));
    }

    public function testAnOrderWithoutAPaymentKeepsTheDefaultShipButton(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn(null);
        $view = $this->getMockBuilder(View::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'updateButton'])
            ->getMock();
        $view->method('getOrder')->willReturn($order);
        $view->expects($this->never())->method('updateButton');

        $this->plugin->beforeSetLayout($view, $this->createMock(LayoutInterface::class));
    }

    private function js(string $value): string
    {
        return (new Escaper())->escapeJs($value);
    }

    /**
     * @return View|MockObject
     */
    private function aView(string $method, bool $paymentVoided, bool $canShip): MockObject
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')
            ->with(Method::PAYMENT_VOIDED)
            ->willReturn($paymentVoided ? true : null);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('canShip')->willReturn($canShip);

        $view = $this->getMockBuilder(View::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'updateButton', 'getShipUrl'])
            ->getMock();
        $view->method('getOrder')->willReturn($order);
        $view->method('getShipUrl')->willReturn('/ship/url');

        return $view;
    }
}
