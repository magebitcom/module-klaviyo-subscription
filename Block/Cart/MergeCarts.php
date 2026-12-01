<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   https://magebit.com/code-license
 */

declare(strict_types=1);

namespace Magebit\KlaviyoSubscription\Block\Cart;

use Magebit\KlaviyoSubscription\Model\ReclaimQuoteResolver;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * Exposes quote merge eligibility for the cart merge modal.
 */
class MergeCarts extends Template
{
    /**
     * @var string|null|false false until the pending link has been read from the session
     */
    private string|null|false $mergeQuoteId = false;

    /**
     * @param Context $context
     * @param CheckoutSession $checkoutSession
     * @param ReclaimQuoteResolver $reclaimQuoteResolver
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly CheckoutSession $checkoutSession,
        private readonly ReclaimQuoteResolver $reclaimQuoteResolver,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Whether the Klaviyo link the visitor just opened can be merged into their cart.
     *
     * @return bool
     */
    public function isMergeAllowedForRequest(): bool
    {
        return $this->getRequestedQuoteId() !== null;
    }

    /**
     * Klaviyo link value the popup posts back, or null when there is nothing to ask about.
     *
     * The value is put in the session by the reclaim controller and read once. A customer link
     * is only returned to the logged-in customer it names.
     *
     * @return string|null
     */
    public function getRequestedQuoteId(): ?string
    {
        if ($this->mergeQuoteId === false) {
            $quoteId = $this->checkoutSession->getData(ReclaimQuoteResolver::SESSION_PENDING_QUOTE_ID, true);
            $this->mergeQuoteId = is_string($quoteId) && $this->reclaimQuoteResolver->resolve($quoteId) !== null
                ? $quoteId
                : null;
        }

        return $this->mergeQuoteId;
    }

    /**
     * URL the merge / replace choice is posted to.
     *
     * @return string
     */
    public function getMergeUrl(): string
    {
        return $this->getUrl('magebitReclaim/checkout/mergeCarts');
    }
}
