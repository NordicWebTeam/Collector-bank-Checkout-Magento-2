<?php
declare(strict_types=1);


namespace Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout;

use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Cart\Item;

class Cart
{
    private array $items = [];
    private $totalAmount;
    private ?array $shippingProperties;

    /**
     * @param array      $items
     * @param int|null   $totalAmount
     * @param array|null $shippingProperties Key/value pairs Walley passes to the delivery adapter as query
     *                                       parameters (Delivery Module only). A changed value makes Walley
     *                                       fetch the delivery methods again.
     */
    public function __construct(
        array $items,
        ?int $totalAmount = null,
        ?array $shippingProperties = null
    ) {
        $this->shippingProperties = $shippingProperties ?: null;
        // Type check items
        foreach ($items as $item) {
            $this->addItem($item);
        }
    }

    private function addItem(Item $item)
    {
        $this->items[] = $item;
    }

    public function getItems() : array
    {
        return $this->items;
    }

    public function getTotalAmount()
    {
        return $this->totalAmount;
    }

    public function getShippingProperties(): ?array
    {
        return $this->shippingProperties;
    }

    public function toArray() : array
    {
        $items = array_map(function($item) {
            return $item->toArray();
        }, $this->getItems());

        $data = [
            'items' => $items,
        ];
        if ($this->shippingProperties) {
            $data['shippingProperties'] = $this->shippingProperties;
        }

        return $data;
    }
}
