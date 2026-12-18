# Bundles through Magento's order API

Magento's order API can't store a bundle the way the checkout does. This module fixes that.

With `Hyva_OrderApiBundles` installed, an order you create through `POST /V1/orders` holds a real bundle: one bundle row with its components under it. Invoices, shipments, credit memos, cancellations and the customer's order history then treat it as a bundle, the same as an order from the checkout.

It's for anyone who creates orders over the API: a point of sale, an ERP, a marketplace connector, an order import.

## What goes wrong without it

When a customer buys a bundle in the checkout, Magento stores a bundle row and, under it, one row per component. Each component row points at its bundle row. The bundle row also remembers what was chosen, which rows carry the money and which rows are shipped.

When you post the same bundle through the order API, Magento saves the bundle row and the component rows side by side, with nothing linking them. See [magento/magento2#38812](https://github.com/magento/magento2/issues/38812), which was closed without a fix.

That order looks fine at first, and then breaks:

- **Shipping or refunding fails** on a store with Magento Inventory. Magento looks for the chosen options on the bundle row, finds none and throws a `TypeError`.
- **The invoice charges twice** on a bundle with dynamic pricing: once for the bundle row and once for its components.

There are two reasons the API can't do better on its own:

- Magento links a component to its bundle in one place only, while saving, from the parent object it holds in memory. Over JSON, a component's `parent_item` arrives as a loose copy without an id, so the component is saved without a parent.
- You can't send the link yourself (`parent_item_id`), because the bundle row has no id until the same request saves it.

## What the module does

Just before Magento saves the order, the module looks for components that name a bundle on the same order. For each one it:

1. points the component at its bundle row, so Magento stores the link;
2. writes on the bundle row what a checkout order has there: the chosen options (`bundle_options`), which rows carry the money (`product_calculations`) and which rows are shipped (`shipment_type`);
3. writes on the component what a checkout order has there: `bundle_selection_attributes` and the buy request;
4. sets `is_virtual` on the component and the bundle row as the checkout does: a component is virtual when its product is, and the bundle row when every component is. What you post for it is replaced, so a virtual component (a warranty, a download) is never shipped or put back into stock. A component whose product the catalog no longer holds keeps the `is_virtual` you posted, and counts with that value for its bundle row.

On a new order it also sets the order's own `is_virtual` from its rows, as the checkout does: the order is virtual when every row that is not under another row is, bundle or not. An order flagged virtual can't be shipped, whatever its rows. Where a row doesn't send `is_virtual`, the order keeps the value you posted.

From then on Magento reads the bundle from the order itself, never from the catalog. If the bundle changes in the catalog later, the order is still invoiced, shipped and refunded the way it was sold.

Three things the module does not do:

- **It doesn't touch your figures.** It never recalculates a price, a total or a tax, and never moves money from one row to another. What you post is what is stored.
- **It doesn't convert selection prices.** A selection price is stored as you post it, or, without a description, as the component row or the catalog has it. On an order in a currency other than the store's base currency, the selection prices in the bundle's options can differ from those of the same order placed at checkout.
- **It doesn't take stock.** See [Stock](#stock).

## Installation

### Everything in one step

[`hyva-themes/magento2-api-gaps`](https://github.com/hyva-themes/magento2-api-gaps) installs this module together with the packages for configurables, custom options and the stock of an order. It works on any store, with or without Magento Inventory (MSI):

```bash
composer require hyva-themes/magento2-api-gaps
bin/magento setup:upgrade
```

### This package alone

```bash
composer require hyva-themes/magento2-order-api-bundles
bin/magento setup:upgrade
```

The module needs Magento 2.4.7 and higher, on PHP 8.2 to 8.5. It adds no tables and has no configuration.

## Stock

Magento reserves or deducts stock when the checkout places an order. It does not do that when an order is saved through the order API. So an order created through the API is stored correctly as a bundle, but its stock is not taken unless something else does that.

[`hyva-themes/magento2-inventory-order-reservation`](https://github.com/hyva-themes/magento2-inventory-order-reservation) does, and Composer suggests it when you install this module. You can also use a module of your own.

Installing it isn't enough: it only takes the stock of an order that asks for it. Send `reserve_stock: true` in the order's own `extension_attributes`, next to `items`:

```json
{"entity": {"items": ["..."], "extension_attributes": {"reserve_stock": true}}}
```

Without it the order is saved and linked as a bundle, and no stock is taken. Magento refuses an extension attribute that no module declares, so check first that the store accepts `reserve_stock` and can register stock: `GET /V1/inventory/order-reservation` answers `ready`. That package's README explains the answer.

## Post a bundle

Use Magento's own format. Send the bundle as one item, then each component as an item that names the bundle in `parent_item`. The example asks the [stock](#stock) package to take the stock (`reserve_stock`); leave that out where the store doesn't have it:

```json
{"entity": {"extension_attributes": {"reserve_stock": true}, "items": [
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

The rules:

- **The bundle row** has `product_type: "bundle"` and lists the chosen options in `product_option.extension_attributes.bundle_options`.
- **Each component** comes after its bundle row and names it in `parent_item`, by the bundle's `sku`.
- **Always send `product_type: "bundle"` in `parent_item`.** Without it Magento takes the parent for another kind of product. A typo in the SKU then stores the component unlinked, where it should refuse the order.

### What each row needs

The module links the rows and writes their options. Everything else on a row is stored as you post it, so post it as the sale had it:

| Field | Bundle row | Component |
|---|---|---|
| `sku`, `product_id`, `name` | the bundle's | the product sold; without a description, `name` is not used, and with one it is the selection's title in the bundle's options |
| `product_type` | `bundle` | the product's type (`simple`, `virtual`, …); stored as posted |
| `qty_ordered` | the number of bundles | the quantity per bundle times the number of bundles (see [Quantities](#quantities)) |
| `parent_item` | none | `sku`, `product_id` and `product_type: "bundle"` of its bundle row |
| `product_option.extension_attributes.bundle_options` | the chosen options and selections | none |
| `price`, `row_total`, `tax_amount`, `discount_amount` and the rest of the money, with their `base_` columns | **dynamic:** the sums of its components, which carry the money. **fixed:** the bundle's price and totals | **dynamic:** the component's own share. **fixed:** `price` is the selection's unit price, and the totals, tax and discount are 0 |
| `weight`, `row_weight` | as the sale had them; the module never sets them | as the sale had them |
| `is_virtual` | set by the module | set by the module, except for a product the catalog no longer holds |

Shipped together or separately doesn't change what you post: `bundle_shipment_type`, or the catalog without a description, decides which rows a shipment names. Shipped together, a shipment names the bundle row; shipped separately, it names the components.

The `extension_attributes` on the items in the example are optional. They are explained next.

### Describe the bundle

You can tell the store exactly what you sold, so it doesn't have to look the bundle up in the catalog. That is the *bundle description*: six extra attributes.

| On | Attribute | Values |
|---|---|---|
| bundle row | `bundle_price_type` | `dynamic` (the components carry the money) or `fixed` (the bundle row does) |
| bundle row | `bundle_shipment_type` | `together` (shipped by the bundle row) or `separately` (by the components) |
| component | `bundle_option_id` | the option the component was chosen under |
| component | `bundle_option_title` | the option's title as the sale showed it |
| component | `bundle_selection_id` | the selection it is |
| component | `bundle_selection_price` | the selection's unit price as the bundle's options list it; on a fixed-price bundle the component row itself carries 0 |

What happens depends on how much of it you send:

- **All six.** The bundle is stored as you describe it, and the catalog is read only for whether each component is virtual. A sale made before a selection was removed, or before a quantity or a type changed, is stored as it was sold. Send the description if your sales can reach the store later than they were made, as with a point of sale that works offline.

A described bundle is stored on your word, as the prices and totals you post already are on this API. The module checks that the description and the bundle row's `bundle_options` agree with each other, but it doesn't read the catalog to check that a selection belongs to the bundle, that it is the product you post, or that the options and quantities are ones the catalog allows. That is what lets a sale made offline through, for a bundle that changed since. A client that posts what it didn't sell gets it stored as posted.
- **None.** The bundle is matched against the catalog as it is when the order arrives. The price type and shipment type come from the product, and components are matched to the chosen selections by product id. The catalog is read in the order's store view (its `store_id`, else the bundle row's), so the option titles, selection names and selection prices are that store view's, as at checkout. The same product in two options can't be told apart this way. You may still send `bundle_price_type` or `bundle_shipment_type` on the bundle row; each one you send has to be the product's.
- **Some of them.** The order is refused. The module never fills a gap in what you sent with what the catalog says now.

### Quantities

You don't post how many of a component go into one bundle. The module works it out: the component's `qty_ordered` divided by the bundle row's. In the example, 4 wall lights over 2 bundles is 2 per bundle.

That number has to be one Magento can work with. Every quantity is taken at the 4 decimals Magento stores and compared exactly:

- **A whole number**, normally. Magento's invoices, shipments and stock round the quantity per bundle down to a whole number.
- **A decimal**, only when the component row sends `is_qty_decimal: true`, and with 4 decimals at most. It has to be above 0 at those 4 decimals. 3 m of rope over 2 bundles is 1.5 per bundle and is accepted. 1 over 3 bundles is refused.

The bundle row's own `qty_ordered` is a whole number of bundles, unless the bundle row sends `is_qty_decimal: true`.

`option_qty` is optional. Where you send it for an option with one selection, it has to match the component's quantity per bundle.

The module writes the quantity per bundle it worked out into the buy request of the bundle row and of each component, for every option with one selection, as the checkout does. A reorder, and an order read and posted as a new one, then take that quantity. An option with several selections carries no quantity in the buy request, as at checkout, so a reorder takes the catalog's quantity for each of its selections.

`option_qty` is a whole number in Magento's API, so a decimal quantity per bundle can't be read back through it. The buy request keeps 1.5, but `GET /V1/orders/{id}` answers `option_qty: 1`. To post such an order as a new one, leave `option_qty` out of that option, or describe the bundle.

## Read an order back

`GET /V1/orders/{id}` and `GET /V1/orders` return two attributes on every stored bundle row, in `extension_attributes`. It doesn't matter how the order was placed: the checkout, the admin or this API.

| Attribute | Values |
|---|---|
| `bundle_price_type` | `dynamic` (the components carry the money) or `fixed` (the bundle row does) |
| `bundle_shipment_type` | `together` (shipped by the bundle row) or `separately` (by the components) |

They tell you how the bundle ships and refunds. They are read from the order, never from the catalog. A bundle row that stores neither has no value. The four component attributes are not returned.

### Post a stored order back

If you read an order and post it back with its item ids, it is left as it was stored. Rows that have an item id keep the options they were stored with.

A stored bundle keeps what was chosen. Post its bundle row back with the `bundle_options` the read returned, or without any, and its components with the `product_id` they have. Other selections, another `option_qty` or a component posted back as another product are refused (see [When an order is refused](#when-an-order-is-refused)): Magento would keep the stored components and write the new choice into the bundle row's buy request, so the bundle row and its components would disagree.

Magento itself gets this wrong before 2.4.9. An order posted back through the API lost the stored options of its rows: a bundle row kept only its buy request and its components kept nothing, so the order could no longer be shipped ([magento/magento2#38251](https://github.com/magento/magento2/issues/38251)).

- **On Magento 2.4.9 and higher**, Magento fixes this itself and the module leaves it alone.
- **On Magento 2.4.7 and 2.4.8**, the module does what 2.4.9 does: before the rows are saved through the REST or SOAP API, every row with an item id gets its stored options back. The buy request Magento rebuilds from the post is merged into them.

This covers every kind of product on the order, not only bundles.

### Post a read order as a new one

If you post what you read as a *new* order, without item ids, the bundle row carries only the two attributes above and the components carry no description. That counts as "no description", so the bundle is matched against the catalog. The two values then have to be the product's: while the catalog's price type and shipment type are the ones the read returned, the order is linked. Once either differs, the order is refused.

## When an order is refused

The module refuses an order with HTTP 400, and nothing is saved, when:

1. **A component names a bundle that isn't there, or a stored one.** No bundle row with that SKU comes before it, or the nearest one is already stored. Or a new row names a stored bundle row by item id, in `parent_item.item_id` or in `parent_item_id`: a stored bundle row takes no new component, and one of another order is not on this order.
2. **A bundle row chooses nothing.** A component names it, but its `bundle_options` hold no selections.
3. **A bundle row names an option or a selection twice.** Its `bundle_options` send the same `option_id` in two entries, the same selection twice under one option, or one selection under two options.
4. **The description is incomplete.** The message says what is missing on which row.
5. **The description doesn't fit the bundle row.** A component names a selection the bundle row doesn't choose under that option, a chosen selection has no component, or two components name the same selection.
6. **A quantity can't be used.** A bundle or a component is ordered in a quantity that is 0 or less at 4 decimals. A bundle row without `is_qty_decimal` is ordered in part of a bundle. A quantity per bundle isn't whole and the row has no `is_qty_decimal`, or it needs more than 4 decimals. Or, for an option with a single selection, the component's quantity per bundle differs from the row's `option_qty`.
7. **The catalog can't place it** (only without a description). The catalog's bundle doesn't hold a chosen selection, or can't place a component. Or the choice is one the checkout wouldn't take: a required option with nothing chosen under it, more than one selection under a drop-down or radio-button option, or a component whose quantity per bundle isn't the quantity the catalog fixes for a selection the customer can't change the quantity of.
8. **A stated type is wrong** (only without a description). The bundle row sends a `bundle_price_type` other than `dynamic` or `fixed`, a `bundle_shipment_type` other than `together` or `separately`, or a type the catalog's bundle doesn't have.
9. **A stored bundle is posted back with another choice.** A stored bundle row sends other selections or another `option_qty` in `bundle_options` than it is stored with, or a stored component is posted back as another product.

A bundle with a full description is never refused because of the catalog.

### What a refusal looks like

The answer is Magento's own error body. `message` is the sentence with its placeholders (`%1`, `%2`, …) left in, as Magento sends every error. `parameters` holds the value for each placeholder under its number, every value as a string, and two more keys:

- `outcome` is always `bundle_description_refused`. It tells this refusal apart from any other 400.
- `reason_code` names the check that refused the order.

```json
{"message": "The line \"%1\" sells %2 per bundle of \"%3\". Send a whole number per bundle, or set is_qty_decimal on the line.",
 "parameters": {"1": "rope", "2": "1.5", "3": "rope-kit", "outcome": "bundle_description_refused", "reason_code": "qty_per_bundle_not_whole"}}
```

To show the sentence, replace each `%n` with `parameters["n"]`. Match on `reason_code`, not on the sentence: the codes don't change, the wording may.

This is the REST answer. Over SOAP, Magento renumbers a fault's numbered parameters, so each value arrives under the number one higher than its placeholder; `outcome` and `reason_code` arrive as they are.

| `reason_code` | `message` |
|---|---|
| `bundle_not_on_order` | The line "%1" names the bundle "%2", which is not on the order before it. |
| `bundle_not_on_order` | The line "%1" names the stored bundle row %2, which is not on this order. |
| `bundle_row_stored` | The line "%1" names the bundle "%2" by SKU, but that bundle row is already stored and cannot take a new line; send the line with a new bundle row. |
| `bundle_row_stored` | The line "%1" names the bundle row %2 by item id, but that bundle row is already stored and cannot take a new line; send the line with a new bundle row. |
| `no_selections` | The bundle "%1" names no selections. |
| `option_chosen_twice` | The bundle "%1" sends option %2 twice in bundle_options. Send each option once. |
| `selection_chosen_twice` | The bundle "%1" chooses selection %2 twice in bundle_options. Send each selection once, under its own option. |
| `description_incomplete` | The bundle "%1" is described in part. Send the whole description or none of it. Missing: %2. |
| `description_value_invalid` | The line "%1" of the bundle "%2" names option %3, selection %4 at price %5; ids must be above 0 and the price not below 0. |
| `price_type_invalid` | The bundle "%1" states the price type "%2"; send "dynamic" or "fixed". |
| `shipment_type_invalid` | The bundle "%1" states the shipment type "%2"; send "together" or "separately". |
| `selection_not_chosen` | The line "%1" names selection %2 under option %3, which the bundle "%4" does not choose. |
| `selection_named_twice` | Two lines of the bundle "%1" name selection %2. |
| `chosen_selection_not_sold` | The bundle "%1" chooses selection %2, and no line of it sells it. |
| `chosen_selection_not_sold` | The bundle "%1" chooses the selections %2, and no line of it sells them. |
| `qty_differs_from_option_qty` | The line "%1" sells %2 per bundle, and the bundle "%3" states %4. |
| `bundle_qty_not_positive` | The bundle "%1" is ordered in quantity %2. |
| `bundle_qty_not_whole` | The bundle "%1" is ordered in quantity %2. Send a whole number of bundles, or set is_qty_decimal on the bundle row. |
| `line_qty_not_positive` | The line "%1" of the bundle "%2" is ordered in quantity %3. |
| `qty_per_bundle_not_positive` | The line "%1" of the bundle "%2" is ordered in quantity %3, which is 0 at %4 decimals. |
| `qty_per_bundle_too_precise` | The line "%1" sells %2 for %3 bundles of "%4", which is not a quantity per bundle of at most %5 decimals. |
| `qty_per_bundle_not_whole` | The line "%1" sells %2 per bundle of "%3". Send a whole number per bundle, or set is_qty_decimal on the line. |
| `catalog_bundle_not_found` | The line "%1" names no bundle the catalog holds. Describe the bundle to place it without the catalog. |
| `catalog_selection_not_found` | The bundle "%1" names the selection %2, which the catalog does not hold for it. |
| `catalog_selection_not_found` | The bundle "%1" names the selections %2, which the catalog does not hold for it. |
| `catalog_selection_under_other_option` | The bundle "%1" names the selection "%2" under an option it does not belong to. |
| `catalog_selection_not_sold` | The bundle "%1" names the selection "%2", and no line of it sells that product in that quantity. |
| `line_not_a_catalog_selection` | The line "%1" is not one of the selections the bundle "%2" names. |
| `price_type_differs_from_catalog` | The bundle "%1" states the price type "%2", and the catalog has "%3" for it. Send the whole description to link it as sold, or leave the types out. |
| `shipment_type_differs_from_catalog` | The bundle "%1" states the shipment type "%2", and the catalog has "%3" for it. Send the whole description to link it as sold, or leave the types out. |
| `required_option_not_chosen` | The bundle "%1" chooses nothing under the required option %2. |
| `required_option_not_chosen` | The bundle "%1" chooses nothing under the required options %2. |
| `option_takes_one_selection` | The bundle "%1" chooses %2 selections under option %3, which takes one. |
| `qty_fixed_by_catalog` | The line "%1" sells %2 per bundle of "%3", and the catalog fixes the quantity of that selection at %4. |
| `choice_changed` | The stored bundle row "%1" (item %2) sends other selections or option quantities than it is stored with. A stored bundle row keeps its choice. |
| `choice_changed` | The stored line "%1" (item %2) sends the product %3, and it is stored as the product %4. A stored line keeps its choice. |

Version 0.1.0 sends its sentences with `parameters` as a plain list of the values, and no `outcome` or `reason_code`.

## Limits of Magento itself

Two things Magento does the same for a checkout order, which a client of the order API should know:

- **After a partial invoice of a fixed-price bundle, name the rows of the next invoice.** An invoice that names no rows takes the full ordered quantity of every row that carries no money, whatever was invoiced before. The components' invoiced quantities then run over what was ordered, and with Magento Inventory a later return of the bundle is booked as a reservation instead of going back on the shelf.
- **With Magento Inventory, name the components in a credit memo's return to stock.** A return to stock that names only the bundle row puts nothing back on the shelf: Magento Inventory returns a line only when its own row is named. Without Magento Inventory, the bundle row's return takes its components along.

## What the module leaves alone

It only links a component that names a bundle on the same order and isn't stored yet. Everything else is saved as posted:

- **An order that is already stored**, whether loaded from the database or read over the API and posted back with its item ids. A posted `parent_item_id` doesn't count as proof, because Magento sets it from `parent_item` when it saves.
- **A new row whose `parent_item` or `parent_item_id` names a stored row that isn't a bundle row**, such as a stored configurable row. Magento stores it under that row.
- **A checkout order**, whose rows already point at each other.
- **The child of a configurable product.**
- **A bundle row that no component names.**

Whether a row needs linking depends only on the rows. A save that failed and is tried again with the same order links nothing twice.

## Check that the store supports it

Magento refuses extension attributes that no module declares. So before you send a description, ask the store whether the module is there:

For example, a store with 0.1.1 installed and no stock package answers:

```http
GET /rest/V1/order-api/bundles
{"version": "0.1.1", "attributes": ["bundle_price_type", "bundle_shipment_type", "bundle_option_id", "bundle_option_title", "bundle_selection_id", "bundle_selection_price"], "companion_ok": true}
```

- `version` is the package version Composer installed: `dev-main` for a branch install, `unknown` outside Composer.
- `attributes` are the description attributes the store accepts.
- `companion_ok` (from 0.1.1) says whether the store's stock registration can handle a linked bundle. It concerns `hyva-themes/magento2-inventory-order-reservation-msi` (module `Hyva_InventoryOrderReservationMsi`), the part of the [stock](#stock) package that works with Magento Inventory. Before 0.1.2 it reads the invoiced, canceled and refunded quantities of a bundle's components wrong, and can reserve the wrong stock for them. `companion_ok` is `true` when that module isn't enabled, or is at 0.1.2 or higher. It is `false` when it's older, or when its version can't be read (a branch install of a release before 0.1.2). It is always there, `true` or `false`. A 0.1.0 store doesn't send it.
- `companion_ok: true` does not say that the store takes stock. A store without any stock registration answers `true` too, because nothing there reads a bundle wrong. Whether stock is taken depends on the stock package being installed and ready (its own `GET /V1/inventory/order-reservation` answers `ready`) and on the order sending `reserve_stock: true`.
- The route needs the ACL resource `Hyva_OrderApiBundles::capabilities`. Grant it to the integration or role your client uses.

## For module developers: where it runs

The linking is a `beforeSave` plugin on `Magento\Sales\Api\OrderRepositoryInterface`, at sortOrder 12. That position is chosen for two reasons:

- A module that answers a repeated request with the order it already placed, using an around plugin at 10 or lower, does so before the linking runs.
- A refusal comes before any plugin from 15 up books money against the order.

An `after` plugin on the repository's `get` and `getList` adds the two bundle types to the orders it reads.

For an order posted back (see [Post a stored order back](#post-a-stored-order-back)), a `before` plugin on `Magento\Sales\Model\ResourceModel\Order\Relation::processRelation` restores the stored product options, in the `webapi_rest` and `webapi_soap` areas only. It checks whether Magento's own plugin for this exists (2.4.9 and higher) and does nothing when it does.

## Tests

### Unit tests

They run on their own with PHPUnit 10, against a Magento install's autoloader. Set `MAGENTO_VENDOR_PATH` to that install's `vendor/autoload.php` (the file, not the directory), or keep a Magento install next to the package.

```bash
MAGENTO_VENDOR_PATH=/path/to/magento/vendor/autoload.php php phpunit-10.phar
```

The PHPUnit 10 phar isn't in the repository. Get it from `https://phar.phpunit.de/phpunit-10.phar`. Don't use the PHPUnit 12 in Magento 2.4.9's `vendor/`: `phpunit.xml.dist` is written for PHPUnit 10.

### Integration tests

They run against a live development store with the module installed, so inside the store's container. `MAGENTO_ROOT` says where the store is (default `/var/www/html`).

```bash
php phpunit-10.phar -c phpunit.integration.xml.dist
```

With DDEV, from the store root: `ddev exec "cd <path to this package> && php phpunit-10.phar -c phpunit.integration.xml.dist"`.

What they do:

- They post orders through Magento's own request handling and the order repository, then invoice, ship, refund and cancel them through the services behind the REST routes.
- They sell the catalog's `bundle-lighting-trio` and a fixed-price bundle (`bundle-nook-corner`, or the SKU in `BUNDLE_FIXED_SKU`). The fixed-price case is skipped when the catalog has none.
- They set the stock of the components to 10 for each test and put it back after.
- The orders stay in the store, under `bundle-order-proof@example.com`.

What they need:

- `hyva-themes/magento2-inventory-order-reservation` in the store (`require-dev` in `composer.json`), because every order they post asks it to reserve stock. Without it the tests are skipped.
- Components that can be sold. Reservations that other orders still hold on these SKUs count against the 10.

## License

Dual-licensed under OSL 3.0 and AFL 3.0; see `COPYING.txt`.
