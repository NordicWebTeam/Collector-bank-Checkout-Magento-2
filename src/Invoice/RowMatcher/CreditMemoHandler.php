<?php

namespace Webbhuset\CollectorCheckout\Invoice\RowMatcher;

use Webbhuset\CollectorCheckout\Helper\ProductType;
use Webbhuset\CollectorCheckout\Service\Sdk\Payment\Invoice\Article\ArticleList as ArticleList;

class CreditMemoHandler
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
    public function addShipping (
        ArticleList $matchingArticles,
        ArticleList $articleList,
        \Magento\Sales\Model\Order\Creditmemo $creditMemo,
        \Magento\Sales\Api\Data\OrderInterface $order
    ): ArticleList {

        $orderShippingAmount = round($order->getShippingAmount(),2);
        $creditMemoShippingAmount = round($creditMemo->getShippingAmount(), 2);

        if ($creditMemoShippingAmount > 0
            && $orderShippingAmount != $creditMemoShippingAmount
        ) {
            throw new \Webbhuset\CollectorCheckout\Exception\Exception(
                __('Can only refund the whole shipping amount. Please use the merchant portal for other cases.')
            );
        }

        if ($creditMemoShippingAmount > 0
            && $orderShippingAmount == $creditMemoShippingAmount
        ) {
            foreach ($this->getShippingArticles($articleList, $creditMemo, $order) as $shippingArticle) {
                $matchingArticles->addArticle($shippingArticle);
            }
        }

        return $matchingArticles;
    }


    /**
     * WAL-50: find the Walley rows for the order's shipping, and refuse rather than send a refund without them.
     * Delivery checkout: the fee rows saved with the order (shipments[].feeItemId). Otherwise: the shipping
     * method code (the id checkout sends for shipping), then the older fixed names. The rows must add up to the
     * credit memo's shipping including tax, so a product row with the same id is never refunded as shipping.
     *
     * @return \Webbhuset\CollectorCheckout\Service\Sdk\Payment\Invoice\Article\Article[]
     * @throws \Webbhuset\CollectorCheckout\Exception\Exception
     */
    private function getShippingArticles(
        ArticleList $articleList,
        \Magento\Sales\Model\Order\Creditmemo $creditMemo,
        \Magento\Sales\Api\Data\OrderInterface $order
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

        // The Walley shipping rows are the gross fee; a shipping discount would then be refunded too
        if ((float) $order->getShippingDiscountAmount() > 0) {
            throw new \Webbhuset\CollectorCheckout\Exception\Exception(
                __('Refunding shipping on an order with a shipping discount is not supported. Please use the merchant portal for this refund.')
            );
        }

        // Compare in minor units (öre/cent)
        $shippingInclTax = (int) round((float) $creditMemo->getShippingInclTax() * 100);
        foreach ($candidates as $articles) {
            $total = 0;
            foreach ($articles as $article) {
                $total += (int) round((float) $article->getUnitPrice() * 100) * (int) $article->getQuantity();
            }
            if ($total === $shippingInclTax) {
                return $articles;
            }
        }

        throw new \Webbhuset\CollectorCheckout\Exception\Exception(
            __('The shipping row was not found on the Walley invoice. Please use the merchant portal for this refund.')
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
    public function addDecimalRounding (
        ArticleList $matchingArticles,
        ArticleList $articleList,
        \Magento\Sales\Model\Order\Creditmemo $creditMemo,
        \Magento\Sales\Api\Data\OrderInterface $order
    ): ArticleList {
        if (!$this->orderHandler->getDecimalRoundingCredited($order)) {
            $decimalRounding = $articleList->getDecimalRounding();
            if ($decimalRounding) {
                $this->orderHandler->setDecimalRoundingCredited($order);
                $this->orderRepository->save($order);
                $matchingArticles->addArticle($decimalRounding);
            }
        }

        return $matchingArticles;
    }
}
