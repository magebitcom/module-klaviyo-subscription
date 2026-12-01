<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   https://magebit.com/code-license
 */

declare(strict_types=1);

namespace Magebit\KlaviyoSubscription\Model;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Quote\Model\QuoteRepository;

/**
 * Resolves the quote a Klaviyo cart-rebuild link points at.
 *
 * Klaviyo links carry either a masked guest quote id or `kx_identifier_<base64(customer id)>`.
 * Customer ids are sequential, so the second form is not a secret: a customer's quote is only
 * resolved for that same customer while logged in.
 */
class ReclaimQuoteResolver
{
    public const CUSTOMER_IDENTIFIER_PREFIX = 'kx_identifier_';

    /**
     * Checkout session key holding the link a visitor with a non-empty cart is asked about.
     */
    public const SESSION_PENDING_QUOTE_ID = 'magebit_klaviyo_pending_reclaim_quote_id';

    /**
     * @param CustomerSession $customerSession
     * @param CheckoutSession $checkoutSession
     * @param QuoteRepository $quoteRepository
     * @param QuoteIdMaskFactory $quoteIdMaskFactory
     */
    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly CheckoutSession $checkoutSession,
        private readonly QuoteRepository $quoteRepository,
        private readonly QuoteIdMaskFactory $quoteIdMaskFactory
    ) {
    }

    /**
     * Whether the value is a `kx_identifier_` (customer) link rather than a masked guest quote id.
     *
     * @param string $quoteId
     * @return bool
     */
    public function isCustomerIdentifier(string $quoteId): bool
    {
        return str_starts_with($quoteId, self::CUSTOMER_IDENTIFIER_PREFIX);
    }

    /**
     * Decode the customer id of a `kx_identifier_` value; null when it is not a well-formed one.
     *
     * @param string $quoteId
     * @return int|null
     */
    public function decodeCustomerId(string $quoteId): ?int
    {
        if (!$this->isCustomerIdentifier($quoteId)) {
            return null;
        }

        // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
        $decoded = base64_decode(substr($quoteId, strlen(self::CUSTOMER_IDENTIFIER_PREFIX)), true);
        if ($decoded === false || !preg_match('/^[1-9]\d{0,9}$/', $decoded)) {
            return null;
        }

        return (int) $decoded;
    }

    /**
     * Whether the logged-in customer is exactly the customer a `kx_identifier_` value names.
     *
     * @param string $quoteId
     * @return bool
     */
    public function isCurrentCustomerIdentifier(string $quoteId): bool
    {
        $customerId = $this->decodeCustomerId($quoteId);

        return $customerId !== null
            && $this->customerSession->isLoggedIn()
            && (int) $this->customerSession->getCustomerId() === $customerId;
    }

    /**
     * Resolve the quote of a Klaviyo link that may be copied into the visitor's cart.
     *
     * Returns null when the link is malformed, names another customer, the quote is gone,
     * inactive, already used for an order, or is the visitor's own current cart.
     *
     * @param string $quoteId
     * @return Quote|null
     */
    public function resolve(string $quoteId): ?Quote
    {
        if ($quoteId === '') {
            return null;
        }

        try {
            if ($this->isCustomerIdentifier($quoteId)) {
                if (!$this->isCurrentCustomerIdentifier($quoteId)) {
                    return null;
                }

                $quote = $this->quoteRepository->getActiveForCustomer($this->decodeCustomerId($quoteId));
            } else {
                /** @phpstan-ignore-next-line */
                $realQuoteId = $this->quoteIdMaskFactory->create()->load($quoteId, 'masked_id')->getQuoteId();
                if (!$realQuoteId) {
                    return null;
                }

                $quote = $this->quoteRepository->get((int) $realQuoteId);
            }
        } catch (NoSuchEntityException) {
            return null;
        }

        return $quote instanceof Quote && $this->isMergeAllowed($quote) ? $quote : null;
    }

    /**
     * Prevent merging quotes that are inactive, already used for an order, or the current cart itself.
     *
     * @param Quote $quote
     * @return bool
     */
    private function isMergeAllowed(Quote $quote): bool
    {
        if (!$quote->getIsActive() || $quote->getReservedOrderId()) {
            return false;
        }

        $currentQuoteId = $this->checkoutSession->getQuoteId();

        return !$currentQuoteId || (int) $currentQuoteId !== (int) $quote->getId();
    }
}
