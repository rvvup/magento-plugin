<?php

declare(strict_types=1);

namespace Rvvup\Payments\Service;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Rvvup\Payments\Model\Config\Source\Origin;

/**
 * Decides whether an origin chosen by a merchant in the admin is sent to the Rvvup API.
 */
class OriginResolver
{
    public const XML_PATH_SEND_ORIGIN = 'payment/rvvup/send_origin';

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Returns the origin to send, or null when it must be left out so the Rvvup default applies: the setting is
     * off, nothing was chosen, or the value is not one the API accepts.
     *
     * @param mixed $origin
     * @param string|int|null $storeId
     * @return string|null
     */
    public function resolve($origin, $storeId): ?string
    {
        if (!is_string($origin) || !array_key_exists($origin, Origin::OPTIONS)) {
            return null;
        }

        if (!$this->scopeConfig->isSetFlag(self::XML_PATH_SEND_ORIGIN, ScopeInterface::SCOPE_STORE, $storeId)) {
            return null;
        }

        return $origin;
    }

    /**
     * Whether a choice is required but was not made (or is not one the API accepts).
     *
     * @param mixed $origin
     * @param string|int|null $storeId
     * @return bool
     */
    public function isMissing($origin, $storeId): bool
    {
        return $this->isEnabled($storeId) && $this->resolve($origin, $storeId) === null;
    }

    /**
     * @param string|int|null $storeId
     * @return bool
     */
    public function isEnabled($storeId): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_SEND_ORIGIN, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
