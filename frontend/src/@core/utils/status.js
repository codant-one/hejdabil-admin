export const resolveSignatureStatus = state => {
  switch (state) {
    case 'created':
    case 'pending':
      return { name: 'Skapad', class: 'info', icon: 'custom-star' }
    case 'sent':
      return { name: 'Skickad', class: 'success', icon: 'custom-forward' }
    case 'signed':
      return { name: 'Signerad', class: 'success', icon: 'custom-signature' }
    case 'delivered':
      return { name: 'Levererad', class: 'success', icon: 'custom-check-mark-2' }
    case 'reviewed':
      return { name: 'Granskad', class: 'info', icon: 'custom-eye' }
    case 'delivery_issues':
      return { name: 'Leveransproblem', class: 'pending', icon: 'custom-risk' }
    case 'failed':
      return { name: 'Misslyckades', class: 'error', icon: 'custom-close' }
    case 'cancelled':
      return { name: 'Annullerad', class: 'error', icon: 'custom-signature-off' }
  }
}

export const resolveBillingStatus = stateId => {
  switch (stateId) {
    case 4:
      return { class: 'pending' }
    case 7:
      return { class: 'success' }
    case 8:
    case 9:
      return { class: 'error' }
  }
}

export const resolvePayoutStatus = stateId => {
  switch (stateId) {
    case 1:
      return { class: 'pending' }
    case 2:
      return { class: 'info' }
    case 3:
    case 5:
    case 6:
      return { class: 'error' }
    case 4:
      return { class: 'success' }
  }
}

export const resolveArchivedFileStatus = file => {
  const unknown = { name: 'Okänd status', class: 'disabled' }

  switch (file.type) {
    case 'agreements':
    case 'documents':
      return resolveSignatureStatus(file.signature_status || 'pending') ?? unknown
    case 'billings':
    case 'invoices':
      return file.state?.name
        ? { name: file.state.name, class: resolveBillingStatus(Number(file.state_id))?.class ?? 'disabled' }
        : unknown
    case 'payouts':
      return file.payout_state?.name
        ? { name: file.payout_state.name, class: resolvePayoutStatus(Number(file.payout_state_id))?.class ?? 'disabled' }
        : unknown
    default:
      return unknown
  }
}

export const resolveActiveStatus = stateId => {
  switch (stateId) {
    case 2:
      return { class: 'success' }
    case 1:
      return { class: 'error' }
  }
}

export const resolveStockStatus = stateId => {
  switch (stateId) {
    case 10:
      return { class: 'pending' }
    case 11:
      return { class: 'info' }
    case 13:
      return { class: 'success' }
  }
}

export const resolveVehicleStatus = stateId => {
  if (stateId === 12)
    return { class: 'success' }

  return resolveStockStatus(stateId)
}

export const resolveTrashStatus = deletedAt => {
  if (!deletedAt)
    return { class: 'warning', days: 0, text: 'dagar' }

  const deletedDate = new Date(deletedAt)
  const now = new Date()
  const diffInDays = Math.floor((now - deletedDate) / (1000 * 60 * 60 * 24))
  const text = diffInDays > 1 || diffInDays === 0 ? 'dagar' : 'dag'

  return { class: diffInDays > 5 ? 'days' : 'warning', days: diffInDays, text }
}

export const resolveSmsBillingStatus = item => {
  if (Number(item?.billable_count) > 0)
    return { class: 'success' }
  if (Number(item?.billable_count) === 0)
    return { class: 'error' }
}

const notificationStatusClasses = {
  queued: 'pending',
  sending: 'info',
  sent: 'success',
  failed: 'error',
}

export const resolveNotificationStatus = state => ({
  label: state?.name ?? '-',
  class: notificationStatusClasses[state?.label] ?? 'disabled',
})
