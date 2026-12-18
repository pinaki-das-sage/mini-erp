<form id="purchasing-vendor" class="panel" method="post" action="{$basePath}/api/purchasing/vendors" hidden>
  <h2>New vendor</h2><div class="purchasing-grid">
  <div class="purchase-summary"><strong>Vendor code</strong><span>Assigned when saved (V-001, V-002, ...)</span></div>
  <label>Vendor name * <input name="name" type="text" maxlength="100" required></label>
  <label>Contact Person <input name="contact" type="text" maxlength="100"></label>
  <label>Email <input name="email" type="email" maxlength="100"></label>
  <label>Phone <input name="phone" type="tel" maxlength="20" pattern="[6-9][0-9]{ldelim}9{rdelim}" placeholder="10-digit Indian mobile number"></label>
  <label>Address line 1 * <input name="addr_1" type="text" maxlength="150" required></label>
  <label>Address line 2 <input name="addr_2" type="text" maxlength="250"></label>
  <label>City * <input name="city" type="text" maxlength="80" pattern="(?=.*\p{ldelim}L{rdelim})[\p{ldelim}L{rdelim}\p{ldelim}M{rdelim} .'’\-]+" title="Use letters, spaces, apostrophes, periods or hyphens. Numbers are not allowed." required></label>
  <label>State <input name="state" type="text" maxlength="80" pattern="(?=.*\p{ldelim}L{rdelim})[\p{ldelim}L{rdelim}\p{ldelim}M{rdelim} .'’\-]+" title="Use letters, spaces, apostrophes, periods or hyphens. Numbers are not allowed."></label>
  <label>Postal code <input name="postal_code" type="text" maxlength="10"></label>
  <label>Country * <input name="country" type="text" maxlength="80" pattern="(?=.*\p{ldelim}L{rdelim})[\p{ldelim}L{rdelim}\p{ldelim}M{rdelim} .'’\-]+" title="Use letters, spaces, apostrophes, periods or hyphens. Numbers are not allowed." required></label>
  <label>Status <select name="status"><option value="active">Active</option><option value="inactive">Inactive</option></select></label>
  {include file='purchasing/payment_terms.tpl'}
  </div><button type="submit">Create vendor</button> <button type="button" data-close>Cancel</button>
</form>
