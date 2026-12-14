<?php declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Model\Payment;

use PHPUnit\Framework\TestCase;
use Rvvup\Payments\Model\Payment\RestPaymentMethodName;

class RestPaymentMethodNameTest extends TestCase
{
    /** @var RestPaymentMethodName */
    private $restPaymentMethodName;

    protected function setUp(): void
    {
        $this->restPaymentMethodName = new RestPaymentMethodName();
    }

    public function testItNamesPayByBankAsPayByBankForTheRestApiAndTheSdk(): void
    {
        $this->assertSame('PAY_BY_BANK', $this->restPaymentMethodName->fromCode('rvvup_YAPILY'));
    }

    public function testItNamesPayByBankAsPayByBankWhateverTheCaseOfTheGraphQlName(): void
    {
        $this->assertSame('PAY_BY_BANK', $this->restPaymentMethodName->fromCode('YAPILY'));
        $this->assertSame('PAY_BY_BANK', $this->restPaymentMethodName->fromCode('rvvup_yapily'));
    }

    public function testItKeepsOtherMethodsNamedAsTheirCodeWithoutThePrefix(): void
    {
        $this->assertSame('CARD', $this->restPaymentMethodName->fromCode('rvvup_CARD'));
        $this->assertSame('APPLE_PAY', $this->restPaymentMethodName->fromCode('rvvup_APPLE_PAY'));
        $this->assertSame('PAYPAL', $this->restPaymentMethodName->fromCode('rvvup_PAYPAL'));
    }
}
