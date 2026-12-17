# Changelog

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/).

---

## 0.1.2 (unreleased)

### Fixed
* A new row that names a stored bundle row by item id, in `parent_item.item_id` or in `parent_item_id`, is refused with `bundle_row_stored`, as one that names it by SKU already was. Magento stored it under that row without the `bundle_selection_attributes` a component needs, so shipments, cancellations and stock read it wrong. A new row that names a stored bundle row of another order is refused with `bundle_not_on_order`.
* A stored bundle posted back with other selections or another `option_qty` on its bundle row, or with a stored component as another product, is refused with the new reason code `choice_changed`. Magento kept the stored components and wrote the new choice into the bundle row's buy request, so a reorder took the new choice. An order posted back as it was read still passes.
* A bundle row that sends an option twice in `bundle_options`, a selection twice under one option, or one selection under two options is refused with the new reason codes `option_chosen_twice` and `selection_chosen_twice`. Magento added the repeated entries up in the bundle row's buy request, while the components were linked to one of them.
* An undescribed bundle is read from the catalog in the order's store view (its `store_id`, else the bundle row's), so its option titles, selection names and selection prices are that store view's, as at checkout. They were the admin's or those of the store view in the request's URL.
* On Magento 2.4.7 and 2.4.8, an order posted back gets the stored options of its own rows only. An item id of another order's row no longer brought that row's options into the answer.
* A refusal that names several selections says so in the plural. A sentence that names one selection is unchanged.
* The refusal of a new row that names a stored bundle row by SKU writes "SKU" in capitals.
* Quantities are compared exactly at the 4 decimals Magento stores, no longer with a float tolerance: a component sold 1.0001 per bundle no longer passes for an `option_qty` of 1. A component whose quantity is 0 at 4 decimals is refused with the new reason code `qty_per_bundle_not_positive`, where it was linked as 0 per bundle. A bundle row ordered in part of a bundle without `is_qty_decimal` is refused with the new reason code `bundle_qty_not_whole`; Magento's invoices cut such a quantity to a whole number.
* An undescribed bundle is refused where the checkout would not take its choice: a required option with nothing chosen under it (`required_option_not_chosen`), more than one selection under a drop-down or radio-button option (`option_takes_one_selection`), or a component in another quantity per bundle than the catalog fixes for a selection whose quantity can't be changed (`qty_fixed_by_catalog`). A described bundle is not checked against the catalog, as before.
* The buy request of a linked bundle row and of its components names the quantity per bundle of every option with one selection, also where the bundle row sent no `option_qty`. A reorder took 1 of such a component, and an order read and posted as a new one was refused.
* A new order's `is_virtual` is set from its rows, as at checkout: virtual when every row that is not under another row is. An order posted as virtual with a shippable row could not be shipped. An order with a row that sends no `is_virtual` keeps what was posted.
* A bundle row's `is_virtual` counts a component the catalog no longer holds with the value posted for it, so a bundle row is virtual exactly when all its components are.

### Changed
* The README says that the stock package only takes the stock of an order that sends `reserve_stock: true`, and shows it in the example, and that `companion_ok: true` does not say the store takes stock.
* The README says that a described bundle is stored on the caller's word without the catalog, that selection prices are stored unconverted, which fields each row needs per price type and shipment type, and two limits of Magento itself: an invoice after a partial invoice of a fixed-price bundle has to name its rows, and with Magento Inventory a return to stock has to name the components.

## 0.1.1 (2026-12-14)

### Added
* Every refusal of a posted bundle before the order is saved says which check refused it. The web API's error body keeps its HTTP 400 and its `message`, and its `parameters` now carry `outcome: "bundle_description_refused"` and a `reason_code` per check, with the values under the number of the placeholder each fills, as strings. The README lists every code with its message.
* `GET /V1/order-api/bundles` answers `companion_ok`: `false` when `hyva-themes/magento2-inventory-order-reservation-msi` is enabled and older than 0.1.2, the release that reads a bundle's component quantities right, or when its version can't be read; `true` otherwise.

### Fixed
* A linked bundle's rows get the `is_virtual` the checkout gives them, whatever the client posted: a component is virtual when its product is, and the bundle row when every component is. A virtual component posted as shippable was shipped with the bundle and, on a refund, put back into stock. A component whose product the catalog no longer holds keeps what was posted.

## 0.1.0 (2026-12-11)

### Added
* `POST /V1/orders` and `PUT /V1/orders/create` link the bundle components a client posts to their bundle row, and write the product options a checkout order has, so Magento stores a real bundle that invoices, ships, refunds and cancels as one.
* An order already stored and posted back with its item ids keeps the options it was stored with. A new order is linked even when it carries a `parent_item_id` or a `parent_item` with another order's item id. A new component that names a stored bundle row by sku is refused; one whose `parent_item` carries that row's item id is left as posted, so core stores it under that row without `bundle_selection_attributes`.
* A bundle can carry a description (`bundle_price_type`, `bundle_shipment_type`, `bundle_option_id`, `bundle_option_title`, `bundle_selection_id`, `bundle_selection_price`) and is then linked as it was sold, without reading the catalog. A bundle without one is linked against the catalog; a bundle with part of one is refused.
* `GET /V1/orders/{id}` and `GET /V1/orders` return `bundle_price_type` and `bundle_shipment_type` on every stored bundle row.
* A bundle row that carries only those two, with no description on its components, counts as undescribed, so an order read and posted as a new one is linked against the catalog. A type the row states has to be the catalog's, or the order is refused.
* `GET /V1/order-api/bundles` reports the installed version and the description attributes, under the ACL resource `Hyva_OrderApiBundles::capabilities`.
* `composer.json` suggests `hyva-themes/magento2-inventory-order-reservation`, which takes the stock of an order created through the order API, and lists it under `require-dev` for the integration tests.

### Fixed
* On Magento 2.4.7 and 2.4.8, an order read with `GET /V1/orders/{id}` and posted back with its item ids lost its items' product options: a bundle row kept only its buy request and its components kept nothing ([magento/magento2#38251](https://github.com/magento/magento2/issues/38251)). Every item with an item id now keeps the options it was stored with, as Magento 2.4.9 does in core.
