# Bundles through Magento's order API

`POST /V1/orders` can't store a bundle the way the checkout does. `Hyva_OrderApiBundles` closes that gap: it links the components a client posts to their bundle item, so invoices, shipments, credit memos, cancellations, stock and the customer's order history read the order as a bundle.

For stock, that holds once something takes the order's stock: core reserves or deducts stock when the checkout places an order, not when the order repository saves one. That takes `hyva-themes/magento2-inventory-order-reservation` or the client's own module.

## The problem

A bundle bought through the checkout is stored as a bundle row with its component rows under it. Each component points at its bundle through `parent_item_id`. The bundle row's product options record which rows carry the money (`product_calculations`) and which rows a shipment names (`shipment_type`).

`POST /V1/orders` (and `PUT /V1/orders/create`) can't produce that order:

- Core writes `parent_item_id` in exactly one place, the order item's resource model, from the in-memory parent object at save time. Over JSON, the webapi turns a component's `parent_item` into a detached copy that has no id, so core saves the component with no parent.
- A client can't send `parent_item_id` itself, because the parent has no id until it's saved in the same request.

The result is a bundle row next to loose components ([magento/magento2#38812](https://github.com/magento/magento2/issues/38812), [#38251](https://github.com/magento/magento2/issues/38251)). With Magento Inventory, shipping or refunding such an order fails: `GetSkuFromOrderItem` reads `bundle_options` off the bundle row, finds nothing, and throws a `TypeError`. On a dynamic-price bundle, the invoice also charges the bundle row and its components side by side.

## What the module does

Before the order repository saves an order, the module finds every component whose `parent_item` is a copy that isn't on the order. It points that component at the bundle row the copy names and writes the product options a checkout order has:

- **On the bundle row:** `bundle_options`, `product_calculations` and `shipment_type`.
- **On each component:** `bundle_selection_attributes` and the buy request.

Core's own save then writes `parent_item_id`. From then on Magento reads the bundle from these options, never from the catalog. A bundle that changes in the catalog after the sale doesn't change how its order is invoiced, shipped or refunded.

The module trusts the figures the client posts: it never recomputes a price, a total or a tax, and never moves money from one row to another.

It leaves these as they are:

- an order that is already stored, whether loaded from the database or read with `GET /V1/orders/{id}` and posted back with its item ids: a component that has an item id keeps the options it was stored with. A posted `parent_item_id` doesn't count, because core sets it from `parent_item` when it saves
- a component without an item id whose `parent_item` carries the item id of a row on the same order: it's left as posted, so core stores it under that row, without the `bundle_selection_attributes` a linked component gets, and the bundle row's options don't change
- a checkout order, whose rows already point at each other
- the child of a configurable
- a bundle row that no component names

Whether a row needs linking depends only on the rows, so a save that failed and is retried with the same order doesn't link anything twice.

## The wire shape

Magento's own: the bundle is one item of `product_type: "bundle"` carrying `product_option.extension_attributes.bundle_options`. Each component follows it and names it in `parent_item`, by the bundle's `sku` and with `product_type: "bundle"`. Send the type: a `parent_item` without it is taken for another kind of parent, so a typo in the sku stores the component unlinked instead of refusing the order.

```json
{"entity": {"items": [
  {"sku": "lighting-trio", "product_id": 170, "product_type": "bundle", "qty_ordered": 2, "price": 140,
   "product_option": {"extension_attributes": {"bundle_options": [
     {"option_id": 9, "option_selections": [9], "option_qty": 1},
     {"option_id": 11, "option_selections": [11], "option_qty": 2}]}},
   "extension_attributes": {"bundle_price_type": "dynamic", "bundle_shipment_type": "together"}},
  {"sku": "lamp-arc-floor", "product_id": 40, "product_type": "simple", "qty_ordered": 2, "price": 100,
   "parent_item": {"sku": "lighting-trio", "product_id": 170, "product_type": "bundle"},
   "extension_attributes": {"bundle_option_id": 9, "bundle_option_title": "Floor lamp",
     "bundle_selection_id": 9, "bundle_selection_price": 100}},
  {"sku": "sconce-wall-brass", "product_id": 62, "product_type": "simple", "qty_ordered": 4, "price": 20,
   "parent_item": {"sku": "lighting-trio", "product_id": 170, "product_type": "bundle"},
   "extension_attributes": {"bundle_option_id": 11, "bundle_option_title": "Wall light",
     "bundle_selection_id": 11, "bundle_selection_price": 20}}
]}}
```

A component's quantity per bundle isn't posted: it's the component's `qty_ordered` divided by the bundle row's. Magento keeps it with 4 decimals, and its invoices, shipments and stock cut what they derive from it to a whole number unless the component row has `is_qty_decimal`. So it has to be a whole number, or the component row has to send `is_qty_decimal: true` and the quantity per bundle has to come out at 4 decimals at most (3 m of rope over 2 bundles is 1.5 per bundle; 1 over 3 bundles is refused). `option_qty` is an integer on Magento's interface, so it's only checked, never used to carry the quantity.

### The bundle description

The extension attributes in the example make up the *bundle description*: what the client sold, so the store doesn't have to ask the catalog.

| On | Attribute | Values |
|---|---|---|
| bundle row | `bundle_price_type` | `dynamic` (the components carry the money) or `fixed` (the bundle row does) |
| bundle row | `bundle_shipment_type` | `together` (shipped by the bundle row) or `separately` (by the components) |
| component | `bundle_option_id` | the option the component was chosen under |
| component | `bundle_option_title` | the option's title as the sale showed it |
| component | `bundle_selection_id` | the selection it is |
| component | `bundle_selection_price` | the selection's unit price as the bundle's options list it; on a fixed-price bundle the component row itself carries 0 |

How a bundle is linked depends on how much of the description it carries:

- **The whole description.** The bundle is linked from the description alone and the catalog isn't read. A sale made before a selection was removed, or before a quantity or a type changed, is stored as it was sold. A client that queues sales, such as a point of sale working offline, should send the description.
- **No description.** The bundle is linked against the catalog as it is when the order arrives: the bundle's types come from the product, and components are matched to the chosen selections by product id. The same product in two options can't be told apart this way. The bundle row may still state `bundle_price_type` or `bundle_shipment_type`; each one it states has to be the product's.
- **Part of the description.** The order is refused. The module never fills a gap in what a client said with what the catalog says now.

### Reading the order back

`GET /V1/orders/{id}` and `GET /V1/orders` return two of these attributes on every stored bundle row, in `extension_attributes`, whichever way the order was placed (the checkout, the admin or this API):

| Attribute | Values |
|---|---|
| `bundle_price_type` | `dynamic` (the components carry the money) or `fixed` (the bundle row does) |
| `bundle_shipment_type` | `together` (shipped by the bundle row) or `separately` (by the components) |

They're read from the bundle row's stored product options, never from the catalog. A bundle row that stores neither has no value. The component attributes aren't returned. An order read this way and posted back with its item ids is left as it was stored.

Posted as a new order instead, a bundle whose row carries only these two attributes and whose components carry no description counts as having no description, so it's linked against the catalog. The two values then have to be the product's types: while the catalog's price type and shipment type match the ones the read returned the order is linked, and once either one differs the order is refused.

## What is refused

The order is refused with HTTP 400 and isn't saved when:

1. a new component names a bundle by sku, and there's no bundle row with that sku before it, or the nearest one is already stored (a component whose `parent_item` carries the stored row's item id is left as posted; see above)
2. a bundle row that a component names chooses no selections
3. a bundle carries part of a description (the message names what's missing on which row)
4. with a description: a component names a selection the bundle row doesn't choose under that option, a chosen selection has no component, or two components name one selection
5. a bundle or a component is ordered in a quantity that isn't above 0; a component's quantity per bundle isn't whole and the row has no `is_qty_decimal`, or doesn't come out at 4 decimals; or, for an option with a single selection, a component sells a different quantity per bundle than the row's `option_qty`
6. without a description: the catalog's bundle doesn't hold a chosen selection, or can't place a component
7. without a description: the bundle row states a `bundle_price_type` other than `dynamic` or `fixed`, or a `bundle_shipment_type` other than `together` or `separately`, or a type the catalog's bundle doesn't have

The module never refuses a described bundle because of the catalog.

## Check that the store supports it

Magento's input validation rejects extension attributes that no module declares, so a client should check before it sends a description:

```http
GET /rest/V1/order-api/bundles
{"version": "0.1.0", "attributes": ["bundle_price_type", "bundle_shipment_type", "bundle_option_id", "bundle_option_title", "bundle_selection_id", "bundle_selection_price"]}
```

`version` is the package version Composer installed (`dev-main` for a branch install, `unknown` outside Composer). The route requires the ACL resource `Hyva_OrderApiBundles::capabilities`; grant it to the integration or role the client uses.

## Where it runs

The module adds a `beforeSave` plugin on `Magento\Sales\Api\OrderRepositoryInterface` at sortOrder 12. A client module that answers a repeated request with the order it already placed, using an around plugin at 10 or lower, does so before linking runs. A refusal comes before any plugin from 15 up books money against the order. An `after` plugin on the repository's `get` and `getList` adds the two bundle types to the orders it reads.

## Installation

```bash
composer require hyva-themes/magento2-order-api-bundles
bin/magento setup:upgrade
```

The module needs Magento 2.4.7 and higher on PHP 8.2 to 8.5. It has no tables and no configuration.

## Tests

The unit tests run standalone with PHPUnit 10 against Magento's vendor autoloader: `MAGENTO_VENDOR_PATH` set to a Magento install's `vendor/autoload.php` (the file, not the directory), or a sibling Magento install. The PHPUnit 10 phar isn't in the repository; get it from `https://phar.phpunit.de/phpunit-10.phar`. `phpunit.xml.dist` is written for PHPUnit 10, so don't run it with the PHPUnit 12 in Magento 2.4.9's `vendor/`.

```bash
MAGENTO_VENDOR_PATH=/path/to/magento/vendor/autoload.php php phpunit-10.phar
```

The integration tests need `hyva-themes/magento2-inventory-order-reservation` in the store (`require-dev` in `composer.json`), because every order they post asks it to reserve stock; without it they're skipped. They run against a live development store with the module installed (`MAGENTO_ROOT`, default `/var/www/html`, so inside the store's container). They post orders through Magento's own request deserialization and the order repository, then invoice, ship, refund and cancel them through the services behind the REST routes:

```bash
php phpunit-10.phar -c phpunit.integration.xml.dist
```

With DDEV, from the store root: `ddev exec "cd <path to this package> && php phpunit-10.phar -c phpunit.integration.xml.dist"`.

They sell the catalog's `bundle-lighting-trio` and a fixed-price bundle (`bundle-nook-corner`, or the sku in `BUNDLE_FIXED_SKU`; that case is skipped when the catalog holds none). They set the stock of the components to 10 for each test and put it back after. The orders stay in the store, under `bundle-order-proof@example.com`.

The tests need the components to be salable. Reservations that other orders still hold on these skus count against the 10.

## License

Dual-licensed under OSL 3.0 and AFL 3.0; see `COPYING.txt`.
