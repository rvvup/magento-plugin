<?php

declare(strict_types=1);

namespace Rvvup\Payments\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * The origin terms the Rvvup public API accepts. Only these description terms are shown to merchants, never the
 * FCA codes they are mapped to.
 */
class Origin implements OptionSourceInterface
{
    /** @var array<string, string> API value => label */
    public const OPTIONS = [
        'IN_STORE' => 'In store',
        'CUSTOMER_PREMISES' => 'At the customer\'s premises',
        'TELEPHONE' => 'Telephone',
        'MOBILE_APP' => 'Mobile app',
        'WEBSITE' => 'Website',
        'POST' => 'Post',
        'BROKER' => 'Broker',
        'OTHER' => 'Other',
        'UNKNOWN' => 'Unknown',
    ];

    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach (self::OPTIONS as $value => $label) {
            $options[] = ['value' => $value, 'label' => __($label)];
        }

        return $options;
    }
}
