<?php

namespace Aplazo\AplazoPayment\Helper;

use Magento\Framework\View\LayoutFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Store\Model\StoreManagerInterface;
use Aplazo\AplazoPayment\Service\ApiService as AplazoService;
use Aplazo\AplazoPayment\Model\Config\Source\CheckoutMode;

class Data extends \Magento\Payment\Helper\Data
{
    const GENERAL_SECTION = 'payment/aplazo_gateway/';
    /**
     * BNPL-1664: written (store scope) before a store's first payment-first attempt is created, never by the admin, and
     * never cleared by the module. Read from configuration only. See isPaymentFirstInUse().
     */
    const PAYMENT_FIRST_IN_USE_PATH = 'payment/aplazo_gateway/payment_first_in_use';
    const APLAZO_WEBHOOK_RECEIVED = 'aplazo_webhook_received';
    const APLAZO_ORDER_CANCELLED = 'aplazo_order_cancelled';
    const LOGS_VVV = 2;
    const APLAZO_CURRENCY = 'MXN';
    private const DEFAULT_TRACKING_BASE_URL_STG = 'https://core.aplazo.net';
    private const DEFAULT_TRACKING_BASE_URL_PROD = 'https://core.aplazo.mx';
    // Origin of the checkout URL returned by the Aplazo API: api.aplazo.net (sandbox) or api.aplazo.mx (production).
    private const CHECKOUT_ORIGIN_STG = 'https://checkout.aplazo.net';
    private const CHECKOUT_ORIGIN_PROD = 'https://checkout.aplazo.mx';
    private const PLATFORM_CODE = 'MGT';

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var \Magento\Framework\Encryption\EncryptorInterface
     */
    private $encryptor;
    /**
     * @var \Aplazo\AplazoPayment\Logger\Logger
     */
    private $aplazoLogger;

    public function __construct(
        \Magento\Framework\App\Helper\Context $context,
        LayoutFactory $layoutFactory,
        \Magento\Payment\Model\Method\Factory $paymentMethodFactory,
        \Magento\Store\Model\App\Emulation $appEmulation,
        \Magento\Payment\Model\Config $paymentConfig,
        \Magento\Framework\App\Config\Initial $initialConfig,
        StoreManagerInterface $storeManager,
        \Aplazo\AplazoPayment\Logger\Logger $logger,
        \Magento\Framework\Encryption\EncryptorInterface $encryptor
    )
    {
        parent::__construct($context, $layoutFactory, $paymentMethodFactory, $appEmulation, $paymentConfig, $initialConfig);
        $this->storeManager = $storeManager;
        $this->aplazoLogger = $logger;
        $this->encryptor = $encryptor;
    }

    public function getDebugVerbosity(){
        return $this->getConfigFlag(
            self::GENERAL_SECTION . 'debug_mode'
        );
    }

    public function isHealthyCheck(){
        return $this->getConfigFlag(
            self::GENERAL_SECTION . 'check_healthy_site'
        );
    }

    public function isActive(){
        return $this->getConfigFlag(self::GENERAL_SECTION . 'active');
    }

    public function getNewOrderStatus(){
        return $this->getConfigData(self::GENERAL_SECTION . 'order_status');
    }

    public function getApprovedOrderStatus(){
        return $this->getConfigData(self::GENERAL_SECTION . 'approved_order_status');
    }

    public function getFailureOrderStatus(){
        return $this->getConfigData(self::GENERAL_SECTION . 'failure_order_status');
    }

    public function getReserveStock(){
        return $this->getConfigData(self::GENERAL_SECTION . 'reserve_stock');
    }

    public function getCancelTime(){
        return $this->getConfigData(self::GENERAL_SECTION . 'cancel_time');
    }

    public function getShowOnProductPage(){
        return $this->getConfigData(self::GENERAL_SECTION . 'show_on_product_page');
    }

    public function getShowOnCart(){
        return $this->getConfigData(self::GENERAL_SECTION . 'show_on_cart');
    }

    public function getRefund(){
        return $this->getConfigData(self::GENERAL_SECTION . 'refund');
    }

    public function getRmaRefund(){
        return $this->getConfigData(self::GENERAL_SECTION . 'rma_refund');
    }

    public function getSendEmail(){
        return $this->getConfigData(self::GENERAL_SECTION . 'send_email');
    }

    public function getTrackingEnvironment(): string
    {
        return $this->getConfigFlag(self::GENERAL_SECTION . 'sanbox_mode') ? 'stg' : 'prod';
    }

    public function getTrackingBaseUrl(): string
    {
        return $this->getConfigFlag(self::GENERAL_SECTION . 'sanbox_mode')
            ? self::DEFAULT_TRACKING_BASE_URL_STG
            : self::DEFAULT_TRACKING_BASE_URL_PROD;
    }

    public function getPlatformCode(): string
    {
        return self::PLATFORM_CODE;
    }

    public function canCancelOnFailure(){
        return $this->getConfigFlag(self::GENERAL_SECTION . 'cancel_order');
    }

    public function getMerchantId(){
        return $this->getConfigData(self::GENERAL_SECTION . 'merchantid');
    }

    public function getStoreBaseUrl(): string
    {
        try {
            return rtrim((string)$this->storeManager->getStore()->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_WEB), '/');
        } catch (\Exception $e) {
            return '';
        }
    }

    public function getStoreName(): string
    {
        try {
            return (string)$this->storeManager->getStore()->getName();
        } catch (\Exception $e) {
            return '';
        }
    }

    public function getApiToken(){
        return $this->encryptor->decrypt($this->getConfigData(self::GENERAL_SECTION . 'apitoken'));
    }

    public function getCancelActive(){
        return $this->getConfigData(self::GENERAL_SECTION . 'cancel_active');
    }

    public function getCancelMessage(){
        return $this->getConfigData(self::GENERAL_SECTION . 'cancel_message');
    }

    public function getEnableRecoverCart(){
        return $this->getConfigData(self::GENERAL_SECTION . 'enable_recover_cart');
    }

    public function getCallbackUrl(): string
    {
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->storeManager->getStore();
        return $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_WEB) . 'rest/default/V1/aplazo/callback';
    }

    public function getCurrentCurrencyCode(){
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->storeManager->getStore();
        return $store->getCurrentCurrency()->getCode();
    }

    /**
     * Aplazo always settles in MXN and ignores the currency code, so every amount
     * we send must already be expressed in pesos. This decides whether to read the
     * order/display amounts (getX) or the base amounts (getBaseX):
     *  - base == order currency (typical MXN/MXN): display equals base, default to display.
     *  - they differ: send whichever side is actually MXN. If neither is MXN the store is
     *    unsupported (the admin currency check already warns); default to display.
     *
     * @param OrderInterface $order
     * @return bool true to use display (order-currency) amounts, false to use base amounts
     */
    public function shouldUseDisplayAmounts(OrderInterface $order): bool
    {
        $orderCurrency = (string)$order->getOrderCurrencyCode();
        $baseCurrency = (string)$order->getBaseCurrencyCode();

        if ($orderCurrency === '' || $orderCurrency === $baseCurrency) {
            return true;
        }
        if ($baseCurrency === self::APLAZO_CURRENCY) {
            return false;
        }
        return true;
    }

    public function getServiceUrl(){
        return $this->getConfigFlag(self::GENERAL_SECTION . 'sanbox_mode') ? 'https://api.aplazo.net' : 'https://api.aplazo.mx';
    }

    /**
     * Checkout origin of the same environment as getServiceUrl(): the sandbox flag picks both.
     *
     * @param int|null $storeId null: the current store
     */
    public function getCheckoutOrigin(?int $storeId = null): ?string
    {
        return $this->getConfigFlag(self::GENERAL_SECTION . 'sanbox_mode', $storeId)
            ? self::CHECKOUT_ORIGIN_STG
            : self::CHECKOUT_ORIGIN_PROD;
    }

    /**
     * Effective checkout mode: popup only when it is configured and the checkout origin is known.
     *
     * @param int|null $storeId null: the current store
     */
    public function getCheckoutMode(?int $storeId = null): string
    {
        $mode = (string)$this->getConfigData(self::GENERAL_SECTION . 'checkout_mode', $storeId);
        if ($mode === CheckoutMode::MODE_POPUP && $this->getCheckoutOrigin($storeId) !== null) {
            return CheckoutMode::MODE_POPUP;
        }
        return CheckoutMode::MODE_REDIRECT;
    }

    /**
     * Popup payment-first switch (BNPL-1664): checkout_mode = popup and a known checkout origin. Reads configuration
     * only, never the database, so everything payment-first asks it first and a store without popup pays nothing.
     *
     * @param int|null $storeId null: the current store
     */
    public function isPaymentFirstEnabled(?int $storeId = null): bool
    {
        return $this->getCheckoutMode($storeId) === CheckoutMode::MODE_POPUP;
    }

    /**
     * Whether this store may hold payment-first attempts: popup is on now, or an attempt was ever started here (the
     * flag written by StartService before the attempt row). Configuration only, no query.
     *
     * The switch (isPaymentFirstEnabled) decides NEW flows only: whether a click starts an attempt. Everything that
     * looks after attempts that already exist (reconciliation cron, webhook routing, KeepConvertedQuoteClosed) asks
     * this instead, so turning popup off never abandons a loan that is open or paid. A store that never started an
     * attempt answers false and pays nothing.
     *
     * Why the flag is always visible when it matters: it is committed before the first attempt row, and a cached
     * configuration that shows popup off was loaded after popup was turned off, so after that commit as well.
     *
     * @param int|null $storeId null: the current store
     */
    public function isPaymentFirstInUse(?int $storeId = null): bool
    {
        return (bool)$this->getConfigData(self::PAYMENT_FIRST_IN_USE_PATH, $storeId)
            || $this->isPaymentFirstEnabled($storeId);
    }

    /**
     * isPaymentFirstInUse() for work with no store of its own (reconciliation cron, webhook routing).
     */
    public function isPaymentFirstInUseInAnyStore(): bool
    {
        foreach ($this->storeManager->getStores() as $store) {
            if ($this->isPaymentFirstInUse((int)$store->getId())) {
                return true;
            }
        }

        return false;
    }

    public function getUrl($route, $params = []){
        return $this->_getUrl($route, $params);
    }

    private function getConfigFlag($path, $storeId = null){
        return $this->scopeConfig->isSetFlag(
            $path,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    private function getConfigData($path, $storeId = null){
        return $this->scopeConfig->getValue(
            $path,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function log($message, $verbosity = 1)
    {
        $this->aplazoLogger->setName('aplazo_payments.log');
        if($this->getDebugVerbosity() == self::LOGS_VVV and $verbosity == self::LOGS_VVV) {
            $this->aplazoLogger->info($message);
        } elseif($this->getDebugVerbosity() == 1) {
            $this->aplazoLogger->info($message);
        }
        return true;
    }
}
