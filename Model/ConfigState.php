<?php
declare(strict_types=1);

namespace Aplazo\AplazoPayment\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * BNPL-2343: the state of the Aplazo switches that decide whether buyers see Aplazo, reported to Aplazo's log service on
 * every admin save and once a day (Cron\ReportConfigState) so a merchant turning the method or a widget off is visible.
 *
 * Only the fields listed in FIELDS are read: never the credentials (merchantid, apitoken), nor any other payment
 * method's or the store's configuration, nor any buyer or order data.
 */
class ConfigState
{
    public const FIELDS = [
        'active' => 'payment/aplazo_gateway/active',
        'checkout_mode' => 'payment/aplazo_gateway/checkout_mode',
        'show_on_product_page' => 'payment/aplazo_gateway/show_on_product_page',
        'show_on_cart' => 'payment/aplazo_gateway/show_on_cart',
    ];

    /** Switches whose change to off hides Aplazo from buyers; each gets its own warn so a monitor can match it. */
    public const SWITCHES = [
        'active' => 'Aplazo payment method disabled',
        'show_on_product_page' => 'Aplazo widget disabled: product page',
        'show_on_cart' => 'Aplazo widget disabled: cart',
    ];

    public function __construct(private ScopeConfigInterface $scopeConfig)
    {
    }

    /**
     * Effective values at a website (its own or inherited from default), or at default scope when $websiteId is null.
     *
     * @return array{active: bool, checkout_mode: string, show_on_product_page: bool, show_on_cart: bool}
     */
    public function read(?int $websiteId = null): array
    {
        $state = [];
        foreach (self::FIELDS as $key => $path) {
            $value = $websiteId === null
                ? $this->scopeConfig->getValue($path)
                : $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_WEBSITES, $websiteId);
            $state[$key] = $key === 'checkout_mode' ? (string)($value ?: 'redirect') : (bool)$value;
        }

        return $state;
    }

    /**
     * Keys of FIELDS among the config paths an admin save changed.
     *
     * @param string[] $changedPaths
     * @return string[]
     */
    public function changedFields(array $changedPaths): array
    {
        return array_keys(array_intersect(self::FIELDS, $changedPaths));
    }
}
