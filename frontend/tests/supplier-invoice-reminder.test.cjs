const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const path = require('node:path')
const { test } = require('node:test')
const Vue = require('vue')
const { renderToString } = require('@vue/server-renderer')
const { parse, compileScript } = require('@vue/compiler-sfc')

const filename = path.join(__dirname, '../src/views/apps/ecommerce/customer/view/CustomerTabBilling.vue')
const { descriptor, errors } = parse(readFileSync(filename, 'utf8'), { filename })
const script = descriptor.scriptSetup.content
const reminderScript = script.slice(script.indexOf('const sendReminder ='), script.indexOf('const sendBilling ='))

function harness(send) {
  const events = []
  const state = new Function('ref', 'supplierInvoices', 'emit', `
    const selectedBilling = ref({})
    const isConfirmSendReminderVisible = ref(false)
    const advisor = ref({})
    ${reminderScript}
    return { selectedBilling, isConfirmSendReminderVisible, advisor, sendReminder, reminder }
  `)(Vue.ref, { reminder: send }, (...args) => events.push(args))
  return { ...state, events }
}

test('reminder action is available on desktop and mobile only for overdue invoices with edit permission', async () => {
  assert.deepEqual(errors, [])
  assert.ok(compileScript(descriptor, { id: 'supplier-billing' }).content)
  for (const variable of ['billing', 'selectedBillingForAction']) {
    const template = descriptor.template.content.match(new RegExp(
      `<VListItem\\s+v-if="\\$can\\('edit', 'suppliers'\\) && ${variable}\\.state_id === 8"[\\s\\S]*?<\\/VListItem>`,
    ))?.[0]
    assert.ok(template)
    for (const [state, allowed, visible] of [[8, true, true], [4, true, false], [8, false, false]]) {
      const app = Vue.createSSRApp({
        setup: () => ({ [variable]: { state_id: state }, sendReminder: () => {}, isMobileActionDialogVisible: false }),
        render: Vue.compile(template),
      })
      app.config.globalProperties.$can = () => allowed
      for (const name of ['VListItem', 'VListItemTitle', 'VIcon'])
        app.component(name, { render() { return Vue.h('div', this.$slots.default?.()) } })
      assert.equal((await renderToString(app)).includes('Påminnelse'), visible)
    }
  }
})

test('confirmation sends the selected invoice and reports queued or failed requests', async () => {
  const calls = []
  const success = harness(async id => {
    calls.push(id)
    return { data: { success: true } }
  })
  success.sendReminder({ id: 17, invoice_id: 123 })
  assert.equal(success.isConfirmSendReminderVisible.value, true)
  await success.reminder()
  assert.deepEqual(calls, [17])
  assert.equal(success.isConfirmSendReminderVisible.value, false)
  assert.equal(success.advisor.value.type, 'success')
  assert.deepEqual(success.events.map(event => event[0]), ['loading', 'loading', 'alert'])

  const failure = harness(async () => { throw { response: { data: { message: 'PDF saknas' } } } })
  failure.sendReminder({ id: 18 })
  await failure.reminder()
  assert.equal(failure.advisor.value.type, 'error')
  assert.equal(failure.advisor.value.message, 'PDF saknas')
  assert.equal(failure.events[1][1], false)
})

const detailFilename = path.join(__dirname, '../src/pages/dashboard/admin/suppliers/billings/[id].vue')
const detail = parse(readFileSync(detailFilename, 'utf8'), { filename: detailFilename })

test('invoice detail exposes desktop and mobile reminder actions only for authorized overdue invoices', async () => {
  assert.deepEqual(detail.errors, [])
  assert.ok(compileScript(detail.descriptor, { id: 'supplier-billing-detail' }).content)

  for (const tag of ['VBtn', 'VListItem']) {
    const template = detail.descriptor.template.content.match(new RegExp(
      `<${tag}\\s+v-if="\\$can\\('edit', 'suppliers'\\) && invoice\\.state_id === 8"[\\s\\S]*?<\\/${tag}>`,
    ))?.[0]
    assert.ok(template)

    for (const [state, allowed, visible] of [[8, true, true], [4, true, false], [7, true, false], [8, false, false]]) {
      let onClick
      const isConfirmSendReminderVisible = Vue.ref(false)
      const isMobileActionDialogVisible = Vue.ref(true)
      const app = Vue.createSSRApp({
        setup: () => ({ invoice: { state_id: state }, isConfirmSendReminderVisible, isMobileActionDialogVisible }),
        render: Vue.compile(template),
      })
      app.config.globalProperties.$can = () => allowed
      app.component(tag, {
        render() {
          onClick = this.$attrs.onClick
          return Vue.h('div', this.$slots.default?.())
        },
      })
      for (const name of ['VListItemTitle', 'VIcon'])
        app.component(name, { render() { return Vue.h('div', this.$slots.default?.()) } })

      assert.equal((await renderToString(app)).includes('Påminnelse'), visible)
      if (visible) {
        onClick()
        assert.equal(isConfirmSendReminderVisible.value, true)
        if (tag === 'VListItem')
          assert.equal(isMobileActionDialogVisible.value, false)
      }
    }
  }
})

test('detail confirmation sends the current invoice and clears loading on success or error', async () => {
  const source = detail.descriptor.scriptSetup.content
  const reminder = source.slice(source.indexOf('const reminder ='), source.indexOf('const printInvoice ='))

  for (const fail of [false, true]) {
    const calls = []
    const state = new Function('ref', 'supplierInvoicesStores', `
      const invoice = ref({ id: 25 })
      const isConfirmSendReminderVisible = ref(true)
      const isRequestOngoing = ref(false)
      const advisor = ref({})
      ${reminder}
      return { reminder, isConfirmSendReminderVisible, isRequestOngoing, advisor }
    `)(Vue.ref, {
      reminder: async id => {
        calls.push(id)
        assert.equal(state.isRequestOngoing.value, true)
        if (fail)
          throw { response: { data: { message: 'Kunde inte skicka påminnelsen.' } } }
        return { data: { success: true } }
      },
    })

    await state.reminder()
    assert.deepEqual(calls, [25])
    assert.equal(state.isConfirmSendReminderVisible.value, false)
    assert.equal(state.isRequestOngoing.value, false)
    assert.equal(state.advisor.value.show, true)
    assert.equal(state.advisor.value.type, fail ? 'error' : 'success')
    if (fail)
      assert.equal(state.advisor.value.message, 'Kunde inte skicka påminnelsen.')
  }
})
