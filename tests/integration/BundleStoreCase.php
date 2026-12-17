<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Integration;

use Hyva\OrderApiBundles\Model\BundleRowLinker;
use Magento\Bundle\Api\ProductOptionRepositoryInterface;
use Magento\BundleGraphQl\Model\Resolver\Order\Item\BundleOptions as OrderHistoryBundleOptions;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Model\Indexer\Stock\Processor as StockIndexProcessor;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\InventoryIndexer\Indexer\SourceItem\Strategy\Sync as SourceItemSyncIndexer;
use Magento\InventoryIndexer\Model\GetStockItemData\CacheStorage as StockItemDataCache;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsExtensionFactory;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsInterface;
use Magento\Sales\Api\Data\CreditmemoItemCreationInterface;
use Magento\Sales\Api\Data\InvoiceItemCreationInterface;
use Magento\Sales\Api\Data\OrderExtensionInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterface;
use Magento\Sales\Api\Data\ShipmentItemCreationInterface;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\RefundOrderInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order\ItemRepository;
use Magento\Sales\Model\OrderRepository;
use Magento\Sales\Model\Service\OrderService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

/**
 * A live store with the module installed, and a bundle of its catalog sold through the order API.
 *
 * Every order starts as the array a REST client posts and goes through Magento's own request
 * deserialization (ServiceInputProcessor), which is where the parent link is lost; the order repository
 * then saves it, with this module's plugin in place. Invoices, shipments and credit memos go through the
 * services behind the REST routes (/V1/order/:id/invoice, /ship and /refund), and between steps the
 * repositories forget what they loaded, so each step reads the order from the database as a new request
 * would. One process in the REST area: no HTTP call and no token.
 *
 * The Lighting Trio is sold twice per order: one lamp at 100, one at 60 and two sconces at 20 each per
 * bundle, 21% tax on top, so one bundle is 200 + 42 and the order 400 + 84. The components' stock is set
 * to 10 for each test and put back after it; the orders stay in the store, under
 * bundle-order-proof@example.com.
 */
abstract class BundleStoreCase extends TestCase
{
    protected const BUNDLE_SKU = 'bundle-lighting-trio';
    protected const EMAIL = 'bundle-order-proof@example.com';
    protected const WEBSITE_CODE = 'base';
    protected const BUNDLES = 2.0;
    protected const STOCK_BEFORE = 10.0;
    protected const TAX_PERCENT = 21.0;
    /** Per option of the bundle, in its order: the unit price before tax and the quantity in one bundle. */
    protected const COMPONENT_TERMS = [[100.0, 1.0], [60.0, 1.0], [20.0, 2.0]];

    protected static ObjectManagerInterface $objectManager;

    /** @var array{sku: string, name: string, product_id: int, components: array<int, array<string, mixed>>} */
    protected array $bundle;
    protected ?string $sourceCode = null;
    /** @var array<string, array<string, float>> sku => source code => quantity before the test */
    protected array $sourceBefore = [];
    /** @var array<string, float> sku => stock item quantity before the test */
    protected array $legacyBefore = [];
    /** @var int[] */
    protected array $orderIds = [];
    /** @var string[] what a case found different from what it expected */
    protected array $differences = [];

    public static function boot(ObjectManagerInterface $objectManager): void
    {
        self::$objectManager = $objectManager;
    }

    protected function setUp(): void
    {
        // Every posted order asks for its stock to be reserved, and the stock the cases measure at placement
        // is that package's work; without it, input validation refuses the attribute on every post.
        if (!method_exists(OrderExtensionInterface::class, 'getReserveStock')) {
            self::markTestSkipped('needs hyva-themes/magento2-inventory-order-reservation, which declares reserve_stock');
        }
        $this->bundle = $this->readBundle(self::BUNDLE_SKU, self::COMPONENT_TERMS);
        $this->differences = [];
        $this->orderIds = [];
        $this->putStockAtStart();
    }

    protected function tearDown(): void
    {
        $this->putStockBack();
        $this->forgetLoadedOrders();
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function bundleKinds(): array
    {
        return [
            'dynamic price, shipped together' => [true, false],
            'dynamic price, shipped separately' => [true, true],
            'fixed price, shipped together' => [false, false],
            'fixed price, shipped separately' => [false, true],
        ];
    }

    // ---- posting an order: Magento's own deserialization, then the repository save the plugin is on

    /**
     * A described bundle of the given kind, posted and linked by the plugin.
     */
    protected function postDescribed(bool $pricedOnChildren, bool $shipsSeparately, int $times = 1): int
    {
        return $this->post($this->payload($pricedOnChildren, true, $times, $this->description($pricedOnChildren, $shipsSeparately)));
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function post(array $payload): int
    {
        $orderId = (int) self::$objectManager->get(OrderRepositoryInterface::class)->save($this->deserialize($payload))->getEntityId();
        $this->orderIds[] = $orderId;
        $this->forgetLoadedOrders();
        return $orderId;
    }

    /**
     * The order as the web API hands it to the repository, parent_item copies and all.
     *
     * @param array<string, mixed> $payload
     */
    protected function deserialize(array $payload): OrderInterface
    {
        [$order] = self::$objectManager->get(ServiceInputProcessor::class)
            ->process(OrderRepositoryInterface::class, 'save', ['entity' => $payload]);
        return $order;
    }

    /**
     * How many orders the proof's customer has, to show a refused post stored none.
     */
    protected function ordersPlaced(): int
    {
        $connection = $this->connection();
        return (int) $connection->fetchOne(
            $connection->select()->from($this->table('sales_order'), ['COUNT(*)'])->where('customer_email = ?', self::EMAIL)
        );
    }

    /**
     * @return array{bundle: array<string, mixed>, components: array<int, array<string, mixed>>} the extension
     *     attributes of the bundle row and of each component, by the component's place in the bundle
     */
    protected function description(bool $pricedOnChildren, bool $shipsSeparately): array
    {
        return [
            'bundle' => [
                'bundle_price_type' => $pricedOnChildren ? 'dynamic' : 'fixed',
                'bundle_shipment_type' => $shipsSeparately ? 'separately' : 'together',
            ],
            'components' => array_map(static fn (array $component): array => [
                'bundle_option_id' => $component['option_id'],
                'bundle_option_title' => $component['option_title'],
                'bundle_selection_id' => $component['selection_id'],
                'bundle_selection_price' => $component['price'],
            ], $this->bundle['components']),
        ];
    }

    /**
     * @param array{bundle: array<string, mixed>, components: array<int, array<string, mixed>>}|null $description
     *     null: an undescribed bundle
     * @param int $times how often the bundle is on the order, each time followed by its components
     * @param float|null $bundlePrice the bundle's unit price; null: the sum of its components
     * @return array<string, mixed>
     */
    protected function payload(
        bool $pricedOnChildren,
        bool $reserveStock,
        int $times = 1,
        ?array $description = null,
        ?float $bundlePrice = null,
    ): array {
        if ($bundlePrice === null) {
            $bundlePrice = 0.0;
            foreach ($this->bundle['components'] as $component) {
                $bundlePrice += $component['price'] * $component['qty_per_bundle'];
            }
        }
        $bundleLine = $this->line(
            $this->bundle['sku'],
            $this->bundle['name'],
            $this->bundle['product_id'],
            'bundle',
            self::BUNDLES,
            $bundlePrice,
        );
        $bundleLine['product_option'] = ['extension_attributes' => ['bundle_options' => array_map(
            static fn (array $component): array => [
                'option_id' => $component['option_id'],
                'option_qty' => (int) $component['qty_per_bundle'],
                'option_selections' => [$component['selection_id']],
            ],
            $this->bundle['components'],
        )]];
        if ($description !== null) {
            $bundleLine['extension_attributes'] = $description['bundle'];
        }
        $items = [$bundleLine];
        foreach ($this->bundle['components'] as $index => $component) {
            $line = $this->line(
                $component['sku'],
                $component['name'],
                $component['product_id'],
                'simple',
                $component['qty_per_bundle'] * self::BUNDLES,
                $pricedOnChildren ? $component['price'] : 0.0,
            );
            $line['parent_item'] = [
                'sku' => $this->bundle['sku'],
                'product_id' => $this->bundle['product_id'],
                'product_type' => 'bundle',
            ];
            if ($description !== null) {
                $line['extension_attributes'] = $description['components'][$index];
            }
            $items[] = $line;
        }
        $items = array_merge(...array_fill(0, $times, $items));
        $subtotal = round($bundlePrice * self::BUNDLES * $times, 2);
        $tax = round($subtotal * self::TAX_PERCENT / 100, 2);
        $address = [
            'firstname' => 'Bundle',
            'lastname' => 'Proof',
            'street' => ['Teststraat 1'],
            'city' => 'Heerlen',
            'postcode' => '6411AA',
            'country_id' => 'NL',
            'telephone' => '0000000000',
            'email' => self::EMAIL,
        ];
        $extension = ['shipping_assignments' => [[
            'shipping' => ['address' => $address + ['address_type' => 'shipping'], 'method' => 'flatrate_flatrate'],
        ]]];
        if ($reserveStock) {
            $extension['reserve_stock'] = true;
        }
        return [
            'store_id' => 1,
            'state' => 'new',
            'status' => 'pending',
            'is_virtual' => 0,
            'customer_is_guest' => 1,
            'customer_group_id' => 0,
            'customer_email' => self::EMAIL,
            'customer_firstname' => 'Bundle',
            'customer_lastname' => 'Proof',
            'base_currency_code' => 'EUR',
            'order_currency_code' => 'EUR',
            'global_currency_code' => 'EUR',
            'store_currency_code' => 'EUR',
            'subtotal' => $subtotal,
            'base_subtotal' => $subtotal,
            'subtotal_incl_tax' => $subtotal + $tax,
            'base_subtotal_incl_tax' => $subtotal + $tax,
            'tax_amount' => $tax,
            'base_tax_amount' => $tax,
            'shipping_amount' => 0,
            'base_shipping_amount' => 0,
            'grand_total' => $subtotal + $tax,
            'base_grand_total' => $subtotal + $tax,
            'total_qty_ordered' => self::BUNDLES * $times,
            'shipping_description' => 'Flat Rate',
            'items' => $items,
            'billing_address' => $address + ['address_type' => 'billing'],
            'payment' => ['method' => 'checkmo'],
            'extension_attributes' => $extension,
        ];
    }

    /**
     * Two bundles bought as a guest through checkout's own code: a cart with the bundle on it, then
     * QuoteManagement::submit, which converts the cart to an order and has OrderService::place save it
     * through the order repository, the plugin included. That is the path of the storefront, the admin and
     * a reorder. The repository handed to OrderService keeps what checkout built on each row just before
     * the save, and switches the order confirmation mail off.
     *
     * @return array{0: int, 1: array<int, mixed>} the order id, and each row's product options as checkout built them
     */
    protected function checkout(): array
    {
        $repository = self::$objectManager->get(OrderRepositoryInterface::class);
        $beforeItSaves = new class ($repository) implements OrderRepositoryInterface {
            /** @var array<int, mixed> */
            public array $built = [];

            public function __construct(private readonly OrderRepositoryInterface $repository)
            {
            }

            public function save(OrderInterface $entity): OrderInterface
            {
                $entity->setCanSendNewEmailFlag(false);
                $this->built = array_map(static fn ($item) => $item->getProductOptions(), array_values($entity->getItems()));
                return $this->repository->save($entity);
            }

            public function get($id): OrderInterface
            {
                return $this->repository->get($id);
            }

            public function getList(SearchCriteriaInterface $searchCriteria): OrderSearchResultInterface
            {
                return $this->repository->getList($searchCriteria);
            }

            public function delete(OrderInterface $entity): bool
            {
                return $this->repository->delete($entity);
            }
        };
        $quoteManagement = self::$objectManager->create(QuoteManagement::class, [
            'orderManagement' => self::$objectManager->create(OrderService::class, ['orderRepository' => $beforeItSaves]),
        ]);

        $address = [
            'firstname' => 'Bundle',
            'lastname' => 'Proof',
            'street' => 'Teststraat 1',
            'city' => 'Heerlen',
            'postcode' => '6411AA',
            'country_id' => 'NL',
            'telephone' => '0000000000',
            'email' => self::EMAIL,
        ];
        $quote = self::$objectManager->get(QuoteFactory::class)->create();
        $quote->setStoreId(1)
            ->setIsActive(true)
            ->setIsMultiShipping(0)
            ->setCheckoutMethod('guest')
            ->setCustomerIsGuest(true)
            ->setCustomerGroupId(0)
            ->setCustomerEmail($address['email'])
            ->setCustomerFirstname($address['firstname'])
            ->setCustomerLastname($address['lastname']);
        $added = $quote->addProduct(
            self::$objectManager->get(ProductRepositoryInterface::class)->getById($this->bundle['product_id'], false, 1, true),
            new DataObject([
                'qty' => self::BUNDLES,
                'bundle_option' => array_column($this->bundle['components'], 'selection_id', 'option_id'),
            ]),
        );
        self::assertIsObject($added, 'the cart takes the bundle: ' . (is_string($added) ? $added : ''));
        $quote->getBillingAddress()->addData($address);
        $quote->getShippingAddress()->addData($address)
            ->setShippingMethod('flatrate_flatrate')
            ->setCollectShippingRates(true);
        $quote->getPayment()->setMethod('checkmo');
        $quote->collectTotals();
        self::$objectManager->get(CartRepositoryInterface::class)->save($quote);

        $order = $quoteManagement->submit($quote);

        self::assertNotNull($order, 'checkout places the order');
        $orderId = (int) $order->getEntityId();
        $this->orderIds[] = $orderId;
        $this->forgetLoadedOrders();
        return [$orderId, $beforeItSaves->built];
    }

    /**
     * @return array<string, mixed>
     */
    protected function line(string $sku, string $name, int $productId, string $type, float $qty, float $unitPrice): array
    {
        $taxPercent = $unitPrice > 0 ? self::TAX_PERCENT : 0.0;
        $unitPriceInclTax = round($unitPrice * (1 + $taxPercent / 100), 2);
        $rowTotal = round($unitPrice * $qty, 2);
        $rowTax = round($rowTotal * $taxPercent / 100, 2);
        return [
            'sku' => $sku,
            'name' => $name,
            'product_id' => $productId,
            'product_type' => $type,
            'store_id' => 1,
            'is_virtual' => 0,
            'qty_ordered' => $qty,
            'price' => $unitPrice,
            'base_price' => $unitPrice,
            'original_price' => $unitPrice,
            'base_original_price' => $unitPrice,
            'price_incl_tax' => $unitPriceInclTax,
            'base_price_incl_tax' => $unitPriceInclTax,
            'row_total' => $rowTotal,
            'base_row_total' => $rowTotal,
            'tax_amount' => $rowTax,
            'base_tax_amount' => $rowTax,
            'tax_percent' => $taxPercent,
            'row_total_incl_tax' => $rowTotal + $rowTax,
            'base_row_total_incl_tax' => $rowTotal + $rowTax,
        ];
    }

    // ---- the documents, through the services behind the REST routes

    /**
     * @param array<int, float> $qtyByItemId order item id => quantity; empty invoices what is left
     */
    protected function invoice(int $orderId, array $qtyByItemId = []): int
    {
        $this->forgetLoadedOrders();
        $lines = [];
        foreach ($qtyByItemId as $itemId => $qty) {
            $line = self::$objectManager->create(InvoiceItemCreationInterface::class);
            $line->setOrderItemId((int) $itemId);
            $line->setQty((float) $qty);
            $lines[] = $line;
        }
        return (int) self::$objectManager->get(InvoiceOrderInterface::class)->execute($orderId, true, $lines);
    }

    /**
     * @param array<int, float> $qtyByItemId order item id => quantity; empty ships what is left
     */
    protected function ship(int $orderId, array $qtyByItemId = []): int
    {
        $this->forgetLoadedOrders();
        $lines = [];
        foreach ($qtyByItemId as $itemId => $qty) {
            $line = self::$objectManager->create(ShipmentItemCreationInterface::class);
            $line->setOrderItemId((int) $itemId);
            $line->setQty((float) $qty);
            $lines[] = $line;
        }
        $arguments = self::$objectManager->create(ShipmentCreationArgumentsInterface::class);
        if ($this->sourceCode !== null) {
            $extension = self::$objectManager->get(ShipmentCreationArgumentsExtensionFactory::class)->create();
            $extension->setSourceCode($this->sourceCode);
            $arguments->setExtensionAttributes($extension);
        }
        return (int) self::$objectManager->get(ShipOrderInterface::class)
            ->execute($orderId, $lines, false, false, null, [], [], $arguments);
    }

    /**
     * @param array<int, float> $qtyByItemId order item id => quantity; empty refunds what is left
     * @param int[] $returnToStockItemIds the order items whose goods go back on the shelf
     */
    protected function refund(int $orderId, array $qtyByItemId, array $returnToStockItemIds): int
    {
        $this->forgetLoadedOrders();
        $lines = [];
        foreach ($qtyByItemId as $itemId => $qty) {
            $line = self::$objectManager->create(CreditmemoItemCreationInterface::class);
            $line->setOrderItemId((int) $itemId);
            $line->setQty((float) $qty);
            $lines[] = $line;
        }
        $arguments = self::$objectManager->create(CreditmemoCreationArgumentsInterface::class);
        if ($returnToStockItemIds !== []) {
            $extension = self::$objectManager->get(CreditmemoCreationArgumentsExtensionFactory::class)->create();
            $extension->setReturnToStockItems($returnToStockItemIds);
            $arguments->setExtensionAttributes($extension);
        }
        return (int) self::$objectManager->get(RefundOrderInterface::class)
            ->execute($orderId, $lines, false, false, null, $arguments);
    }

    /**
     * The message Magento or the linker refuses with; an empty string when the call went through.
     */
    protected function refusal(callable $call): string
    {
        try {
            $call();
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }
        return '';
    }

    /**
     * The plugin runs on every save of the order, not only the first. Called on the order as a later
     * request loads it, the linker has to leave every row as the database has it.
     */
    protected function expectLinkerLeavesTheSavedOrderAlone(int $orderId, string $when): void
    {
        $order = $this->loadOrder($orderId);
        self::$objectManager->create(BundleRowLinker::class)->link($order);
        $stored = array_column($this->rowList($orderId), null, 'item_id');
        foreach ($order->getItems() as $item) {
            $row = $stored[$item->getItemId()];
            $this->expect(
                sprintf('%s, linker called %s: options', $item->getSku(), $when),
                $this->options($row),
                $item->getProductOptions() ?: [],
            );
            $this->expect(
                sprintf('%s, linker called %s: parent', $item->getSku(), $when),
                (int) $row['parent_item_id'],
                (int) $item->getParentItemId(),
            );
        }
    }
    /**
     * The storefront's order history reads a bundle's options through this resolver (GraphQL
     * OrderItem.bundle_options); it reads the bundle row's options and each component's buy request.
     */
    protected function expectOrderHistoryReadsTheBundle(int $orderId, int $bundleItemId): void
    {
        if (!class_exists(OrderHistoryBundleOptions::class)) {
            return;
        }
        $resolver = self::$objectManager->get(OrderHistoryBundleOptions::class);
        foreach ($this->loadOrder($orderId)->getAllItems() as $item) {
            if ((int) $item->getItemId() !== $bundleItemId) {
                continue;
            }
            try {
                $options = (new ReflectionMethod($resolver, 'getBundleOptions'))
                    ->invoke($resolver, $item, ['product_sale_price' => ['currency' => 'EUR']]);
            } catch (Throwable $e) {
                $this->differences[] = 'order history: ' . get_class($e) . ': ' . $e->getMessage();
                return;
            }
            $this->expect('order history: options', 3, count($options));
            $quantities = [];
            foreach ($options as $option) {
                foreach ($option['values'] as $value) {
                    $quantities[] = (float) $value['quantity'];
                }
            }
            $this->expect('order history: quantity per bundle of each selection', [1.0, 1.0, 2.0], $quantities);
        }
    }

    /**
     * @return int[]
     */
    protected function componentItemIds(int $orderId): array
    {
        $rows = $this->rows($orderId);
        return array_map(
            static fn (array $component): int => (int) $rows[$component['sku']]['item_id'],
            $this->bundle['components'],
        );
    }

    // ---- reading the store

    protected function loadOrder(int $orderId): OrderInterface
    {
        $this->forgetLoadedOrders();
        return self::$objectManager->get(OrderRepositoryInterface::class)->get($orderId);
    }

    /**
     * The order and order item repositories keep what they loaded or saved for the
     * length of the process. A REST client's next call is a new process, so the
     * proof empties them before every step.
     */
    protected function forgetLoadedOrders(): void
    {
        $repositories = [
            OrderRepository::class => OrderRepositoryInterface::class,
            ItemRepository::class => OrderItemRepositoryInterface::class,
        ];
        foreach ($repositories as $class => $interface) {
            $repository = self::$objectManager->get($interface);
            self::assertInstanceOf($class, $repository);
            (new ReflectionProperty($class, 'registry'))->setValue($repository, []);
        }
    }

    /**
     * @return array<string, array<string, mixed>> the order's item rows by SKU, for an order with each SKU once
     */
    protected function rows(int $orderId): array
    {
        return array_column($this->rowList($orderId), null, 'sku');
    }

    /**
     * @return array<int, array<string, mixed>> the order's item rows in the order they were saved
     */
    protected function rowList(int $orderId): array
    {
        $connection = $this->connection();
        return $connection->fetchAll(
            $connection->select()->from($this->table('sales_order_item'))->where('order_id = ?', $orderId)->order('item_id')
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function options(array $row): array
    {
        return json_decode((string) ($row['product_options'] ?? ''), true) ?: [];
    }

    /**
     * @return array<string, mixed> the row of an order, invoice or credit memo
     */
    protected function document(string $table, int $id): array
    {
        $connection = $this->connection();
        return $connection->fetchRow($connection->select()->from($this->table($table))->where('entity_id = ?', $id)) ?: [];
    }

    protected function documentCount(string $table, int $orderId): int
    {
        $connection = $this->connection();
        return (int) $connection->fetchOne(
            $connection->select()->from($this->table($table), ['COUNT(*)'])->where('order_id = ?', $orderId)
        );
    }

    protected function inventoryInstalled(): bool
    {
        return self::$objectManager->get(ModuleManager::class)->isEnabled('Magento_InventorySales');
    }

    /**
     * What is on the shelf: the source the proof ships from with Magento Inventory, the stock item without.
     */
    protected function physicalQty(string $sku): float
    {
        $connection = $this->connection();
        if ($this->inventoryInstalled()) {
            return (float) $connection->fetchOne(
                $connection->select()->from($this->table('inventory_source_item'), ['quantity'])
                    ->where('sku = ?', $sku)->where('source_code = ?', $this->sourceCode)
            );
        }
        return (float) $connection->fetchOne(
            $connection->select()->from($this->table('cataloginventory_stock_item'), ['qty'])
                ->where('product_id = ?', $this->productId($sku))
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function reservationRows(int $orderId, string $sku): array
    {
        $connection = $this->connection();
        $incrementId = (string) $this->document('sales_order', $orderId)['increment_id'];
        return $connection->fetchAll(
            $connection->select()->from($this->table('inventory_reservation'))
                ->where('sku = ?', $sku)
                ->where(
                    'metadata LIKE ' . $connection->quote('%"object_id":"' . $orderId . '"%')
                    . ' OR metadata LIKE ' . $connection->quote('%"object_id":' . $orderId . ',%')
                    . ' OR metadata LIKE ' . $connection->quote('%"object_id":' . $orderId . '}%')
                    . ' OR metadata LIKE ' . $connection->quote('%"object_increment_id":"' . $incrementId . '"%')
                )
        );
    }

    protected function reservationSum(int $orderId, string $sku): float
    {
        return round(array_sum(array_map('floatval', array_column($this->reservationRows($orderId, $sku), 'quantity'))), 4);
    }

    protected function productId(string $sku): int
    {
        $connection = $this->connection();
        $id = (int) $connection->fetchOne(
            $connection->select()->from($this->table('catalog_product_entity'), ['entity_id'])->where('sku = ?', $sku)
        );
        self::assertNotSame(0, $id, sprintf('sku %s is in this store\'s catalog', $sku));
        return $id;
    }

    /**
     * A bundle as the catalog has it: its first selection per option. With terms, the proof's own unit
     * price and quantity per bundle for the first options; without, every option, the catalog's quantity
     * and no price on the component (a fixed-price bundle).
     *
     * @param array<int, array{0: float, 1: float}>|null $terms per option, in the bundle's order
     * @return array{sku: string, name: string, product_id: int, components: array<int, array<string, mixed>>}
     */
    protected function readBundle(string $sku, ?array $terms): array
    {
        $products = self::$objectManager->get(ProductRepositoryInterface::class);
        $bundle = $products->get($sku, false, null, true);
        $options = array_values(self::$objectManager->get(ProductOptionRepositoryInterface::class)->getList($sku));
        if ($terms !== null) {
            self::assertGreaterThanOrEqual(count($terms), count($options), sprintf('%s has %d options', $sku, count($terms)));
            $options = array_slice($options, 0, count($terms));
        }
        $components = [];
        foreach ($options as $index => $option) {
            $link = array_values($option->getProductLinks() ?? [])[0];
            $product = $products->get($link->getSku());
            $components[] = [
                'option_id' => (int) $option->getOptionId(),
                'option_title' => (string) $option->getTitle(),
                'selection_id' => (int) $link->getId(),
                'sku' => (string) $product->getSku(),
                'name' => (string) $product->getName(),
                'product_id' => (int) $product->getId(),
                'price' => $terms[$index][0] ?? 0.0,
                'qty_per_bundle' => $terms[$index][1] ?? (float) $link->getQty(),
            ];
        }
        return [
            'sku' => (string) $bundle->getSku(),
            'name' => (string) $bundle->getName(),
            'product_id' => (int) $bundle->getId(),
            'price_type' => (int) $bundle->getPriceType(),
            'shipment_type' => (int) $bundle->getShipmentType(),
            'components' => $components,
        ];
    }

    /**
     * Sell another bundle in this case: the trio's stock is put back, the other bundle's set.
     */
    protected function useBundle(string $sku, ?array $terms = null): void
    {
        $this->putStockBack();
        $this->sourceBefore = [];
        $this->legacyBefore = [];
        $this->bundle = $this->readBundle($sku, $terms);
        $this->putStockAtStart();
    }
    // ---- the components' stock: set for the test, put back after it

    /**
     * Sets the components' stock for the test, then brings the stock indexes up to date for them, so the
     * checkout reads the stock the test set whatever mode the store's indexers are in.
     */
    protected function putStockAtStart(): void
    {
        $connection = $this->connection();
        if ($this->inventoryInstalled()) {
            $this->sourceCode = $this->sourceHoldingEveryComponent();
        }
        foreach ($this->bundle['components'] as $component) {
            $sku = $component['sku'];
            if ($this->inventoryInstalled()) {
                $this->sourceBefore[$sku] = array_map('floatval', $connection->fetchPairs(
                    $connection->select()->from($this->table('inventory_source_item'), ['source_code', 'quantity'])
                        ->where('sku = ?', $sku)
                ));
                $connection->update(
                    $this->table('inventory_source_item'),
                    ['quantity' => self::STOCK_BEFORE, 'status' => 1],
                    ['sku = ?' => $sku, 'source_code = ?' => $this->sourceCode],
                );
            }
            $this->legacyBefore[$sku] = (float) $connection->fetchOne(
                $connection->select()->from($this->table('cataloginventory_stock_item'), ['qty'])
                    ->where('product_id = ?', $component['product_id'])
            );
            if (!$this->inventoryInstalled()) {
                $this->writeLegacyQty((int) $component['product_id'], self::STOCK_BEFORE);
            }
        }
        $this->reindexStock();
    }

    /**
     * Puts the components' stock back as it was before the test, removes the reservations of the test's
     * orders, and brings the stock indexes up to date for them again.
     */
    protected function putStockBack(): void
    {
        $connection = $this->connection();
        foreach ($this->bundle['components'] ?? [] as $component) {
            $sku = $component['sku'];
            if ($this->inventoryInstalled()) {
                foreach ($this->orderIds as $orderId) {
                    $ids = array_column($this->reservationRows($orderId, $sku), 'reservation_id');
                    if ($ids !== []) {
                        $connection->delete($this->table('inventory_reservation'), ['reservation_id IN (?)' => $ids]);
                    }
                }
                foreach ($this->sourceBefore[$sku] ?? [] as $sourceCode => $qty) {
                    $connection->update(
                        $this->table('inventory_source_item'),
                        ['quantity' => $qty],
                        ['sku = ?' => $sku, 'source_code = ?' => $sourceCode],
                    );
                }
            }
            if (isset($this->legacyBefore[$sku])) {
                $this->writeLegacyQty((int) $component['product_id'], $this->legacyBefore[$sku]);
            }
        }
        if (isset($this->bundle['components'])) {
            $this->reindexStock();
        }
    }

    /**
     * Brings the stock indexes up to date for the bundle and its components, as the checkout reads them.
     *
     * The stock is written straight to its tables, which no indexer sees. The legacy stock index is rebuilt for
     * the products whatever its mode. With Magento Inventory, the website's stock index is rebuilt for the
     * components' skus right away, also where the store's indexers are on schedule or its strategy is to queue
     * the work; that rebuild writes the bundle's row too.
     */
    protected function reindexStock(): void
    {
        $productIds = array_map('intval', array_column($this->bundle['components'], 'product_id'));
        $productIds[] = (int) $this->bundle['product_id'];
        self::$objectManager->get(StockIndexProcessor::class)->reindexList($productIds, true);
        if (!$this->inventoryInstalled()) {
            return;
        }
        $connection = $this->connection();
        $sourceItemIds = $connection->fetchCol(
            $connection->select()->from($this->table('inventory_source_item'), ['source_item_id'])
                ->where('sku IN (?)', array_column($this->bundle['components'], 'sku'))
        );
        if ($sourceItemIds !== []) {
            self::$objectManager->get(SourceItemSyncIndexer::class)->executeList(array_map('intval', $sourceItemIds));
        }
        $this->forgetStockReads();
    }

    /**
     * Magento Inventory keeps the stock rows it read for the length of the process; a REST client's next call is
     * a new process, so they are forgotten after the index is rebuilt.
     */
    protected function forgetStockReads(): void
    {
        if (!class_exists(StockItemDataCache::class)) {
            return;
        }
        $cache = self::$objectManager->get(StockItemDataCache::class);
        foreach ([...array_column($this->bundle['components'], 'sku'), $this->bundle['sku']] as $sku) {
            $cache->delete((string) $sku, null);
        }
    }

    protected function writeLegacyQty(int $productId, float $qty): void
    {
        $this->connection()->update(
            $this->table('cataloginventory_stock_item'),
            ['qty' => $qty, 'is_in_stock' => 1],
            ['product_id = ?' => $productId],
        );
        // the stock registry keeps the stock item it last read for the process
        $storage = self::$objectManager->get(StockRegistryStorage::class);
        $storage->removeStockItem($productId);
        $storage->removeStockStatus($productId);
    }

    /**
     * The first source of the website's stock, by priority, that holds all three components.
     */
    protected function sourceHoldingEveryComponent(): string
    {
        $connection = $this->connection();
        $stockId = (int) $connection->fetchOne(
            $connection->select()->from($this->table('inventory_stock_sales_channel'), ['stock_id'])
                ->where('type = ?', 'website')->where('code = ?', self::WEBSITE_CODE)
        );
        $sources = $connection->fetchCol(
            $connection->select()->from($this->table('inventory_source_stock_link'), ['source_code'])
                ->where('stock_id = ?', $stockId)->order('priority')
        );
        $skus = array_column($this->bundle['components'], 'sku');
        foreach ($sources as $sourceCode) {
            $held = (int) $connection->fetchOne(
                $connection->select()->from($this->table('inventory_source_item'), ['COUNT(*)'])
                    ->where('source_code = ?', $sourceCode)->where('sku IN (?)', $skus)
            );
            if ($held === count($skus)) {
                return (string) $sourceCode;
            }
        }
        self::fail('no source of the website\'s stock holds all three components');
    }

    protected function connection(): AdapterInterface
    {
        return self::$objectManager->get(ResourceConnection::class)->getConnection();
    }

    protected function table(string $name): string
    {
        return self::$objectManager->get(ResourceConnection::class)->getTableName($name);
    }

    /**
     * With BUNDLE_PROOF_TRACE=1: the quantities on every row, the shelf and the reservations after a step.
     */
    protected function trace(int $orderId, string $step): void
    {
        if (!getenv('BUNDLE_PROOF_TRACE')) {
            return;
        }
        fwrite(STDERR, sprintf("\n  [%s] %s\n", $this->dataName() ?: $this->name(), $step));
        foreach ($this->rows($orderId) as $sku => $row) {
            $isComponent = $sku !== $this->bundle['sku'];
            fwrite(STDERR, sprintf(
                "    %-24s ordered %s invoiced %s shipped %s refunded %s%s\n",
                $sku,
                (float) $row['qty_ordered'],
                (float) $row['qty_invoiced'],
                (float) $row['qty_shipped'],
                (float) $row['qty_refunded'],
                $isComponent ? sprintf(
                    ' | shelf %s%s',
                    $this->physicalQty($sku),
                    $this->inventoryInstalled() ? ' reservations ' . $this->reservationSum($orderId, $sku) : '',
                ) : '',
            ));
        }
    }

    // ---- expectations that let a case run to its end and list every difference

    protected function expect(string $what, mixed $expected, mixed $actual): void
    {
        if (is_float($expected) || is_float($actual)) {
            $same = is_numeric($expected) && is_numeric($actual) && abs((float) $expected - (float) $actual) < 0.0001;
        } else {
            $same = $expected === $actual;
        }
        if (!$same) {
            $this->differences[] = sprintf('%s: expected %s, found %s', $what, var_export($expected, true), var_export($actual, true));
        }
    }

    /**
     * @param array<string, mixed> $document the row of an invoice or credit memo
     */
    protected function expectMoney(string $what, float $subtotal, float $tax, array $document): void
    {
        $this->expect($what . ': subtotal', $subtotal, (float) ($document['subtotal'] ?? -1));
        $this->expect($what . ': tax', $tax, (float) ($document['tax_amount'] ?? -1));
        $this->expect($what . ': grand total', $subtotal + $tax, (float) ($document['grand_total'] ?? -1));
    }
}
