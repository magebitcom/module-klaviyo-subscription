<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   https://magebit.com/code-license
 */

declare(strict_types=1);

namespace Magebit\KlaviyoSubscription\Controller\Checkout;

use Magebit\KlaviyoSubscription\Model\ReclaimQuoteResolver;
use Magento\Checkout\Model\Cart;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteRepository;

/**
 * Merge carts from Klaviyo controller
 */
class MergeCarts implements HttpPostActionInterface
{
    /**
     * @param Session $customerSession
     * @param RedirectFactory $resultRedirectFactory
     * @param Cart $cart
     * @param QuoteRepository $quoteRepository
     * @param RequestInterface $request
     * @param FormKeyValidator $formKeyValidator
     * @param ReclaimQuoteResolver $reclaimQuoteResolver
     */
    public function __construct(
        private readonly Session $customerSession,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly Cart $cart,
        private readonly QuoteRepository $quoteRepository,
        private readonly RequestInterface $request,
        private readonly FormKeyValidator $formKeyValidator,
        private readonly ReclaimQuoteResolver $reclaimQuoteResolver
    ) {
    }

    /**
     * Controller execute method
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('checkout/cart');

        if (!$this->formKeyValidator->validate($this->request)) {
            return $redirect;
        }

        if ($this->request->getParam('replace')) {
            $this->_replaceCart();

            return $redirect;
        }

        $this->_mergeCart();

        return $redirect;
    }

    /**
     * Replace current cart with cart from Klaviyo.
     *
     * @return void
     */
    private function _replaceCart(): void
    {
        $sourceQuote = $this->_getQuote();

        if (!$sourceQuote) {
            return;
        }

        $quote = $this->cart->getQuote();
        $quote->removeAllItems();

        $this->quoteRepository->save(
            $quote->merge($sourceQuote)->collectTotals()
        );
    }

    /**
     * Merge cart from Klaviyo with current cart.
     *
     * @return void
     */
    private function _mergeCart(): void
    {
        $sourceQuote = $this->_getQuote();

        if (!$sourceQuote) {
            return;
        }

        $quote = $this->cart->getQuote();

        $customer = $this->customerSession->getCustomer();
        $quote->setCustomerId($customer->getId());
        $quote->setCustomerEmail($customer->getEmail());

        $this->quoteRepository->save(
            $quote->merge($sourceQuote)->collectTotals()
        );
    }

    /**
     * Get cart from Klaviyo params.
     *
     * A `kx_identifier_` value resolves only for the logged-in customer it names.
     *
     * @return Quote|null
     */
    private function _getQuote(): ?Quote
    {
        $quoteId = $this->request->getParam('quoteId');

        return is_string($quoteId) ? $this->reclaimQuoteResolver->resolve($quoteId) : null;
    }
}
