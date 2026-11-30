// Inlined into the accompanying Bruno collection. Requires its existing runtime helpers.
async function runHarness(variants, assertEvidence) {
  for (const variant of variants) {
    let response;
    try { response = await bru.sendRequest({ method: 'POST', url: need('harness_url'), headers: {
      'Content-Type': 'application/json', Accept: 'application/json', Authorization: 'Bearer ' + need('harness_token')
    }, data: { protocol: 'sales-oe-qa-v1', case_id: CASE_ID, variant, run_marker: marker,
      target_base_url: env('baseUrl'), business_date: today }, timeout: Number(env('harness_timeout_ms', '120000')) }); }
    catch (error) {
      if (error && error.response) response = error.response;
      else throw new Error('Fixture service transport failure: ' + (error && error.code || 'connection error'));
    }
    if (response.status !== 200) {
      const error = response.data && response.data.error;
      const code = error && error.code || 'FIXTURE_HTTP_' + response.status;
      const missing = ['OCI8_REQUIRED', 'LOGISTICS_OWNER_REQUIRED', 'QA_DISABLED', 'QA_ACTOR_REQUIRED',
        'QA_PRODUCT_REQUIRED', 'STOCK_FIXTURE_REQUIRED', 'SCHEMA_MISMATCH', 'FRACTIONAL_INVENTORY_CONTRACT_REQUIRED'].includes(code);
      throw new Error((missing ? 'BLOCKED: ' : '') + code + ': ' + (error && error.message || 'Fixture service did not return successful execution evidence.'));
    }
    const e = response.data;
    ok(e && e.protocol === 'sales-oe-qa-v1' && e.case_id === CASE_ID && e.variant === variant, 'fixture response identifies the exact case and variant');
    eq(e.run_marker, marker, 'fresh evidence belongs to this run');
    eq(e.execution_scope, 'application-services-oracle-test', 'evidence scope is real application services in a disposable Oracle schema');
    eq(e.http_transport_acceptance, false, 'service-call evidence is not presented as HTTP transport acceptance');
    ok(Array.isArray(e.request_evidence) && e.request_evidence.length > 0, 'application operation evidence exists');
    for (const operation of e.request_evidence) {
      ok(operation && operation.method === 'CALL' && operation.transport === 'php-service-call' &&
        typeof operation.path === 'string' && Number.isInteger(operation.status), 'typed application-service operation and observed status recorded');
    }
    ok(Array.isArray(e.record_ids) && e.record_ids.length > 0, 'actual fixture record identities supplied');
    ok(typeof e.observed_at === 'string' && Number.isFinite(Date.parse(e.observed_at)), 'timestamped observations');
    await assertEvidence(e, variant);
  }
}
