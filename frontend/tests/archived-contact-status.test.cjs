const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const path = require('node:path')
const { test } = require('node:test')
const vm = require('node:vm')
const Vue = require('vue')
const { renderToString } = require('@vue/server-renderer')
const { parse } = require('@vue/compiler-sfc')

const source = readFileSync(path.join(__dirname, '../src/@core/utils/status.js'), 'utf8')
const { resolveArchivedFileStatus } = vm.runInNewContext(`${source.replace(/export /g, '')}
  ;({ resolveArchivedFileStatus })`)
const filename = path.join(__dirname, '../src/pages/dashboard/admin/contacts/index.vue')
const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename })
const template = descriptor.template.content.match(/<div\s+class="status-chip(?:\s[^"]*)?"[\s\S]*?<\/div>/)[0]

async function render(file) {
  const app = Vue.createSSRApp({
    setup: () => ({ file, resolveArchivedFileStatus }),
    render: Vue.compile(template),
  })
  app.component('VIcon', {
    props: ['icon', 'size'],
    render() { return Vue.h('i', { 'data-icon': this.icon, 'data-size': this.size }) },
  })
  return renderToString(app)
}

test('agreements and documents use signature status with the existing Swedish labels and colors', async () => {
  const cases = [
    ['created', 'Skapad', 'info', 'custom-star'],
    ['pending', 'Skapad', 'info', 'custom-star'],
    ['sent', 'Skickad', 'success', 'custom-forward'],
    ['signed', 'Signerad', 'success', 'custom-signature'],
    ['delivered', 'Levererad', 'success', 'custom-check-mark-2'],
    ['reviewed', 'Granskad', 'info', 'custom-eye'],
    ['delivery_issues', 'Leveransproblem', 'pending', 'custom-risk'],
    ['failed', 'Misslyckades', 'error', 'custom-close'],
    ['cancelled', 'Annullerad', 'error', 'custom-signature-off'],
  ]
  for (const type of ['agreements', 'documents']) {
    for (const [signature_status, label, color, icon] of cases) {
      const html = await render({
        type, signature_status, state_id: 7, state: { name: 'Betald' },
      })
      assert.match(html, new RegExp(`status-chip-${color}`))
      assert.match(html, new RegExp(label))
      assert.match(html, new RegExp(`data-icon="${icon}"`))
      assert.match(html, /data-size="16"/)
      assert.doesNotMatch(html, /Betald/)
    }
  }
})

test('billings and invoices use state_id and the state name, ignoring signature status', async () => {
  for (const type of ['billings', 'invoices']) {
    for (const [state_id, name, color] of [
      [4, 'Obetald', 'pending'], [7, 'Betald', 'success'],
      [8, 'Förfallna', 'error'], [9, 'Krediterad', 'error'],
    ]) {
      const html = await render({ type, state_id, state: { name }, signature_status: 'signed' })
      assert.match(html, new RegExp(`status-chip-${color}`))
      assert.match(html, new RegExp(name))
      assert.doesNotMatch(html, /Signerad/)
      assert.doesNotMatch(html, /data-icon/)
    }
  }
})

test('payouts use payout_state_id even when state_id contains a different state', async () => {
  for (const [payout_state_id, name, color] of [
    [1, 'Väntande', 'pending'], [2, 'Skickad', 'info'], [3, 'Avbruten', 'error'],
    [4, 'Slutförd', 'success'], [5, 'Misslyckad', 'error'], [6, 'Utgången', 'error'],
  ]) {
    const html = await render({
      type: 'payouts', payout_state_id, payout_state: { name },
      state_id: 7, state: { name: 'Betald' }, signature_status: 'signed',
    })
    assert.match(html, new RegExp(`status-chip-${color}`))
    assert.match(html, new RegExp(name))
    assert.doesNotMatch(html, /Betald|Signerad/)
  }
})

test('missing signature status preserves the existing pending display and unavailable states are explicit', async () => {
  const pending = await render({ type: 'agreements' })
  assert.match(pending, /status-chip-info/)
  assert.match(pending, /Skapad/)
  assert.match(pending, /data-icon="custom-star"/)
  for (const file of [
    { type: 'billings', state_id: null },
    { type: 'payouts', payout_state_id: 999 },
    { type: 'documents', signature_status: 'unrecognized' },
  ]) {
    const html = await render(file)
    assert.match(html, /status-chip-disabled/)
    assert.match(html, /Okänd status/)
  }
})
