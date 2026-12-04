const API = 'http://localhost:8000/api';

async function j(method, path, body, token) {
  const r = await fetch(API + path, {
    method,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: body ? JSON.stringify(body) : undefined,
  });
  let data = null;
  try { data = await r.json(); } catch {}
  return { status: r.status, data };
}

const base = {
  origin: 'Santo Domingo, DO', destination: 'Santiago de los Caballeros, DO',
  sender_name: 'Cliente Demo', sender_company: 'Cliente Demo SRL',
  sender_address: 'Calle 1 #2', sender_city: 'Santo Domingo', sender_country: 'DO', sender_phone: '8095550000', sender_email: 'cliente@tr3slog.demo',
  recipient_name: 'Rec Test ' + Date.now(), recipient_address: 'Av. 27 #45', recipient_city: 'Santiago', recipient_country: 'DO', recipient_phone: '8095551111',
  service_type: 'Terrestre', delivery_mode: 'standard',
  packages: [{ type: 'box', pieces: '1', weight: 5, weight_unit: 'kg', content: 'Prueba metodo pago' }],
  prohibited_accepted: true,
};

const login = await j('POST', '/login', { email: 'cliente@tr3slog.demo', password: 'Tr3slog2024' });
console.log('LOGIN cliente:', login.status, login.data?.user?.email);
const token = login.data.token;
if (!token) process.exit(1);

// documento legal activo de artículos prohibidos
const docs = await j('GET', '/legal-documents/prohibited_items/active', null, token);
const docId = docs.data?.id || docs.data?.document?.id;
console.log('LEGAL DOC:', docs.status, JSON.stringify(docs.data).slice(0, 150), '-> id', docId);
if (!docId) process.exit(1);

// Intent de Stripe (sin STRIPE_SECRET debe dar 503)
const intent = await j('POST', '/payments/intent', { amount: 55.5 }, token);
console.log('\n=== POST /payments/intent ===');
console.log('HTTP', intent.status, JSON.stringify(intent.data).slice(0, 200));

const cases = [
  ['card (sin payment_intent)', { payment_method: 'card', payment_method_id: 'pm_fake_test_12345', amount: 50 }],
  ['card (intent inexistente)', { payment_method: 'card', payment_intent_id: 'pi_fake_123', amount: 50 }],
  ['transfer', { payment_method: 'transfer', payment_bank: 'bhd', payment_reference: 'TRF-002' }],
  ['paypal', { payment_method: 'paypal' }],
  ['contract (cliente sin contrato)', { payment_method: 'contract' }],
  ['metodo invalido', { payment_method: 'bitcoin' }],
  ['sin metodo', {}],
];

for (const [name, extra] of cases) {
  const payload = { ...base, ...extra, prohibited_document_id: docId, notes: `test ${name}` };
  const res = await j('POST', '/shipments', payload, token);
  const s = res.data?.shipment || res.data;
  console.log(`\n=== ${name} ===`);
  console.log('HTTP', res.status, '| tracking:', s?.tracking_number || s?.tracking_code || res.data?.message || JSON.stringify(res.data).slice(0, 200));
  if (s?.id) console.log('  id:', s.id, '| payment_method:', s.payment_method, '| payment_method_id:', s.payment_method_id, '| amount:', s.amount, '| status:', s.status);
}
