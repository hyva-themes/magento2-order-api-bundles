# Changelog

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/).

---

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
