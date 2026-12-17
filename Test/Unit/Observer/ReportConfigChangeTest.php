<?php
declare(strict_types=1);

namespace Aplazo\AplazoPayment\Test\Unit\Observer;

use Aplazo\AplazoPayment\Model\ConfigState;
use Aplazo\AplazoPayment\Observer\ReportConfigChange;
use Aplazo\AplazoPayment\Service\LogService;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

/**
 * BNPL-2343: an admin save reports the Aplazo switches only when one of them changed, and each switch turned off gets
 * its own warn with a fixed message for the Datadog monitor.
 */
class ReportConfigChangeTest extends TestCase
{
    private array $sent = [];

    public function testSaveOfOtherPaymentMethodsSendsNothing(): void
    {
        $this->observer(['payment/checkmo/active' => '0'])->execute($this->event(['payment/checkmo/active'], ''));

        $this->assertSame([], $this->sent);
    }

    public function testWidgetTurnedOffAtWebsiteSendsStateAndWarn(): void
    {
        $values = ['payment/aplazo_gateway/active' => '1', 'payment/aplazo_gateway/checkout_mode' => 'popup',
            'payment/aplazo_gateway/show_on_product_page' => '0', 'payment/aplazo_gateway/show_on_cart' => '1'];

        $this->observer($values, 2)->execute($this->event(['payment/aplazo_gateway/show_on_product_page'], '2'));

        $this->assertCount(2, $this->sent);
        [$level, $message, , $attributes] = $this->sent[0];
        $this->assertSame(['info', 'Aplazo config saved'], [$level, $message]);
        $this->assertSame(['scope' => 'website', 'website_id' => 2, 'changed' => ['show_on_product_page'],
            'active' => true, 'checkout_mode' => 'popup', 'show_on_product_page' => false, 'show_on_cart' => true],
            $attributes);
        $this->assertSame(['warn', 'Aplazo widget disabled: product page'], array_slice($this->sent[1], 0, 2));
    }

    public function testSwitchTurnedOnSendsNoWarn(): void
    {
        $values = ['payment/aplazo_gateway/active' => '1', 'payment/aplazo_gateway/show_on_product_page' => '1',
            'payment/aplazo_gateway/show_on_cart' => '1'];

        $this->observer($values)->execute($this->event(['payment/aplazo_gateway/active'], ''));

        $this->assertCount(1, $this->sent);
        $this->assertSame('default', $this->sent[0][3]['scope']);
        $this->assertSame('redirect', $this->sent[0][3]['checkout_mode']);
    }

    public function testPaymentMethodDisabledSendsItsWarn(): void
    {
        $this->observer(['payment/aplazo_gateway/active' => '0'])
            ->execute($this->event(['payment/aplazo_gateway/active', 'payment/aplazo_gateway/sort_order'], ''));

        $this->assertSame(['warn', 'Aplazo payment method disabled'], array_slice($this->sent[1], 0, 2));
        $this->assertSame(['active'], $this->sent[0][3]['changed']);
    }

    private function observer(array $values, ?int $websiteId = null): ReportConfigChange
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function (string $path, string $scope = 'default', $scopeCode = null) use ($values, $websiteId) {
                if ($websiteId !== null) {
                    $this->assertSame([ScopeInterface::SCOPE_WEBSITES, $websiteId], [$scope, $scopeCode]);
                }
                return $values[$path] ?? null;
            }
        );
        $logService = $this->createMock(LogService::class);
        $logService->method('send')->willReturnCallback(function (...$args) {
            $this->sent[] = $args;
        });

        return new ReportConfigChange(new ConfigState($scopeConfig), $logService);
    }

    private function event(array $changedPaths, string $website): Observer
    {
        $event = new Event(['changed_paths' => $changedPaths, 'website' => $website, 'store' => '']);

        return new Observer(['event' => $event]);
    }
}
