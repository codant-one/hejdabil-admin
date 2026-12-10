const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const path = require('node:path')
const { test } = require('node:test')
const vm = require('node:vm')
const Vue = require('vue')
const { renderToString } = require('@vue/server-renderer')
const { parse, compileScript, compileTemplate } = require('@vue/compiler-sfc')

const filename = path.join(__dirname, '../src/pages/dashboard/settings/plan/index.vue')
const { descriptor, errors } = parse(readFileSync(filename, 'utf8'), { filename })
const script = descriptor.scriptSetup.content.replace(/^import .+$/gm, '')

function createHarness({ showSupplier = async () => null, role = 'Supplier', user } = {}) {
  const requestedIds = []
  const state = vm.runInNewContext(`${script}
    ;({ loadUserData, supplierData, boss, userTab, advisor, isRequestOngoing,
        windowWidth, snackbarLocation, tabs, isConfirmCancelDialogVisible,
        isConfirmActiveDialogVisible, selectedCancellationReason, cancellationFeedback,
        cancellationReasons, role, showAlert, showLoading, closeCancelDialog,
        cancelSubscription, activeSubscription, formatDateSimple })`, {
    ref: Vue.ref,
    computed: Vue.computed,
    onMounted() {},
    onBeforeUnmount() {},
    useWindowSize: () => ({ width: Vue.ref(1280) }),
    useSuppliersStores: () => ({
      showSupplier: async id => { requestedIds.push(id); return showSupplier(id) },
      getPlans: [],
    }),
    localStorage: { getItem: () => JSON.stringify(user === undefined ? { roles: [{ name: role }], supplier: { id: 7 } } : user) },
    formatDateSimple: value => value,
  })
  return { state, requestedIds }
}

async function render(state) {
  const app = Vue.createSSRApp({ setup: () => state, render: Vue.compile(descriptor.template.content) })
  const component = { render() { return Vue.h('div', null, this.$slots.default?.()) } }
  for (const name of new Set(descriptor.template.content.match(/(?<=<)(?:[A-Z][A-Za-z0-9]*|billings)(?=[\s>])/g)))
    app.component(name, component)
  return renderToString(app)
}

const supplier = {
  id: 7, is_yearly: true, plan_id: 2,
  plan: { name: 'Business', price_annual: 1200, price_month: 100 },
  state_id: 2, state: { name: 'Aktiv' },
  start_date: '2026-01-01', end_date: '2026-12-31',
}

test('plan script and template compile', () => {
  assert.deepEqual(errors, [])
  assert.ok(compileScript(descriptor, { id: 'plan' }).content)
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: 'plan' }).errors, [])
})

test('both tabs render safely before and during loading, then show subscription data', async () => {
  let resolve
  const { state, requestedIds } = createHarness({ showSupplier: () => new Promise(done => { resolve = done }) })
  for (const tab of [0, 1]) {
    state.userTab.value = tab
    assert.doesNotMatch(await render(state), /1200 kr/)
  }
  const loading = state.loadUserData()
  assert.equal(state.isRequestOngoing.value, true)
  assert.doesNotMatch(await render(state), /1200 kr/)
  resolve(supplier)
  await loading
  assert.deepEqual(requestedIds, [7])
  assert.equal(state.isRequestOngoing.value, false)
  assert.equal(state.boss.value.id, 7)
  assert.match(await render(state), /1200 kr/)
})

test('employee subscription uses the boss dates', async () => {
  const { state } = createHarness({ role: 'User', showSupplier: async () => ({ ...supplier, boss: { start_date: '2025-01-01', end_date: '2027-01-01' } }) })
  await state.loadUserData()
  assert.match(await render(state), /2025-01-01 - 2027-01-01/)
})

test('failed or incomplete loads report errors, clear stale data and stop loading', async () => {
  for (const showSupplier of [
    async () => { throw new Error('Network failed') },
    async () => null,
    async () => ({ ...supplier, plan: null }),
    async () => ({ ...supplier, state: null }),
  ]) {
    const { state } = createHarness({ showSupplier })
    state.supplierData.value = supplier
    state.boss.value = supplier
    await state.loadUserData()
    assert.equal(state.isRequestOngoing.value, false)
    assert.equal(state.supplierData.value, null)
    assert.equal(state.advisor.value.type, 'error')
    assert.equal(state.advisor.value.show, true)
    assert.ok(state.advisor.value.message)
    await render(state)
  }
  const { state, requestedIds } = createHarness({ user: null })
  await state.loadUserData()
  assert.deepEqual(requestedIds, [])
  assert.equal(state.advisor.value.type, 'error')
  assert.equal(state.isRequestOngoing.value, false)
})
