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

function createHarness() {
  const downloads = []
  const requests = []
  const revokedUrls = []
  const state = vm.runInNewContext(`${script}
    ;({ downloadSelectedZip, advisor, isRequestOngoing })`, {
    ref: Vue.ref,
    computed: Vue.computed,
    inject: () => ({}),
    useDisplay: () => ({ mdAndDown: Vue.ref(false) }),
    useWindowSize: () => ({ width: Vue.ref(1280) }),
    useContactsStores: () => ({}),
    watchEffect: () => {},
    onMounted: () => {},
    onBeforeUnmount: () => {},
    Blob,
    ContactsApi: {
      async downloadZip(data) {
        requests.push({ ...data })
        return { data: new Blob(['test zip']) }
      },
    },
    URL: {
      createObjectURL: () => 'blob:test-zip',
      revokeObjectURL: url => revokedUrls.push(url),
    },
    document: {
      createElement: () => ({
        click() { downloads.push({ name: this.download, href: this.href }) },
      }),
      body: { appendChild() {}, removeChild() {} },
    },
    setTimeout: () => {},
  })

  return { state, downloads, requests, revokedUrls }
}

test('ZIP filenames use the contact name and the Swedish section name', async () => {
  const { state, downloads, requests, revokedUrls } = createHarness()
  const contact = { id: 7, full_name: 'Steffani Castro', company: 'Different Company' }
  const cases = [
    [null, 'steffani-castro.zip'],
    ['billings', 'steffani-castro-fakturor.zip'],
    ['invoices', 'steffani-castro-fakturahistorik.zip'],
    ['agreements', 'steffani-castro-avtal.zip'],
    ['documents', 'steffani-castro-dokument.zip'],
    ['payouts', 'steffani-castro-swish.zip'],
  ]

  for (const [type, name] of cases) {
    await state.downloadSelectedZip(contact, type)
    assert.deepEqual(downloads.at(-1), { name, href: 'blob:test-zip' })
    assert.deepEqual(requests.at(-1), { id: 7, type })
    assert.equal(state.advisor.value.show, false)
    assert.equal(state.isRequestOngoing.value, false)
  }

  assert.equal(revokedUrls.length, cases.length)
})

test('ZIP filenames normalize accents, punctuation and repeated whitespace', async () => {
  const { state, downloads } = createHarness()
  await state.downloadSelectedZip({ id: 8, full_name: '  Stéffani / Cästro!  ' }, 'billings')

  assert.equal(downloads[0].name, 'steffani-castro-fakturor.zip')
  assert.equal(state.advisor.value.show, false)
})
