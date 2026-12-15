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
const formatters = readFileSync(path.join(__dirname, '../src/@core/utils/formatters.js'), 'utf8')
const formatFileSize = new Function(`${formatters.match(/export const formatFileSize = bytes => \{[\s\S]*?\n\}/)[0].replace('export ', '')}; return formatFileSize`)()
const formatDateSimple = new Function(`${formatters.match(/export const formatDateSimple = value => \{[\s\S]*?\n\}/)[0].replace('export ', '')}; return formatDateSimple`)()
const formatActivityDateTime = new Function(`${descriptor.scriptSetup.content.match(/function formatActivityDateTime\(dateString\) \{[\s\S]*?\n\}/)[0]}; return formatActivityDateTime`)()

test('deleted date omits time on mobile and preserves it on desktop', async () => {
  const template = descriptor.template.content.match(/<span>\{\{ mdAndDown[\s\S]*?<\/span>/)[0]

  for (const mobile of [true, false]) {
    const app = Vue.createSSRApp({
      setup: () => ({
        mdAndDown: mobile,
        selectedContact: { deleted_at: '2026-09-27T14:32:00' },
        formatDateSimple,
        formatActivityDateTime,
      }),
      render: Vue.compile(template),
    })
    assert.equal(await renderToString(app), mobile
      ? '<span>27 sep 2026</span>'
      : '<span>27 sep 2026, 14:32</span>')
  }
})

test('mobile retention notice keeps the bold date in the sentence without a time', async () => {
  const template = descriptor.template.content.match(/<VCardText\s+class="contact-retention [\s\S]*?<\/VCardText>/)[0]
  for (const mobile of [true, false]) {
    const app = Vue.createSSRApp({
      setup: () => ({
        mdAndDown: mobile,
        selectedContact: { retention_until: '2033-12-31T14:32:00' },
        formatDateSimple,
        formatActivityDateTime,
      }),
      render: Vue.compile(template),
    })
    app.component('VCardText', { render() { return Vue.h('div', this.$attrs, this.$slots.default?.()) } })
    app.component('VIcon', { render() { return Vue.h('i', this.$attrs) } })
    const html = await renderToString(app)
    if (mobile) {
      assert.match(html.replace(/<[^>]*>/g, ''), /Sparas enligt lagstadgad lagringstid och raderas automatiskt\s+31 dec 2033\./)
      assert.match(html, /contact-retention-mobile/)
      assert.doesNotMatch(html, /14:32|Arkivet sparas/)
    } else {
      assert.match(html, /Arkivet sparas enligt lagstadgad lagringstid och raderas automatiskt\./)
      assert.match(html, /31 dec 2033\./)
      assert.doesNotMatch(html, /contact-retention-mobile/)
    }
  }
})

function findCategoryCard(node, type) {
  for (const child of node.children || []) {
    const found = findCategoryCard(child, type)
    if (found)
      return found
  }

  if (node.tag === 'VCard' && node.loc.source.includes(`showDownloadFolder(selectedContact?.files_by_type?.${type}, '${type}')`))
    return node.loc.source
}

async function renderCard(invoices, mobile, type = 'invoices', zipSize = 2048) {
  const calls = []
  const downloads = []
  let onClick
  let onDownload
  const contact = {
    id: 7,
    files_by_type: invoices === undefined ? {} : { [type]: invoices },
    zip_sizes_by_type: { [type]: zipSize },
  }
  const app = Vue.createSSRApp({
    setup: () => ({
      selectedContact: contact,
      types: { invoices: 'Fakturahistorik' },
      formatFileSize,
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
      assert.match(card.html, /ZIP · 2 kb/)
      assert.equal(card.clickDownload(), true)
      assert.deepEqual(card.downloads, [[card.contact, type]])
      assert.deepEqual(card.calls, [])

      card.click()
      assert.deepEqual(card.calls, [[files, type]])
      assert.equal(card.downloads.length, 1)
    }
  }
})

test('archive sizes use the whole module ZIP and each original file independently', async () => {
  for (const [size, expected] of [[4096, '4 kb'], [null, 'okand storlek']]) {
    const header = descriptor.template.content.match(/<span class="text-selected-type-desc">[\s\S]*?<\/span>/)[0]
    const fileInfo = descriptor.template.content.match(/<span class="text-files-date">[\s\S]*?<\/span>/)[0]
    const state = {
      files: [{ size_bytes: 1024 }],
      selectedContact: { zip_sizes_by_type: { documents: size } },
      selectedContactType: { type: 'documents' },
      file: { size_bytes: size, date: '2026-09-24' },
      formatFileSize,
      formatDateSimple: () => '24 Sep 2026',
    }
    const render = template => renderToString(Vue.createSSRApp({
      setup: () => state,
      render: Vue.compile(template),
    }))
    assert.match(await render(header), new RegExp(`1 filer · ZIP · ${expected}`))
    assert.match(await render(fileInfo), new RegExp(`24 sep 2026 · ${expected}`))
  }

  const card = await renderCard([{ id: 1 }], false, 'documents', null)
  assert.match(card.html, /ZIP · okand storlek/)
  assert.doesNotMatch(descriptor.template.content, /21 MB/)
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
