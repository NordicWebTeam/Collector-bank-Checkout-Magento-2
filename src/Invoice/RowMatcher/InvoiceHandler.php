<?php

namespace Webbhuset\CollectorCheckout\Invoice\RowMatcher;

use Webbhuset\CollectorCheckout\Helper\ProductType;
use Webbhuset\CollectorCheckout\Service\Sdk\Payment\Invoice\Article\ArticleList as ArticleList;

class InvoiceHandler
{
    /**
     * @var \Webbhuset\CollectorCheckout\Data\OrderHandler
     */
    protected $orderHandler;
    /**
     * @var \Magento\Sales\Api\OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * rowMatcher constructor.
     */
    public function __construct(
        \Webbhuset\CollectorCheckout\Data\OrderHandler $orderHandler,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository
    ) {
        $this->orderHandler         = $orderHandler;
        $this->orderRepository      = $orderRepository;
    }

    /**
     *
     * Add shipping as matchingArticles
     *
     * @param ArticleList                            $matchingArticles
     * @param ArticleList                            $articleList
     * @param \Magento\Sales\Model\Order\Creditmemo  $creditMemo
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @return ArticleList
     * @throws \Webbhuset\CollectorCheckout\Exception\Exception
     */
    public function addShipping(
        ArticleList $matchingArticles,
        ArticleList $articleList,
        \Magento\Sales\Model\Order\Invoice $invoice,
        \Magento\Sales\Api\Data\OrderInterface $order
    ): ArticleList {
        // Only this invoice's shipping: an earlier invoice that wasn't captured online (shipping_captured
        // still 0) must not make a later invoice without shipping capture the whole shipping row.
        // Compared in minor units (öre/cent), like the credit memo side.
        $invoiceShippingInclTax = (int) round((float) $invoice->getShippingInclTax() * 100);

        if ($invoiceShippingInclTax > 0
            && !$order->getPayment()->getShippingCaptured()
        ) {
            // No silent capture without shipping: Magento would mark the invoice paid while Walley only
            // captured the products. Refuse when the rows aren't found, like the credit memo side.
            foreach ($this->getShippingArticles($articleList, $order, $invoiceShippingInclTax) as $shippingArticle) {
                $matchingArticles->addArticle($shippingArticle);
            }
        }

        return $matchingArticles;
    }

    /**
     * The Walley rows for the invoice's shipping, found like CreditMemoHandler does: the delivery checkout
     * fee rows saved with the order (shipments[].feeItemId), then the shipping method code, then the older
     * fixed names. The rows must add up to the invoice's shipping incl. tax.
     *
     * @return \Webbhuset\CollectorCheckout\Service\Sdk\Payment\Invoice\Article\Article[]
     * @throws \Webbhuset\CollectorCheckout\Exception\Exception
     */
    private function getShippingArticles(
        ArticleList $articleList,
        \Magento\Sales\Api\Data\OrderInterface $order,
        int $invoiceShippingInclTax
    ): array {
        $candidates = [];
        $feeItemIds = $this->getDeliveryFeeItemIds($order);
        if ($feeItemIds) {
            $articles = [];
            foreach ($feeItemIds as $feeItemId) {
                $article = $articleList->getArticleBySku($feeItemId);
                if (!$article) {
                    $articles = [];
                    break;
                }
                $articles[] = $article;
            }
            if ($articles) {
                $candidates[] = $articles;
            }
        }
        foreach ([(string) $order->getShippingMethod(), 'Frakt', 'Fragt', 'Toimituskulut'] as $id) {
            if ($id !== '' && ($article = $articleList->getArticleBySku($id))) {
                $candidates[] = [$article];
            }
        }

        foreach ($candidates as $articles) {
            $total = 0;
            foreach ($articles as $article) {
                $total += (int) round((float) $article->getUnitPrice() * 100) * (int) $article->getQuantity();
            }
            if ($total === $invoiceShippingInclTax) {
                return $articles;
            }
        }

        throw new \Webbhuset\CollectorCheckout\Exception\Exception(
            __('The shipping row on the Walley invoice does not match this invoice\'s shipping. Please capture this invoice in the merchant portal.')
        );
    }

    /**
     * @return string[]
     */
    private function getDeliveryFeeItemIds(\Magento\Sales\Api\Data\OrderInterface $order): array
    {
        if (!$order instanceof \Magento\Sales\Model\Order) {
            return [];
        }
        $data = json_decode((string) json_encode($this->orderHandler->getDeliveryCheckoutShipmentData($order)), true);
        $ids = [];
        foreach ((array) ($data['shipments'] ?? []) as $shipment) {
            if (is_array($shipment) && !empty($shipment['feeItemId'])) {
                $ids[] = (string) $shipment['feeItemId'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     *
     * Add decimal rounding to matchingArticles
     *
     * @param ArticleList                            $matchingArticles
     * @param ArticleList                            $articleList
     * @param \Magento\Sales\Model\Order\Creditmemo  $creditMemo
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @return ArticleList
     */
    public function addDecimalRounding(
        ArticleList $matchingArticles,
        ArticleList $articleList
    ): ArticleList {
        $decimalRounding = $articleList->getArticleBySku(\Webbhuset\CollectorCheckout\Gateway\Config::CURRENCY_ROUNDING_SKU);

        if ($decimalRounding) {
            $matchingArticles->addArticle($decimalRounding);
        }

        return $matchingArticles;
    }

    /**
     * isDecimalRoundingInvoiced checks if decimal rounding has been invoiced on the invoice
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @return bool
     */
    public function isDecimalRoundingInvoiced(
        \Magento\Sales\Api\Data\OrderInterface $order
    ) {
        return $this->orderHandler->getDecimalRoundingInvoiced($order);
    }

    /**
     * setDecimalRoundingIsInvoiced set on the order that decimal rounding has been invoiced
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     */
    public function setDecimalRoundingIsInvoiced(
        \Magento\Sales\Api\Data\OrderInterface $order
    ):void {
        $this->orderHandler->setDecimalRoundingInvoiced($order);
    }
}
