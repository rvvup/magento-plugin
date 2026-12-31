<?php

declare(strict_types=1);

namespace Rvvup\Payments\ViewModel;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Rvvup\Payments\Model\Config\Source\Origin;
use Rvvup\Payments\Service\OriginResolver;

/**
 * Supplies the "How did the customer order?" choices to the admin order create payment forms.
 */
class OriginSelect implements ArgumentInterface
{
    /** @var OriginResolver */
    private $originResolver;

    /**
     * @param OriginResolver $originResolver
     */
    public function __construct(OriginResolver $originResolver)
    {
        $this->originResolver = $originResolver;
    }

    /**
     * @param string|int|null $storeId
     * @return bool
     */
    public function isEnabled($storeId): bool
    {
        return $this->originResolver->isEnabled($storeId);
    }

    /**
     * @return array<string, string> API value => label
     */
    public function getOptions(): array
    {
        return Origin::OPTIONS;
    }
}
