<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   https://magebit.com/code-license
 */

declare(strict_types=1);

namespace Magebit\KlaviyoSubscription\Plugin;

use Exception;
use Klaviyo\Reclaim\Helper\Logger;
use Klaviyo\Reclaim\Helper\ScopeSetting;
use Magebit\KlaviyoSubscription\Helper\Data as KlaviyoHelper;
use Magebit\KlaviyoSubscription\KlaviyoV3Sdk\KlaviyoV3Api;
use Magento\Customer\Api\CustomerRepositoryInterface as CustomerRepository;
use Magento\Customer\Model\Customer\DataProviderWithDefaultAddresses;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Newsletter\Model\SubscriptionManager;
use Magento\Store\Model\StoreManagerInterface;

class AddSubscriptionsToCustomerData
{
    /**
     * Customer form data key: '1' when the subscription fields hold Klaviyo's real state, '0' when the
     * Klaviyo lookup failed. {@see CustomerSavePlugin} applies no subscription change for '0'.
     */
    public const STATE_KNOWN_FIELD = 'klaviyo_subscription_state_known';

    /**
     * Profile lookup result, null until looked up (a failed lookup is not repeated)
     *
     * @var array|bool|null
     */
    private $userInfo = null;

    /**
     * Whether the profile lookup failed, i.e. the subscription state is unknown
     *
     * @var bool
     */
    private bool $lookupFailed = false;

    /**
     * @param RequestInterface $request
     * @param CustomerRepository $customerRepository
     * @param Logger $klaviyoLogger
     * @param SubscriptionManager $subscriptionManager
     * @param StoreManagerInterface $storeManager
     * @param SubscriberFactory $subscriberFactory
     * @param ScopeSetting $klaviyoScopeSetting
     * @param KlaviyoHelper $klaviyoHelper
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly CustomerRepository $customerRepository,
        private readonly Logger $klaviyoLogger,
        private readonly SubscriptionManager $subscriptionManager,
        private readonly StoreManagerInterface $storeManager,
        private readonly SubscriberFactory $subscriberFactory,
        private readonly ScopeSetting $klaviyoScopeSetting,
        private readonly KlaviyoHelper $klaviyoHelper
    ) {
    }

    /**
     * @param DataProviderWithDefaultAddresses $subject
     * @param array $result
     * @return array
     */
    public function afterGetData(DataProviderWithDefaultAddresses $subject, array $result): array
    {
        $customerId = $this->request->getParam('id') ?: null;

        if (!$customerId) {
            return $result;
        }

        if (!$this->isSubscriptionStateKnown()) {
            // No subscription values: "unknown" must not be posted back as "unsubscribed"
            $result[$customerId]['customer'][self::STATE_KNOWN_FIELD] = '0';

            return $result;
        }

        $result[$customerId]['customer'][self::STATE_KNOWN_FIELD] = '1';
        $result[$customerId]['customer']['newsletter_subscription'] = (string) $this->isCustomerEmailSubscribed();
        $result[$customerId]['customer']['is_sms_subscribed'] = (string) $this->isCustomerSmsSubscribed();

        return $result;
    }

    /**
     * Disable the subscription toggles, with a notice, when Klaviyo could not be asked.
     *
     * @param DataProviderWithDefaultAddresses $subject
     * @param array $result
     * @return array
     */
    public function afterGetMeta(DataProviderWithDefaultAddresses $subject, array $result): array
    {
        if (!$this->request->getParam('id') || $this->isSubscriptionStateKnown()) {
            return $result;
        }

        $config = [
            'disabled' => true,
            'notice' => __(
                'Klaviyo could not be reached, so the current subscription status is unknown.'
                . ' Saving the customer will not change it. Reload the page to try again.'
            ),
        ];

        // newsletter_subscription is declared in customer_form.xml; is_sms_subscribed is only
        // present when the attribute is shown in the admin customer form
        foreach (['newsletter_subscription', 'is_sms_subscribed'] as $field) {
            if ($field === 'newsletter_subscription' || isset($result['customer']['children'][$field])) {
                $result['customer']['children'][$field]['arguments']['data']['config'] = array_merge(
                    $result['customer']['children'][$field]['arguments']['data']['config'] ?? [],
                    $config
                );
            }
        }

        return $result;
    }

    /**
     * Whether Klaviyo answered the profile lookup for the customer being edited.
     *
     * A customer without a Klaviyo profile is a known state ("not subscribed").
     *
     * @return bool
     */
    public function isSubscriptionStateKnown(): bool
    {
        $email = $this->getCustomerEmail();
        if (!$email) {
            return true;
        }

        $this->searchProfileByEmail($email);

        return !$this->lookupFailed;
    }

    /**
     * Check if the customer is subscribed to SMS.
     *
     * @return bool
     */
    public function isCustomerSmsSubscribed(): bool
    {
        $email = $this->getCustomerEmail();
        if (!$email) {
            return false;
        }

        $user = $this->searchProfileByEmail($email);

        if (!$user) {
            return false;
        }

        if (!isset($user['response']['data'][0]['attributes']['subscriptions']['sms']['marketing']['consent'])) {
            $this->klaviyoLogger->log(
                sprintf('Unable to fetch consent, missing on profile %s', $this->klaviyoHelper->getProfileId($user))
            );

            $this->klaviyoHelper->saveSmsSubscriptionAttribute($email, false);

            return false;
        }

        $consent = $user['response']['data'][0]['attributes']['subscriptions']['sms']['marketing']['consent'];

        $isSmsSubscribed = $consent === KlaviyoV3Api::SUBSCRIBE;

        $this->klaviyoHelper->saveSmsSubscriptionAttribute($email, $isSmsSubscribed);

        return $isSmsSubscribed;
    }

    /**
     * Check if the customer is subscribed to the newsletter.
     *
     * @return bool
     */
    public function isCustomerEmailSubscribed(): bool
    {
        $email = $this->getCustomerEmail();
        if (!$email) {
            return false;
        }

        $user = $this->searchProfileByEmail($email);

        if (!isset($user['response']['data'][0]['attributes']['subscriptions']['email']['marketing']['consent'])) {
            $this->klaviyoLogger->log(
                sprintf('Unable to fetch consent, missing on profile %s', $this->klaviyoHelper->getProfileId($user))
            );

            return false;
        }

        $consent = $user['response']['data'][0]['attributes']['subscriptions']['email']['marketing']['consent'];

        $isKlaviyoSubscribed = $consent === KlaviyoV3Api::SUBSCRIBE;

        if ($isKlaviyoSubscribed) {
            $this->subscriptionManager->subscribe($email, (int) $this->storeManager->getStore()->getId());

            return true;
        }

        /**
         * @var Subscriber $subscriber
         */
        $subscriber = $this->subscriberFactory->create()->loadBySubscriberEmail(
            $email,
            (int) $this->storeManager->getWebsite()->getId()
        );

        if ($subscriber->isSubscribed()) {
            $code = $subscriber->getSubscriberConfirmCode();

            $this->subscriptionManager->unsubscribe($email, (int) $this->storeManager->getStore()->getId(), $code);
        }

        return $isKlaviyoSubscribed;
    }

    /**
     * Get customer email
     *
     * @return string|null
     */
    private function getCustomerEmail(): ?string
    {
        $customerId = $this->request->getParam('id') ?: null;

        if (!$customerId) {
            return null;
        }

        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (NoSuchEntityException $e) {
            return null;
        }

        return $customer->getEmail();
    }

    /**
     * Search profile by email
     *
     * @param string $email
     * @return array|bool
     */
    private function searchProfileByEmail(string $email): array|bool
    {
        if ($this->userInfo !== null) {
            return $this->userInfo;
        }

        $api = new KlaviyoV3Api(
            $this->klaviyoScopeSetting->getPublicApiKey(),
            $this->klaviyoScopeSetting->getPrivateApiKey(),
            $this->klaviyoScopeSetting
        );

        try {
            $this->userInfo = $api->searchProfileByEmail($email);
        } catch (Exception $e) {
            // A Klaviyo failure must not break the page, and is not a "no profile" answer
            $this->klaviyoLogger->log(sprintf('Unable to fetch Klaviyo profile: %s', $e->getMessage()));
            $this->userInfo = false;
            $this->lookupFailed = true;
        }

        return $this->userInfo;
    }
}
