<script setup>

import { watch } from 'vue'
import { useDisplay } from "vuetify";
import { useMobilePaginationScroll } from '@/@core/composable/useMobilePaginationScroll'
import { useAgreementsStores } from '@/stores/useAgreements'
import { useNotificationsStore } from '@/stores/useNotifications'
import { requiredValidator, emailValidator, phoneValidator } from '@/@core/utils/validators'
import { getAgreementSmsVisibilityCacheKey, loadAgreementSmsActionPreference } from '@/@core/utils/smsVisibility'
import { excelParser } from '@/plugins/csv/excelParser'
import { themeConfig } from '@themeConfig'
import { formatNumber } from '@/@core/utils/formatters'
import { useRoute } from 'vue-router'
import { openOrDownloadFile } from '@/composables/useFileDownload'
import Toaster from "@/components/common/Toaster.vue";
import router from '@/router'
import VuePdfEmbed from '@/plugins/vuePdfEmbed'
import PdfLoadState from '@/components/common/PdfLoadState.vue'
import PdfPageNav from '@/components/common/PdfPageNav.vue'
import { usePdfPagination, usePdfSource } from '@/composables/usePdfSource'
import LoadingOverlay from "@/components/common/LoadingOverlay.vue";
import PresetAvatarImage from "@/components/common/PresetAvatarImage.vue";
import ExportDateMenu from '@/components/common/ExportDateMenu.vue'
import AlertsList from '@/components/common/AlertsList.vue'
import AgreementsApi from '@/api/agreements'

const { width: windowWidth } = useWindowSize();

const agreementsStores = useAgreementsStores()
const notificationsStore = useNotificationsStore()
const emitter = inject("emitter")
const route = useRoute()

const agreements = ref([])
const searchQuery = ref('')
const rowPerPage = ref(10)
const currentPage = ref(1)
const totalPages = ref(1)
const totalAgreements = ref(0)
const isRequestOngoing = ref(true)
const isConfirmDeleteDialogVisible = ref(false)
const isConfirmCancelSignatureDialogVisible = ref(false)
const hasLoaded = ref(false)
const isSignatureDialogVisible = ref(false) 
const signatureEmail = ref('')              
const signaturePhone = ref('')
const refSignatureForm = ref()              
const refResendSignatureForm = ref()
const isConfirmSendMailVisible = ref(false)
const isConfirmResendSignatureVisible = ref(false)
const emailDefault = ref(true)
const selectedTags = ref([])
const existingTags = ref([])
const isValid = ref(false)
const resendSignatureEmail = ref('')
const resendSignaturePhone = ref('')
const selectedAgreement = ref({})
const isStaticSignatureFlow = ref(false)
const filtreraMobile = ref(false);
const isFilterDialogVisible = ref(false);
const skapaMobile = ref(false);

const userData = ref(null)
const role = ref(null)
const suppliers = ref([])
const supplier_id = ref(null)
const canShowAgreementSmsAction = ref(false)
const isAgreementSmsActionVisibilityLoading = ref(true)
const agreementSmsVisibilityCacheKey = ref('')

const isFilterDateVisible = ref(false)
const filterDateRange = ref(null)
const selectedAgreementIds = ref([])

const loadAgreementSmsActionVisibility = async currentUserData => {
  const resolvedUserData = currentUserData ?? userData.value
  const nextCacheKey = getAgreementSmsVisibilityCacheKey(resolvedUserData)

  if (nextCacheKey && agreementSmsVisibilityCacheKey.value === nextCacheKey) {
    isAgreementSmsActionVisibilityLoading.value = false
    return
  }

  isAgreementSmsActionVisibilityLoading.value = true

  try {
    canShowAgreementSmsAction.value = await loadAgreementSmsActionPreference(resolvedUserData)
    agreementSmsVisibilityCacheKey.value = nextCacheKey
  } finally {
    isAgreementSmsActionVisibilityLoading.value = false
  }
}

// 👉 Column visibility state
const isColumnsDialogVisible = ref(false)
const visibleColumns = ref([])
const didInitVisibleColumns = ref(false)

const columnOptions = [
  { id: 'agreement_id', label: '#ID' },
  { id: 'reg_num', label: 'Reg. nr' },
  { id: 'interchange_reg_num', label: 'Inbytesfordon Reg. nr' },
  { id: 'type', label: 'Typ' },
  { id: 'customer', label: 'Kund' },
  { id: 'created', label: 'Skapad' },
  { id: 'signature_status', label: 'Signera status' },
  { id: 'created_by', label: 'Skapad av' },
  { id: 'installment', label: 'Kredit / Leasing' } ,
  { id: 'supplier', label: 'Leverantör' },
]

const availableColumnOptions = computed(() => {
  const canSeeSupplier = role.value === 'SuperAdmin' || role.value === 'Administrator'
  return canSeeSupplier
    ? columnOptions
    : columnOptions.filter(opt => opt.id !== 'supplier')
})

const defaultColumns = computed(() => availableColumnOptions.value.slice(0, 8).map(opt => opt.id))

watch(
  () => role.value,
  () => {
    if (!didInitVisibleColumns.value && role.value) {
      const saved = localStorage.getItem('agreements_visible_columns')
      const allowed = new Set(availableColumnOptions.value.map(o => o.id))
      const initial = saved ? JSON.parse(saved).filter((id) => allowed.has(id)) : defaultColumns.value
      visibleColumns.value = initial
      didInitVisibleColumns.value = true
    }
  },
  { immediate: true }
)

watch(
  () => visibleColumns.value,
  (val) => {
    if (didInitVisibleColumns.value) {
      localStorage.setItem('agreements_visible_columns', JSON.stringify(val))
    }
  },
  { deep: true }
)

const isColVisible = (id) => visibleColumns.value.includes(id)

const payoutDetailRoute = payoutId => ({
  name: 'dashboard-admin-payouts',
  query: { payout_id: payoutId },
})

const selectAllColumns = () => {
  visibleColumns.value = availableColumnOptions.value.map(o => o.id)
}

const selectDefaultColumns = () => {
  visibleColumns.value = defaultColumns.value
}

const clearColumns = () => {
  visibleColumns.value = []
}

const selectedAgreementForAction = ref({});
const isMobileActionDialogVisible = ref(false);

// Tracker Logic
const isTrackerDialogVisible = ref(false)
const trackerAgreement = ref(null)
const isTrackerPreviewVisible = ref(false)
const trackerPreviewPdfSource = ref(null)
const trackerPreviewError = ref('')

const {
  pdfSource: trackerPreviewPdfData,
  isLoading: isTrackerPreviewPdfLoading,
  error: trackerPreviewPdfError,
  reload: reloadTrackerPreviewPdf,
  handleError: handleTrackerPreviewPdfError,
} = usePdfSource(trackerPreviewPdfSource)

const {
  page: trackerPreviewPdfPage,
  currentPage: trackerPreviewPdfCurrentPage,
  numPages: trackerPreviewPdfNumPages,
  isPaged: isTrackerPreviewPdfPaged,
  onLoaded: handleTrackerPreviewPdfLoaded,
} = usePdfPagination(trackerPreviewPdfData)

const agreementTypes = ref([])
const agreement_type_id_select = ref(null)

const isPlacementModalVisible = ref(false) // Controla el modal del PDF
const placementPdfSource = ref(null)      // Almacena la URL del PDF a mostrar
const isLoadingPlacementPdf = ref(false)  // Muestra un spinner mientras carga el PDF

const {
  pdfSource: placementPdfData,
  isLoading: isPlacementPdfDataLoading,
  error: placementPdfError,
  reload: reloadPlacementPdf,
  handleError: handlePlacementPdfError,
} = usePdfSource(placementPdfSource)

const signaturePlacement = ref({ x: 0, y: 0, page: 1, visible: false }) // Coordenadas elegidas
const pdfPlacementContainer = ref(null) // Ref para el contenedor del PDF

// Modal select type contract
const isModalVisible = ref(false)
const agreement_type_id = ref(null) 

const status = ref(null);

const sectionEl = ref(null);
const { mdAndDown } = useDisplay();
const snackbarLocation = computed(() => mdAndDown.value ? "" : "top end");

useMobilePaginationScroll({
  targetRef: sectionEl,
  currentPage,
  isRequestOngoing,
  enabled: mdAndDown,
})

const advisor = ref({
  type: '',
  message: '',
  show: false
})

const toYmd = value => {
  if (!value)
    return null

  if (value instanceof Date) {
    if (Number.isNaN(value.getTime()))
      return null

    const year = value.getFullYear()
    const month = `${value.getMonth() + 1}`.padStart(2, '0')
    const day = `${value.getDate()}`.padStart(2, '0')

    return `${year}-${month}-${day}`
  }

  if (typeof value === 'string') {
    const normalized = value.trim()

    if (!normalized)
      return null

    const ymdMatch = normalized.match(/\d{4}-\d{2}-\d{2}/)
    if (ymdMatch)
      return ymdMatch[0]

    const parsed = new Date(normalized)
    if (!Number.isNaN(parsed.getTime())) {
      const year = parsed.getFullYear()
      const month = `${parsed.getMonth() + 1}`.padStart(2, '0')
      const day = `${parsed.getDate()}`.padStart(2, '0')

      return `${year}-${month}-${day}`
    }
  }

  return null
}

const resolveAgreementDateRange = value => {
  if (!value)
    return null

  if (Array.isArray(value)) {
    const from = toYmd(value[0])
    const to = toYmd(value[1] ?? value[0])

    return from && to ? [from, to] : null
  }

  if (typeof value === 'string') {
    const splitByRange = value.split(/\s+-\s+|\s+to\s+|\s+till\s+|\s+a\s+/i)

    if (splitByRange.length >= 2) {
      const from = toYmd(splitByRange[0])
      const to = toYmd(splitByRange[1])

      return from && to ? [from, to] : null
    }

    const single = toYmd(value)

    return single ? [single, single] : null
  }

  if (value instanceof Date) {
    const single = toYmd(value)

    return single ? [single, single] : null
  }

  return null
}

const states = [
  { name: 'Skapad', id: 'created' },
  { name: 'Levererad', id: 'delivered' },
  { name: 'Leveransproblem', id: 'delivery_issues' },
  { name: 'Granskad', id: 'reviewed' },
  { name: 'Signerad', id: 'signed' },
  { name: 'Annullerad', id: 'cancelled' },
]

const visibleAgreementIds = computed(() => {
  return agreements.value
    .map(agreement => agreement?.id)
    .filter(id => id !== null && id !== undefined)
})

const hasDateRangeFilter = computed(() => {
  const dateRange = resolveAgreementDateRange(filterDateRange.value)
  return Boolean(dateRange?.[0] && dateRange?.[1])
})

const buildAgreementListParams = (overrides = {}) => {
  const dateRange = resolveAgreementDateRange(filterDateRange.value)

  return {
    search: searchQuery.value,
    orderByField: 'created_at',
    orderBy: 'desc',
    limit: rowPerPage.value,
    page: currentPage.value,
    supplier_id: supplier_id.value,
    agreement_type_id: agreement_type_id_select.value,
    status: agreementsStores.getStatus ?? status.value,
    date_from: dateRange?.[0] ?? null,
    date_to: dateRange?.[1] ?? null,
    ...overrides,
  }
}

const fetchAllFilteredAgreementIds = async () => {
  const response = await AgreementsApi.get(buildAgreementListParams({
    limit: -1,
    page: 1,
  }))

  const items = response?.data?.data?.agreements?.data ?? []

  return items
    .map(item => Number(item?.id))
    .filter(id => Number.isInteger(id) && id > 0)
}

const allAgreementsSelected = computed({
  get: () => {
    if (!totalAgreements.value)
      return false

    return selectedAgreementIds.value.length >= Number(totalAgreements.value)
  },
  set: value => {
    if (!value) {
      selectedAgreementIds.value = []
      return
    }

    void (async () => {
      isRequestOngoing.value = true

      try {
        const allIds = await fetchAllFilteredAgreementIds()
        selectedAgreementIds.value = [...new Set(allIds)]
      } catch (error) {
        advisor.value = {
          type: 'error',
          message: 'Det gick inte att markera alla avtal.',
          show: true,
        }

        setTimeout(() => {
          advisor.value = {
            type: '',
            message: '',
            show: false,
          }
        }, 3000)
      } finally {
        isRequestOngoing.value = false
      }
    })()
  },
})

const hasSelectedAgreements = computed(() => selectedAgreementIds.value.length > 0)

const syncAgreementSelection = () => {
  if (!totalAgreements.value) {
    selectedAgreementIds.value = []
    return
  }

  // Preserve cross-page selections and remove duplicates.
  selectedAgreementIds.value = [...new Set(selectedAgreementIds.value)]
}

// 👉 Computing pagination data
const paginationData = computed(() => {
  const firstIndex = agreements.value.length ? (currentPage.value - 1) * rowPerPage.value + 1 : 0
  const lastIndex = agreements.value.length + (currentPage.value - 1) * rowPerPage.value

  return `${totalAgreements.value} resultat`
})

// 👉 watching current page
watchEffect(() => {
  if (currentPage.value > totalPages.value)
    currentPage.value = totalPages.value
})

// Computed para detectar si hay agreements activos esperando interacción
const hasActiveAgreements = computed(() => {
  const agreementItems = Array.isArray(agreements.value) ? agreements.value : []

  return agreementItems.some(agr => 
    ['sent', 'delivered', 'reviewed'].includes(agr.token?.signature_status)
  )
})

// Verificación silenciosa de cambios sin activar spinner
const checkForUpdates = async () => {
  try {
    const data = buildAgreementListParams()

    // Hacer la petición silenciosa (sin cambiar isRequestOngoing)
    await agreementsStores.fetchAgreements(data)
    
    const newAgreements = Array.isArray(agreementsStores.getAgreements)
      ? agreementsStores.getAgreements
      : []
    
    // Solo comparar si hay cambios, NO actualizar aquí
    const hasChanges = JSON.stringify(agreements.value) !== JSON.stringify(newAgreements)
    
    return hasChanges
  } catch (error) {
    console.error('Error checking for updates:', error)
    return false
  }
}

onMounted(async () => {
  status.value = agreementsStores.getStatus ?? status.value;
  updateStatus(status.value);

  await loadData()
  
  // Escuchar notificaciones y refrescar datos cuando llegue una relacionada con agreements
  notificationsStore.onNotificationReceived(async (notification) => {    
    // Si la notificación tiene una ruta relacionada con agreements, refrescar
    if (notification.route && notification.route.includes('/agreements')) {
      
      // Si el tracker está abierto, actualizar también el agreement actual
      if (isTrackerDialogVisible.value && trackerAgreement.value?.id) {
        try {
          const response = await agreementsStores.showAgreement(trackerAgreement.value.id)
          trackerAgreement.value = response
        } catch (e) {
          console.error('Failed to refresh tracker agreement in real-time', e)
        }
      }
    } else {
      console.warn('Route does not match /agreements criteria')
    }
  })

  // Polling inteligente: solo activo cuando hay agreements esperando firma
  let pollingInterval = null
  
  const startPolling = () => {
    if (pollingInterval) return // Ya está corriendo
    
    pollingInterval = setInterval(async () => {
      // Solo hacer polling si:
      // 1. El tracker está visible O
      // 2. Hay agreements activos esperando interacción
      if (isTrackerDialogVisible.value && trackerAgreement.value?.id) {
        try {
          const response = await agreementsStores.showAgreement(trackerAgreement.value.id)
          const currentHistoryLength = trackerAgreement.value?.token?.histories?.length || 0
          const newHistoryLength = response?.token?.histories?.length || 0
          
          if (newHistoryLength > currentHistoryLength) {
            trackerAgreement.value = response
            // Llamar a fetchData con spinner ya que sabemos que hay cambios
            await fetchData()
          }
        } catch (e) {
          console.error('Failed to poll tracker updates:', e)
        }
      } else if (hasActiveAgreements.value) {
        // Verificar cambios sin spinner
        const hasChanges = await checkForUpdates()
        // Si hay cambios, llamar a fetchData para actualización completa
        if (hasChanges) {
          await fetchData()
        }
      }
    }, 5000) // Poll every 5 seconds
    
    window._trackerPollingInterval = pollingInterval
  }
  
  const stopPolling = () => {
    if (pollingInterval) {
      clearInterval(pollingInterval)
      pollingInterval = null
      window._trackerPollingInterval = null
    }
  }
  
  // Iniciar polling si hay agreements activos
  if (hasActiveAgreements.value) {
    startPolling()
  }
  
  // Watch para iniciar/detener polling según haya agreements activos
  watch(hasActiveAgreements, (hasActive) => {
    if (hasActive) {
      startPolling()
    } else {
      stopPolling()
    }
  })
  
  // Detener polling cuando la pestaña está oculta, reanudar cuando vuelve
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
      stopPolling()
    } else {
      // Reiniciar polling si es necesario
      if (hasActiveAgreements.value) {
        startPolling()
      }
    }
  })
})

function resizeSectionToRemainingViewport() {
  const el = sectionEl.value;
  if (!el) return;

  const rect = el.getBoundingClientRect();
  const remaining = Math.max(0, window.innerHeight - rect.top - 25);
  el.style.minHeight = `${remaining}px`;
}

watchEffect(fetchData)

async function fetchData(cleanFilters = false) {

  if(cleanFilters === true) {
    searchQuery.value = ''
    rowPerPage.value = 10
    currentPage.value = 1
    supplier_id.value = null
    agreement_type_id_select.value = null
    status.value = null;
    filterDateRange.value = null
    selectedAgreementIds.value = []
  }

  const data = buildAgreementListParams()

  isRequestOngoing.value = searchQuery.value !== '' ? false : true
  isFilterDialogVisible.value = false;

  userData.value = JSON.parse(localStorage.getItem('user_data') || 'null')
  role.value = userData.value?.roles?.[0]?.name ?? null
  const agreementSmsVisibilityPromise = loadAgreementSmsActionVisibility(userData.value)

  await agreementsStores.fetchAgreements(data)
  agreements.value = Array.isArray(agreementsStores.getAgreements)
    ? agreementsStores.getAgreements
    : []
  syncAgreementSelection()
  totalPages.value = agreementsStores.last_page
  totalAgreements.value = agreementsStores.agreementsTotalCount
  hasLoaded.value = true

  if(role.value === 'SuperAdmin' || role.value === 'Administrator') {
    suppliers.value = agreementsStores.getSuppliers
  }

  await agreementSmsVisibilityPromise
  
  isRequestOngoing.value = false

}

watchEffect(registerEvents)

function registerEvents() {
    emitter.on('cleanFilters', fetchData)
}

const loadData = async () => {
  await agreementsStores.info()

  agreementTypes.value = agreementsStores.agreementTypes
}

const editAgreement = agreementData => {

  var route = ''

  switch(agreementData.agreement_type_id) {
    case 1: 
      route = 'dashboard-admin-agreements-sales-edit-id'
    break
    case 2:
      route = 'dashboard-admin-agreements-purchase-edit-id'
    break
    case 3:
      route = 'dashboard-admin-agreements-mediation-edit-id'
    break   
    case 4:
      route = 'dashboard-admin-agreements-business-edit-id'
    break 
  }

  router.push({ name : route , params: { id: agreementData.id } })
}

const showDeleteDialog = agreementData => {
  isConfirmDeleteDialogVisible.value = true
  selectedAgreement.value = { ...agreementData }
}

const addTag = (event) => {
  const newTag = event.target.value.trim();
  const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

  if (newTag && emailRegex.test(newTag)) {
    // no hago nada, sino invalido
  } else {
    isValid.value = true
    selectedTags.value.pop();
  }
};

const send = agreementData => {
  isConfirmSendMailVisible.value = true
  selectedAgreement.value = { ...agreementData }
}

const getResendRecipientEmail = (agreement) => {
  return agreement?.token?.recipient_email || agreement?.agreement_client?.email || agreement?.vehicle_client?.email || ''
}

const getAgreementRecipientPhone = (agreement) => {
  return agreement?.token?.recipient_phone || agreement?.agreement_client?.phone || agreement?.vehicle_client?.phone || ''
}

const resetResendSignatureState = () => {
  resendSignatureEmail.value = ''
  resendSignaturePhone.value = ''
}

const closeResendSignatureDialog = () => {
  isConfirmResendSignatureVisible.value = false
  resetResendSignatureState()
}

const sendMails = async () => {

  if(!isValid.value) {
    isConfirmSendMailVisible.value = false
    isRequestOngoing.value = true

    let data = {
      id: selectedAgreement.value.id,
      emailDefault: emailDefault.value,
      emails: selectedTags.value
    }

    let res = await agreementsStores.sendMails(data)

    isRequestOngoing.value = false

    advisor.value = {
      type: res.data.success ? 'success' : 'error',
      message: res.data.success ? 'Avtalan är skickad!' : res.data.message,
      show: true
    }

    setTimeout(() => {
      selectedTags.value = []
      existingTags.value = []
      emailDefault.value = true 

      advisor.value = {
        type: '',
        message: '',
        show: false
      }
    }, 3000)

    return true
  }
}

const removeAgreement = async () => {
  isConfirmDeleteDialogVisible.value = false
  let res = await agreementsStores.deleteAgreement(selectedAgreement.value.id)
  selectedAgreement.value = {}

  advisor.value = {
    type: res.data.success ? 'success' : 'error',
    message: res.data.success ? 'Avtal borttagen!' : res.data.message,
    show: true
  }

  await fetchData()

  setTimeout(() => {
    advisor.value = {
      type: '',
      message: '',
      show: false
    }
  }, 3000)

  return true
}

const download = async(agreement) => {
  try {
    const response = await fetch(themeConfig.settings.urlbase + 'proxy-image?url=' + themeConfig.settings.urlStorage + agreement.file);
    const blob = await response.blob();
    
    const blobUrl = URL.createObjectURL(blob);

    const a = document.createElement('a');
    a.href = blobUrl;
    a.download = agreement.file.replace('pdfs/', '');
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);

  } catch (error) {
    console.error('Error:', error);
  }
};

const downloadSelectedZip = async () => {
  if (!selectedAgreementIds.value.length)
    return

  isRequestOngoing.value = true

  try {
    const response = await AgreementsApi.downloadZip({
      ids: selectedAgreementIds.value,
    })

    const zipBlob = new Blob([response.data], { type: 'application/zip' })
    const zipUrl = URL.createObjectURL(zipBlob)
    const link = document.createElement('a')

    link.href = zipUrl
    link.download = 'avtal.zip'
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(zipUrl)
  } catch (error) {
    let message = 'Det gick inte att ladda ner valda avtal.'
    const errorPayload = error?.response?.data

    if (errorPayload instanceof Blob) {
      try {
        const text = await errorPayload.text()
        const parsed = JSON.parse(text)
        message = parsed?.message || message
      } catch (_) {
        // Keep fallback message when blob error payload is not JSON.
      }
    }

    advisor.value = {
      type: 'error',
      message,
      show: true,
    }

    setTimeout(() => {
      advisor.value = {
        type: '',
        message: '',
        show: false,
      }
    }, 3000)
  } finally {
    isRequestOngoing.value = false
    filterDateRange.value = null
  }
}

const downloadCSV = async () => {

  isRequestOngoing.value = true

  let data = { limit: -1 }

  await agreementsStores.fetchAgreements(data)

  let dataArray = [];
      
  agreementsStores.getAgreements.forEach(element => {

    var 
      id = element.agreement_type_id === 4 ?
          element.offer.offer_id : 
          ( element.agreement_type_id === 3 ? 
            element.commission.commission_id : 
            element.agreement_id
          ) 
    var 
      reg = element.agreement_type_id === 4 ?
            element.offer.reg_num : 
            (element.agreement_type_id === 3 ? 
              element.commission?.vehicle.reg_num   :
              element.vehicle_client?.vehicle.reg_num 
            )  
            
    var skapad = 
      new Date(element.created_at).toLocaleString('sv-SE', { 
        year: 'numeric', 
        month: '2-digit', 
        day: '2-digit', 
        hour: '2-digit', 
        minute: '2-digit',
        hour12: false
      })

    let data = {
      ID: id,
      REG_NR: reg,
      INBYTESFORDON_REG_NR: element.vehicle_interchange?.reg_num,
      KREDIT_LEASING: formatNumber(element.installment_amount ?? 0) + ' kr',
      TYP: element.agreement_type.name,
      KUND: getAgreementClientName(element) ,
      SKAPAD: skapad,
      SIGNERA_STATUS: resolveStatus(element.token?.signature_status)?.name,
    }

    dataArray.push(data)
  })

  excelParser()
    .exportDataFromJSON(dataArray, "avtal", "csv");

  isRequestOngoing.value = false

}

const resolveStatus = state => {
  if (state === 'created')
    return { 
      name: 'Skapad',
      class: 'info',
      icon: 'custom-star'
    }
  if (state === 'sent')
    return { 
      name: 'Skickad',
      class: 'success',
      icon: 'custom-forward'
    }
  if (state === 'signed')
    return { 
      name: 'Signerad',
      class: 'success',
      icon: 'custom-signature'
    }
  if (state === 'pending')
    return { 
      name: 'Skapad',
      class: 'info',
      icon: 'custom-star'
    }
  if (state === 'delivered')
    return { 
      name: 'Levererad',
      class: 'success',
      icon: 'custom-check-mark-2'
    }
  if (state === 'reviewed')
    return { 
      name: 'Granskad',
      class: 'info',
      icon: 'custom-eye'
    }
  if (state === 'delivery_issues')
    return { 
      name: 'Leveransproblem',
      class: 'pending',
      icon: 'custom-risk'
    }
  if (state === 'failed')
    return { 
      name: 'Misslyckades',
      class: 'error',
      icon: 'custom-close'
    }
  if (state === 'cancelled')
    return {
      name: 'Annullerad',
      class: 'error',
      icon: 'custom-signature-off'
    }
}

const handleAdminPdfClick = (event) => {
  const container = event.currentTarget; 
  if (!container) return;

  const rect = container.getBoundingClientRect();

  // --- VOLVEMOS A CALCULAR PÍXELES ---
  const x = event.clientX - rect.left;
  const y = event.clientY - rect.top + container.scrollTop;

  signaturePlacement.value = {
    // Guardamos los píxeles, como antes
    x: x,
    y: y,
    page: 1,
    visible: true,
  }
}

const openSignatureDialog = (agreementData) => {
  if (agreementData?.id)
    selectedAgreement.value = { ...agreementData }

  isStaticSignatureFlow.value = false
  signatureEmail.value = getResendRecipientEmail(agreementData)
  signaturePhone.value = canShowAgreementSmsAction.value
    ? getAgreementRecipientPhone(agreementData)
    : ''
  isSignatureDialogVisible.value = true
}

const openStaticSignatureDialog = (agreementData) => {
  selectedAgreement.value = { ...agreementData }; // Aseguramos que el agreement está seleccionado
  isStaticSignatureFlow.value = true // ¡Importante! Indicamos que es el flujo estático
  signatureEmail.value = getResendRecipientEmail(agreementData)
  signaturePhone.value = canShowAgreementSmsAction.value
    ? getAgreementRecipientPhone(agreementData)
    : ''
  isSignatureDialogVisible.value = true // Abrimos el mismo modal de siempre
}

const openResendSignature = async (agreementData) => {
  if (!agreementData?.id) return

  selectedAgreement.value = { ...agreementData }
  resendSignatureEmail.value = getResendRecipientEmail(agreementData)
  resendSignaturePhone.value = getAgreementRecipientPhone(agreementData)
  isConfirmResendSignatureVisible.value = true
}

const openCancelSignatureDialog = (agreementData) => {
  if (!agreementData?.id) return

  selectedAgreement.value = { ...agreementData }
  isConfirmCancelSignatureDialogVisible.value = true
}

const revokeSignature = async () => {
  isConfirmCancelSignatureDialogVisible.value = false

  try {
    isRequestOngoing.value = true
    const response = await agreementsStores.cancelSignature({ id: selectedAgreement.value.id })
    advisor.value = {
      type: 'success',
      message: response.data.message || 'Signeringsförfrågan har återkallats.',
      show: true,
    }
    await fetchData()
  } catch (error) {
    advisor.value = {
      type: 'error',
      message: error.response?.data?.message || 'Det gick inte att återkalla signeringsförfrågan.',
      show: true,
    }
  } finally {
    isRequestOngoing.value = false
    setTimeout(() => {
      advisor.value = { show: false }
    }, 3000)
  }
}

const submitResendSignature = async () => {
  const { valid } = await refResendSignatureForm.value?.validate();
  if (!valid) return;

  const trimmedEmail = resendSignatureEmail.value.trim()
  const trimmedPhone = resendSignaturePhone.value.trim()

  isConfirmResendSignatureVisible.value = false

  try {
    isRequestOngoing.value = true
    const response = await agreementsStores.resendSignature({
      id: selectedAgreement.value.id,
      emailDefault: false,
      emails: [trimmedEmail],
    })
    let advisorType = 'success'
    let advisorMessage = response.data.message || 'E-postmeddelandet har skickats igen.'

    if (canShowAgreementSmsAction.value && trimmedPhone) {
      try {
        await agreementsStores.resendSignatureSms({
          id: selectedAgreement.value.id,
          phone: trimmedPhone,
        })
        advisorMessage = 'E-postmeddelandet och SMS-meddelandet har skickats igen.'
      } catch (smsError) {
        advisorType = 'warning'
        advisorMessage = `${advisorMessage}\n${smsError.response?.data?.message || 'SMS-kunde inte skickas. Kontrollera att telefonnumret är korrekt och försök igen.'}`
      }
    }

    advisor.value = {
      type: advisorType,
      message: advisorMessage,
      show: true,
    }
    await fetchData()
  } catch (error) {
    advisor.value = {
      type: 'error',
      message: error.response?.data?.message || 'Det gick inte att skicka om e-postmeddelandet.',
      show: true,
    }
  } finally {
    isRequestOngoing.value = false
    resetResendSignatureState()
    setTimeout(() => {
      advisor.value = { show: false }
    }, 3000)
  }
}

/**
 * Esta función se ejecuta al hacer clic en "Skicka" dentro del diálogo.
 * Valida el formulario y llama a la acción de Pinia con los datos correctos.
 */
const submitPlacementSignatureRequest  = async () => {
  // 1. Valida el formulario usando la referencia 'refSignatureForm'
  const { valid } = await refSignatureForm.value?.validate()

  // 2. Si el formulario no es válido (ej: email vacío o incorrecto), no hace nada.
  if (!valid) return

  // 3. Cierra el diálogo y muestra el spinner de carga
  isSignatureDialogVisible.value = false
  isPlacementModalVisible.value = false
  isRequestOngoing.value = true

  const signatureRequestPhone = canShowAgreementSmsAction.value
    ? signaturePhone.value.trim()
    : ''
  
  try {

    const container = pdfPlacementContainer.value;
    if (!container) {
      throw new Error("No se pudo encontrar la referencia del contenedor del PDF.");
    }

    // Convertimos los píxeles guardados a porcentajes
    const x_percent = (signaturePlacement.value.x / container.offsetWidth) * 100;
    const y_percent = (signaturePlacement.value.y / container.scrollHeight) * 100;
    // 4. Prepara el 'payload' que espera nuestra acción de Pinia
    const payload = {
      agreementId: selectedAgreement.value.id,
      email: signatureEmail.value,
      phone: signatureRequestPhone,
      x: x_percent.toFixed(2),
      y: y_percent.toFixed(2),
      page: signaturePlacement.value.page,
    }

    // 5. Llama a la acción de Pinia que modificamos en el paso anterior
    const response = await agreementsStores.requestSignature(payload)
    
    // 6. Muestra el mensaje de éxito
    advisor.value = {
      type: response.data?.warning ? 'warning' : 'success',
      message: response.data.message || 'Signeringsförfrågan har skickats!',
      show: true,
    }

    // 7. Refresca los datos de la tabla para mostrar el nuevo estado de la firma
    await fetchData() 
    
  } catch (error) {
    // Maneja el error como antes
    advisor.value = {
      type: 'error',
      message: error.response?.data?.message || 'Ett fel uppstod när begäran skickades.',
      show: true,
    }
    console.error('Error sending signature request:', error.response)
  } finally {
    // Limpia todo y oculta el spinner
    isRequestOngoing.value = false
    signatureEmail.value = '' // Limpia el email para la próxima vez
    signaturePhone.value = ''
    setTimeout(() => {
      advisor.value = { show: false }
    }, 3000)
  }
}

const submitStaticSignatureRequest = async () => {
  // 1. Valida el formulario
  const { valid } = await refSignatureForm.value?.validate();
  if (!valid) return;

  // 2. Cierra modal y activa spinner
  isSignatureDialogVisible.value = false;
  isRequestOngoing.value = true;

  const signatureRequestPhone = canShowAgreementSmsAction.value
    ? signaturePhone.value.trim()
    : ''

  try {
    // 3. Prepara un payload más simple, sin coordenadas
    const payload = {
      agreementId: selectedAgreement.value.id,
      email: signatureEmail.value,
      phone: signatureRequestPhone,
    };

    // 4. Llama a una NUEVA acción en el store de Pinia
    const response = await agreementsStores.requestStaticSignature(payload);

    // 5. Muestra mensaje de éxito
    advisor.value = {
      type: response.data?.warning ? 'warning' : 'success',
      message: response.data.message || 'Signeringsförfrågan har skickats!',
      show: true,
    };
    await fetchData();

  } catch (error) {
    // Manejo de errores
    advisor.value = {
      type: 'error',
      message: error.response?.data?.message || 'Ett fel uppstod när begäran skickades.',
      show: true,
    };
  } finally {
    // Limpieza
    isRequestOngoing.value = false;
    signatureEmail.value = '';
    signaturePhone.value = '';
    setTimeout(() => {
      advisor.value = { show: false };
    }, 3000);
  }
};

const handleSignatureSubmit = async () => {
  if (isStaticSignatureFlow.value) {
    await submitStaticSignatureRequest();
  } else {
    // Asegúrate de que el nombre aquí coincida con cómo renombraste la función original
    await submitPlacementSignatureRequest(); 
  }
};

const handlePlacementModalClose = (value) => {
  if (!value) {
    if (placementPdfSource.value) {
      URL.revokeObjectURL(placementPdfSource.value);
    }
    placementPdfSource.value = null;
  }
}

const handleCloseModal = () => {
  isModalVisible.value = false
}

const addAgreements = () => {
  switch(agreement_type_id.value) {
    case 1: 
      router.push({ name : 'dashboard-admin-agreements-sales' })
    break
    case 2:
      router.push({ name : 'dashboard-admin-agreements-purchase' })
    break
    case 3:
      router.push({ name : 'dashboard-admin-agreements-mediation' })
    break   
    case 4:
      router.push({ name : 'dashboard-admin-agreements-business' })
    break 
  }
}

const updateStatus = (newStatus) => {
  // Si ya está seleccionado, desmarcarlo (poner null)
  if (status.value === newStatus) {
    newStatus = null;
  }

  agreementsStores.setStatus(newStatus);
  status.value = newStatus;
  filtreraMobile.value = false;
};

const onDateFilterUpdate = async (isFiltered) => {
  currentPage.value = 1
  isFilterDateVisible.value = false

  if (!isFiltered) {
    selectedAgreementIds.value = []

    await fetchData()
    return
  }

  await fetchData()

  // When a date filter is active, auto-select all filtered agreements across pages.
  allAgreementsSelected.value = true
}

const setSkapa = (newSkapa) => {
  // Si ya está seleccionado, desmarcarlo (poner null)
  if (agreement_type_id.value === newSkapa) {
    newSkapa = null;
  }

  agreement_type_id.value = newSkapa;
  skapaMobile.value = false;

  addAgreements();
};

const openLink = async function (agreementData) {
  await openOrDownloadFile(themeConfig.settings.urlStorage + agreementData.file)
}

const goToTracker = (agreementData) => {
  openTracker(agreementData)
}

const trackerEvents = computed(() => {
  if (!trackerAgreement.value) return []

  const items = []
  const token = trackerAgreement.value.token
  const history = Array.isArray(token?.histories)
    ? [...token.histories].sort((a, b) => {
      const createdAtDiff = new Date(a.created_at) - new Date(b.created_at)

      if (createdAtDiff !== 0) return createdAtDiff

      return Number(a.id ?? 0) - Number(b.id ?? 0)
    })
    : []

  const hasSignedEvent = history.some(event => event.event_type === 'signed')

  history.forEach((event, index) => {
    const eventConfig = getEventConfig(event.event_type, event)
    if (eventConfig) {
      items.push({
        key: `${event.id ?? event.created_at}-${event.event_type}-${index}`,
        eventType: event.event_type,
        title: eventConfig.title,
        meta: new Date(event.created_at).toLocaleString('en-GB', {
          year: 'numeric',
          month: '2-digit',
          day: '2-digit',
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
          hour12: false
        }),
        text: event.description || eventConfig.text,
        color: eventConfig.color,
        bgClass: eventConfig.bgClass,
        icon: eventConfig.icon,
        showFile: event.event_type === 'signed' || (event.event_type === 'created' && !hasSignedEvent),
        ipAddress: event.ip_address,
        userAgent: event.user_agent
      })
    }
  })
  
  // Assign sides strictly alternating
  return items.map((item, index) => ({
    ...item,
    side: index % 2 === 0 ? 'right' : 'left'
  }))
})

const getEventChannel = event => event?.metadata?.channel === 'sms' ? 'sms' : 'email'

const getEventRecipient = event => getEventChannel(event) === 'sms'
  ? event?.metadata?.phone || event?.metadata?.recipient_phone || 'mottagare'
  : event?.metadata?.email || event?.metadata?.recipient || 'mottagare'

const getEventConfig = (eventType, event) => {
  const isSms = getEventChannel(event) === 'sms'
  const isResend = Boolean(event?.metadata?.resend)
  const configs = {
    'created': {
      title: 'Avtal skapad',
      text: trackerAgreement.value?.title || 'Avtal',
      color: '#00EEB0',
      bgClass: 'status-info',
      icon: 'custom-star'
    },
    'sent': {
      title: isSms
        ? (isResend ? 'SMS skickat igen' : 'SMS skickat')
        : (isResend ? 'E-post skickad igen' : 'E-post skickad'),
      text: `Skickad till ${getEventRecipient(event)}`,
      color: '#1890FF',
      bgClass: 'status-success',
      icon: 'custom-forward'
    },
    'delivered': {
      title: isSms
        ? (isResend ? 'SMS levererat igen' : 'SMS levererat')
        : (isResend ? 'E-post levererad igen' : 'E-post levererad'),
      text: isSms
        ? 'SMS-meddelandet har levererats framgångsrikt'
        : 'E-postmeddelandet har levererats framgångsrikt',
      color: '#52C41A',
      bgClass: 'status-success',
      icon: 'custom-check-mark-2'
    },
    'delivery_issues': {
      title: isSms ? 'SMS-leveransproblem' : 'E-postleveransproblem',
      text: isSms
        ? 'Det uppstod problem med SMS-leveransen'
        : 'Det uppstod problem med e-postleveransen',
      color: '#FAAD14',
      bgClass: 'status-warning',
      icon: 'custom-risk'
    },
    'reviewed': {
      title: 'Avtal granskat',
      text: 'Kunden har öppnat och granskat avtalet',
      color: '#1890FF',
      bgClass: 'status-info',
      icon: 'custom-eye'
    },
    'signed': {
      title: 'Avtal signerat',
      text: 'Signeringen är slutförd',
      color: '#52C41A',
      bgClass: 'status-success',
      icon: 'custom-signature'
    },
    'failed': {
      title: 'Signeringen misslyckades',
      text: 'Ett fel inträffade under signeringsprocessen',
      color: '#FF4D4F',
      bgClass: 'status-error',
      icon: 'custom-close'
    },
    'cancelled': {
      title: 'Signering annullerad',
      text: 'Signeringslänken har återkallats och kan inte längre användas',
      color: '#FF4D4F',
      bgClass: 'status-error',
      icon: 'custom-signature-off'
    }
  }
  return configs[eventType] || null
}

const openTracker = async (agreement) => {
  await fetchData()
  trackerAgreement.value = agreement
  isTrackerDialogVisible.value = true

  try {
    const response = await agreementsStores.showAgreement(agreement.id)
    trackerAgreement.value = response
  } catch (e) {
    console.error('Failed to refresh agreement details', e)
  }
}

const openTrackerPreview = async () => {
  if (!trackerAgreement.value) return
  isTrackerPreviewVisible.value = true
  isRequestOngoing.value = true
  trackerPreviewError.value = ''
  try {
    const response = await agreementsStores.getAdminPreviewPdf(trackerAgreement.value.id)
    trackerPreviewPdfSource.value = URL.createObjectURL(response.data)
  } catch (e) {
    trackerPreviewError.value = 'Kunde inte ladda PDF-förhandsvisning.'
  } finally {
    isRequestOngoing.value = false
  }
}

watch(isTrackerPreviewVisible, val => {
  if (!val && trackerPreviewPdfSource.value) {
    URL.revokeObjectURL(trackerPreviewPdfSource.value)
    trackerPreviewPdfSource.value = null
  }
})

const truncateText = (text, length = 15) => {
  if (text && text.length > length) {
    return text.substring(0, length) + '...';
  }
  return text;
};

const resolveAgreementClient = (agreement) => {
  if (!agreement)
    return null

  return agreement.agreement_client?.client
    ?? agreement.agreement_client
    ?? agreement.vehicle_client?.client
    ?? agreement.agreement_client
    ?? agreement.vehicle_client
    ?? null
}

const getAgreementClientName = (agreement) => {
  return resolveAgreementClient(agreement)?.fullname ?? ''
}

const deletedAgreementClientLabel = '(Borttagen)'
const agreementClientMaxLength = 16

const getAgreementClientDisplayText = (agreement) => {
  const clientName = getAgreementClientName(agreement)

  return isAgreementClientDeleted(agreement)
    ? `${clientName} ${deletedAgreementClientLabel}`.trim()
    : clientName
}

const getAgreementClientTruncatedName = (agreement, maxLength = agreementClientMaxLength) => {
  const clientName = getAgreementClientName(agreement)

  if (!isAgreementClientDeleted(agreement))
    return truncateText(clientName, maxLength)

  const availableLength = maxLength - deletedAgreementClientLabel.length - 1

  if (clientName.length <= availableLength)
    return clientName

  if (availableLength <= 3)
    return '.'.repeat(Math.max(availableLength, 0))

  return `${clientName.substring(0, availableLength - 3)}...`
}

const isAgreementClientDeleted = (agreement) => {
  return !!(
    agreement?.agreement_client?.client_id
    && agreement?.agreement_client?.client?.deleted_at
  ) || !!(
    agreement?.vehicle_client?.client_id
    && agreement?.vehicle_client?.client?.deleted_at
  )
}

const deletedAgreementSupplierLabel = '(Borttagen)'
const agreementSupplierMaxLength = agreementClientMaxLength

const getAgreementSupplierName = (agreement) => {
  return `${agreement?.supplier?.user?.name ?? ''} ${agreement?.supplier?.user?.last_name ?? ''}`.trim()
}

const getAgreementSupplierDisplayText = (agreement) => {
  const supplierName = getAgreementSupplierName(agreement)

  return isAgreementSupplierDeleted(agreement)
    ? `${supplierName} ${deletedAgreementSupplierLabel}`.trim()
    : supplierName
}

const getAgreementSupplierTruncatedName = (agreement, maxLength = agreementSupplierMaxLength) => {
  const supplierName = getAgreementSupplierName(agreement)

  if (!isAgreementSupplierDeleted(agreement))
    return truncateText(supplierName, maxLength)

  const availableLength = maxLength - deletedAgreementSupplierLabel.length - 1

  if (supplierName.length <= availableLength)
    return supplierName

  if (availableLength <= 3)
    return '.'.repeat(Math.max(availableLength, 0))

  return `${supplierName.substring(0, availableLength - 3)}...`
}

const isAgreementSupplierDeleted = (agreement) => {
  return !!agreement?.supplier?.deleted_at || !!agreement?.supplier?.user?.deleted_at
}

const deletedAgreementCreatorLabel = '(Borttagen)'

const getAgreementCreatorName = (agreement) => {
  return `${agreement?.user?.name ?? ''} ${agreement?.user?.last_name ?? ''}`.trim()
}

const isAgreementCreatorDeleted = (agreement) => {
  return !!agreement?.user?.deleted_at
}

// Watch for route changes to open tracker automatically
watch(() => route.query.file_id, async (fileId) => {
  if (fileId && hasLoaded.value) {
    const agreementId = parseInt(fileId)
    let agreement = agreements.value.find(agr => agr.id === agreementId)
    
    if (!agreement) {
      // If not found in current page, try to fetch it directly
      try {
        agreement = await agreementsStores.showAgreement(agreementId)
      } catch (error) {
        console.error('Agreement not found:', error)
        advisor.value = {
          type: 'error',
          message: 'Avtalet kunde inte hittas.',
          show: true
        }
        setTimeout(() => {
          advisor.value.show = false
        }, 3000)
        return
      }
    }
    
    if (agreement) {
      await goToTracker(agreement)
    }
  }
}, { immediate: true })

// Watch hasLoaded to trigger file_id check after data is loaded
watch(hasLoaded, async (loaded) => {
  if (loaded && route.query.file_id) {
    const agreementId = parseInt(route.query.file_id)
    let agreement = agreements.value.find(agr => agr.id === agreementId)
    
    if (!agreement) {
      try {
        agreement = await agreementsStores.showAgreement(agreementId)
      } catch (error) {
        console.error('Agreement not found:', error)
        advisor.value = {
          type: 'error',
          message: 'Avtalet kunde inte hittas.',
          show: true
        }
        setTimeout(() => {
          advisor.value.show = false
        }, 3000)
        return
      }
    }
    
    if (agreement) {
      await goToTracker(agreement)
    }
  }
})

onMounted(() => {
  resizeSectionToRemainingViewport();
  window.addEventListener("resize", resizeSectionToRemainingViewport);
});

onBeforeUnmount(() => {
  window.removeEventListener("resize", resizeSectionToRemainingViewport);
  
  // Limpiar listeners de notificaciones
  notificationsStore.offNotificationReceived()
  
  // Limpiar el polling interval
  if (window._trackerPollingInterval) {
    clearInterval(window._trackerPollingInterval)
    window._trackerPollingInterval = null
  }
});
</script>

<template>
  <section class="page-section" ref="sectionEl">
    <LoadingOverlay :is-loading="isRequestOngoing" />

    <VSnackbar
      v-model="advisor.show"
      transition="scroll-y-reverse-transition"
      :location="snackbarLocation"
      :color="advisor.type"
      class="snackbar-alert snackbar-dashboard"
    >
      <span class="snackbar-message">{{ advisor.message }}</span>
    </VSnackbar>

    <Toaster />

    <VCard class="card-fill">
      <AlertsList />

      <VCardTitle
        class="d-flex gap-6 justify-space-between"
        :class="[
          windowWidth < 1024 ? 'flex-column' : 'flex-row',
          $vuetify.display.mdAndDown ? 'pa-6' : 'pa-4'
        ]"
      >
        <div class="d-flex align-center w-100 w-md-auto font-blauer">
          <h2>Avtal <span v-if="hasLoaded">({{ totalAgreements }})</span></h2>
        </div>

        <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-flex'"/>

        <div class="d-flex" :class="windowWidth < 1024 ? 'flex-column gap-2' : 'gap-4'">

          <VBtn
            v-if="hasSelectedAgreements"
            class="btn-blue w-auto"
            block
            :class="windowWidth < 1024 ? 'd-flex' : 'd-none'"
            @click="downloadSelectedZip">
            <VIcon icon="custom-download" size="24" />
            Ladda ner
          </VBtn>

          <VBtn
            v-if="hasSelectedAgreements"
            class="btn-blue w-auto"
            block
            :class="windowWidth < 1024 ? 'd-none' : 'd-flex'"
            @click="downloadSelectedZip">
            <VIcon icon="custom-download" size="24" />
            Ladda ner
          </VBtn>
          
          <div class="d-flex gap-4">
            <VBtn
              class="btn-light w-auto"
              block
              @click="downloadCSV">
              <VIcon icon="custom-export" size="24" />
              Exportera
            </VBtn>

            <VBtn
              v-if="$can('create','agreements') && $vuetify.display.mdAndDown"
              class="btn-gradient"
              block
              @click="skapaMobile = true"
            >
              <VIcon icon="custom-plus" size="24" />
              Skapa
            </VBtn>
          </div>
          
          <VMenu v-if="!$vuetify.display.mdAndDown">
            <template #activator="{ props }">
              <VBtn
                v-if="$can('create','agreements') && !$vuetify.display.mdAndDown"
                class="btn-gradient"
                block
                v-bind="props"
              >
                <VIcon icon="custom-plus" size="24" />
                Skapa
              </VBtn>
            </template>
            <VList>
              <VListItem @click="setSkapa(1)">
                <VListItemTitle>Försäljningsavtal</VListItemTitle>
              </VListItem>

              <VListItem @click="setSkapa(2)">
                <VListItemTitle>Inköpsavtal</VListItemTitle>
              </VListItem>

              <VListItem @click="setSkapa(3)">
                <VListItemTitle>Förmedlingsavtal</VListItemTitle>
              </VListItem>

              <VListItem @click="setSkapa(4)">
                <VListItemTitle>Prisförslag</VListItemTitle>
              </VListItem>
            </VList>
          </VMenu>

          <ExportDateMenu
            v-model="filterDateRange"
            v-model:menuVisible="isFilterDateVisible"
            @update:filtrera="onDateFilterUpdate"
            :show-activator="false"
            :is-mobile="windowWidth < 1024"
            :reset-on-open="false"
            activator="#agreements-download-button"
            button-text="Tillämpa"
            button-icon="custom-filter"
            picker-label="Filtrera efter datum"
            picker-placeholder="Välj datum"
            :show-clear="true"
          />
        </div>
      </VCardTitle>

      <VDivider :class="$vuetify.display.smAndDown ? 'm-0' : 'mt-2 mx-4'" />

      <VCardText
        class="d-flex align-center justify-space-between gap-1"
        :class="$vuetify.display.smAndDown ? 'pa-6' : 'pa-4'"
      >
        <!-- 👉 Search  -->
        <div class="search">
          <VTextField v-model="searchQuery" placeholder="Sök" clearable />
        </div>

        <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-block'" />

        <VBtn 
          id="agreements-download-button"
          class="btn-white-2 px-3"
          @click="isFilterDateVisible = true"
        >
          <VIcon icon="custom-calendar-2" size="24" />
          <span :class="windowWidth < 1024 ? 'd-none' : 'd-flex'">Datum</span>
        </VBtn>

        <VBtn 
          class="btn-white-2 px-3"
          :class="windowWidth < 1024 ? 'd-none' : 'd-flex'"
          @click="isFilterDialogVisible = true"
        >
          <VIcon icon="custom-filter" size="24" />
          <span :class="windowWidth < 1024 ? 'd-none' : 'd-flex'">Filtrera efter</span>
        </VBtn>

        <VBtn 
          class="btn-white-2 px-3"
          :class="windowWidth >= 1024 ? 'd-none' : 'd-flex'"
          @click="filtreraMobile = true"
        >
          <VIcon icon="custom-filter" size="24" />
        </VBtn>

        <VBtn
          class="btn-white-2"
          :class="windowWidth < 1024 ? 'd-none' : 'd-flex'"
          @click="isColumnsDialogVisible = true">
          <VIcon icon="custom-column" size="24" />
          <span>Kolumner</span>
        </VBtn>
        
        <div
          v-if="!$vuetify.display.smAndDown"
          class="d-flex align-center visa-select"
        >
          <span class="text-no-wrap pr-4">Visa</span>
          <VSelect
            v-model="rowPerPage"
            class="custom-select-hover"
            :items="[10, 20, 30, 50]"
          />
        </div>
      </VCardText>

      <VTable
        v-if="!$vuetify.display.smAndDown"
        v-show="agreements.length"
        class="px-4 pb-6 text-no-wrap"
      >
        <!-- 👉 table head -->
        <thead>
          <tr>
            <th scope="col" v-if="hasDateRangeFilter">
              <VCheckbox
                :model-value="allAgreementsSelected"
                @update:model-value="allAgreementsSelected = $event"
                density="compact"
                hide-details
              />
            </th>
            <th scope="col" v-if="isColVisible('agreement_id')">#ID</th>
            <th scope="col" class="text-center" v-if="isColVisible('reg_num')"> Reg. nr </th>
            <th scope="col" class="text-center" v-if="isColVisible('interchange_reg_num')"> Inbytesfordon Reg. nr </th>
            <th scope="col" class="text-center" v-if="isColVisible('installment')"> Kredit / Leasing </th>
            <th scope="col" class="text-center" v-if="isColVisible('type')"> Typ </th>
            <th scope="col" v-if="(role === 'SuperAdmin' || role === 'Administrator') && isColVisible('supplier')"> Leverantör </th>
            <th scope="col" v-if="isColVisible('customer')">Kund</th>
            <th scope="col" class="text-center" v-if="isColVisible('created')"> Skapad </th>
            <th scope="col" class="text-center" v-if="isColVisible('signature_status')"> 
              Signera status                            
              <VTooltip location="bottom" max-width="200"> 
                <template #activator="{ props }">
                  <span v-bind="props" class="cursor-pointer">
                    <VIcon icon="custom-circle-help" size="20" />
                  </span>
                </template>
                Klicka för att se hur signeringsprocessen fortskrider.
              </VTooltip>
            </th>
            <th scope="col" v-if="isColVisible('created_by')"> Skapad Av </th>
            <th scope="col"></th>
          </tr>
        </thead>
        <!-- 👉 table body -->
        <tbody>
          <tr 
            v-for="agreement in agreements"
            :key="agreement.id"
            style="height: 3rem;">
            <td style="min-width: 30px;" v-if="hasDateRangeFilter">
              <VCheckbox
                  :value="agreement.id"
                  v-model="selectedAgreementIds"
                  density="compact"
                  hide-details
              />
            </td>
            <td v-if="isColVisible('agreement_id')">
              {{ agreement.agreement_type_id === 4 ?
                agreement.offer.offer_id : 
                ( agreement.agreement_type_id === 3 ? 
                  agreement.commission.commission_id : 
                  agreement.agreement_id
                )                    
              }}
            </td>           
            <td class="text-center" v-if="isColVisible('reg_num')" @click="goToTracker(agreement)">
              <span class="font-weight-medium cursor-pointer text-aqua">
                {{ agreement.agreement_type_id === 4 ?
                  agreement.offer.reg_num : 
                  (agreement.agreement_type_id === 3 ? 
                    agreement.commission?.vehicle.reg_num   :
                    agreement.vehicle_client?.vehicle.reg_num 
                  )                    
                }} 
              </span> 
            </td>
            <td class="text-center" v-if="isColVisible('interchange_reg_num')"> {{ agreement.vehicle_interchange?.reg_num }} </td>
            <td class="text-center" v-if="isColVisible('installment')"> {{ formatNumber(agreement.installment_amount ?? 0) }} kr </td>
            <td class="text-center" v-if="isColVisible('type')"> {{ agreement.agreement_type.name  }}</td>
            <td class="text-wrap" v-if="(role === 'SuperAdmin' || role === 'Administrator') && isColVisible('supplier')">
              <VTooltip 
                v-if="agreement.supplier && getAgreementSupplierDisplayText(agreement).length > agreementSupplierMaxLength"
                location="bottom">
                <template #activator="{ props }">
                  <span v-bind="props" class="cursor-pointer d-inline-flex gap-1 align-center font-weight-medium text-neutral-3">
                    <span>{{ getAgreementSupplierTruncatedName(agreement) }}</span>
                    <span v-if="isAgreementSupplierDeleted(agreement)" class="text-neutral-25">
                      {{ deletedAgreementSupplierLabel }}
                    </span>
                  </span>
                </template>
                <span class="d-inline-flex gap-1 align-center font-weight-medium text-neutral-3">
                  <span>{{ getAgreementSupplierName(agreement) }}</span>
                  <span v-if="isAgreementSupplierDeleted(agreement)" class="text-neutral-25">
                    {{ deletedAgreementSupplierLabel }}
                  </span>
                </span>
              </VTooltip>
              <span v-else-if="agreement.supplier" class="d-inline-flex gap-1 align-center font-weight-medium text-neutral-3">
                <span>{{ getAgreementSupplierName(agreement) }}</span>
                <span v-if="isAgreementSupplierDeleted(agreement)" class="text-neutral-25">
                  {{ deletedAgreementSupplierLabel }}
                </span>
              </span>
            </td>      
            <td v-if="isColVisible('customer')">
              <VTooltip 
                v-if="getAgreementClientDisplayText(agreement).length > agreementClientMaxLength"
                location="bottom">
                <template #activator="{ props }">
                  <span v-bind="props" class="cursor-pointer d-flex gap-1 align-center font-weight-medium text-neutral-3">
                    <span>{{ getAgreementClientTruncatedName(agreement) }}</span>
                    <span v-if="isAgreementClientDeleted(agreement)" class="text-neutral-25">
                      {{ deletedAgreementClientLabel }}
                    </span>
                  </span>
                </template>
                <span class="d-flex gap-1 align-center font-weight-medium text-neutral-3">
                    {{ getAgreementClientName(agreement) }}
                    <span v-if="isAgreementClientDeleted(agreement)" class="text-neutral-25">
                      {{ deletedAgreementClientLabel }}
                    </span>
                </span>
              </VTooltip>
              <span class="text-disabled"v-else>
                <span class="d-flex gap-1 align-center font-weight-medium text-neutral-3">
                    {{ getAgreementClientName(agreement) }}
                    <span v-if="isAgreementClientDeleted(agreement)" class="text-neutral-25">
                      {{ deletedAgreementClientLabel }}
                    </span>
                </span>
              </span>
            </td>   
            <td class="text-center" v-if="isColVisible('created')">  
              {{ new Date(agreement.created_at).toLocaleString('sv-SE', { 
                  year: 'numeric', 
                  month: '2-digit', 
                  day: '2-digit', 
                  hour: '2-digit', 
                  minute: '2-digit',
                  hour12: false
              }) }}
            </td>           
            <!-- 👉 Status -->
            <td class="text-center text-wrap d-flex justify-center align-center" v-if="isColVisible('signature_status')">
              <div
                v-if="agreement.token"
                class="status-chip"
                :class="`status-chip-${resolveStatus(agreement.token?.signature_status)?.class}`"
              >
                <VIcon size="16" :icon="resolveStatus(agreement.token?.signature_status)?.icon" class="action-icon" />
                {{ resolveStatus(agreement.token?.signature_status)?.name }}
              </div>

              <div
                v-else
                class="status-chip"
                :class="`status-chip-${resolveStatus('pending')?.class}`"
              >
                <VIcon size="16" :icon="resolveStatus('pending')?.icon" class="action-icon" />
                 {{ resolveStatus('pending')?.name }}
              </div>
            </td>
            <td style="width: 1%; white-space: nowrap" v-if="isColVisible('created_by')">
              <div class="d-flex align-center gap-x-1">
                <VAvatar
                  variant="outlined"
                  size="38"
                >
                  <VImg
                    v-if="agreement.user.avatar"
                    style="border-radius: 50%"
                    :src="themeConfig.settings.urlStorage + agreement.user.avatar"
                  />
                  <PresetAvatarImage
                    v-else
                    :avatar-id="agreement.user?.user_detail?.avatar_id"
                  />
                </VAvatar>
                <div class="d-flex flex-column">
                  <span class="font-weight-medium">
                    {{ getAgreementCreatorName(agreement) }}
                  </span>
                  <span class="text-sm text-disabled">
                    <VTooltip 
                      v-if="agreement.user.email && agreement.user.email.length > 20"
                      location="bottom">
                      <template #activator="{ props }">
                        <span v-bind="props" class="cursor-pointer">
                          {{ truncateText(agreement.user.email, 20) }}
                        </span>
                      </template>
                      <span>{{ agreement.user.email }}</span>
                    </VTooltip>
                    <span class="text-sm text-disabled"v-else>{{ agreement.user.email }}</span>
                  </span>
                </div>
              </div>
            </td> 
            <!-- 👉 Actions -->
            <td class="text-center" style="width: 3rem;">      
              <VMenu>
                <template #activator="{ props }">
                  <VBtn v-bind="props" icon variant="text" class="btn-white" :disabled="isAgreementSmsActionVisibilityLoading">
                    <VIcon icon="custom-dots-vertical" size="22" />
                  </VBtn>
                </template>
                <VList>
                  <VListItem
                    v-if="$can('view','agreements')"
                    @click="goToTracker(agreement)">
                    <template #prepend>
                      <VIcon icon="custom-eye" size="24" class="mr-2" />
                    </template>
                    <VListItemTitle>Spårare</VListItemTitle>
                  </VListItem>
                  <VListItem
                    v-if="agreement.payout_id && $can('view', 'payouts')"
                    :to="payoutDetailRoute(agreement.payout_id)"
                  >
                    <template #prepend>
                      <VIcon icon="custom-swish" size="24" class="mr-2" />
                    </template>
                    <VListItemTitle>Visa Swish</VListItemTitle>
                  </VListItem>
                  <VListItem 
                    v-if="$can('edit','agreements') && (agreement.token?.signature_status === 'created' || agreement.token?.signature_status === 'cancelled')"
                    @click="openStaticSignatureDialog(agreement)">
                    <template #prepend>
                      <VIcon icon="custom-signature" class="mr-2" />
                    </template>
                    <VListItemTitle>Skicka för e-signering</VListItemTitle>
                  </VListItem>
                  <VListItem 
                    v-if="$can('edit','agreements') && (agreement.token?.signature_status === 'delivered' || agreement.token?.signature_status ==='delivery_issues' || agreement.token?.signature_status === 'reviewed')"
                    @click="openCancelSignatureDialog(agreement)"
                   >
                    <template #prepend>
                      <VIcon icon="custom-signature-off" class="mr-2" />
                    </template>
                    <VListItemTitle>Återkalla signering</VListItemTitle>
                  </VListItem>
                  <VListItem 
                    v-if="$can('edit','agreements') && (agreement.token?.signature_status === 'delivered' || agreement.token?.signature_status ==='delivery_issues' || agreement.token?.signature_status === 'reviewed')"
                    @click="openResendSignature(agreement)"
                   >
                    <template #prepend>
                      <VIcon icon="custom-forward" class="mr-2" />
                    </template>
                    <VListItemTitle>Skicka om</VListItemTitle>
                  </VListItem>
                  <VListItem
                     v-if="$can('view', 'agreements')"
                     @click="openLink(agreement)">
                    <template #prepend>
                      <VIcon icon="custom-pdf" class="mr-2" />
                    </template>
                    <VListItemTitle>Visa som PDF</VListItemTitle>
                  </VListItem>
                  <VListItem v-if="$can('view','agreements') && agreement.token?.signature_status === 'signed'"
                    @click="send(agreement)">
                    <template #prepend>
                      <VIcon icon="custom-send" class="mr-2" />
                    </template>
                    <VListItemTitle>Sänd PDF</VListItemTitle>
                  </VListItem>
                  <VListItem v-if="$can('view','agreements')" @click="download(agreement)">
                    <template #prepend>
                      <VIcon icon="custom-download" class="mr-2"/>
                    </template>
                    <VListItemTitle>Ladda ner</VListItemTitle>
                  </VListItem>
                  <VListItem 
                    v-if="$can('edit','agreements') && (agreement.token?.signature_status === 'created' || agreement.token?.signature_status === 'cancelled')"
                    @click="editAgreement(agreement)">
                    <template #prepend>
                      <VIcon icon="custom-pencil" size="24" />
                    </template>
                    <VListItemTitle>Redigera</VListItemTitle>
                  </VListItem>
                  <VListItem v-if="$can('delete','agreements')" @click="showDeleteDialog(agreement)">
                    <template #prepend>
                      <VIcon icon="custom-waste" size="24" class="mr-2" />
                    </template>
                    <VListItemTitle>Ta bort</VListItemTitle>
                  </VListItem>
                </VList>
              </VMenu>
            </td>
          </tr> 
        </tbody>
      </VTable>

      <div
        v-if="!isRequestOngoing && !agreements.length"
        class="empty-state"
        :class="$vuetify.display.smAndDown ? 'px-6 py-0' : 'pa-4'"
      >
        <VIcon
          :size="$vuetify.display.smAndDown ? 80 : 120"
          icon="custom-f-agreement"
        />
        <div class="empty-state-content">
          <div class="empty-state-title">Du har inga sparade avtal</div>
          <div class="empty-state-text">
            Här kommer alla dina köpeavtal och servicedokument att listas. Skapa ditt första avtal för att enkelt hantera och spåra dina överenskommelser.
          </div>
        </div>
        <VBtn
          class="btn-ghost"
          v-if="$can('create', 'agreements') && !$vuetify.display.mdAndDown"
          @click="isModalVisible = true"
        >
          Skapa nytt avtal
          <VIcon icon="custom-arrow-right" size="24" />
        </VBtn>

        <VBtn
          class="btn-ghost"
          v-if="$vuetify.display.mdAndDown && $can('create', 'agreements')"
          @click="skapaMobile = true"
        >
          Skapa nytt avtal
          <VIcon icon="custom-arrow-right" size="24" />
        </VBtn>        
      </div>

      <div v-if="agreements.length && $vuetify.display.smAndDown" class="pb-2 px-6">
        <div v-for="agreement in agreements" :key="agreement.id" class="mobile-card-wrapper mb-4">
          <div class="card-header-type">
            {{ agreement.agreement_type.name }}
          </div>
          <VExpansionPanels class="custom-expansion-panels expansion-panels">
            <VExpansionPanel elevation="0">
              <VExpansionPanelTitle
                collapse-icon="custom-chevron-right"
                expand-icon="custom-chevron-down"
                style="height: 56px !important;"
              >
                <span class="order-id" @click.stop>
                  <VCheckbox
                    v-if="hasDateRangeFilter"
                    :value="agreement.id"
                    v-model="selectedAgreementIds"
                    density="compact"
                    hide-details
                  />

                  {{ agreement.agreement_type_id === 4 ?
                    agreement.offer.offer_id : 
                    ( agreement.agreement_type_id === 3 ? 
                      agreement.commission.commission_id : 
                      agreement.agreement_id
                    )                    
                  }}
                </span>
                <div class="order-title-box">
                  <span class="text-aqua">
                     Reg. nr. {{ agreement.agreement_type_id === 4 ?
                        agreement.offer.reg_num : 
                        (agreement.agreement_type_id === 3 ? 
                          agreement.commission?.vehicle.reg_num   :
                          agreement.vehicle_client?.vehicle.reg_num 
                        )                    
                    }}
                  </span>
                </div>
              </VExpansionPanelTitle>
              <VExpansionPanelText>
                <div class="mb-6">
                  <div class="expansion-panel-item-label">Skapad av</div>
                  <div class="expansion-panel-item-value d-inline-flex gap-1 align-center flex-wrap">
                    <span>{{ getAgreementCreatorName(agreement) }}</span>
                    <span v-if="isAgreementCreatorDeleted(agreement)" class="text-neutral-25 font-12">
                      {{ deletedAgreementCreatorLabel }}
                    </span>
                  </div>
                </div>
                
                <div class="mb-6">
                  <div class="expansion-panel-item-label">Status:</div>
                  <div class="expansion-panel-item-value">
                    <div
                      v-if="agreement.token"
                      class="status-chip"
                      :class="`status-chip-${resolveStatus(agreement.token?.signature_status)?.class}`"
                    >
                      <VIcon size="16" :icon="resolveStatus(agreement.token?.signature_status)?.icon" class="action-icon" />
                      {{ resolveStatus(agreement.token?.signature_status)?.name }}
                    </div>

                    <div
                      v-else
                      class="status-chip"
                      :class="`status-chip-${resolveStatus('pending')?.class}`"
                    >
                      <VIcon size="16" :icon="resolveStatus('pending')?.icon" class="action-icon" />
                    {{ resolveStatus('pending')?.name }}
                    </div>
                  </div>
                </div>
                
                <div class="d-flex gap-4">
                  <VBtn class="btn-light flex-1" @click="goToTracker(agreement)"
                  >
                    <VIcon icon="custom-eye" size="24" />
                    Se detaljer
                  </VBtn>
                  
                  <VBtn class="btn-light" icon :disabled="isAgreementSmsActionVisibilityLoading" @click="selectedAgreementForAction = agreement; isMobileActionDialogVisible = true">
                    <VIcon icon="custom-dots-vertical" size="24" />
                  </VBtn>
                </div>
              </VExpansionPanelText>
            </VExpansionPanel>
          </VExpansionPanels>
        </div>
      </div>

      <VCardText
        v-if="agreements.length"
        :class="windowWidth < 1024 ? 'd-block' : 'd-flex'"
        class="align-center flex-wrap gap-4 pt-0 px-6"
      >
        <span class="text-pagination-results">
          {{ paginationData }}
        </span>

        <VSpacer class="d-none d-md-block"/>
        
        <VPagination
          v-model="currentPage"
          size="small"
          :total-visible="4"
          :length="totalPages"
          next-icon="custom-chevron-right"
          prev-icon="custom-chevron-left"
        />
      </VCardText>
    </VCard>

    <!-- Dialogs (Keep existing dialogs but check classes) -->
    <!-- Confirm Delete -->
    <VDialog
      v-model="isConfirmDeleteDialogVisible"
      persistent
      class="action-dialog" >
      
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isConfirmDeleteDialogVisible = !isConfirmDeleteDialogVisible"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <VCard>
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-filled-waste" class="action-icon" />
          <div class="dialog-title">
            Flytta avtal till papperskorgen?
          </div>
        </VCardText>
        <VCardText class="dialog-text">
          Du är på väg att flytta avtalet för fordonet
          <strong>
            {{ selectedAgreement.agreement_type_id === 4 ?
                selectedAgreement.offer.reg_num : 
                (selectedAgreement.agreement_type_id === 3 ? 
                  selectedAgreement.commission?.vehicle.reg_num   :
                  selectedAgreement.vehicle_client?.vehicle.reg_num 
                )                    
            }}
          </strong> till papperskorgen. 
          Händelsen loggas och objektet kan återställas vid behov.
        </VCardText>

        <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
          <VBtn
            class="btn-light"
            @click="isConfirmDeleteDialogVisible = false">
              Avbryt
          </VBtn>
          <VBtn class="btn-gradient" @click="removeAgreement">
              Ja, flytta till papperskorgen
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <VDialog
      v-model="isConfirmCancelSignatureDialogVisible"
      persistent
      class="action-dialog" >
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isConfirmCancelSignatureDialogVisible = false"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <VCard>
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-signature-off" class="action-icon" />
          <div class="dialog-title">
            Återkalla signering
          </div>
        </VCardText>
        <VCardText class="dialog-text">
          Är du säker på att du vill annullera signeringsförfrågan för fordonet
          <strong>
            #{{ selectedAgreement.agreement_type_id === 4 ?
                selectedAgreement.offer.reg_num : 
                (selectedAgreement.agreement_type_id === 3 ? 
                  selectedAgreement.commission?.vehicle.reg_num :
                  selectedAgreement.vehicle_client?.vehicle.reg_num 
                )                    
            }}
          </strong>?
        </VCardText>

        <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
          <VBtn
            class="btn-light"
            @click="isConfirmCancelSignatureDialogVisible = false">
              Avbryt
          </VBtn>
          <VBtn class="btn-gradient" @click="revokeSignature">
              Acceptera
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- Signature Dialog -->
    <VDialog
      v-model="isSignatureDialogVisible"
      persistent
      class="action-dialog"
    >
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isSignatureDialogVisible = !isSignatureDialogVisible"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <VForm
          ref="refSignatureForm"
          @submit.prevent="handleSignatureSubmit"
        >
        <VCard flat class="card-form">
          <VCardText class="dialog-title-box">
            <VIcon size="32" icon="custom-signature" class="action-icon" />
            <div class="dialog-title">
              Skicka signeringsförfrågan
            </div>
          </VCardText>     
          <VCardText class="dialog-text">
            Ange den e-postadress till vilken du vill att länken för att underteckna fordonsavtalet, 
            Reg.nr
            <strong>
              {{ selectedAgreement.agreement_type_id === 4 ?
                selectedAgreement.offer.reg_num : 
                (selectedAgreement.agreement_type_id === 3 ? 
                  selectedAgreement.commission?.vehicle.reg_num   :
                  selectedAgreement.vehicle_client?.vehicle.reg_num 
                )                    
              }}
            </strong>
            ska skickas.
          </VCardText>
          <VCardText class="dialog-text pt-2">
            <VLabel class="mb-1 text-body-2 text-high-emphasis" text="E-postadress*" />
            <VTextField
              v-model="signatureEmail"
              placeholder="kund@exempel.com"
              :rules="[requiredValidator, emailValidator]"
            />
          </VCardText>
          <VCardText class="dialog-text pt-2" v-if="canShowAgreementSmsAction">
            <VLabel class="mb-1 text-body-2 text-high-emphasis me-1" text="Telefon" />
            <VTooltip location="bottom" max-width="200">
              <template #activator="{ props }">
                <span v-bind="props" class="cursor-pointer">
                  <VIcon icon="custom-circle-help" size="24" />
                </span>
              </template>
              Ange telefonnumret med landskod, till exempel +46701234567.
            </VTooltip>
            <VTextField
              v-model="signaturePhone"
              placeholder="+46701234567"
              :rules="[phoneValidator]"
            />
          </VCardText>
          <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
            <VBtn
              class="btn-light"
              @click="isSignatureDialogVisible = false">
                Avbryt
            </VBtn>
            <VBtn class="btn-gradient" type="submit">
                Skicka
            </VBtn>
          </VCardText>
        </VCard>
      </VForm>
    </VDialog>

    <!-- Modal Select type Contract -->
    <VDialog
      v-model="isModalVisible"
      persistent
      class="action-dialog"
    >
      <VBtn
        icon
        class="btn-white close-btn"
        @click="handleCloseModal"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>
    
      <VForm
        @submit.prevent="addAgreements"
      >
        <VCard flat class="card-form">
          <VCardText class="dialog-title-box">
              <VIcon size="32" icon="custom-contract" class="action-icon" />
              <div class="dialog-title">Skapa</div>
          </VCardText>
          <VCardText class="dialog-text">
            <VRow>
              <VCol cols="12">
                <AppAutocomplete
                  :menu-props="{ maxHeight: '300px' }"
                  v-model="agreement_type_id"
                  :items="agreementTypes"
                  item-title="name"      
                  item-value="id"
                  label="Välj typ"
                  placeholder="Välj typ"
                  :rules="[requiredValidator]"
                  clearable
                />
              </VCol>
            </VRow>
          </VCardText>

          <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
            <VBtn
              class="btn-light"
              @click="handleCloseModal"
            >
              Avbryt
            </VBtn>
            <VBtn class="btn-gradient" type="submit" >
              Bekräfta
            </VBtn>
          </VCardText>
        </VCard>
      </VForm>
    </VDialog>

    <!-- Confirm send -->
    <VDialog
      v-model="isConfirmSendMailVisible"
      persistent
      class="action-dialog" >
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isConfirmSendMailVisible = !isConfirmSendMailVisible"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>
      <VCard>
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-paper-plane" class="action-icon" />
          <div class="dialog-title">Skicka avtal via e-post</div>
        </VCardText>
        <VCardText class="dialog-text">
          Är du säker på att du vill skicka avtal till följande e-postadresser?
        </VCardText>
        <VCardText class="d-flex flex-column gap-2">
          <VCheckbox
            v-model="emailDefault"
            :label="selectedAgreement.agreement_client?.email"
            class="ml-2"
          />
          <VLabel class="text-body-2 text-high-emphasis" text="Ange e-postadresser för att skicka avtal" />
          <VCombobox
            v-model="selectedTags"
            :items="existingTags"
            multiple
            chips
            deletable-chips
            clearable
            @blur="addTag"
            @keydown.enter.prevent="addTag"
            @input="isValid = false"
          /> 
          <span 
            class="text-xs text-error" 
            v-if="isValid">
            E-postadressen måste vara en giltig e-postadress
          </span>
        </VCardText>

        <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions pt-0">
          <VBtn
            class="btn-light"
            @click="isConfirmSendMailVisible = false">
              Avbryt
          </VBtn>
          <VBtn class="btn-gradient" @click="sendMails">
              Skicka
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <VDialog
      v-model="isConfirmResendSignatureVisible"
      persistent
      class="action-dialog" >
      <VBtn
        icon
        class="btn-white close-btn"
        @click="closeResendSignatureDialog"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>
      <VForm
        ref="refResendSignatureForm"
        @submit.prevent="submitResendSignature"
      >
        <VCard flat class="card-form">
          <VCardText class="dialog-title-box">
            <VIcon size="30" icon="custom-forward" class="action-icon" />
            <div class="dialog-title">Skicka om signeringsförfrågan</div>
          </VCardText>
          <VCardText class="dialog-text">
            Ange den e-postadress till vilken du vill att länken för att skicka om avtalet ska skickas.
          </VCardText>
          <VCardText class="dialog-text pt-2">
            <VLabel class="mb-1 text-body-2 text-high-emphasis" text="E-postadress*" />
            <VTextField
              v-model="resendSignatureEmail"
              placeholder="kund@exempel.com"
              :rules="[requiredValidator, emailValidator]"
            />
          </VCardText>
          <VCardText class="dialog-text pt-2" v-if="canShowAgreementSmsAction">
            <VLabel class="mb-1 text-body-2 text-high-emphasis me-1" text="Telefon" />
            <VTooltip location="bottom" max-width="200">
              <template #activator="{ props }">
                <span v-bind="props" class="cursor-pointer">
                  <VIcon icon="custom-circle-help" size="24" />
                </span>
              </template>
              Ange telefonnumret med landskod, till exempel +46701234567.
            </VTooltip>
            <VTextField
              v-model="resendSignaturePhone"
              placeholder="+46701234567"
              :rules="[phoneValidator]"
            />
          </VCardText>

          <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
            <VBtn
              class="btn-light"
              @click="closeResendSignatureDialog">
                Avbryt
            </VBtn>
            <VBtn class="btn-gradient" type="submit">
                Skicka
            </VBtn>
          </VCardText>
        </VCard>
      </VForm>
    </VDialog>

    <!-- Placement Modal (Keep as is mostly, but check if it needs styling) -->
    <VDialog
      v-model="isPlacementModalVisible"
      fullscreen
      :scrim="false"
      transition="dialog-bottom-transition"
      @update:modelValue="handlePlacementModalClose"
    >
      <VCard>
        <VToolbar
          dark
          color="primary"
        >
          <VBtn
            icon
            dark
            @click="isPlacementModalVisible = false"
          >
            <VIcon>mdi-close</VIcon>
          </VBtn>
          <VToolbarTitle>Placera signatur för Avtal #{{ selectedAgreement.agreement_id }}</VToolbarTitle>
          <VSpacer />
          <VToolbarItems>
            <VBtn
              variant="text"
              :disabled="!signaturePlacement.visible"
              @click="openSignatureDialog(selectedAgreement)"
            >
              Bekräfta och skicka
            </VBtn>
          </VToolbarItems>
        </VToolbar>
        
        <VCardText class="pa-0 d-flex justify-center align-center" style="background-color: #525659;">
          <VProgressCircular
            v-if="isLoadingPlacementPdf"
            indeterminate
            color="white"
          />
          <div 
            v-show="!isLoadingPlacementPdf"
            ref="pdfPlacementContainer" 
            class="pdf-container-admin" 
            @click="handleAdminPdfClick"
          >
            <PdfLoadState
              v-if="placementPdfSource"
              :loading="isPlacementPdfDataLoading"
              :error="placementPdfError"
              :url="placementPdfSource"
              @retry="reloadPlacementPdf"
            />
            <vue-pdf-embed
              v-if="placementPdfData && !placementPdfError"
              :source="placementPdfData"
              @loading-failed="handlePlacementPdfError"
              @rendering-failed="handlePlacementPdfError"
            />

            <div 
              v-if="signaturePlacement.visible"
              class="signature-placeholder-admin"
              :style="{ left: signaturePlacement.x + 'px', top: signaturePlacement.y + 'px' }"
            >
              <span class="signature-placeholder-content">
                <VIcon icon="mdi-draw" />
                <span>Signera här</span>
              </span>
              
            </div>
          </div>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- 👉 Columns -->
    <VDialog
      v-model="isColumnsDialogVisible"
      persistent
      class="action-dialog"
    >
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isColumnsDialogVisible = false"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>
      <VCard>
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-column" class="action-icon" />
          <div class="dialog-title">
            Välj kolumner
          </div>
        </VCardText>
        <VCardText class="pt-0">
          <VRow>
            <VCol cols="12">
              <div class="d-flex gap-2 flex-wrap">
                <VBtn class="btn-gradient" size="small" @click="selectAllColumns">Alla</VBtn>
                <VBtn class="btn-blue" size="small" @click="selectDefaultColumns">Standard (8)</VBtn>
                <VBtn class="btn-light" size="small" @click="clearColumns">Rensa</VBtn>
              </div>
            </VCol>
            <VCol cols="12">
              <VCheckbox
                v-for="opt in availableColumnOptions"
                :key="opt.id"
                :label="opt.label"
                :value="opt.id"
                v-model="visibleColumns"
                density="comfortable"
                hide-details
              />
            </VCol>
          </VRow>
        </VCardText>
        <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions pt-0">
          <VBtn class="btn-light" @click="isColumnsDialogVisible = false">Stäng</VBtn>
        </VCardText>
      </VCard>
    </VDialog>
  
    <!-- 👉 Mobile Skapa Dialog -->
    <VDialog
      v-model="skapaMobile"
      transition="dialog-bottom-transition"
      content-class="dialog-bottom-full-width"
    >
      <VCard>
        <VList>
          <VListItem @click="setSkapa(1)">
            <VListItemTitle>Försäljningsavtal</VListItemTitle>
          </VListItem>

          <VListItem @click="setSkapa(2)">
            <VListItemTitle>Inköpsavtal</VListItemTitle>
          </VListItem>

          <VListItem @click="setSkapa(3)">
            <VListItemTitle>Förmedlingsavtal</VListItemTitle>
          </VListItem>

          <VListItem @click="setSkapa(4)">
            <VListItemTitle>Prisförslag</VListItemTitle>
          </VListItem>
        </VList>
      </VCard>
    </VDialog>

    <!-- 👉 Mobile Filter Dialog -->
    <VDialog
      v-model="filtreraMobile"
      transition="dialog-bottom-transition"
      content-class="dialog-bottom-full-width"
    >
      <VCard class="card-form">
        <VList>
          <VListItem class="form py-0" v-if="role === 'SuperAdmin' || role === 'Administrator'">
            <AppAutocomplete
              :menu-props="{ maxHeight: '300px' }"
              prepend-icon="custom-profile"
              v-model="supplier_id"
              placeholder="Leverantörer"
              :items="suppliers"
              :item-title="item => item.full_name"
              :item-value="item => item.id"
              autocomplete="off"
              clearable
              clear-icon="tabler-x"
              class="selector-user selector-truncate"
            />
          </VListItem>
          <VListItem class="form">
            <VLabel class="mb-1 text-body-2 text-high-emphasis" text="Status" />            
            <AppAutocomplete
              :menu-props="{ maxHeight: '300px' }"
              v-model="status"
              :items="states"
              :item-title="item => item.name"
              :item-value="item => item.id"
              autocomplete="off"
              clearable
              clear-icon="tabler-x"/>
          </VListItem>           
          <VListItem class="form pt-6">
            <VLabel class="mb-1 text-body-2 text-high-emphasis" text="Typ" />
            <AppAutocomplete
              :menu-props="{ maxHeight: '300px' }"
              v-model="agreement_type_id_select"
              :items="agreementTypes"
              :item-title="item => item.name"
              :item-value="item => item.id"
              autocomplete="off"
              clearable
              clear-icon="tabler-x"/>
          </VListItem>
          <VListItem class="form mt-5">
            <VBtn class="btn-gradient w-100" @click="filtreraMobile = false">
                Visa resultat
            </VBtn>
          </VListItem>
        </VList>
      </VCard>
    </VDialog>

    <!-- 👉 Filter Dialog -->
    <VDialog
      v-model="isFilterDialogVisible"
      persistent
      class="action-dialog"
    >
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isFilterDialogVisible = false"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <VCard flat class="card-form">
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-filter" class="action-icon" />
          <div class="dialog-title">
            Filtrera
          </div>
        </VCardText>
        
        <VCardText class="pt-0">
          <VRow class="pt-3">
            <VCol 
              cols="12" md="12" 
              v-if="role === 'SuperAdmin' || role === 'Administrator'"
              class="pb-0">
                <AppAutocomplete
                  :menu-props="{ maxHeight: '300px' }"
                  prepend-icon="custom-profile"
                  v-model="supplier_id"
                  placeholder="Leverantörer"
                  :items="suppliers"
                  :item-title="item => item.full_name"
                  :item-value="item => item.id"
                  autocomplete="off"
                  clearable
                  clear-icon="tabler-x"
                  class="selector-user selector-truncate"
                />
            </VCol>
            <VCol cols="12" md="12" class="pb-0">
              <VLabel class="mb-1 text-body-2 text-high-emphasis" text="Status" />
              <AppAutocomplete
                :menu-props="{ maxHeight: '300px' }"
                v-model="status"
                :items="states"
                :item-title="item => item.name"
                :item-value="item => item.id"
                autocomplete="off"
                clearable
                clear-icon="tabler-x"/>
            </VCol>
            <VCol cols="12" md="12" class="pb-0">
              <VLabel class="mb-1 text-body-2 text-high-emphasis" text="Typ" />
              <AppAutocomplete
                :menu-props="{ maxHeight: '300px' }"
                v-model="agreement_type_id_select"
                :items="agreementTypes"
                :item-title="item => item.name"
                :item-value="item => item.id"
                autocomplete="off"
                clearable
                clear-icon="tabler-x"/>
            </VCol>
          </VRow>
        </VCardText>

        <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions pt-2">
          <VBtn
            class="btn-light"
            @click="fetchData(true); isFilterDialogVisible = false">
              Rensa filter
          </VBtn>
          <VBtn class="btn-gradient" @click="isFilterDialogVisible = false">
              Visa resultat
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- 👉 Mobile Action Dialog -->
    <VDialog
      v-model="isMobileActionDialogVisible"
      transition="dialog-bottom-transition"
      content-class="dialog-bottom-full-width"
    >
      <VCard>
        <VList>
          <VListItem
            v-if="selectedAgreementForAction.payout_id && $can('view', 'payouts')"
            :to="payoutDetailRoute(selectedAgreementForAction.payout_id)"
            @click="isMobileActionDialogVisible = false"
          >
            <template #prepend>
              <VIcon icon="custom-swish" size="24" class="mr-2" />
            </template>
            <VListItemTitle>Visa Swish</VListItemTitle>
          </VListItem>
          <VListItem 
            v-if="$can('edit','agreements') && (selectedAgreementForAction.token?.signature_status === 'created' || selectedAgreementForAction.token?.signature_status === 'cancelled')" 
            @click="openStaticSignatureDialog(selectedAgreementForAction); isMobileActionDialogVisible = false;">
            <template #prepend>
              <VIcon icon="custom-signature" class="mr-2" />
            </template>
            <VListItemTitle>Skicka för e-signering</VListItemTitle>
          </VListItem>
          <VListItem 
            v-if="$can('edit','agreements') && (selectedAgreementForAction.token?.signature_status === 'delivered' || selectedAgreementForAction.token?.signature_status === 'delivery_issues' || selectedAgreementForAction.token?.signature_status === 'reviewed')" 
            @click="openCancelSignatureDialog(selectedAgreementForAction); isMobileActionDialogVisible = false;">
            <template #prepend>
              <VIcon icon="custom-signature-off" class="mr-2" />
            </template>
            <VListItemTitle>Återkalla signering</VListItemTitle>
          </VListItem>
          <VListItem 
            v-if="$can('edit','agreements') && (selectedAgreementForAction.token?.signature_status === 'delivered' || selectedAgreementForAction.token?.signature_status === 'delivery_issues' || selectedAgreementForAction.token?.signature_status === 'reviewed')" 
            @click="openResendSignature(selectedAgreementForAction); isMobileActionDialogVisible = false;">
            <template #prepend>
              <VIcon icon="custom-forward" class="mr-2" />
            </template>
            <VListItemTitle>Skicka om</VListItemTitle>
          </VListItem>
          <VListItem
              v-if="$can('view', 'agreements')"
              @click="openLink(selectedAgreementForAction); isMobileActionDialogVisible = false;">
            <template #prepend>
              <VIcon icon="custom-pdf" class="mr-2" />
            </template>
            <VListItemTitle>Visa som PDF</VListItemTitle>
          </VListItem>
          <VListItem v-if="$can('view','agreements') && selectedAgreementForAction.token?.signature_status === 'signed'"
            @click="send(selectedAgreementForAction); isMobileActionDialogVisible = false;">
            <template #prepend>
              <VIcon icon="custom-send" class="mr-2" />
            </template>
            <VListItemTitle>Sänd PDF</VListItemTitle>
          </VListItem>
          <VListItem v-if="$can('view','agreements')" @click="download(selectedAgreementForAction); isMobileActionDialogVisible = false;">
            <template #prepend>
              <VIcon icon="custom-download" class="mr-2"/>
            </template>
            <VListItemTitle>Ladda ner</VListItemTitle>
          </VListItem>
          <VListItem 
            v-if="$can('edit','agreements') && (selectedAgreementForAction.token?.signature_status === 'created' || selectedAgreementForAction.token?.signature_status === 'cancelled')"
            @click="editAgreement(selectedAgreementForAction); isMobileActionDialogVisible = false;">
            <template #prepend>
              <VIcon icon="custom-pencil" size="24" />
            </template>
            <VListItemTitle>Redigera</VListItemTitle>
          </VListItem>
          <VListItem v-if="$can('delete','agreements')" @click="showDeleteDialog(selectedAgreementForAction); isMobileActionDialogVisible = false;">
            <template #prepend>
              <VIcon icon="custom-waste" size="24" class="mr-2" />
            </template>
            <VListItemTitle>Ta bort</VListItemTitle>
          </VListItem>
        </VList>
      </VCard>
    </VDialog>

    <!-- 👉 Tracker Dialog -->
    <VDialog 
      v-model="isTrackerDialogVisible"
      :fullscreen="windowWidth < 1024"
      persistent
      :scrim="windowWidth < 1024 ? false : true"
      :scrollable="windowWidth >= 1024"
      :class="windowWidth >= 1024 ? 'action-dialog' : 'action-dialog dialog-fullscreen'"
      :transition="windowWidth < 1024 ? 'dialog-bottom-transition' : undefined"
    >
      <!-- Dialog close btn -->
      <VBtn
        icon
          class="btn-white close-btn"
          @click="isTrackerDialogVisible = false"
        >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <VCard :class="windowWidth < 1024 ? 'h-100 d-flex flex-column' : ''">
        <VCardText class="dialog-title-box" :class="windowWidth < 1024 ? 'mb-2 pb-2 flex-0' : ''">
          <div class="dialog-title">
            Signaturprocess
          </div>
        </VCardText>

        <VDivider :class="windowWidth < 1024 ? '' : 'd-none'"/>
        
        <VCardText class="tracker-body">
          <div class="snake-timeline">
            <div 
              v-for="(item, index) in trackerEvents" 
              :key="item.key"
              class="snake-item"
              :class="[
                index % 2 === 0 ? 'icon-right' : 'icon-left',
                { 'is-first': index === 0 },
                { 'is-last': index === trackerEvents.length - 1 }
              ]"
            >
              <!-- Curved Border Line -->
              <div class="snake-curve"></div>
              
              <!-- Content Block (centered, covers the line) -->
              <div class="snake-content">
                <span class="snake-date">{{ item.meta }}</span>
                <h4 class="snake-heading">{{ item.title }}</h4>
                <p class="snake-text">{{ item.text }}</p>
                <div 
                  v-if="(item.eventType === 'created' || item.eventType === 'signed') && trackerAgreement && item.showFile" 
                  class="snake-file-btn" 
                  @click="openTrackerPreview"
                >
                  <VIcon icon="custom-pdf-2" size="14" />
                  <span>{{ item.eventType === 'created' ? trackerAgreement.file?.split('/').pop() : 'Signerad PDF' }}</span>
                </div>
              </div>

              <!-- Status Icon Circle -->
              <div class="snake-icon-wrapper" :class="item.bgClass">
                <VIcon :icon="item.icon" size="16" color="white" />
              </div>
            </div>
          </div>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- 👉 Tracker Preview Dialog -->
    <VDialog 
      v-model="isTrackerPreviewVisible"
      persistent
      class="action-dialog" >
      <!-- Dialog close btn -->
      <VBtn
        icon
          class="btn-white close-btn"
          @click="isTrackerPreviewVisible = !isTrackerPreviewVisible"
        >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <VCard>
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-signature" class="action-icon" />
          <div class="dialog-title">
            Förhandsvisa avtal
          </div>
        </VCardText>
        <VDivider />
        <VCardText class="d-flex justify-center p-0" style="min-height:400px;">
          <VAlert 
            v-if="trackerPreviewError" 
            type="error" class="mb-4">
            {{ trackerPreviewError }}
          </VAlert>
          <template v-else-if="trackerPreviewPdfSource">
            <PdfLoadState
              :loading="isTrackerPreviewPdfLoading"
              :error="trackerPreviewPdfError"
              :url="trackerPreviewPdfSource"
              file-name="avtal.pdf"
              @retry="reloadTrackerPreviewPdf"
            />
            <div
              v-if="trackerPreviewPdfData && !trackerPreviewPdfError"
              class="d-flex flex-column align-center"
            >
              <VuePdfEmbed 
                :source="trackerPreviewPdfData" 
                :page="trackerPreviewPdfPage"
                :width="windowWidth < 1024 ? 300 : 450"
                @loaded="handleTrackerPreviewPdfLoaded"
                @loading-failed="handleTrackerPreviewPdfError"
                @rendering-failed="handleTrackerPreviewPdfError"
                />
              <PdfPageNav
                v-if="isTrackerPreviewPdfPaged"
                v-model:page="trackerPreviewPdfCurrentPage"
                :total="trackerPreviewPdfNumPages"
              />
            </div>
          </template>
        </VCardText>
      </VCard>
    </VDialog>
  </section>
</template>

<style lang="scss" scoped>
  .snackbar-message {
    white-space: pre-line;
  }

  .bottom-sheet-card {
    border-radius: 20px 20px 0 0;
    width: 100%;
    max-height: 75vh;
    overflow-y: auto;
  }

  /* PDF Placement Styles */
  :deep(.pdf-container-admin) {
    position: relative;
    cursor: crosshair;
    box-shadow: 0 0 20px rgba(0,0,0,0.5);
    width: 90%;
    max-width: 800px;
    height: 95%;
    overflow-y: auto;
  }

  :deep(.pdf-container-admin > div){
    width: 100% !important;
  }

  :deep(.signature-placeholder-admin) {
      position: absolute;
      z-index: 10;
      pointer-events: none;
  }

  :deep(.signature-placeholder-content) {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      border: 2px dashed #ffc107;
      background-color: rgba(255, 193, 7, 0.2);
      border-radius: 8px;
      padding: 8px 12px;
      color: #ffc107;
      font-weight: 600;
      white-space: nowrap;
  }

  /* Mobile Card Styles */
  .mobile-card-wrapper {
    border-radius: 16px;
    overflow: hidden;
    background-color: #fff;
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
  }

  .card-header-type {
    background-color: #E7E7E7;
    padding: 4px;
    font-weight: 600;
    font-size: 12px;
    line-height: 16px;
    letter-spacing: 0;
    color: #5D5D5D;
    text-align: center;
  }

  .custom-expansion-panels {
    /* Remove default margins/shadows if needed */
    margin-top: 0;
    background-color: #f6f6f6 !important;
  }

  :deep(.custom-expansion-panels .v-expansion-panel) {
    background-color: transparent !important;
  }

  :deep(.custom-expansion-panels .v-expansion-panel-title) {
    padding: 16px;
    min-height: unset;
  }

  :deep(.custom-expansion-panels .v-expansion-panel-title__overlay) {
    background-color: transparent;
  }

  .reg-nr-text {
    color: #008C91;
    font-weight: 500;
  }

  :deep(.custom-expansion-panels .v-expansion-panel-title__icon .v-icon) {
    color: #008C91 !important;
  }

  .btn-details {
    /*border-color: #E0E0E0;*/
    text-transform: none;
    letter-spacing: normal;
    font-weight: 500;
    border: solid 1px #6e9383 !important;
    background-color: transparent !important;
  }

  /* Tracker Styles */
  .tracker-title {
    font-weight: 600;
    color: #333;
    font-size: 1.2rem;
  }

  .tracker-body {
    padding: 24px 32px 32px !important;
    max-height: 80vh;
    overflow-y: auto;
    
    /* Hide scrollbar but keep functionality */
    scrollbar-width: none; /* Firefox */
    -ms-overflow-style: none;  /* IE and Edge */
    &::-webkit-scrollbar {
      display: none; /* Chrome/Safari/Edge */
    }
  }

  /* ===== SNAKE TIMELINE - PROD STYLE (Pixel Perfect Refinement) ===== */
  .snake-timeline {
    position: relative;
    display: flex;
    flex-direction: column;
    width: 100%;
    max-width: 600px; 
    margin: 0 auto;
    padding: 0 32px;
  }

  .snake-item {
    position: relative;
    display: flex;
    width: 100%;
    min-height: 140px;
    box-sizing: border-box;
    
    /* SOLUCIÓN DOBLE LÍNEA */
    & + .snake-item {
      margin-top: -2px; 
    }
  }

  /* Variables SASS Ajustadas */
  $curve-width: 2px;
  $curve-color: #E7E7E7;
  $curve-radius: 70px; /* Aumentado para curva más pronunciada/circular */
  $gap-to-center: 12px; /* 12px per Figma */

  /* ===== LA CURVA (SNAKE LINE) ===== */
  .snake-curve {
    position: absolute;
    top: 0;
    bottom: 0;
    width: calc(50% + 1px); 
    border: 0 solid $curve-color;
    pointer-events: none;
    z-index: 1;
  }

  /* --- Ítem: Icono Derecha (Contenido Izquierda) --- */
  .snake-item.icon-right {
    flex-direction: row;
    justify-content: flex-end; 
    padding-right: 10%; 
    text-align: right;

    .snake-curve {
      left: 50%; 
      border-top-width: $curve-width;
      border-right-width: $curve-width;
      border-bottom-width: $curve-width;
      border-radius: 0 $curve-radius $curve-radius 0;
    }

    .snake-content {
      align-items: flex-end; 
      margin-right: $gap-to-center;
    }
  }

  /* --- Ítem: Icono Izquierda (Contenido Derecha) --- */
  .snake-item.icon-left {
    flex-direction: row;
    justify-content: flex-start;
    padding-left: 10%; 
    text-align: left;

    .snake-curve {
      right: 50%; 
      border-top-width: $curve-width;
      border-left-width: $curve-width;
      border-bottom-width: $curve-width;
      border-radius: $curve-radius 0 0 $curve-radius;
    }

    .snake-content {
      align-items: flex-start; 
      margin-left: $gap-to-center;
    }
  }

  /* --- PRIMER ÍTEM (Corrección "Cola") --- */
  .snake-item.is-first {
    .snake-curve {
      top: 50%; 
      height: 50% !important;
      border-top-width: 0; /* IMPORTANTE: Eliminar borde superior */
      border-bottom-width: $curve-width;
    }
    
    &.icon-right .snake-curve {
      border-top-right-radius: 0; /* Eliminar curva superior */
      border-bottom-right-radius: $curve-radius;
      border-radius: 0 0 $curve-radius 0; /* Solo curva abajo-derecha */
    }

    &.icon-left .snake-curve {
      border-top-left-radius: 0; /* Eliminar curva superior */
      border-bottom-left-radius: $curve-radius;
      border-radius: 0 0 0 $curve-radius; /* Solo curva abajo-izquierda */
    }
  }

  /* --- ÚLTIMO ÍTEM (Final) --- */
  .snake-item.is-last {
    .snake-curve {
      top: 0;
      height: 50% !important; 
      border-top-width: $curve-width;
      border-bottom-width: 0; 
    }

    &.icon-right .snake-curve {
      border-radius: 0 $curve-radius 0 0;
    }
    &.icon-left .snake-curve {
      border-radius: $curve-radius 0 0 0;
    }
  }

  /* --- CONTENIDO DE TEXTO --- */
  .snake-content {
    position: relative;
    z-index: 10;
    display: flex;
    flex-direction: column;
    justify-content: center;
    width: 100%;
    max-width: 320px; 
    padding: 12px 0;
  }

  /* Typography */
  .snake-date {
    font-weight: 400;
    font-size: 12px;
    line-height: 16px;
    color: #878787;
    margin-bottom: 4px;
    text-transform: uppercase;
  }

  .snake-heading {
    font-weight: 600;
    font-size: 16px;
    line-height: 16px;
    text-align: right;
    color: #454545;
    margin: 0 0 4px 0;
  }

  .snake-text {
    font-weight: 400;
    font-size: 14px;
    line-height: 16px;
    color: #454545;
    margin: 0;
  }

  /* File Badge */
  .snake-file-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #E7E7E7;
    padding: 6px 12px;
    border-radius: 6px;
    margin-top: 8px;
    cursor: pointer;
    transition: all 0.2s;
    border: 1px solid transparent;

    span {
      font-weight: 400;
      font-size: 14px;
      line-height: 16px;
      color: #454545;

      max-width: 160px;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
    
    &:hover {
      background: #E5E7EB;
      border-color: #D1D5DB;
    }
  }

  /* ===== ESTADO (ICONO) ===== */
  .snake-icon-wrapper {
    position: absolute;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    border-radius: 50%;
    z-index: 20;
    top: 48%;
  }

  /* Icon Right */
  .snake-item.icon-right .snake-icon-wrapper {
    right: 0;
    transform: translate(50%, -50%);
  }

  /* Icon Left */
  .snake-item.icon-left .snake-icon-wrapper {
    left: 0;
    transform: translate(-50%, -50%);
  }

  /* Status Colors */
  .snake-icon-wrapper.status-success {
    background-color: #00EEB0;
  }

  .snake-icon-wrapper.status-info {
    background-color: #1890FF;
  }

  .snake-icon-wrapper.status-warning {
    background-color: #FAAD14;
  }

  .snake-icon-wrapper.status-error {
    background-color: #EF4444;
  }

   /* ===== RESPONSIVE ===== */
  @media (max-width: 480px) {
    .tracker-body {
      max-height: none; /* Reset max-height */
      min-height: 85vh;
      padding: 16px 12px 24px !important;
    }

    .snake-timeline {
      padding: 0 24px;
    }

    .snake-item {
      min-height: 120px;
    }
    
    .snake-content {
      max-width: none; 
    }

    .snake-item.icon-right .snake-content { margin-right: 20px; }
    .snake-item.icon-left .snake-content { margin-left: 20px; }

    .snake-icon-wrapper {
      width: 32px;
      height: 32px;
      
      .v-icon {
        font-size: 16px !important;
      }
    }
  }

  .file-upload-area {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    padding: 16px;
    border: 1px dashed #E7E7E7;
    border-radius: 8px;
    min-height: 88px !important;
    cursor: pointer;
    transition: all 0.2s ease;
    background-color: #F6F6F6;
    position: relative;

    &.has-error {
      border-color: rgb(var(--v-theme-error));
      background-color: rgba(var(--v-theme-error), 0.04);
    }
  }

  .file-upload-text {
    font-weight: 400;
    font-size: 16px;
    line-height: 24px;
    text-align: center;
    max-width: calc(100% - 40px);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .file-pdf-icon {
    font-size: 32px !important;
    width: 32px !important;
    height: 32px !important;
  }

  .file-remove-btn {
    position: absolute;
    top: 6px;
    right: 6px;
    width: 20px;
    height: 20px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background-color: white;
    cursor: pointer;
    transition: background-color 0.2s ease;

    &:hover {
      background-color: rgba(0, 0, 0, 0.2);
    }
  }

  .file-error-message {
    color: rgb(var(--v-theme-error));
    font-size: 12px;
    margin-top: 4px;
    padding-left: 8px;
  }

</style>
<style lang="scss">
  .card-form {
    .v-list {
      padding: 28px 24px 24px !important;

      .v-list-item {
        margin-bottom: 0px;
        padding: 4px 0 !important;
        gap: 0px !important;

        .v-input--density-compact {
          --v-input-control-height: 48px !important;
        }

        .v-select .v-field,
        .v-autocomplete .v-field {

          .v-select__selection, .v-autocomplete__selection {
            align-items: center;
          }

          .v-field__input > input {
            top: 0px;
            left: 0px;
          }

          .v-field__append-inner {
            align-items: center;
            padding-top: 0px;
          }
        }

        .selector-user {
          .v-input__control {
            background: white !important;
            padding-top: 0 !important;
          }
          .v-input__prepend, .v-input__append {
            padding-top: 12px !important;
          }
        }

        .v-text-field {
          .v-input__control {
            padding-top: 0;
            input {
              min-height: 48px;
              padding: 12px 16px;
            }
          }
        }
      }
    }
    & .v-input {
      .v-input__prepend {
        padding-top: 12px !important;
      }
      & .v-input__control {
        .v-field {
          background-color: #f6f6f6;
          min-height: 48px !important;

          .v-text-field__suffix {
            padding: 12px 16px !important;
          }

          .v-field__input {
            min-height: 48px !important;
            padding: 12px 16px !important;

            input {
                min-height: 48px !important;
            }
          }

          .v-field-label {
            top: 12px !important;
          }

          .v-field__append-inner {
            align-items: center;
            padding-top: 0px;
          }
        }
      }
    }
  }

  .dialog-bottom-full-width {
    .v-card {
      border-radius: 24px 24px 0 0 !important;
    }
  }
</style>

<route lang="yaml">
  meta:
    action: view
    subject: agreements
</route>