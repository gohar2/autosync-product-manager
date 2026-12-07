# AutoSync Product Manager: Block Unsellable Products and Automatically Remove Them

## Ticket overview

The client wants to improve the AutoSync Product Manager so that
products that cannot be sold are automatically blocked and eventually
removed from the store.

The system should identify products that are unsellable for reasons such
as:

-   A product has no price.
-   A product has been out of stock for too long.
-   A product no longer exists in the AutoSync API.
-   A product has been discontinued or removed by the supplier.

The goal is to ensure customers only see products that are actually
available and sellable.

## 1. Updated rule #2: Track stale zero-stock products ourselves

The client originally considered using AutoSync's `UpdatedAt` field to
determine how long a product had been out of stock.

AutoSync clarified that `UpdatedAt` does **not** track inventory
changes. It tracks when the catalog record was updated.

For example:

-   Product A has 462 items in stock.
-   Its `UpdatedAt` date is July 31, 2026.
-   Product B has disappeared from the supplier's file and has zero
    inventory.
-   Its `UpdatedAt` date is also July 31, 2026.

Both products can have the same `UpdatedAt` date even though their
inventory situations are different.

**Conclusion:** Do not use `UpdatedAt` to calculate how long a product
has been out of stock.

Instead, implement our own tracking using a new database column called
`zero_since`.

## 2. Add the `zero_since` column

Add a `zero_since` column to the product hash table. It stores the date
and time when a product's inventory first changes from a value above
zero to zero.

The tracking should work as follows:

### When inventory changes from above zero to zero

-   Set `zero_since` to the current date and time.
-   This marks the beginning of the product's out-of-stock period.

### While inventory remains zero

-   Keep the original `zero_since` value.
-   Do not update or reset it on every sync.

### When inventory becomes greater than zero again

-   Clear `zero_since`.
-   The product's consecutive zero-stock period has ended.

## 3. Block products after the configured number of zero-stock days

Block a product when it has remained at zero inventory for **more than N
consecutive days**.

-   The default value of N is **60 days**.
-   The setting must be configurable; do not hardcode 60 days.
-   Use the blocking reason `zero_stock_expired`.

Examples:

-   With a 30-day setting, block after more than 30 consecutive days at
    zero.
-   With a 60-day setting, block after more than 60 consecutive days at
    zero.
-   With a 90-day setting, block after more than 90 consecutive days at
    zero.

If inventory becomes greater than zero during that period, clear
`zero_since` and reset the consecutive-day count.

## 4. Handle products that are already at zero when the feature is deployed

There may already be products with zero inventory when this feature
first ships.

Do **not** block all those products immediately.

On the first run after deployment:

-   Find products that are already at zero inventory and do not yet have
    a `zero_since` value.
-   Set `zero_since` to the deployment date/time.
-   Start counting the configured zero-stock period from that point.

The client will handle older existing products separately through a
one-time cleanup list.

## 5. AutoSync clarification about discontinued products

AutoSync explained that tires and wheels behave differently.

### Tires

-   Suppliers do not notify AutoSync when a part is discontinued.
-   The part simply disappears from the supplier file.
-   AutoSync sets its inventory to zero but keeps the last known price
    on the record.
-   There is no discontinued tracking for tires, so the `Status` field
    cannot be used to identify discontinued tires.

This is why the new `zero_since` tracking is needed.

### Wheels

-   Wheels do have discontinued tracking.
-   The API is configured to return Active wheels only.
-   Discontinued wheels are already excluded from API results.
-   The existing missing-from-API rule (#4) therefore handles
    discontinued wheels.

**No change is needed for wheels.**

## 6. What to do with `UpdatedAt`

-   Adding `i-updatedAt` to the API calls is no longer necessary for
    this rule.
-   It is acceptable to keep it if it is useful for the review list.
-   Do not use it to determine how long inventory has been zero.

## 7. Implementation progress

Use the checklist below to track the implementation tasks. Tick each item off as it is completed.

-   [ ] Add a `zero_since` column to the product hash table.
-   [ ] Detect when inventory changes from above zero to zero.
-   [ ] Store the current timestamp when inventory first becomes zero.
-   [ ] Keep `zero_since` unchanged while inventory remains zero.
-   [ ] Clear `zero_since` when inventory becomes greater than zero.
-   [ ] Add a configurable zero-stock expiration setting, defaulting to
    60 days.
-   [ ] Block products after they have been at zero for more than the
    configured number of consecutive days.
-   [ ] Use `zero_stock_expired` as the blocking reason.
-   [ ] On the first run after deployment, initialize `zero_since` for
    products already at zero using the deployment date/time.
-   [ ] Keep the existing missing-from-API rule for discontinued wheels.
-   [ ] Do not use `UpdatedAt` to determine inventory age.
-   [ ] Keep the other rules and requirements in the original ticket
    unchanged.

## 8. Example

Imagine a tire called **Michelin Defender**.

  Date       Inventory `zero_since`   Status
  -------- ----------- -------------- ----------
  Jan 1             20 NULL           Sellable
  Jan 5              0 Jan 5          Sellable
  Jan 20             0 Jan 5          Sellable
  Feb 20             0 Jan 5          Sellable
  Mar 7              0 Jan 5          Blocked

Once the tire has been at zero for more than 60 consecutive days, the
system blocks it with the reason `zero_stock_expired`.

If inventory becomes 10 on February 20 instead, `zero_since` is cleared
and the product's zero-stock period resets.

## 9. What changed in the ticket?

The client has **not changed the entire ticket**. Only rule #2 has been
replaced.

### Previous approach

Use AutoSync's `UpdatedAt` field to identify stale inventory.

### New approach

-   Track inventory changes ourselves using `zero_since`.
-   Block products after more than 60 consecutive days at zero inventory
    by default.
-   Make the zero-stock threshold configurable.
-   Initialize existing zero-stock products from the deployment date on
    the first run.

**Everything else in the original ticket stays the same.**

## Main takeaway

The main backend work is to implement zero-stock tracking, configurable
expiration, and automatic product blocking. The implementation must
preserve the original zero-stock start date while inventory remains at
zero, reset it when inventory returns, and avoid immediately blocking
products that were already out of stock when the feature is deployed.
