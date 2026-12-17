<?php
declare(strict_types=1);

namespace Aplazo\AplazoPayment\Observer;

use Aplazo\AplazoPayment\Model\ConfigState;
use Aplazo\AplazoPayment\Service\LogService;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * BNPL-2343: after an admin saves Sales > Payment Methods, reports the Aplazo switches if any of them changed. One info
 * line carries the whole state; each switch turned off also gets its own warn with a fixed message (ConfigState::SWITCHES)
 * for a Datadog monitor. Saves that only touch other payment methods send nothing. LogService swallows its own errors,
 * so a failing log service never breaks the admin save.
 */
class ReportConfigChange implements ObserverInterface
{
    public function __construct(
        private ConfigState $configState,
        private LogService $logService
    ) {
    }

    public function execute(Observer $observer): void
    {
        $changed = $this->configState->changedFields((array)$observer->getEvent()->getData('changed_paths'));
        if ($changed === []) {
            return;
        }
        $website = $observer->getEvent()->getData('website');
        $websiteId = $website === null || $website === '' ? null : (int)$website;
        $state = $this->configState->read($websiteId);
        $attributes = ['scope' => $websiteId === null ? 'default' : 'website', 'website_id' => $websiteId,
            'changed' => $changed] + $state;

        $this->logService->send('info', 'Aplazo config saved', ['module:config'], $attributes);
        foreach (ConfigState::SWITCHES as $field => $message) {
            if (in_array($field, $changed, true) && $state[$field] === false) {
                $this->logService->send('warn', $message, ['module:config'], $attributes);
            }
        }
    }
}
