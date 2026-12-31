<?php

declare(strict_types=1);

namespace Rvvup\Payments\Test\Unit\Service;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Rvvup\Payments\Model\Config\Source\Origin;
use Rvvup\Payments\Service\OriginResolver;

/**
 * @covers \Rvvup\Payments\Service\OriginResolver
 */
class OriginResolverTest extends TestCase
{
    /** @var ScopeConfigInterface|MockObject */
    private $scopeConfig;

    /** @var OriginResolver */
    private $resolver;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->resolver = new OriginResolver($this->scopeConfig);
    }

    public function testAChosenOriginIsReturnedWhenTheSettingIsOn(): void
    {
        $this->settingIs(true);

        $this->assertSame('TELEPHONE', $this->resolver->resolve('TELEPHONE', '1'));
    }

    public function testAChosenOriginIsLeftOutWhenTheSettingIsOff(): void
    {
        $this->settingIs(false);

        $this->assertNull($this->resolver->resolve('TELEPHONE', '1'));
    }

    /**
     * @dataProvider unusableValues
     * @param mixed $value
     */
    public function testAnEmptyOrUnknownValueIsLeftOut($value): void
    {
        $this->settingIs(true);

        $this->assertNull($this->resolver->resolve($value, '1'));
    }

    public function testAMissingChoiceIsFlaggedWhenTheSettingIsOn(): void
    {
        $this->settingIs(true);

        $this->assertTrue($this->resolver->isMissing('', '1'));
        $this->assertTrue($this->resolver->isMissing(null, '1'));
        $this->assertFalse($this->resolver->isMissing('TELEPHONE', '1'));
    }

    public function testNothingIsRequiredWhenTheSettingIsOff(): void
    {
        $this->settingIs(false);

        $this->assertFalse($this->resolver->isMissing('', '1'));
    }

    public function testEveryOptionOfferedToMerchantsIsAccepted(): void
    {
        $this->settingIs(true);

        foreach (array_keys(Origin::OPTIONS) as $value) {
            $this->assertSame($value, $this->resolver->resolve($value, '1'));
        }
    }

    public function testTheOptionsMatchTheNamesTheApiAccepts(): void
    {
        $this->assertSame(
            ['IN_STORE', 'CUSTOMER_PREMISES', 'TELEPHONE', 'MOBILE_APP', 'WEBSITE', 'POST', 'BROKER', 'OTHER', 'UNKNOWN'],
            array_keys(Origin::OPTIONS)
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusableValues(): array
    {
        return [
            'not chosen' => [''],
            'null' => [null],
            'an FCA code' => ['C'],
            'lower case' => ['telephone'],
            'an array' => [['TELEPHONE']],
        ];
    }

    private function settingIs(bool $on): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with(OriginResolver::XML_PATH_SEND_ORIGIN, ScopeInterface::SCOPE_STORE, '1')
            ->willReturn($on);
    }
}
