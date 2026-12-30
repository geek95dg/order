# Change Log

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/)
and this project adheres to [Semantic Versioning](http://semver.org/).

## [2.14.3.12] - 2026-12-23

The GLPI 12 line: version 2.14.3 for GLPI 12.0 and later (PHP 8.3 or newer). GLPI 11 stays on
2.14.3 (branch `main`). The plugin does the same as on GLPI 11 and takes the database over as it
is: update GLPI, replace the plugin folder, run `php bin/console plugin:resume_execution`, then
update and enable the plugin in *Setup > Plugins*.

### Changed

- GLPI 12 only: typed core properties; no CSRF token fields, no `inc/includes.php`, no `getEntitiesRestrictRequest()`; the signature image is returned to the kernel
- OT documents and the e-mail header image: file name, path and type are written to the document after it was created, because GLPI 12 removes them from the input of `Document::add()`
- References list: an empty type or model stays empty; GLPI 12 would show the id `0`
- Orders list: the core actions to add or remove a group, new in GLPI 12, are not offered; an order has one group and the action would fail
- "Late orders" mail: the empty order it is raised with gets its columns first; GLPI 12 would log a warning
- `front/ordertype.php` and `front/othertype.form.php` are served by GLPI's own dropdown controllers, like the other dropdowns
- `tools/glpi12/`: upgrade test GLPI 11.0.4 -> 12.0.3 with data in every table (`upgrade-path.sh`), run by the *GLPI 12* workflow

### Fixed

- Updating the plugin no longer overwrites the VAT of existing order lines with the VAT of their order, nor their entity
- Every second update of the plugin removed a column of the configuration table that the update before had added

## [UNRELEASED]

### Security

- `front/ot.form.php` served any GLPI document by its number to anyone who can view orders. It now serves only documents attached to an order the user can view; everything else answers 404 (2.14.3)

### Added

- Orders list: default sort by creation date, newest first
- Orders list: "Invoiced" column available in the column view settings
- OT generation popup: order number and optional commissioning / warehouse deposit dates
- New "Invoicing" massive action: create and link a bill without generating the OT file
- Configurable e-mail reminders (multiple day thresholds) for orders not yet invoiced
- Reopening an invoiced order keeps its bill, and the validation tab asks whether that bill is still correct
- A correcting bill can cover only part of an order, and a regenerated OT or a fully superseded bill is archived while staying attached to the order
- Dedicated profile rights for "Generate OT" and "Invoicing"; profiles holding UPDATE on orders receive both on upgrade
- Plugin setup can hold an uploaded header image, prepended to every e-mail the plugin sends (native notifications included)
- Administrator-mapped extra asset fields (e.g. an IMEI) as additional columns on the item generation form, per item type - covering plain table columns, the fields plugin and GLPI 11 custom assets
- The OT popup can use a mapped extra field (e.g. IMEI) as the document's serial-number source, falling back per item
- CLI tools for the notification chain: `tools/diagnose_notifications.php` (read-only report naming the first thing that silently stops a notification - the plugin's native notifications ship active but without recipients, so they can never be sent) and `tools/seed_notification_targets.php` (fills the missing recipient, preview by default, `--apply` to write)

### Fixed

- Deleting a GLPI profile no longer fails with an SQL error after its rights and user assignments were already removed: the plugin declared a relation to a table it drops itself
- An account section can be deleted again, and GLPI now sees the orders that use it: it offers a replacement, and requires one when the account section is mandatory
- No more "Invalid relations declared" warning in `php-errors.log` each time a record is purged, for example on every agent inventory
- OT/invoicing massive actions require their dedicated right server-side, instead of being runnable by read-only users
- The reminder cron no longer consumes thresholds while notifications are disabled or the reminder notification is inactive
- Unticking every position in the invoicing picker aborts with a message instead of billing the whole order
- Confirming the bill of a reopened order re-validates the order state, so a stale tab cannot re-close it
- Bill-to-item linking and the invoiced aggregate are no longer silently blocked by mandatory analytic-nature / account-section rules on legacy rows
- OT file names deduplicate in a loop, so same-second bulk runs cannot overwrite an earlier document
- Purging an order removes its reminder-ledger rows
- Mapped extra-field inputs on the generation form get the same minimum column width as the other text columns - they were crushed to a few pixels, which also made typed characters invisible
- The mail header now travels inside the message as an inline (cid:) attachment instead of a link back to the server: it referenced an URL the recipient's mail client had to fetch, which clients routinely block and which needs a reachable server, so the header arrived as a broken image
- Prepending the mail header can no longer affect whether a notification is queued: the hook is fully guarded, skips messages it already decorated, and builds the replacement through a callback so no character of the image markup can be read as a regex backreference
- Uploading the mail header now confirms with a message and shows the preview through a root-relative URL (independent of url_base); a stale schema is reported instead of silently ignoring the upload
- Fix fatal error when opening the "Generate item" massive action form for
  assignable assets (including GLPI 11 custom assets): an array value reaching a
  single-select dropdown triggered `strlen(): ... array given`
- Fix `Take item delivery` and `Cancel reception` action for `Software License`
- Texts: columns with a wrong header (supplier's product code, item type, entity on the bill tabs), search options with the name of another field, a wrong tag label of the notifications, and several texts that could not be translated

### Changed

- Order item rows are now expanded by default
- Polish translation for the OT and invoicing actions
- Polish translation completed and corrected: every text of the plugin has one, with one term per notion ("produkt" for a product reference, "pozycja" for an order line, "zasób" for the generated item). Names of order and bill states are stored in the database at installation and stay as they are
- The OT popup field feeding the document's Order column is labeled "ORDER number"
- Plugin buttons use semantic Tabler classes, so custom themes cannot leave them unreadable
- Synchronised with upstream pluginsGLPI/order 2.12.9; custom assets now become orderable through the upstream "Orderable" capacity, granted automatically on upgrade to definitions that were already in use
- Code brought in line with the checks of the plugin workflow (PHPStan, Rector, TwigCS, code style); no change in behaviour. A stored OT document or mail header image that exists but cannot be read now answers 404 instead of an empty file

## [2.12.9] - 2026-08-04

### Added
- Add grouped actions to link consumables and related items

## [2.12.8] - 2026-06-24

### Added
- Add an `Orderable` capacity for GLPI 11 custom asset definitions.

## [2.12.7] - 2026-06-03

### Fixed

- Clean plugin uninstall residual data
- Fix generate associated item massive action
- Prevent invalid references and non-existent classes during generate item flow.
- Remove unnecessary message during plugin installation
- Update locales
- Fix getDatabaseRelations() declarations to fix warnings on order deletion
- Fix `glpi_plugin_order_referencefrees` table not removed on uninstall

## [2.12.6] - 2026-02-23

### Fixed

- Fix SQL query error when displaying deliveries
- Fix error during generate associated material action
- Fix SQL warning during installation

## [2.12.5] - 2026-01-08

### Fixed

- Fix `Validation` tab from `Order`
- Fix invalid relations declared
- Fix uninstall method
- Fix action to link an existing item

## [2.12.4] - 2025-12-02

### Fixed

- Fix `order` search option from `Bill`
- Fix SQL error : Truncated incorrect DOUBLE value: `glpi_plugin_order_orders_items.plugin_order_orders_id`
- Fix missing PDF generation menu
- Fix warning: Invalid relations declared between `glpi_plugin_order_accountsections` and `glpi_plugin_order_accountsections` table.

### Added

- Add missing `value` / `num_order` from `Bill` search option

## [2.12.3] - 2025-11-25

### Fixed

- Fix SQL syntax errors in cronComputeLateOrders cron task

## [2.12.2] - 2025-11-13

### Fixed

- Restore inline editing functionality in items tab
- Fix the 'Missing table name' error message on the order.
- Add missing mass input field for immobilization number.

## [2.12.1] - 2025-10-14

### Fixed

- SQL expression in supplier survey total calculation
- Add `users_id_tech` field field for tech assignment compatibility

## [2.12.0] - 2025-10-01

### Added

- GLPI 11 compatibility

## [2.11.3] - 2025-10-14

### Fixed

- Add missing mass input field for immobilization number
- SQL expression in supplier survey total calculation

## [2.11.2] - 2025-08-07

- Update exemple.odt file to include ecotax tags
- Fix icon for `transfer` action
- Fix reference form error when ecotax_price field is not set
- Fix expanding all rows in table shows incorrect reference

## [2.11.1] - 2025-07-11

### Fixed

- Fix ODT export generation

## [2.11.0] - 2025-07-10

### Fixed

- Improved access control checks when updating user preferences
- Access checks improved for ODT export generation.
- Added missing access control.


### Added

- Add eco responsibility fees
- Addition of a massive action “Cancel receipt” (in the “attachments” tab)
- Batch data entry for item generation
- Add massive selection for delivered items
- Duplicate the delivery button at the top of the reception list

### Changed

- Implement `Twig` template for order items list and associated items

## [2.10.7] - 2025-03-19

- Fixed the cumulative total order price (TTC) calculation in budgets.
- Paid invoice changes status to Paid

## [2.10.6] - 2024-03-08

### Changed

- Fix error message during plugin update
- Fix few errors messages in debug mode


## [2.10.5] - 2024-02-23

### Changed

- Restores the ability to clone an order


## [1.9.6] - 2017-03-03

**Compatible with GLPI 0.85 and above**

### Added

- add parameter in config (Ask) to allow change of these 3 fields during each reception

### Changed

- fix bill creation on non default GLPI display method
- fix error in supplier notation
- fix various minor issues on ODT generation
- fix wrong call to CONFIG_ASK constant
- missing getTable function preventing data injection
