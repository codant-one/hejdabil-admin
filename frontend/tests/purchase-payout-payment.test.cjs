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

function createExistingAgreementHarness({ fromPayout = true, prefill = { payoutId: 12 }, linkError = null } = {}) {
  const calls = []
  const state = {
    ref: Vue.ref,
    isFromPayout: fromPayout,
    payoutPrefill: prefill,
    existingPurchaseAgreement: Vue.ref(null),
    messageVehicleExistentDialog: Vue.ref(''),
    redirectTo: Vue.ref(null),
    showVehicleExistentDialog: Vue.ref(false),
    isRequestOngoing: Vue.ref(false),
    allowNavigation: Vue.ref(false),
    advisor: Vue.ref({}),
    agreementsStores: {
      linkPayout: async (...args) => {
        calls.push(['link', ...args])
        if (linkError) throw linkError
        return { data: { success: true } }
      },
    },
    router: { push: async route => calls.push(['route', route]) },
    emitter: { emit: (...args) => calls.push(['event', ...args]) },
  }
  const functions = script.slice(script.indexOf('const showExistingVehicle ='), script.indexOf('const validateVehicle ='))

  return {
    ...state,
    ...vm.runInNewContext(`${functions}; ({ showExistingVehicle, linkPayoutToAgreement })`, state),
    calls,
  }
}

test('existing purchase prompt only offers linking from a payout and never links before acceptance', () => {
  const error = {
    message: 'Detta fordon är redan markerat som befintligt i lager.',
    purchase_agreement: { id: 8, agreement_id: '123' },
    redirect: 'dashboard-admin-stock',
  }
  for (const options of [{}, { fromPayout: false }, { prefill: null }]) {
    const harness = createExistingAgreementHarness(options)
    harness.showExistingVehicle(error)
    assert.equal(harness.showVehicleExistentDialog.value, true)
    assert.equal(Boolean(harness.existingPurchaseAgreement.value), options.fromPayout !== false && options.prefill !== null)
    harness.showVehicleExistentDialog.value = false
    assert.equal(harness.calls.length, 0)
  }
  const harness = createExistingAgreementHarness()
  harness.showExistingVehicle({ ...error, purchase_agreement: null })
  assert.equal(harness.existingPurchaseAgreement.value, null)
  assert.equal(harness.messageVehicleExistentDialog.value, error.message)
})

test('accepting an existing purchase links its ID and returns to the selected payout', async () => {
  const harness = createExistingAgreementHarness()
  harness.showExistingVehicle({ purchase_agreement: { id: 8, agreement_id: '123' } })
  await harness.linkPayoutToAgreement()

  assert.deepEqual(harness.calls[0], ['link', 8, 12])
  assert.equal(harness.calls[1][1].name, 'dashboard-admin-payouts')
  assert.equal(harness.calls[1][1].query.payout_id, 12)
  assert.equal(harness.allowNavigation.value, true)
  assert.equal(harness.showVehicleExistentDialog.value, false)
  assert.equal(harness.isRequestOngoing.value, false)
})

test('failed linking keeps the confirmation open and displays the server error', async () => {
  const harness = createExistingAgreementHarness({ linkError: { message: 'Avtalet är redan kopplat.' } })
  harness.showExistingVehicle({ purchase_agreement: { id: 8 } })
  await harness.linkPayoutToAgreement()

  assert.equal(harness.calls.length, 1)
  assert.equal(harness.advisor.value.message, 'Avtalet är redan kopplat.')
  assert.equal(harness.advisor.value.type, 'error')
  assert.equal(harness.showVehicleExistentDialog.value, true)
  assert.equal(harness.allowNavigation.value, false)
  assert.equal(harness.isRequestOngoing.value, false)
})

test('vehicle validation passes the payout ID and offers the returned existing purchase on rejection', async () => {
  const harness = createExistingAgreementHarness()
  const payloads = []
  const state = {
    ...harness,
    reg_num: Vue.ref('ABC123'),
    vehicle_id: Vue.ref(null),
    validatedKey: null,
    getValidationKey: (plate, id) => `${plate}:${id}`,
    vehiclesStores: {
      validateRegNum: async payload => {
        payloads.push(payload)
        throw {
          feedback: 'vehicle_already_exists',
          message: 'Detta fordon är redan markerat som befintligt i lager.',
          purchase_agreement: { id: 8, agreement_id: '123' },
        }
      },
    },
  }
  const validate = script.slice(script.indexOf('const validateVehicle ='), script.indexOf('const searchVehicleByPlate ='))
  const run = vm.runInNewContext(`${validate}; validateVehicle`, state)

  assert.equal(await run(), false)
  assert.equal(payloads[0].payout_id, 12)
  assert.equal(harness.showVehicleExistentDialog.value, true)
  assert.equal(harness.existingPurchaseAgreement.value.id, 8)
  assert.equal(harness.calls.length, 0)
  assert.equal(harness.isRequestOngoing.value, false)
})
