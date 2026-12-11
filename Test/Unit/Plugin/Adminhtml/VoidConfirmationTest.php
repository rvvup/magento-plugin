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
use Rvvup\Payments\Plugin\Adminhtml\VoidConfirmation;

/**
 * @covers \Rvvup\Payments\Plugin\Adminhtml\VoidConfirmation
 */
class VoidConfirmationTest extends TestCase
{
    /** @var VoidConfirmation */
    private $plugin;

    protected function setUp(): void
    {
        $this->plugin = new VoidConfirmation(new Escaper());
    }

    public function testACapturedOrderWarnsThatTheMerchantMustRaiseACreditMemo(): void
    {
        $view = $this->aView('rvvup_CARD', true, true);
        $view->expects($this->once())
            ->method('updateButton')
            ->with('void_payment', 'onclick', $this->callback(function (string $onclick): bool {
                return strpos($onclick, 'confirmSetLocation(') === 0
                    && strpos($onclick, $this->js('create a credit memo yourself to refund it')) !== false
                    && stripos($onclick, 'cancel the order and') === false
                    && strpos($onclick, $this->js('/void/url')) !== false;
            }));

        $this->plugin->beforeSetLayout($view, $this->createMock(LayoutInterface::class));
    }

    public function testAnUncapturedOrderWarnsThatTheOrderWillBeCancelled(): void
    {
        $view = $this->aView('rvvup_CARD', false, true);
        $view->expects($this->once())
            ->method('updateButton')
            ->with('void_payment', 'onclick', $this->stringContains($this->js('will also cancel the order')));

        $this->plugin->beforeSetLayout($view, $this->createMock(LayoutInterface::class));
    }

    public function testAnUncapturedOrderThatCannotBeCancelledKeepsTheDefaultConfirmation(): void
    {
        $view = $this->aView('rvvup_CARD', false, false);
        $view->expects($this->never())->method('updateButton');

        $this->plugin->beforeSetLayout($view, $this->createMock(LayoutInterface::class));
    }

    public function testANonRvvupOrderKeepsTheDefaultConfirmation(): void
    {
        $view = $this->aView('checkmo', true, true);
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
    private function aView(string $method, bool $hasInvoices, bool $canCancel): MockObject
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('hasInvoices')->willReturn($hasInvoices);
        $order->method('canCancel')->willReturn($canCancel);

        $view = $this->getMockBuilder(View::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'updateButton', 'getVoidPaymentUrl'])
            ->getMock();
        $view->method('getOrder')->willReturn($order);
        $view->method('getVoidPaymentUrl')->willReturn('/void/url');

        return $view;
    }
}
