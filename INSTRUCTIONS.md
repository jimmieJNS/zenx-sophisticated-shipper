# zenX Sophisticated Shipper — Instructions

**Compatibility:** Zen Cart 2.0.0–2.2.3 (v1.1.4, 2026-12-23). Zen Cart 2.0.0-2.2.3 compatibility: executeUpgrade signature compatible with 2.0.0/2.0.1 installer base; on Zen Cart 2.0.0/2.0.1 (no encapsulated module discovery, added in 2.1.0) the installer copies the shipping/order-total module and language files into the webroot and removes them on uninstall.

Advanced table-rate and live-carrier shipping for Zen Cart
2.2.0–2.2.2. Table methods need **no carrier account**; optional
USPS, UPS, FedEx and Freightquote calculators use your own
carrier credentials. PHP 8.0+ and cURL for live rates.

## Install

1. Upload the `ZenxSophisticatedShipper` folder to `zc_plugins/`.
2. Admin > Modules > Plugin Manager > install **zenX Sophisticated
   Shipper**. This creates the methods/regions tables (with editable
   example methods), product tag/rate/dimension/freight columns, and
   the Tools admin page.
3. Admin > Modules > Shipping > **zenX Sophisticated Shipper** >
   Install, then set Enable = True, tax class/basis, sort order,
   origin/units and any live-carrier credentials.
4. Admin > Tools > **zenX Sophisticated Shipper**: edit the example
   methods/regions to your real rates, or delete them and build
   your own. Use the Test quote form before going live.

Disable any other shipping module you no longer want quoted, or
customers will see both sets of options.

## Concepts

- A **method** is a customer-facing option (Standard Ground,
  Express, Store Pickup, Freight — call store...).
- **Product selection** decides which products a method serves:
  - *Fallover* — every product not specifically assigned elsewhere.
  - *All products* — always offered.
  - *Custom tag* — products whose product-edit **Sophisticated
    Shipper Tag** matches one of the method's selection values.
  - *Category IDs* — products in those categories or any
    subcategory.
  - *Manufacturer IDs or names*.
  - *Product IDs or models*.
  - A product matched by a specific method (tag/category/
    manufacturer/product) ships only by its specific methods plus
    any All-products methods. Otherwise fallover methods apply.
  - **Exclusions** remove products from a method:
    `tag:Heavy`, `category:12`, `manufacturer:5`, `product:MODEL`,
    or a bare tag/model/ID.
- A **region** belongs to a method and carries the rate. Regions
  are tried in sort order; the first match with a covering rate
  table wins. Put specific regions before broad ones.
- Mixed carts whose items belong to different methods produce
  **combined options** (one method choice per product group, costs
  added, titles joined with +).

## Region definitions

Comma/newline separated tokens. Kinds combine with AND, values
within a kind are OR, `!` excludes. Blank = everywhere.

| Example | Matches |
|---|---|
| `country:US` | United States |
| `country:US, state:NY` | New York |
| `country:US, state:NY, state:NJ` | New York or New Jersey |
| `postcode:10001` | one postcode |
| `postcode:100*` | postcodes starting 100 |
| `postcode:10001-10010` | postcode range |
| `city:New York` | New York |
| `country:*` | everywhere (rest of world, put last) |
| `country:US, !state:HI, !state:AK` | US except Hawaii/Alaska |
| `US:10001` | legacy country:postcode form |
| `10001, 10002` | bare postcode list |

State accepts the code (`state:NY`) or full name
(`state:New York`). Zone is accepted as an alias for state.

## Rate tables

Each region has a **basis** (weight, merchandise value, quantity
or packages) and any combination of:

- **Rate table tiers:** `1:7.95, 2:9.95, 5:12.95, *:0.65/lb`
  means up to 1 costs 7.95, up to 2 costs 9.95, up to 5 costs
  12.95, and each unit over 5 adds 0.65. The overage suffix can
  be `/lb`, `/kg`, `/unit`, `/each` or omitted. Without an
  overage entry, amounts above the last tier do not quote from
  that region (the next matching region is tried).
- **Block rates:** `block:5:10` — every started block of 5 basis
  units costs 10 (nested/block pricing).
- **Flat rate** added to the tier charge (or alone, with a blank
  table, for a simple flat rate).
- **Per unit** — per basis unit, added.
- **Percent of value** — percent of merchandise value, added.
- **Per item** — per cart item, added.

Example combination: basis weight, table `5:10, *:1/lb`, flat
2.00, percent 1% — a 7 lb, $100 shipment costs
10 + 2×1 + 2 + 1 = $15.00 before method-level fees.


## Live carrier calculators (USPS / UPS / FedEx / Freightquote)

Any method can be a **table** method or a live calculator method.
This mirrors Advanced Shipper: product selection, fallover,
regions, source/drop-ship address per region, scheduling,
handling/surcharges, packaging and title templates all work the
same; only the base rate comes from the carrier.

1. In **Modules > Shipping > zenX Sophisticated Shipper**, enter
   the global origin address, weight/dimension units, default
   package dimensions, and credentials for each carrier you use.
   Test/sandbox switches are separate per carrier.
2. In **Tools > zenX Sophisticated Shipper**, click **Add disabled
   USPS / UPS / FedEx / Freightquote examples**, or edit a method
   and set **Calculator**.
3. Set **Carrier services** (blank = every returned service),
   rate type, residential/commercial, markup percent/flat,
   cheapest-only or all services, declared value, signature and
   freight accessorials.
4. Keep a region rate table on live methods: it is the
   **fallback** when credentials are missing or the carrier API
   cannot quote (unless fallback is turned off). Region flat /
   per-item / percent fields are add-ons to the carrier charge.
5. For drop-shipping, set the **source company/address/city/
   state/postcode/country on the region**. Blank source fields use
   the global origin. Different regions of one method can rate
   from different warehouses/manufacturers.
6. Enable the method and run **Test quote** with weight, value,
   quantity and dimensions.

Carrier notes:

- **USPS:** OAuth Consumer Key/Secret from the USPS Customer
  Onboarding Portal. Domestic and international Prices v3.
  Services are mail classes such as `USPS_GROUND_ADVANTAGE`,
  `PRIORITY_MAIL`, `PRIORITY_MAIL_EXPRESS`. Price type
  RETAIL/COMMERCIAL/CONTRACT; optional account type/number.
  Multi-package shipments are priced per package and combined by
  service.
- **UPS:** OAuth Client ID/Secret from the UPS Developer Portal
  with Rating API enabled, plus account/shipper number for
  negotiated rates. Service codes such as `03` Ground, `12`
  3 Day Select, `02` 2nd Day Air, `01` Next Day Air. Each selected
  service is rated separately.
- **FedEx:** Developer Portal API Key/Secret and account number.
  Rates and Transit Times API. Services such as `FEDEX_GROUND`,
  `FEDEX_HOME_DELIVERY`, `FEDEX_2_DAY`, `STANDARD_OVERNIGHT`.
  Rate type ACCOUNT/LIST/PREFERRED. Child-key grant fields are
  supported for compatible/integrator accounts.
- **Freightquote:** C.H. Robinson Navisphere Client ID/Secret and
  customer code. LTL (or TL) quotes with carrier names and
  transit days. Product edit fields provide freight class, NMFC,
  package type, quantity per pallet, hazmat and stackable.
  Accessorial codes include `RES`, `LFT`, `IDL`, `CON`, `LTD`,
  `TERM`; residential delivery adds RES+LFT automatically.
  This module quotes freight; it does not book it.

Packages: own-box products ship as their own packages; other
items are consolidated and split at the method max package
weight or carrier limit (USPS 70 lb, UPS/FedEx 150 lb).

Shipment weight limits and freight takeover:

- Every method has **Min shipment weight** and **Max shipment
  weight** (total shipment weight, 0 = no limit). Outside the
  range the method does not quote.
- Parcel carriers also stop at their carrier cap - USPS 70 lb,
  UPS/FedEx 150 lb **total** - instead of splitting a heavy
  shipment into many parcel boxes. Set a higher Max shipment
  weight on the method only if you really ship multi-package
  parcel over the cap. A single own-box package over the
  carrier per-package cap never quotes parcel.
- **Freight takeover:** once a Freightquote method actually
  quotes at or over its activation weight (its Min shipment
  weight; if that is 0, over 150 lb), every other shipping
  method for those items is hidden except store pickup. So a
  700 lb cart shows freight and pickup only - no parcel or
  table rates. Below the activation weight freight is just
  another option and hides nothing. The carrier examples seed
  freight with Min shipment weight 150 and parcel/table
  examples with Max shipment weight at their caps; set the
  same values on existing methods after upgrading. Product
dimensions are used when entered; otherwise the default package
dimensions apply. Packaging weight is added per package.
Declared value over $100 is sent when enabled. Identical quotes
and OAuth tokens are cached for the configured minutes. Debug
Logging records carrier errors without credentials/tokens.

Title templates also support `{carrier}`, `{service}` and
`{method_extra_title}`. Without a template, the carrier service
name is appended to the method title and carrier transit days
drive the estimated delivery date when returned.

## Method charges and rules

- **Handling fee**, **surcharge flat**, **surcharge percent**
  (of the region rate).
- **Insurance surcharge:** percent of merchandise value and/or
  flat, with optional minimum/maximum. This is your own charge;
  it does not buy carrier insurance.
- **Large-order surcharge** when merchandise value reaches a
  threshold.
- **Free over** merchandise value (handling/surcharges are also
  waived). Never-free products still cannot ride a $0 method
  (pickup excepted).
- **Minimum / maximum charge** caps.
- **Store pickup** methods title as Ready today / Ready by date.
- **Contact-store** methods show your contact text instead of a
  calculated rate (useful for freight/oversize).

## Individual product rates

On the product edit page: **Individual Shipping Rate** (blank =
method table rate, 0 = $0), optional US / Canada / International
rates, each-additional-unit rate, per-line maximum, and mode
*Replace method rate* or *Add on top of method rate*. Replace
lines are excluded from weight/value table math; their exact
charge is added to the chosen option and noted in the title.

## Always free / never free

- Always Free Shipping products (and virtual products) ship free
  and are excluded from table math.
- **Never Free Shipping** (product edit radio, value 3) items do
  not ride a $0 shipping method, pickup excepted.

## Packaging

- **Package weight** per package is added to the rated weight.
- **Max package weight** splits heavier shipments into multiple
  packages (for package-basis tables and per-package weight).
- Products flagged ships-in-own-box each count as a package.
- **Dimensional divisor:** when product length/width/height are
  known, dim weight = L×W×H/divisor (139 in/lb, 5000 cm/kg) and
  the greater of actual/dim weight is rated.
- Attribute weight adjustments are included.

## Scheduling and titles

- **Processing days:** 0 = in stock / ready today, ships the same
  business day.
- **Transit min/max** business days, **order cutoff** (HH:MM),
  **shipping weekdays** (1=Mon..7=Sun) and **holidays**
  (YYYY-MM-DD list) drive the estimated delivery date.
- **Available from/to** date-times schedule a method on/off
  (promotions, seasonal methods).
- **Title template** placeholders: `{method}` `{date}`
  `{ship_date}` `{transit}` `{processing}` `{weight}`
  `{packages}` `{carrier}` `{service}` `{method_extra_title}`.
  Blank = automatic title with estimated delivery.

## Test quote, clone, import/export

Tools > zenX Sophisticated Shipper includes a test-quote
simulator (country/postcode/state/city/weight/value/quantity/
tag/dimensions), method cloning, and JSON export/import of all methods and
regions — build rates on a test store, export, import live.

## Settings (Modules > Shipping)

Enable, tax, zone, package weight, contact text, origin,
units/default dimensions, currency conversion, carrier timeout/
cache, USPS/UPS/FedEx/Freightquote credentials and test modes,
freight defaults, debug logging and sort order.

## Uninstall and complete removal

Plugin Manager uninstall removes the admin page and module
settings. Methods/regions tables and product columns/data are
retained so reinstalling restores your setup. To remove
everything, after uninstalling run (adjust DB_PREFIX if used):

```sql
DROP TABLE IF EXISTS zenx_soph_regions;
DROP TABLE IF EXISTS zenx_soph_methods;
ALTER TABLE products
  DROP COLUMN zenx_soph_tag,
  DROP COLUMN zenx_soph_individual_rate,
  DROP COLUMN zenx_soph_individual_rate_us,
  DROP COLUMN zenx_soph_individual_rate_ca,
  DROP COLUMN zenx_soph_individual_rate_intl,
  DROP COLUMN zenx_soph_individual_rate_additional,
  DROP COLUMN zenx_soph_individual_rate_max,
  DROP COLUMN zenx_soph_individual_rate_mode,
  DROP COLUMN zenx_soph_freight_class,
  DROP COLUMN zenx_soph_nmfc,
  DROP COLUMN zenx_soph_package_type,
  DROP COLUMN zenx_soph_pallet_qty,
  DROP COLUMN zenx_soph_hazmat,
  DROP COLUMN zenx_soph_stackable;
```

Never drop stock Zen Cart columns such as
`product_is_always_free_shipping`, `products_length`,
`products_width`, `products_height` or
`product_ships_in_own_box` — they belong to Zen Cart.

## Troubleshooting

- **No options at checkout:** module enabled in Modules >
  Shipping? Method enabled, inside its availability dates, with
  at least one enabled region matching the destination and a rate
  table covering the amount? Run the test quote.
- **Wrong method for a product:** check specific assignments
  (tag/category/manufacturer/product) — they override fallover.
- **Rate too high/low:** check package weight, dimensional
  divisor, handling/surcharges, and whether an earlier region
  matched first.
- **Both old and new options show:** disable the other shipping
  module in Modules > Shipping.

- **Live carrier method falls back / does not quote:** check
  credentials, test vs production mode, origin postcode, service
  codes, account number and product dimensions/weight. Enable
  Debug Logging and check
  `logs/zenx_sophisticated_shipper_debug.log`.


## v1.1.5 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
