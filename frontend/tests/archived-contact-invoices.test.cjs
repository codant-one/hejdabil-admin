const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const path = require('node:path')
const { test } = require('node:test')
const Vue = require('vue')
const { renderToString } = require('@vue/server-renderer')
const { parse } = require('@vue/compiler-sfc')
const { baseParse } = require('@vue/compiler-dom')

const filename = path.join(__dirname, '../src/pages/dashboard/admin/contacts/index.vue')
const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename })
const ast = baseParse(descriptor.template.content)

function findCategoryCard(node, type) {
  for (const child of node.children || []) {
    const found = findCategoryCard(child, type)
    if (found)
      return found
  }

  if (node.tag === 'VCard' && node.loc.source.includes(`showDownloadFolder(selectedContact?.files_by_type?.${type}, '${type}')`))
    return node.loc.source
}

async function renderCard(invoices, mobile, type = 'invoices') {
  const calls = []
  const downloads = []
  let onClick
  let onDownload
  const contact = { id: 7, files_by_type: invoices === undefined ? {} : { [type]: invoices } }
  const app = Vue.createSSRApp({
    setup: () => ({
      selectedContact: contact,
      types: { invoices: 'Fakturahistorik' },
      showDownloadFolder: (...args) => calls.push(args),
      downloadSelectedZip: (...args) => downloads.push(args),
    }),
    render: Vue.compile(findCategoryCard(ast, type)),
  })

  app.component('VCard', {
    render() {
      onClick = this.$attrs.onClick
      return Vue.h('div', this.$attrs, this.$slots.default?.())
    },
  })
  app.component('VAvatar', {
    render() {
      if (this.$attrs.onClick)
        onDownload = this.$attrs.onClick
      return Vue.h('div', this.$attrs, this.$slots.default?.())
    },
  })
  app.component('VIcon', { render() { return Vue.h('i') } })
  app.config.globalProperties.$vuetify = { display: { mdAndDown: mobile } }

  return {
    html: await renderToString(app),
    click: () => onClick(),
    clickDownload() {
      let stopped = false
      onDownload({ stopPropagation: () => { stopped = true } })
      if (!stopped)
        onClick()
      return stopped
    },
    contact,
    calls,
    downloads,
  }
}

test('invoice card shows its count and opens the invoice folder', async () => {
  const invoices = [{ id: 1 }, { id: 2 }]
  const card = await renderCard(invoices, false)

  assert.match(card.html, /Fakturahistorik/)
  assert.match(card.html, /<span>2<\/span> filer/)
  assert.match(card.html, /contact-info-col-4/)
  card.click()
  assert.deepEqual(card.calls, [[invoices, 'invoices']])
})

test('invoice card shows zero when there are no invoices on mobile', async () => {
  const card = await renderCard(undefined, true)

  assert.match(card.html, /<span>0<\/span> filer/)
  assert.match(card.html, /contact-info-col-6/)
})

test('each download icon downloads only its category without opening the folder', async () => {
  for (const mobile of [false, true]) {
    for (const type of ['agreements', 'billings', 'documents', 'invoices', 'payouts']) {
      const files = [{ id: 1 }]
      const card = await renderCard(files, mobile, type)
      assert.equal(card.clickDownload(), true)
      assert.deepEqual(card.downloads, [[card.contact, type]])
      assert.deepEqual(card.calls, [])

      card.click()
      assert.deepEqual(card.calls, [[files, type]])
      assert.equal(card.downloads.length, 1)
    }
  }
})

test('company breadcrumb returns to the selected contact overview', async () => {
  function findBreadcrumb(node) {
    if (node.tag === 'button' && node.loc.source.includes('selectedContact.company'))
      return node.loc.source
    for (const child of node.children || []) {
      const found = findBreadcrumb(child)
      if (found)
        return found
    }
  }

  const selectedContact = Vue.ref({ id: 7, company: 'Test Company' })
  const selectedContactType = Vue.ref({ type: 'invoices' })
  const showSelectedContact = Vue.ref(false)
  let click
  const template = findBreadcrumb(ast).replace(/button/g, 'BreadcrumbButton')
  const app = Vue.createSSRApp({
    setup: () => ({ selectedContact, selectedContactType, showSelectedContact }),
    render: Vue.compile(template),
  })
  app.component('BreadcrumbButton', {
    render() {
      click = this.$attrs.onClick
      return Vue.h('button', this.$attrs, this.$slots.default?.())
    },
  })

  assert.match(await renderToString(app), /Test Company/)
  click()
  assert.deepEqual(selectedContactType.value, {})
  assert.equal(showSelectedContact.value, true)
  assert.equal(selectedContact.value.id, 7)
})
