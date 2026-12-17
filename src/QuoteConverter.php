<?php

namespace Webbhuset\CollectorCheckout;

use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\App\ObjectManager;
use Magento\Quote\Model\Quote;
use Webbhuset\CollectorCheckout\Config\Source\Customer\DefaultType;
use Webbhuset\CollectorCheckout\Model\Voucher\QuoteVoucherTotals;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Cart;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Cart\Item;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Customer\InitializeCustomer;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Fees;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Fees\Fee;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\CartFactory;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Cart\ItemFactory;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Customer\InitializeCustomerFactory;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\FeesFactory;
use Webbhuset\CollectorCheckout\Service\Sdk\Checkout\Checkout\Fees\FeeFactory;

class QuoteConverter
{
    protected $taxConfig;
    protected $taxCalculator;
    protected $scopeConfig;
    protected $configurationHelper;
    protected $config;
    /**
     * @var CustomerRepositoryInterface
     */
    private CustomerRepositoryInterface $customerRepository;
    /**
     * @var AddressRepositoryInterface
     */
    private AddressRepositoryInterface $addressRepository;
    /**
     * @var Data\QuoteHandler
     */
    private Data\QuoteHandler $quoteHandler;
    private CartFactory $cartFactory;
    private ItemFactory $itemFactory;
    private FeesFactory $feesFactory;
    private FeeFactory $feeFactory;
    private InitializeCustomerFactory $initializeCustomerFactory;
    private QuoteVoucherTotals $quoteVoucherTotals;

    public function __construct(
        \Magento\Tax\Model\Config $taxConfig,
        \Magento\Tax\Model\Calculation $taxCalculator,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Webbhuset\CollectorCheckout\Data\QuoteHandler $quoteHandler,
        CustomerRepositoryInterface $customerRepository,
        AddressRepositoryInterface $addressRepository,
        \Magento\Catalog\Helper\Product\Configuration $configurationHelper,
        \Webbhuset\CollectorCheckout\Config\ConfigFactory $config,
        CartFactory $cartFactory,
        ItemFactory $itemFactory,
        FeesFactory $feesFactory,
        FeeFactory $feeFactory,
        InitializeCustomerFactory $initializeCustomerFactory,
        ?QuoteVoucherTotals $quoteVoucherTotals = null
    ) {
        $this->taxConfig            = $taxConfig;
        $this->taxCalculator        = $taxCalculator;
        $this->scopeConfig          = $scopeConfig;
        $this->configurationHelper  = $configurationHelper;
        $this->config               = $config;
        $this->customerRepository   = $customerRepository;
        $this->addressRepository = $addressRepository;
        $this->quoteHandler = $quoteHandler;
        $this->cartFactory = $cartFactory;
        $this->itemFactory = $itemFactory;
        $this->feesFactory = $feesFactory;
        $this->feeFactory = $feeFactory;
        $this->initializeCustomerFactory = $initializeCustomerFactory;
        $this->quoteVoucherTotals = $quoteVoucherTotals
            ?? ObjectManager::getInstance()->get(QuoteVoucherTotals::class);
    }

    public function getCart(\Magento\Quote\Model\Quote $quote) : Cart
    {
        $quoteItems = $quote->getAllVisibleItems();
        $items = [];

        foreach ($quoteItems as $quoteItem) {
            if (\Magento\Bundle\Model\Product\Type::TYPE_CODE === $quoteItem->getProductType()) {
                $items = array_merge($items, $this->extractBundleQuoteItem($quoteItem));
            } else {
                $items = array_merge($items, $this->extractQuoteItem($quoteItem));
            }
        }

        $roundingError = $this->addRoundingError($quote, $items);
        if ($roundingError) {
            $items = array_merge($items, [$roundingError]);
        }
        $items = $this->renameDuplicates($items);
        $cart = $this->cartFactory->create([
            'items' => $items,
            'shippingProperties' => $this->getShippingProperties($quote),
        ]);

        return $cart;
    }

    /**
     * WAL-49: With the custom delivery adapter, Walley fetches delivery methods from Magento again only when
     * the cart it receives changes. A coupon that only gives free shipping leaves the items unchanged, so the
     * iframe kept the old delivery prices while the Magento total dropped, and the purchase was refused.
     * Send a key built from the quote's shipping-relevant state: when it changes, the cart update differs,
     * Walley refetches the delivery methods. Walley passes the key to the adapter as a query parameter, which
     * the delivery controller ignores. The frontend suspends/resumes the iframe around coupon changes so the
     * new delivery fees are loaded.
     *
     * @param Quote $quote
     * @return array|null
     */
    public function getShippingProperties(Quote $quote): ?array
    {
        $config = $this->config->create(['storeId' => (int)$quote->getStoreId()]);
        if (!$config->getIsDeliveryCheckoutActive() || !$config->getIsCustomDeliveryAdapter()) {
            return null;
        }

        $shippingAddress = $quote->getShippingAddress();
        $state = [
            (string)$quote->getCouponCode(),
            (string)$quote->getAppliedRuleIds(),
            (string)$shippingAddress->getAppliedRuleIds(),
            (int)(bool)$shippingAddress->getFreeShipping(),
            number_format((float)$shippingAddress->getShippingDiscountAmount(), 2, '.', ''),
        ];

        return ['magentoShippingRules' => substr(hash('sha256', implode('|', $state)), 0, 16)];
    }

    protected function renameDuplicates($items)
    {
        $duplicates = [];

        foreach ($items as $item) {
            $sku = $item->getId();

            if (!isset($duplicates[$sku])) {
                $duplicates[$sku] = 0;
            } else {
                $duplicates[$sku] = $duplicates[$sku]+1;
                $num = $duplicates[$sku];

                $newSku = $sku . "-" . $num;
                $item->setId($newSku);
            }
        }

        return $items;
    }

    protected function extractQuoteItem($quoteItem)
    {
        $items[] = $this->getCartItem($quoteItem);

        if ((float)$quoteItem->getDiscountAmount()) {
            $items[] = $this->getDiscountItem($quoteItem);
        }

        return $items;
    }

    protected function extractBundleQuoteItem($quoteItem)
    {
        $items = [];

        $childrenTotal = 0;
        foreach ($quoteItem->getChildren() as $child) {
            $childrenItem = $this->getCartItem(
                $child,
                "- ",
                false,
                $quoteItem->getQty()
            );

            $items[] = $childrenItem;
            $childrenTotal += $childrenItem->getUnitPrice();
            if ((float)$child->getDiscountAmount()) {
                $items[] = $this->getDiscountItem(
                    $child,
                    '- ' . __('Discount: '),
                    $quoteItem->getQty()
                );
            }
        }
        $bundleParent = [];
        $bundleParent[] = ($childrenTotal > 0) ?
            $this->getCartItem($quoteItem, "", true) :
            $this->getCartItem($quoteItem);

        $items = array_merge($bundleParent, $items);
        if ((float)$quoteItem->getDiscountAmount()) {
            $items[] = $this->getDiscountItem($quoteItem, __('Discount: '));
        }

        return $items;
    }

    protected function addRoundingError(\Magento\Quote\Model\Quote $quote, $items)
    {
        $collectorCheckoutSum = $this->sumItems($items) + $this->sumFees($this->getFees($quote));
        // Vouchers are deducted by Walley, so the cart sent to Walley is compared without them.
        // Read before the grand total, it may collect totals
        $voucherAmount = $this->quoteVoucherTotals->getAmount($quote);
        $quoteSum = (float) $quote->getGrandTotal() + $voucherAmount;

        $roundingError = round($quoteSum - $collectorCheckoutSum, 2);
        if (!($roundingError != 0 && abs($roundingError) < 0.1)) {
            return false;
        }

        return $this->itemFactory->create([
            'id' => \Webbhuset\CollectorCheckout\Gateway\Config::CURRENCY_ROUNDING_SKU,
            'description' => __("Currency rounding"),
            'unitPrice' => $roundingError,
            'quantity' => 1,
            'vat' => 0,
            'requiresElectronicId' => false,
            'sku' => \Webbhuset\CollectorCheckout\Gateway\Config::CURRENCY_ROUNDING_SKU
        ]);
    }

    public function getCartItem(
        \Magento\Quote\Model\Quote\Item $quoteItem,
        $prefix = "",
        $priceIsZero = false,
        $parentQty = 1
    )
    : Item
    {
        $optionText = $this->getSelectedOptionText($quoteItem);

        $id                     = (string) $prefix . $quoteItem->getSku();
        $description            = (string) $quoteItem->getName() . $optionText;
        $unitPrice              = ($priceIsZero) ? 0.00 : (float) $quoteItem->getPriceInclTax();
        $weight                 = (float) $quoteItem->getWeight();
        $quantity               = (int) $quoteItem->getQty() * $parentQty;
        $vat                    = (float) $quoteItem->getTaxPercent();
        $requiresElectronicId   = (bool) $this->requiresElectronicId($quoteItem);
        $sku                    = (string) $quoteItem->getItemId();

        $item = $this->itemFactory->create([
            'id' => $id,
            'description' => $description,
            'unitPrice' => round($unitPrice, 2),
            'quantity' => $quantity,
            'vat' => $vat,
            'requiresElectronicId' => $requiresElectronicId,
            'sku' => $sku,
            'weight' => $weight
        ]);

        return $item;
    }

    public function getDiscountItem(
        \Magento\Quote\Model\Quote\Item $quoteItem,
        $prefix = "",
        $parentQty = 1
    ) {
        $discountAmount = $quoteItem->getDiscountAmount();
        $taxPercent = $quoteItem->getTaxPercent();
        $priceIncludesTax = $this->scopeConfig->getValue(
            \Magento\Tax\Model\Config::CONFIG_XML_PATH_PRICE_INCLUDES_TAX,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        );

        $discountTax = 0;
        if ($taxPercent && !$priceIncludesTax) {
            $discountTax = ($discountAmount * $taxPercent / 100);
        }

        $id                     = (string) $prefix . $quoteItem->getSku();
        $description            = (string) __('Discount');
        $unitPrice              = (float) ($discountAmount + $discountTax) * -1;
        $quantity               = (int) $quoteItem->getQty() * $parentQty;
        $vat                    = (float) $quoteItem->getTaxPercent();

        $item = $this->itemFactory->create([
            'id' => $id,
            'description' => $description,
            'unitPrice' => round($unitPrice/$quantity, 2),
            'quantity' => $quantity,
            'vat' => $vat,
            'requiresElectronicId' => null,
            'sku' => $quoteItem->getItemId() . ":discount"
        ]);

        return $item;
    }

    public function getFees(\Magento\Quote\Model\Quote $quote) : Fees
    {
        $shippingFee        = $this->getShippingFee($quote);
        $directInvoiceFee   = $this->getDirectInvoiceFee($quote);

        $fees = $this->feesFactory->create([
            'shippingFee' => $shippingFee,
            'directInvoiceFee' => $directInvoiceFee
        ]);

        return $fees;
    }

    public function getFallbackFees(\Magento\Quote\Model\Quote $quote): array
    {
        $shippingFee = $this->getShippingFallbackFee($quote);
        return [
            'provider' => "MerchantFallback",
            "shippingFee" => $shippingFee->getUnitPrice(),
            "shipments" => [
                [
                    "id" => $shippingFee->getId(),
                    "feeItemId" => $shippingFee->getId(),
                    "shippingChoice" => [
                        "id" => $shippingFee->getId(),
                        "name" => $shippingFee->getDescription(),
                        "fee" => $shippingFee->getUnitPrice(),
                        "vat" => $shippingFee->getVat(),
                    ]
                ]
            ]
        ];
    }

    public function getShippingFallbackFee(\Magento\Quote\Model\Quote $quote)
    {
        $shippingAddress = $quote->getShippingAddress();
        $method = $shippingAddress->getShippingMethod();
        if (!$method) {
            return null;
        }

        $config         = $this->config->create();

        $id          = (string) $config->getDeliveryCheckoutFallbackTitle();
        $description = (string) $config->getDeliveryCheckoutFallbackDescription();
        $unitPrice   = (float) $config->getDeliveryCheckoutFallbackPrice();
        $vatPercent  = (float) $this->getShippingTaxPercent($quote);

        $fee = $this->feeFactory->create([
            'id' => $id,
            'description' => $description,
            'unitPrice' => $unitPrice,
            'vat' => $vatPercent,
            'sku' => 'shipping'
        ]);

        return $fee;
    }

    public function getShippingFee(\Magento\Quote\Model\Quote $quote)
    {
        $shippingAddress = $quote->getShippingAddress();
        $method = $shippingAddress->getShippingMethod();
        if (!$method) {
            return null;
        }

        $id          = (string) $method;
        $description = ((string) $shippingAddress->getShippingDescription()) ? ((string) $shippingAddress->getShippingDescription()) : (string) $method;
        $unitPrice   = (float) $shippingAddress->getShippingInclTax();
        $vatPercent  = (float) $this->getShippingTaxPercent($quote);

        $fee = $this->feeFactory->create([
            'id' => $id,
            'description' => $description,
            'unitPrice' => $unitPrice,
            'vat' => $vatPercent,
            'sku' => 'shipping'
        ]);

        return $fee;
    }

    public function getShippingTaxPercent(\Magento\Quote\Model\Quote $quote) : float
    {
        $request = $this->taxCalculator->getRateRequest(
            $quote->getShippingAddress(),
            $quote->getBillingAddress(),
            $quote->getCustomerTaxClassId(),
            $quote->getStoreId()
        );

        $shippingTaxClassId = $this->taxConfig->getShippingTaxClass($quote->getStoreId());
        $vatPercent = (float) $this->taxCalculator->getRate($request->setProductClassId($shippingTaxClassId));

        return $vatPercent;
    }

    public function getDirectInvoiceFee(\Magento\Quote\Model\Quote $quote)
    {
        return null;
    }

    public function getInitializeCustomer(\Magento\Quote\Model\Quote $quote)
    {
        $email                          = (string) $this->getEmail($quote);
        $mobilePhoneNumber              = (string) $this->getMobilePhoneNumber($quote);
        $nationalIdentificationNumber   = (string) $this->getNationalIdentificationNumber($quote);
        $postalCode                     = (string) $this->getPostalCode($quote);
        $deliveryAddress                = $this->getDeliveryAddress($quote);
        $customerType                   = $this->quoteHandler->getCustomerType($quote) ? $this->quoteHandler->getCustomerType($quote): DefaultType::PRIVATE_CUSTOMERS;

        // Email and mobile phone number are required. If we don't have both, we return null
        if ($email && $mobilePhoneNumber) {
            $customer = $this->initializeCustomerFactory->create([
                'email' => $email,
                'mobilePhoneNumber' => $mobilePhoneNumber,
                'nationalIdentificationNumber' => $nationalIdentificationNumber,
                'postalCode' => $postalCode,
                'deliveryAddress' => $deliveryAddress,
                'customerType' => $customerType
            ]);

            return $customer;
        }

        return null;
    }

    public function getEmail(\Magento\Quote\Model\Quote $quote)
    {
        $shippingAddress = $quote->getShippingAddress();
        $email = $quote->getCustomerEmail() ?? $shippingAddress->getEmail();

        return $email;
    }

    public function getMobilePhoneNumber(\Magento\Quote\Model\Quote $quote)
    {
        $shippingAddress = $quote->getShippingAddress();
        $quotePhoneNumber = $shippingAddress->getTelephone();
        if ($quotePhoneNumber) {
            return $quotePhoneNumber;
        }
        $defaultShippingAddressPhoneNumber = $this->getDefaultShippingAddressPhoneNumber($quote);
        if (!$defaultShippingAddressPhoneNumber) {
            return "";
        }

        return $defaultShippingAddressPhoneNumber;
    }

    private function getDefaultShippingAddressId(\Magento\Quote\Model\Quote $quote):?int
    {
        $customer = $this->getLoggedInCustomer($quote);
        if (!$customer) {
            return null;
        }

        return (int) $customer->getDefaultShipping();
    }

    /**
     * @param Quote $quote
     * @return CustomerInterface|null
     */
    private function getLoggedInCustomer(\Magento\Quote\Model\Quote $quote)
    {
        $customerId = (int) $quote->getCustomerId();
        if (!$customerId) {
            return null;
        }
        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (\Exception $e) {
            return null;
        }

        return $customer;
    }

    private function getDefaultShippingAddress(\Magento\Quote\Model\Quote $quote)
    {
        $defaultAddressId = $this->getDefaultShippingAddressId($quote);
        if (!$defaultAddressId) {
            return null;
        }
        try {
            $address = $this->addressRepository->getById($defaultAddressId);
        } catch (LocalizedException $e) {
            return null;
        }

        return $address;
    }

    private function getDefaultShippingAddressPhoneNumber(\Magento\Quote\Model\Quote $quote):?string
    {
        $address = $this->getDefaultShippingAddress($quote);
        if (!$address) {
            return null;
        }

        return (string) $address->getTelephone();
    }

    private function getDefaultShippingAddressPostCode(\Magento\Quote\Model\Quote $quote):?string
    {
        $address = $this->getDefaultShippingAddress($quote);
        if (!$address) {
            return null;
        }

        return (string) $address->getPostcode();
    }

    public function getNationalIdentificationNumber(\Magento\Quote\Model\Quote $quote)
    {
        // Override this to set organization number for company customers
        // Possible to get current customer using $this->getLoggedInCustomer($quote);
        return null;
    }

    public function getPostalCode(\Magento\Quote\Model\Quote $quote)
    {
        $shippingAddress = $quote->getShippingAddress();
        $postCode = $shippingAddress->getPostcode();
        if ($postCode) {
            return $postCode;
        }
        $defaultAddressPostalCode = $this->getDefaultShippingAddressPostCode($quote);
        if (!$defaultAddressPostalCode) {
            return "";
        }

        return $defaultAddressPostalCode;
    }

    public function getReference(\Magento\Quote\Model\Quote $quote)
    {
        return $quote->getReservedOrderId();
    }

    public function requiresElectronicId($quoteItem)
    {
        if ($quoteItem->getIsVirtual()) {
            return true;
        }

        if ($quoteItem->getProductType() == \Magento\Downloadable\Model\Product\Type::TYPE_DOWNLOADABLE) {
            return true;
        }

        return false;
    }

    private function sumFees($fees)
    {
        $sum = 0;
        $fees = ($fees->toArray());
        foreach ($fees as $fee) {
            $sum += $fee['unitPrice'];
        }

        return $sum;
    }

    private function sumItems($items)
    {
        $sum = 0;
        foreach ($items as $item) {
            $sum += $item->getUnitPrice() * $item->getQuantity();
        }

        return $sum;
    }

    private function getSelectedOptionText(\Magento\Catalog\Model\Product\Configuration\Item\ItemInterface $item)
    {
        $optionTexts = $this->getSelectedOptionsOfQuoteItem($item);

        $result = [];
        foreach ($optionTexts as $option) {
            $result[] = $option['value'];
        }

        if (empty($result)) {
            return "";
        }

        return ":" . implode("-", $result);
    }

    private function getSelectedOptionsOfQuoteItem(\Magento\Catalog\Model\Product\Configuration\Item\ItemInterface $item)
    {
        return $this->configurationHelper->getCustomOptions($item);
    }

    public function getDeliveryAddress(\Magento\Quote\Model\Quote $quote)
    {
        $shippingAddress = $this->getDefaultShippingAddress($quote);
        if (!$shippingAddress) {
            return [];
        }
        return [
            'firstName' => $shippingAddress->getFirstname(),
            'lastName' => $shippingAddress->getLastname(),
            'companyName' => $shippingAddress->getCompany(),
            'address' => $shippingAddress->getStreet()[0] ?? '',
            'address2' => $shippingAddress->getStreet()[1] ?? '',
            'postalCode' => $shippingAddress->getPostcode(),
            'city' => $shippingAddress->getCity(),
        ];

    }
}
