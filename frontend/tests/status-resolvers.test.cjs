const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const path = require('node:path')
const { test } = require('node:test')
const vm = require('node:vm')

const source = readFileSync(path.join(__dirname, '../src/@core/utils/status.js'), 'utf8').replace(/export /g, '')
const now = Date.parse('2026-12-13T12:00:00Z')
class FixedDate extends Date {
  constructor(...args) { super(...(args.length ? args : [now])) }
}
const {
  resolveActiveStatus, resolveBillingStatus, resolveStockStatus, resolveVehicleStatus,
  resolveTrashStatus, resolveSmsBillingStatus, resolveNotificationStatus,
} = vm.runInNewContext(`${source}; ({
  resolveActiveStatus, resolveBillingStatus, resolveStockStatus, resolveVehicleStatus,
  resolveTrashStatus, resolveSmsBillingStatus, resolveNotificationStatus,
})`, { Date: FixedDate })

test('activation and billing state IDs preserve their distinct meanings and strict matching', () => {
  assert.equal(resolveActiveStatus(1).class, 'error')
  assert.equal(resolveActiveStatus(2).class, 'success')
  assert.equal(resolveActiveStatus(7), undefined)
  assert.equal(resolveActiveStatus('2'), undefined)
  assert.equal(resolveBillingStatus(4).class, 'pending')
  assert.equal(resolveBillingStatus(7).class, 'success')
  assert.equal(resolveBillingStatus(8).class, 'error')
  assert.equal(resolveBillingStatus(9).class, 'error')
  assert.equal(resolveBillingStatus(2), undefined)
  assert.equal(resolveBillingStatus('7'), undefined)
})

test('stock and vehicle detail status rules retain the sold-state difference', () => {
  for (const [id, color] of [[10, 'pending'], [11, 'info'], [13, 'success']]) {
    assert.equal(resolveStockStatus(id).class, color)
    assert.equal(resolveVehicleStatus(id).class, color)
  }
  assert.equal(resolveStockStatus(12), undefined)
  assert.equal(resolveVehicleStatus(12).class, 'success')
  assert.equal(resolveVehicleStatus(999), undefined)
})

test('trash preserves day counts, plural labels and its five-day threshold', () => {
  for (const [days, color, text] of [[0, 'warning', 'dagar'], [1, 'warning', 'dag'], [5, 'warning', 'dagar'], [6, 'days', 'dagar']]) {
    const status = resolveTrashStatus(new Date(now - days * 86400000).toISOString())
    assert.equal(status.days, days)
    assert.equal(status.class, color)
    assert.equal(status.text, text)
  }
  assert.equal(resolveTrashStatus(null).days, 0)
})

test('SMS billing status remains based on billable count rather than delivery status', () => {
  assert.equal(resolveSmsBillingStatus({ billable_count: '2' }).class, 'success')
  assert.equal(resolveSmsBillingStatus({ billable_count: 0 }).class, 'error')
  assert.equal(resolveSmsBillingStatus({ billable_count: -1 }), undefined)
  assert.equal(resolveSmsBillingStatus({ label: 'sent' }), undefined)
})

test('notification status keeps the supplied name and resolves colors by label', () => {
  for (const [label, color] of [['queued', 'pending'], ['sending', 'info'], ['sent', 'success'], ['failed', 'error']]) {
    const status = resolveNotificationStatus({ name: 'Existing label', label })
    assert.equal(status.label, 'Existing label')
    assert.equal(status.class, color)
  }
  assert.equal(resolveNotificationStatus(null).label, '-')
  assert.equal(resolveNotificationStatus({ label: 'other' }).class, 'disabled')
})
