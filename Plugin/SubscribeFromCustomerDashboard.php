<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   https://magebit.com/code-license
 */

declare(strict_types=1);

namespace Magebit\KlaviyoSubscription\Plugin;

use Klaviyo\Reclaim\Helper\Logger;
use Magento\Customer\Api\CustomerRepositoryInterface as CustomerRepository;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Newsletter\Controller\Manage\Save;
use Magebit\KlaviyoSubscription\Api\SmsPhoneValidationInterface;
use Magebit\KlaviyoSubscription\Helper\Data;
use Throwable;

/**
 * Plugin to subscribe customer to Klaviyo after managing subscriptions in dashboard
 */
class SubscribeFromCustomerDashboard
{
    /**
     * @param Session $customerSession
     * @param CustomerRepository $customerRepository
     * @param Data $helper
     * @param SmsPhoneValidationInterface $smsPhoneValidation
     * @param FormKeyValidator $formKeyValidator
     * @param Logger $klaviyoLogger
     */
    public function __construct(
        private readonly Session $customerSession,
        private readonly CustomerRepository $customerRepository,
        private readonly Data $helper,
        private readonly SmsPhoneValidationInterface $smsPhoneValidation,
        private readonly FormKeyValidator $formKeyValidator,
        private readonly Logger $klaviyoLogger
    ) {
    }

    /**
     * Apply the SMS toggle, but only for a genuine form submit.
     *
     * The core action accepts GET and checks the form key inside execute(), after this plugin has
     * run, so the method and form key are checked here before anything is sent to Klaviyo.
     *
     * @param Save $subject
     * @return void
     */
    public function beforeExecute(Save $subject): void
    {
        $request = $subject->getRequest();
        if (!$request instanceof HttpRequest
            || !$request->isPost()
            || !$this->formKeyValidator->validate($request)
        ) {
            return;
        }

        if ($request->getParam('is_sms_subscribed') == null) {
            return;
        }

        $isSmsSubscribedParam = (bool) $request->getParam('is_sms_subscribed', false);

        $customerId = $this->customerSession->getCustomerId();
        if (!$customerId) {
            return;
        }

        try {
            $this->applySmsSubscription((int) $customerId, $isSmsSubscribedParam, $request->getParam('telephone'));
        } catch (Throwable $exception) {
            // A Klaviyo failure must never break the newsletter save; no email or phone in the log
            $this->klaviyoLogger->log(
                sprintf(
                    'Unable to update SMS subscription of customer %d: %s',
                    (int) $customerId,
                    $exception->getMessage()
                )
            );
        }
    }

    /**
     * Subscribe or unsubscribe the customer's Klaviyo SMS consent when it changed.
     *
     * @param int $customerId
     * @param bool $isSmsSubscribedParam
     * @param mixed $telephone
     * @return void
     */
    private function applySmsSubscription(int $customerId, bool $isSmsSubscribedParam, mixed $telephone): void
    {
        $customer = $this->customerRepository->getById($customerId);

        $email = $customer->getEmail();

        $isSmsSubscribedState = $this->helper->getSmsSubscriptionState($email);

        // Klaviyo unreachable: the current state is unknown, so leave the subscription as it is
        if ($isSmsSubscribedState === null) {
            return;
        }

        // Only proceed if the subscription state has changed
        if ($isSmsSubscribedState !== $isSmsSubscribedParam) {
            if (!$isSmsSubscribedState && $isSmsSubscribedParam) {
                // Going from unsubscribed -> subscribed
                // Phone number from POST
                if (!$telephone || !is_string($telephone)) {
                    return;
                }

                $internationalPhone = $this->smsPhoneValidation->getInternationalNumberOrNull($telephone);

                if ($internationalPhone === null) {
                    return;
                }

                $this->helper->subscribeSmSToKlaviyoList($customer->getEmail(), $internationalPhone);

            } elseif ($isSmsSubscribedState && !$isSmsSubscribedParam) {
                // Going from subscribed -> unsubscribed

                $this->helper->unsubscribeSmSFromKlaviyoList($email);

            }
        }
    }
}
