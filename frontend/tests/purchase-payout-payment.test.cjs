const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const path = require('node:path')
const { test } = require('node:test')
const vm = require('node:vm')
const Vue = require('vue')
const { parse, compileScript, compileTemplate } = require('@vue/compiler-sfc')

const filename = path.join(__dirname, '../src/pages/dashboard/admin/agreements/purchase/index.vue')
const { descriptor, errors } = parse(readFileSync(filename, 'utf8'), { filename })
const script = descriptor.scriptSetup.content
const fetchData = script.slice(script.indexOf('async function fetchData()'), script.indexOf('const getPaymentTypes'))

function createHarness({ fromPayout = true, prefill = { payoutId: 1 }, types = [], warning = '' } = {}) {
  const paymentTypeId = Vue.ref(null)
  const advisor = Vue.ref({ type: '', message: '', show: false })
  const calls = []
  const store = {
    info: async () => {},
    paymentTypes: types,
    agreement_id: 0,
  }
  const state = {
    ref: Vue.ref,
    isRequestOngoing: Vue.ref(false),
    agreementsStores: store,
    authStores: { me: async () => ({ user_data: { roles: [{ name: 'Supplier' }], user_detail: {}, supplier: {} }, userAbilities: [] }) },
    ability: { update() {} },
    localStorage: { getItem: () => JSON.stringify({ roles: [{ name: 'Supplier' }] }), setItem() {} },
    formatDate: () => '2026-01-01',
    isFromPayout: fromPayout,
    payoutPrefill: prefill,
    isPrefillingPayout: Vue.ref(false),
    prefillFromPayout: async value => {
      calls.push(value)
      if (warning)
        advisor.value = { type: 'warning', message: warning, show: true }
    },
    preselectVehicleFromRoute: () => calls.push('vehicle'),
    nextTick: () => {},
    payment_type_id: paymentTypeId,
    advisor,
  }
  for (const name of [
    'userData', 'role', 'company', 'terms_other_conditions', 'agreement_id',
    'vehicles', 'brands', 'models', 'carbodies', 'gearboxes', 'fuels',
    'currencies', 'ivas', 'clients', 'client_types', 'countries',
    'paymentTypes', 'advances', 'purchase_date',
  ]) {
    state[name] = Vue.ref(null)
  }

  return {
    run: vm.runInNewContext(`${fetchData}; fetchData`, state),
    paymentTypeId,
    advisor,
    calls,
  }
}

test('purchase agreement compiles', () => {
  assert.deepEqual(errors, [])
  assert.ok(compileScript(descriptor, { id: 'purchase' }).content)
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: 'purchase' }).errors, [])
})

test('payout prefill selects the Swish ID from the loaded payment types', async () => {
  const harness = createHarness({ types: [{ id: 1, name: 'Kontant' }, { id: 42, name: 'Swish' }] })
  await harness.run()
  assert.equal(harness.paymentTypeId.value, 42)
  assert.equal(harness.calls.length, 1)

  harness.paymentTypeId.value = 1
  assert.equal(harness.paymentTypeId.value, 1)
})

test('ordinary purchase and missing payout prefill do not select Swish', async () => {
  const types = [{ id: 3, name: 'Swish' }]
  for (const options of [{ fromPayout: false }, { prefill: null }]) {
    const harness = createHarness({ ...options, types })
    await harness.run()
    assert.equal(harness.paymentTypeId.value, null)
  }
})

test('missing Swish shows a warning without losing a prefill warning', async () => {
  const harness = createHarness({ types: [{ id: 1, name: 'Kontant' }], warning: 'Ange personnumret.' })
  await harness.run()
  assert.equal(harness.paymentTypeId.value, null)
  assert.equal(harness.advisor.value.type, 'warning')
  assert.match(harness.advisor.value.message, /Ange personnumret\./)
  assert.match(harness.advisor.value.message, /Swish kunde inte hittas/)
})
