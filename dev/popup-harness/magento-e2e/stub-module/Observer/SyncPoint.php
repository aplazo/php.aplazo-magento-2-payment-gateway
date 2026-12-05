<?php

namespace LocalDev\AplazoStub\Observer;

use LocalDev\AplazoStub\Service\StubLog;
use LocalDev\AplazoStub\Service\SwitchFile;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * LOCAL TEST ONLY (BNPL-1664). Synchronization points for the payment-first finalizer's events, so a test can order
 * concurrent requests and stop a process at a precise step. var/localdev_pf_<event> holds:
 *   pause:<seconds>  sleep there; var/localdev_pf_<event>.inside exists while sleeping
 *   once:<seconds>   like pause, but only for the first process that gets there (the file is removed)
 *   crash            the file is removed and the PHP process exits there (a process dying mid-way)
 *   throw            the file is removed and a RuntimeException is thrown there (an ordinary failure)
 * <event> is the event name without the "aplazo_payment_first_" prefix: convert_before, order_saved, approve_before,
 * cancel_requested; or a core event name: order_cancel_after (between an admin cancellation and its save) or
 * sales_order_load_after (right after a process loaded an order; use once:), sales_quote_save_after (after a quote
 * row was written, e.g. the conversion's deactivation), sales_order_invoice_save_after (after an invoice was written) or
 * sales_model_service_quote_submit_before (inside QuoteManagement::submit, before the order is saved).
 */
class SyncPoint implements ObserverInterface
{
    public function __construct(private SwitchFile $switchFile)
    {
    }

    public function execute(Observer $observer)
    {
        $event = $observer->getEvent()->getName();
        $name = strpos($event, 'aplazo_payment_first_') === 0 ? substr($event, strlen('aplazo_payment_first_')) : $event;
        $switch = 'localdev_pf_' . $name;
        $file = $this->switchFile->path($switch);
        $plan = is_file($file) ? trim((string)@file_get_contents($file)) : '';
        if ($plan === 'crash') {
            $this->switchFile->remove($switch);
            StubLog::write('sync', $name, ['plan' => 'crash']);
            exit(1);
        }
        if ($plan === 'throw') {
            $this->switchFile->remove($switch);
            StubLog::write('sync', $name, ['plan' => 'throw']);
            throw new \RuntimeException('kit: synthetic failure at ' . $name);
        }
        if (strpos($plan, 'once:') === 0) {
            // One-shot pause, for events that later fire in other processes too (sales_order_load_after).
            if (!$this->switchFile->claim($switch)) {
                return;
            }
            $plan = 'pause:' . substr($plan, 5);
        }
        if (strpos($plan, 'pause:') === 0) {
            $seconds = min(60, max(0, (int)substr($plan, 6)));
            StubLog::write('sync', $name, ['plan' => 'pause', 'seconds' => $seconds]);
            $this->switchFile->mark($switch . '.inside');
            sleep($seconds);
            $this->switchFile->remove($switch . '.inside');
        }
    }
}
