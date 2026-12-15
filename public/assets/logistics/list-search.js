// Search the existing company-scoped read endpoints without changing their API contract.
const fields = {
  vehicles: ['id', 'vehicle_code', 'registration_number', 'description', 'capacity', 'assignment_status'],
  drivers: ['id', 'driver_code', 'first_name', 'last_name', 'user_id', 'phone', 'licence_number', 'licence_expiry', 'assignment_status'],
  trips: ['id', 'trip_code', 'sales_order_id', 'vehicle_id', 'driver_id', 'planned_departure_at', 'status', 'planned_load_kg', 'capacity_kg', 'remaining_capacity_kg'],
};
const compact = (value) => value.replace(/[\s-]+/g, '');
export function matchesListSearch(resource, record, term) {
  if (!fields[resource]) throw new Error('Unsupported search list.');
  const values = fields[resource].map((key) => record[key] ?? record[key.toUpperCase()] ?? '');
  const active = record.is_active ?? record.isactive ?? record.ISACTIVE;
  if (active === 'T' || active === 'F') values.push(active === 'T' ? 'active' : 'inactive');
  const text = values.join(' ').toLocaleLowerCase();
  return term.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean).every((token) => {
    // Avoid matching "active" inside "inactive" when filtering administrative state.
    if (['active', 'inactive'].includes(token) && active !== undefined) return (active === 'T') === (token === 'active');
    return text.includes(token) || (compact(token) !== '' && compact(text).includes(compact(token)));
  });
}
export async function searchListPage({ resource, term, page, pageSize, request, cachedItems, isCurrent = () => true, onProgress = () => {} }) {
  let allItems = cachedItems;
  if (!Array.isArray(allItems)) {
    allItems = [];
    // Fetch in API-supported batches; do not silently limit search to the visible page.
    for (let sourcePage = 1; ; sourcePage += 1) {
      if (!isCurrent()) return null;
      const result = await request(`/${resource}?page=${sourcePage}&page_size=100`);
      if (!isCurrent()) return null;
      if (!result || !Array.isArray(result.items) || result.page !== sourcePage || result.page_size !== 100 || result.items.length > 100) {
        throw new Error('The server returned an unexpected search response. Refresh and try again.');
      }
      allItems.push(...result.items);
      onProgress(allItems.length);
      if (result.items.length < 100) break;
    }
  }
  if (!isCurrent()) return null;
  const matches = allItems.filter((record) => matchesListSearch(resource, record, term));
  const offset = (page - 1) * pageSize;
  return { items: matches.slice(offset, offset + pageSize), page, page_size: pageSize, total: matches.length, hasMore: offset + pageSize < matches.length, allItems };
}
