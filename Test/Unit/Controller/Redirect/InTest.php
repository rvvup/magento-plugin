<?php declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Controller\Redirect;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Session\SessionManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Rvvup\Payments\Api\Data\SessionMessageInterface;
use Rvvup\Payments\Api\Data\ValidationInterface;
use Rvvup\Payments\Controller\Redirect\In;
use Rvvup\Payments\Model\Data\Validation;
use Rvvup\Payments\Service\Capture;
use Rvvup\Payments\Service\Result;
use Rvvup\Payments\Service\VirtualCheckout;

class InTest extends TestCase
{
    /** @var array<string, string> */
    private $params = [];

    /** @var Capture|MockObject */
    private $capture;

    /** @var ManagerInterface|MockObject */
    private $messageManager;

    /** @var Redirect|MockObject */
    private $redirect;

    /** @var In */
    private $controller;

    protected function setUp(): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(function (string $name) {
            return $this->params[$name] ?? null;
        });

        $this->redirect = $this->createMock(Redirect::class);
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->with(ResultFactory::TYPE_REDIRECT)->willReturn($this->redirect);

        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->capture = $this->createMock(Capture::class);

        $this->controller = new In(
            $request,
            $resultFactory,
            $this->createMock(SessionManagerInterface::class),
            $this->messageManager,
            $this->capture,
            $this->createMock(Result::class),
            $this->createMock(VirtualCheckout::class)
        );
    }

    public function testItSendsTheShopperBackToTheCheckoutWithACancelMessageForTheCancelUrlWithoutAnId(): void
    {
        $this->params = [In::PARAM_PAYMENT_STATUS => 'CANCELLED'];

        $this->capture->expects($this->never())->method('getQuoteByRvvupId');
        $this->capture->expects($this->never())->method('validate');
        $this->messageManager->expects($this->once())
            ->method('addErrorMessage')
            ->with(
                $this->callback(static function ($message): bool {
                    return (string)$message === 'Payment canceled';
                }),
                SessionMessageInterface::MESSAGE_GROUP
            );
        $this->redirect->expects($this->once())
            ->method('setPath')
            ->with(In::FAILURE, ['_secure' => true, '_fragment' => 'payment'])
            ->willReturnSelf();

        $this->assertSame($this->redirect, $this->controller->execute());
    }

    public function testItDoesNotClaimACancelWhenTheReturnCarriesNeitherAnIdNorACancelStatus(): void
    {
        $this->capture->expects($this->never())->method('getQuoteByRvvupId');
        $this->capture->expects($this->never())->method('validate');
        $this->messageManager->expects($this->once())
            ->method('addErrorMessage')
            ->with(
                $this->callback(static function ($message): bool {
                    return (string)$message !== 'Payment canceled';
                }),
                SessionMessageInterface::MESSAGE_GROUP
            );
        $this->redirect->expects($this->once())
            ->method('setPath')
            ->with(In::FAILURE, ['_secure' => true, '_fragment' => 'payment'])
            ->willReturnSelf();

        $this->assertSame($this->redirect, $this->controller->execute());
    }

    public function testItLooksUpTheQuoteByTheRvvupOrderIdOfTheOrderReturnUrl(): void
    {
        $this->params = [In::PARAM_RVVUP_ORDER_ID => 'order-1'];

        $this->capture->expects($this->once())->method('getQuoteByRvvupId')->with('order-1')->willReturn(null);
        $this->capture->method('validate')->willReturn($this->invalidValidation());
        $this->redirect->method('setPath')->willReturnSelf();

        $this->controller->execute();
    }

    public function testItLooksUpTheQuoteByThePaymentSessionIdOfARvvupCheckoutRedirect(): void
    {
        $this->params = [In::PARAM_PAYMENT_SESSION_ID => 'session-1'];

        $this->capture->expects($this->once())->method('getQuoteByRvvupId')->with('session-1')->willReturn(null);
        $this->capture->method('validate')->willReturn($this->invalidValidation());
        $this->redirect->method('setPath')->willReturnSelf();

        $this->controller->execute();
    }

    public function testItPrefersTheRvvupOrderIdOverThePaymentSessionId(): void
    {
        $this->params = [In::PARAM_RVVUP_ORDER_ID => 'order-1', In::PARAM_PAYMENT_SESSION_ID => 'session-1'];

        $this->capture->expects($this->once())->method('getQuoteByRvvupId')->with('order-1')->willReturn(null);
        $this->capture->method('validate')->willReturn($this->invalidValidation());
        $this->redirect->method('setPath')->willReturnSelf();

        $this->controller->execute();
    }

    public function testItValidatesTheCancelledStatusOfTheCheckoutCancelUrl(): void
    {
        $this->params = [In::PARAM_PAYMENT_SESSION_ID => 'session-1', In::PARAM_PAYMENT_STATUS => 'CANCELLED'];

        $this->capture->method('getQuoteByRvvupId')->willReturn(null);
        $this->capture->expects($this->once())
            ->method('validate')
            ->with($this->anything(), 'session-1', 'CANCELLED', 'customer-flow')
            ->willReturn($this->invalidValidation());
        $this->redirect->method('setPath')->willReturnSelf();

        $this->controller->execute();
    }

    private function invalidValidation(): Validation
    {
        $validation = $this->getMockBuilder(Validation::class)->disableOriginalConstructor()->onlyMethods([])
            ->getMock();
        $validation->setData(ValidationInterface::IS_VALID, false);
        $validation->setData(ValidationInterface::REDIRECT_TO_CART, true);

        return $validation;
    }
}
