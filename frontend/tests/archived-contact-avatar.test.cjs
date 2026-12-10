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
const formatters = readFileSync(path.join(__dirname, '../src/@core/utils/formatters.js'), 'utf8')
const avatarText = new Function(`${formatters.match(/export const avatarText = value => \{[\s\S]*?\n\}/)[0].replace('export ', '')}; return avatarText`)()

function findListAvatars(node, results = []) {
  if (node.tag === 'VAvatar' && node.loc.source.includes('v-if="contact.avatar"'))
    results.push(node.loc.source)
  for (const child of node.children || [])
    findListAvatars(child, results)
  return results
}

const avatars = findListAvatars(baseParse(descriptor.template.content))

async function renderAvatar(template, contact, selectedId) {
  const app = Vue.createSSRApp({
    setup: () => ({
      contact,
      selectedContact: { id: selectedId },
      themeConfig: { settings: { urlStorage: 'https://example.test/storage/' } },
      avatarText,
    }),
    render: Vue.compile(template),
  })
  app.component('VAvatar', { render() { return Vue.h('div', this.$attrs, this.$slots.default?.()) } })
  app.component('VImg', {
    props: ['src'],
    render() { return Vue.h('img', { src: this.src }) },
  })
  return renderToString(app)
}

test('desktop and mobile avatars show company initials with selection styling', async () => {
  assert.equal(avatars.length, 2)
  for (const template of avatars) {
    const contact = { id: 1, company: 'Norrköping Bilcenter AB', avatar_id: 5 }
    const normal = await renderAvatar(template, contact, 2)
    assert.match(normal, /<span>NB<\/span>/)
    assert.doesNotMatch(normal, /contact-avatar-selected|<img/)

    const selected = await renderAvatar(template, contact, 1)
    assert.match(selected, /contact-avatar-selected/)
    assert.match(selected, /<span>NB<\/span>/)
  }
})

test('desktop and mobile prefer the uploaded avatar and fall back to the contact name', async () => {
  for (const template of avatars) {
    const image = await renderAvatar(template, { id: 1, company: 'Test Company', avatar: 'avatars/test.png' }, 1)
    assert.match(image, /src="https:\/\/example.test\/storage\/avatars\/test.png"/)
    assert.doesNotMatch(image, /<span>TC<\/span>/)

    const fallback = await renderAvatar(template, { id: 1, full_name: 'Test Contact' }, 2)
    assert.match(fallback, /<span>TC<\/span>/)
  }
})
