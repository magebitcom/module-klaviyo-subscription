<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   https://magebit.com/code-license
 */

declare(strict_types=1);

namespace Magebit\KlaviyoSubscription\Observer;

use Klaviyo\Reclaim\Helper\Logger;
use Klaviyo\Reclaim\Helper\ScopeSetting;
use Magebit\KlaviyoSubscription\Api\SmsPhoneValidationInterface;
use Magebit\KlaviyoSubscription\Helper\Data;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Throwable;

/**
 * Subscribe a newly registered customer to Klaviyo SMS when they ticked the SMS consent box.
 *
 * Runs on `customer_register_success`, so only after an account was actually created in this
 * request, and uses the created customer's email rather than the posted one.
 */
class SubscribeSmsOnRegisterSuccess implements ObserverInterface
{
    /**
     * @param RequestInterface $request
     * @param ScopeSetting $klaviyoScopeSetting
     * @param Data $helper
     * @param SmsPhoneValidationInterface $smsPhoneValidation
     * @param Logger $klaviyoLogger
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly ScopeSetting $klaviyoScopeSetting,
        private readonly Data $helper,
        private readonly SmsPhoneValidationInterface $smsPhoneValidation,
        private readonly Logger $klaviyoLogger
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $customer = $observer->getEvent()->getData('customer');
        if (!$customer instanceof CustomerInterface || !$customer->getId() || !$customer->getEmail()) {
            return;
        }

        if (!$this->request->getParam('sms_subscribed_checkbox')
            || !$this->klaviyoScopeSetting->getConsentAtCheckoutSMSIsActive()
        ) {
            return;
        }

        $phoneNumber = $this->request->getParam('telephone');
        if (!$phoneNumber || !is_string($phoneNumber)) {
            return;
        }

        $internationalPhone = $this->smsPhoneValidation->getInternationalNumberOrNull($phoneNumber);
        if ($internationalPhone === null) {
            return;
        }

        try {
            if ($this->helper->isCustomerSubscribed($customer->getEmail())) {
                return;
            }

            $this->helper->subscribeSmSToKlaviyoList($customer->getEmail(), $internationalPhone);
        } catch (Throwable $exception) {
            // A Klaviyo failure must never break registration; no email or phone in the log
            $this->klaviyoLogger->log(
                sprintf(
                    'Unable to subscribe customer %d to SMS after registration: %s',
                    (int) $customer->getId(),
                    $exception->getMessage()
                )
            );
        }
    }
}
