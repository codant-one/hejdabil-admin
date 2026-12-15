const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const path = require('node:path')
const { test } = require('node:test')
const vm = require('node:vm')
const Vue = require('vue')
const { parse } = require('@vue/compiler-sfc')

const filename = path.join(__dirname, '../src/pages/dashboard/admin/contacts/index.vue')
const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename })
const script = descriptor.scriptSetup.content.replace(/^import .+$/gm, '')

function createHarness(width = 1280) {
  const store = {
    getContacts: [{ id: 1 }, { id: 2 }],
    last_page: 1,
    contactsTotalCount: 2,
    fetchContacts: async () => {},
  }
  const state = vm.runInNewContext(`${script}
    ;({ fetchData, selectedContact, selectedContactType, showSelectedContact })`, {
    ref: Vue.ref,
    computed: Vue.computed,
    inject: () => ({ on: () => {} }),
    useDisplay: () => ({ mdAndDown: Vue.ref(width < 1024) }),
    useWindowSize: () => ({ width: Vue.ref(width) }),
    useContactsStores: () => store,
    watchEffect: () => {},
    onMounted: () => {},
    onBeforeUnmount: () => {},
  })

  return { state, store }
}

test('desktop selects the first contact and replaces a selection removed from the list', async () => {
  const { state, store } = createHarness()
  await state.fetchData()
  assert.equal(state.selectedContact.value.id, 1)
  assert.equal(state.showSelectedContact.value, true)

  store.getContacts = [{ id: 3 }]
  state.selectedContactType.value = { type: 'invoices' }
  await state.fetchData()
  assert.equal(state.selectedContact.value.id, 3)
  assert.equal(Object.keys(state.selectedContactType.value).length, 0)

  store.getContacts = []
  await state.fetchData()
  assert.equal(Object.keys(state.selectedContact.value).length, 0)
  assert.equal(state.showSelectedContact.value, false)
})

test('desktop preserves the chosen contact and open folder when still in the list', async () => {
  const { state, store } = createHarness()
  store.getContacts[1] = {
    id: 2,
    zip_sizes_by_type: { invoices: 44862 },
    files_by_type: { invoices: [{ id: 7, size_bytes: 52642 }] },
  }
  state.selectedContact.value = { id: 2 }
  state.selectedContactType.value = { type: 'invoices' }
  state.showSelectedContact.value = false

  await state.fetchData()
  assert.equal(state.selectedContact.value.id, 2)
  assert.equal(state.selectedContact.value.zip_sizes_by_type.invoices, 44862)
  assert.equal(state.selectedContact.value.files_by_type.invoices[0].size_bytes, 52642)
  assert.equal(state.selectedContactType.value.type, 'invoices')
  assert.equal(state.showSelectedContact.value, false)
})

test('mobile keeps the initial contact list and allows returning to it', async () => {
  const { state } = createHarness(390)
  await state.fetchData()
  assert.equal(Object.keys(state.selectedContact.value).length, 0)
  assert.equal(state.showSelectedContact.value, false)

  state.selectedContact.value = { id: 1 }
  state.showSelectedContact.value = true
  await state.fetchData(true)
  assert.equal(Object.keys(state.selectedContact.value).length, 0)
  assert.equal(state.showSelectedContact.value, false)
})
