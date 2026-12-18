<link rel="stylesheet" href="{$basePath}/assets/inventory-reservations.css?v=18">
<section class="inventory-reservations" aria-label="Reservation detail">
  <nav class="reservation-detail-nav" aria-label="Reservation navigation"><a href="{$data.list_url}">← Back to Reservations</a><a href="{$data.product_url}">View product {$data.sku}</a></nav>
  <div class="reservation-detail-heading"><p>Sales order <strong>{$data.document_number}</strong> / line <strong>{if $data.line_number === null}—{else}{$data.line_number}{/if}</strong></p><span class="reservation-status reservation-status-{$data.status}">{if $data.status == 'ACTIVE'}Active{elseif $data.status == 'DISPATCHED'}Dispatched{else}Released{/if}</span></div>
  <p class="reservation-intro">Quantities below belong to reservation #{$data.reservation_id}.</p>
  <div class="reservation-quantities">
    <article><h2>Active quantity</h2><p class="reservation-value">{$data.active_quantity}</p></article>
    <article><h2>Claimed quantity</h2><p class="reservation-value">{if $data.claimed_quantity === null}<span class="reservation-unknown">Unknown</span>{else}{$data.claimed_quantity}{/if}</p></article>
    <article><h2>Dispatched quantity</h2><p class="reservation-value">{$data.consumed_quantity}</p></article>
  </div>
  {if $data.status != 'ACTIVE'}
    <div class="reservation-notice"><strong>This reservation is closed.</strong> Its active quantity is zero. The source references remain available for review.</div>
  {elseif !$data.claim_check_available}
    <div class="reservation-notice"><strong>Claim information unavailable.</strong> Release eligibility cannot be confirmed until the Logistics claim lookup is connected.</div>
  {elseif $data.claimed_quantity > 0}
    <div class="reservation-notice"><strong>Stock is claimed by Logistics.</strong> The current whole-line release requires all claims to be removed first, even when some quantity is unclaimed.</div>
  {/if}
  <div class="reservation-detail-grid">
    <article><h2>Source references</h2><dl class="reservation-facts">
      <div><dt>Reservation ID</dt><dd>{$data.reservation_id}</dd></div>
      <div><dt>Source Document ID</dt><dd>{$data.document_number}</dd></div>
      <div><dt>Source Document Line Number</dt><dd>{if $data.line_number === null}—{else}{$data.line_number}{/if}</dd></div>
      <div><dt>Product SKU</dt><dd><a href="{$data.product_url}">{$data.sku}</a></dd></div>
      <div><dt>UOM</dt><dd><span class="reservation-uom">{$data.unit_label}</span></dd></div>
    </dl><a href="{$data.same_line_url}">Reservations for this Sales order</a></article>
    <article><h2>Trip references</h2><dl class="reservation-facts">
      <div><dt>Trip ID</dt><dd>{if $data.trip_id === null}—{else}<a href="{$data.trip_url}">{$data.trip_id}</a>{/if}</dd></div>
      <div><dt>Trip-line ID</dt><dd>{if $data.trip_line_id === null}—{else}<a href="{$data.trip_url}">{$data.trip_line_id}</a>{/if}</dd></div>
    </dl></article>
  </div>
  {if $data.trip_line_id !== null}
    <section class="reservation-trip-card" id="trip-line-details" aria-label="Trip line details">
      <div class="reservation-trip-header">
        <div>
          <p class="reservation-trip-eyebrow">Trip line details</p>
          <h2>{if $data.trip_line === null}Line {$data.trip_line_id}{else}Line #{$data.trip_line.line.line_id}{/if}</h2>
        </div>
        <a class="reservation-trip-close" href="#">Close</a>
      </div>
      {if $data.trip_line_forbidden|default:false}
        <div class="reservation-notice"><strong>Trip details unavailable.</strong> You do not have permission to read Logistics trips.</div>
      {elseif $data.trip_line === null}
        <div class="reservation-notice"><strong>Trip line not found.</strong> Line {$data.trip_line_id} is not saved on trip {$data.trip_id} in Logistics.</div>
      {else}
        <div class="reservation-trip-section">
          <h3>Line summary</h3>
          <dl class="reservation-trip-fields">
            <div><dt>Line ID</dt><dd>{$data.trip_line.line.line_id}</dd></div>
            <div><dt>Trip ID</dt><dd>{$data.trip_line.line.trip_id}</dd></div>
            <div><dt>Sales line ID</dt><dd>{$data.trip_line.line.sales_line_id}</dd></div>
            <div><dt>Product ID</dt><dd>{$data.trip_line.line.product_id}</dd></div>
            <div><dt>Quantity</dt><dd>{$data.trip_line.line.quantity}</dd></div>
            <div><dt>Line load (KG)</dt><dd>{$data.trip_line.line.line_load}</dd></div>
            <div><dt>Total weight (KG)</dt><dd>{$data.trip_line.line.total_weight}</dd></div>
            <div><dt>Created</dt><dd>{$data.trip_line.line.created_at}</dd></div>
            <div><dt>Updated</dt><dd>{$data.trip_line.line.updated_at}</dd></div>
          </dl>
        </div>
        <div class="reservation-trip-section">
          <h3>Trip</h3>
          <dl class="reservation-trip-fields">
            <div><dt>Trip code</dt><dd>{$data.trip_line.trip.trip_code}</dd></div>
            <div><dt>Status</dt><dd>{$data.trip_line.trip.status}</dd></div>
            <div><dt>Sales order ID</dt><dd>{$data.trip_line.trip.sales_order_id}</dd></div>
            <div><dt>Vehicle ID</dt><dd>{$data.trip_line.trip.vehicle_id}</dd></div>
            <div><dt>Driver ID</dt><dd>{$data.trip_line.trip.driver_id}</dd></div>
            <div><dt>Planned departure</dt><dd>{$data.trip_line.trip.planned_departure_at}</dd></div>
            <div><dt>Cancellation reason</dt><dd>{$data.trip_line.trip.cancellation_reason}</dd></div>
          </dl>
        </div>
        <div class="reservation-trip-section">
          <h3>Sales line</h3>
          <dl class="reservation-trip-fields">
            <div><dt>Line ID</dt><dd>{$data.trip_line.sales_line.line_id}</dd></div>
            <div><dt>Order ID</dt><dd>{$data.trip_line.sales_line.order_id}</dd></div>
            <div><dt>Line number</dt><dd>{$data.trip_line.sales_line.line_number}</dd></div>
            <div><dt>Description</dt><dd>{$data.trip_line.sales_line.description}</dd></div>
            <div><dt>Quantity</dt><dd>{$data.trip_line.sales_line.quantity}</dd></div>
            <div><dt>Unit price</dt><dd>{$data.trip_line.sales_line.unit_price}</dd></div>
          </dl>
        </div>
        <div class="reservation-trip-section">
          <h3>Product</h3>
          <dl class="reservation-trip-fields">
            <div><dt>Product ID</dt><dd>{$data.trip_line.product.product_id}</dd></div>
            <div><dt>Name</dt><dd>{$data.trip_line.product.name}</dd></div>
            <div><dt>SKU</dt><dd>{$data.trip_line.product.sku}</dd></div>
            <div><dt>Warehouse</dt><dd>{$data.trip_line.product.warehouse}</dd></div>
            <div><dt>Unit pack</dt><dd><span class="reservation-uom">{$data.trip_line.product.unit_pack}</span></dd></div>
            <div><dt>Unit weight (g)</dt><dd>{$data.trip_line.product.unit_weight_grams}</dd></div>
          </dl>
        </div>
        <div class="reservation-trip-section">
          <h3>Current stock balance</h3>
          <dl class="reservation-trip-fields">
            <div><dt>On hand</dt><dd>{$data.trip_line.stock.on_hand}</dd></div>
            <div><dt>Reserved</dt><dd>{$data.trip_line.stock.reserved}</dd></div>
            <div><dt>Available</dt><dd>{$data.trip_line.stock.available}</dd></div>
            <div><dt>Last updated</dt><dd>{$data.trip_line.stock.updated_at}</dd></div>
          </dl>
        </div>
      {/if}
    </section>
  {/if}
</section>
