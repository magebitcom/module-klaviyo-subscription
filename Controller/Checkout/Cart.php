<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   https://magebit.com/code-license
 */

declare(strict_types=1);

namespace Magebit\KlaviyoSubscription\Controller\Checkout;

use Klaviyo\Reclaim\Controller\Checkout\Cart as KlaviyoCart;
use Magebit\KlaviyoSubscription\Model\ReclaimQuoteResolver;
use Magento\Checkout\Model\Cart as CartModel;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Quote\Model\QuoteRepository;

class Cart extends KlaviyoCart
{
    /**
     * @param Session $customerSession
     * @param CartModel $cart
     * @param Context $context
     * @param QuoteRepository $quoteRepository
     * @param QuoteIdMaskFactory $quoteIdMaskFactory
     * @param ReclaimQuoteResolver $reclaimQuoteResolver
     * @param CheckoutSession $checkoutSession
     */
    public function __construct(
        private readonly Session $customerSession,
        CartModel $cart,
        Context $context,
        QuoteRepository $quoteRepository,
        QuoteIdMaskFactory $quoteIdMaskFactory,
        private readonly ReclaimQuoteResolver $reclaimQuoteResolver,
        private readonly CheckoutSession $checkoutSession
    ) {
        parent::__construct(
            $cart,
            $context,
            $quoteRepository,
            $quoteIdMaskFactory
        );
    }

    /**
     * Controller execute method
     *
     * @return Redirect
     */
    public function execute()
    {
        $params = $this->request->getParams();
        $quoteId = isset($params['quote_id']) && is_string($params['quote_id']) ? $params['quote_id'] : '';
        // The link token (a masked guest cart id is a bearer token) must not end up in the cart page URL
        unset($params['quote_id']);

        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('checkout/cart', ['_query' => $params]);

        // A customer's cart link only works for that customer: send visitors to log in first and
        // bring them back to this link afterwards, without looking at the quote it names
        if ($this->reclaimQuoteResolver->decodeCustomerId($quoteId) !== null
            && !$this->reclaimQuoteResolver->isCurrentCustomerIdentifier($quoteId)
        ) {
            if (!$this->customerSession->isLoggedIn()) {
                $linkUrl = $this->_url->getCurrentUrl();
                $this->customerSession->setBeforeAuthUrl($linkUrl);
                $this->customerSession->setAfterAuthUrl($linkUrl);
                $redirect->setPath('customer/account/login');
            }

            return $redirect;
        }

        $sourceQuote = $this->reclaimQuoteResolver->resolve($quoteId);
        if ($sourceQuote === null) {
            return $redirect;
        }

        if ($this->cart->getItemsCount()) {
            // Ask whether to merge or replace; the popup reads the link from the session, not the URL
            $this->checkoutSession->setData(ReclaimQuoteResolver::SESSION_PENDING_QUOTE_ID, $quoteId);

            return $redirect;
        }

        $quote = $this->cart->getQuote();

        $customer = $this->customerSession->getCustomer();
        $quote->setCustomerId($customer->getId());
        $quote->setCustomerEmail($customer->getEmail());

        $this->quoteRepository->save(
            $quote->merge($sourceQuote)->collectTotals()
        );

        return $redirect;
    }
}
