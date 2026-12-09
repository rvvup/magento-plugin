<?php declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Model\Payment;

use PHPUnit\Framework\TestCase;
use Rvvup\Payments\Model\Payment\RestPaymentMethodName;

class RestPaymentMethodNameTest extends TestCase
{
    public function testItNamesPayByBankAsPayByBankForTheRestApiAndTheSdk(): void
    {
        $this->assertSame('PAY_BY_BANK', RestPaymentMethodName::fromCode('rvvup_YAPILY'));
    }

    public function testItNamesPayByBankAsPayByBankWhateverTheCaseOfTheGraphQlName(): void
    {
        $this->assertSame('PAY_BY_BANK', RestPaymentMethodName::fromCode('YAPILY'));
        $this->assertSame('PAY_BY_BANK', RestPaymentMethodName::fromCode('rvvup_yapily'));
    }

    public function testItKeepsOtherMethodsNamedAsTheirCodeWithoutThePrefix(): void
    {
        $this->assertSame('CARD', RestPaymentMethodName::fromCode('rvvup_CARD'));
        $this->assertSame('APPLE_PAY', RestPaymentMethodName::fromCode('rvvup_APPLE_PAY'));
        $this->assertSame('PAYPAL', RestPaymentMethodName::fromCode('rvvup_PAYPAL'));
    }
}
