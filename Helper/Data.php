<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   https://magebit.com/code-license
 */

declare(strict_types=1);

namespace Magebit\KlaviyoSubscription\Helper;

use Exception;
use Klaviyo\Reclaim\Helper\Data as Origin;
use Klaviyo\Reclaim\Helper\Logger;
use Klaviyo\Reclaim\Helper\ScopeSetting;
use Magebit\KlaviyoSubscription\KlaviyoV3Sdk\KlaviyoV3Api;
use Magento\Customer\Api\CustomerRepositoryInterface as CustomerRepository;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Exception\NoSuchEntityException;

class Data extends Origin
{
    /**
     * @param Context $context
     * @param Logger $klaviyoLogger
     * @param ScopeSetting $klaviyoScopeSetting
     * @param CustomerRepository $customerRepository
     */
    public function __construct(
        Context $context,
        Logger $klaviyoLogger,
        ScopeSetting $klaviyoScopeSetting,
        private readonly CustomerRepository $customerRepository
    ) {
        parent::__construct(
            $context,
            $klaviyoLogger,
            $klaviyoScopeSetting
        );
    }

    /**
     * @param string $email
     * @return bool|array|string|null
     */
    public function unsubscribeSmSFromKlaviyoList(string $email): bool|array|string|null
    {
        $api = $this->buildKlaviyoV3Api();
        try {
            $user = $api->searchProfileByEmail($email);
        } catch (Exception $e) {
            $this->_klaviyoLogger->log(sprintf('Unable to unsubscribe, profile lookup failed: %s', $e->getMessage()));

            return false;
        }

        if (!isset($user['response']['data'][0]['attributes']['phone_number'])) {
            $this->_klaviyoLogger->log(
                sprintf('Unable to unsubscribe, phone number is missing on profile %s', $this->getProfileId($user))
            );

            return false;
        }
        $phoneNumber = $user['response']['data'][0]['attributes']['phone_number'];
        try {
            $response = $api->unsubscribeSmSFromKlaviyoList($email, $phoneNumber);
        } catch (Exception $e) {
            $this->_klaviyoLogger->log(
                sprintf('Unable to unsubscribe profile %s: %s', $this->getProfileId($user), $e->getMessage())
            );
            $response = false;
        }

        return $response;
    }

    /**
     * @param string $email
     * @param string $telephone
     * @return array|false|null|string
     */
    public function subscribeSmSToKlaviyoList(string $email, string $telephone): bool|array|string|null
    {
        $api = $this->buildKlaviyoV3Api();

        $listId = $this->_klaviyoScopeSetting->getConsentAtCheckoutSMSListId();

        try {
            $response = $api->subscribeSmSToKlaviyoList($email, $telephone, $listId);
        } catch (Exception $e) {
            $this->_klaviyoLogger->log(sprintf('Unable to subscribe to SMS list %s: %s', $listId, $e->getMessage()));
            $response = false;
        }

        return $response;
    }

    /**
     * Save SMS subscription extension attribute on customer.
     *
     * @param string $email
     * @param bool $isSmsSubscribed
     * @return void
     */
    public function saveSmsSubscriptionAttribute(string $email, bool $isSmsSubscribed): void
    {
        try {
            $customer = $this->customerRepository->get($email);
        } catch (NoSuchEntityException $e) {
            return;
        }

        $customer->getExtensionAttributes()->setIsSmsSubscribed($isSmsSubscribed);
        try {
            $this->customerRepository->save($customer);
        } catch (Exception $e) {
            $this->_logger->error($e->getMessage());
        }
    }

    /**
     * Check if the customer is subscribed to SMS.
     *
     * An unknown state (failed Klaviyo lookup) is reported as "not subscribed"; callers that act on
     * the answer, e.g. to unsubscribe, should use {@see getSmsSubscriptionState()} instead.
     *
     * @param string $email
     * @return bool
     */
    public function isCustomerSubscribed($email): bool
    {
        return $this->getSmsSubscriptionState((string) $email) === true;
    }

    /**
     * SMS marketing consent of the profile: true / false, or null when Klaviyo could not be asked.
     *
     * A missing profile or missing consent is a known "not subscribed"; only a failed lookup
     * (timeout, rate limit, 5xx) is unknown.
     *
     * @param string $email
     * @return bool|null
     */
    public function getSmsSubscriptionState(string $email): ?bool
    {
        $api = $this->buildKlaviyoV3Api();

        try {
            $user = $api->searchProfileByEmail($email);
        } catch (Exception $e) {
            $this->_klaviyoLogger->log(
                sprintf('Unable to fetch SMS consent, profile lookup failed: %s', $e->getMessage())
            );

            return null;
        }

        if (!isset($user['response']['data'][0]['attributes']['subscriptions']['sms']['marketing']['consent'])) {
            $this->_klaviyoLogger->log(
                sprintf('Unable to fetch, sms consent is missing on profile %s', $this->getProfileId($user))
            );

            return false;
        }

        $consent = $user['response']['data'][0]['attributes']['subscriptions']['sms']['marketing']['consent'];

        return $consent === KlaviyoV3Api::SUBSCRIBE;
    }

    /**
     * Klaviyo profile id of a {@see KlaviyoV3Api::searchProfileByEmail()} result, for logging.
     *
     * Only the id is logged: the profile itself holds name, phone and custom properties.
     *
     * @param array|bool $user
     * @return string
     */
    public function getProfileId(array|bool $user): string
    {
        return is_array($user) && isset($user['profile_id']) ? (string) $user['profile_id'] : 'none';
    }

    /**
     * Use this module's client, with short timeouts and bounded retries, for every helper call.
     *
     * Upstream calls made through this helper (newsletter subscribe/unsubscribe, event tracking)
     * run inside storefront requests too.
     *
     * @param int|string|null $storeId
     * @return KlaviyoV3Api
     */
    protected function buildKlaviyoV3Api($storeId = null): KlaviyoV3Api
    {
        return new KlaviyoV3Api(
            $this->_klaviyoScopeSetting->getPublicApiKey($storeId),
            $this->_klaviyoScopeSetting->getPrivateApiKey($storeId),
            $this->_klaviyoScopeSetting
        );
    }
}
