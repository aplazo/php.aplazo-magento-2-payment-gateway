<?php
declare(strict_types=1);

namespace Aplazo\AplazoPayment\Cron;

use Aplazo\AplazoPayment\Helper\Data as AplazoHelper;
use Aplazo\AplazoPayment\Model\ConfigState;
use Aplazo\AplazoPayment\Service\LogService;
use Magento\Store\Model\StoreManagerInterface;

/**
 * BNPL-2343: once a day, the state of the Aplazo switches for each website, so Aplazo sees which merchants have the
 * method or a widget off even if nobody saves the configuration (changes by bin/magento config:set or straight in the
 * database included), and a store that stops reporting stands out. Stores without a merchant id (not onboarded) send
 * nothing. Same fields as the admin-save report (ConfigState::FIELDS): no credentials, no buyer or order data.
 */
class ReportConfigState
{
    public function __construct(
        private ConfigState $configState,
        private LogService $logService,
        private StoreManagerInterface $storeManager,
        private AplazoHelper $aplazoHelper
    ) {
    }

    public function execute(): void
    {
        if ((string)$this->aplazoHelper->getMerchantId() === '') {
            return;
        }
        foreach ($this->storeManager->getWebsites() as $website) {
            $websiteId = (int)$website->getId();
            $this->logService->send('info', 'Aplazo config state', ['module:config'],
                ['scope' => 'website', 'website_id' => $websiteId] + $this->configState->read($websiteId));
        }
    }
}
