<?php
declare(strict_types=1);

namespace Aplazo\AplazoPayment\Test\Unit\Cron;

use Aplazo\AplazoPayment\Cron\ReportConfigState;
use Aplazo\AplazoPayment\Helper\Data as AplazoHelper;
use Aplazo\AplazoPayment\Model\ConfigState;
use Aplazo\AplazoPayment\Service\LogService;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * BNPL-2343: the daily report sends one state line per website, and nothing for a store without merchant id.
 */
class ReportConfigStateTest extends TestCase
{
    public function testOneLinePerWebsite(): void
    {
        $state = ['active' => true, 'checkout_mode' => 'redirect', 'show_on_product_page' => false,
            'show_on_cart' => true];
        $configState = $this->createMock(ConfigState::class);
        $configState->method('read')->willReturn($state);
        $logService = $this->createMock(LogService::class);
        $logService->expects($this->exactly(2))->method('send')
            ->with('info', 'Aplazo config state', ['module:config'], $this->callback(
                fn (array $a) => in_array($a['website_id'], [1, 2], true) && $a['show_on_product_page'] === false
            ));

        $this->cron($configState, $logService, '37', [1, 2])->execute();
    }

    public function testStoreWithoutMerchantIdSendsNothing(): void
    {
        $logService = $this->createMock(LogService::class);
        $logService->expects($this->never())->method('send');

        $this->cron($this->createMock(ConfigState::class), $logService, null, [1])->execute();
    }

    private function cron(ConfigState $configState, LogService $logService, ?string $merchantId, array $ids)
    {
        $helper = $this->createMock(AplazoHelper::class);
        $helper->method('getMerchantId')->willReturn($merchantId);
        $websites = array_map(function (int $id) {
            $website = $this->createMock(WebsiteInterface::class);
            $website->method('getId')->willReturn($id);
            return $website;
        }, $ids);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn($websites);

        return new ReportConfigState($configState, $logService, $storeManager, $helper);
    }
}
