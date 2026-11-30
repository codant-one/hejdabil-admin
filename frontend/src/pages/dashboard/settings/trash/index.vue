<script setup>

import { reactive, ref } from "vue";
import { useDisplay } from "vuetify";
import { useActivitiesStore } from '@/stores/useActivities'
import { canWithPlan } from '@/@layouts/plugins/casl'
import LoadingOverlay from "@/components/common/LoadingOverlay.vue";

const { width: windowWidth } = useWindowSize();

const activitiesStore = useActivitiesStore()
const emitter = inject("emitter")

const { mdAndDown } = useDisplay();

const snackbarLocation = computed(() => mdAndDown.value ? "" : "top end");
const sectionEl = ref(null);

const advisor = ref({
  type: '',
  message: '',
  show: false
})

const registers = ref([])
const searchQuery = ref('')
const rowPerPage = ref(10)
const currentPage = ref(1)
const totalPages = ref(1)
const totalRegisters = ref(0)
const isRequestOngoing = ref(true)
const isConfirmDeleteDialogVisible = ref(false)
const isConfirmRestoreDialogVisible = ref(false)
const isConfirmAllDeleteDialogVisible = ref(false)
const isDialogOpen = ref(false)
const hasLoaded = ref(false);
const isMobileActionDialogVisible = ref(false);
const selectedRegister = ref({})
const filtreraMobile = ref(false);
const state_id = ref(null)

const userData = ref(null)
const user_id = ref(null)
const role = ref(null)
const suppliers = ref([])
const supplier_id = ref(null)
const users = ref([])
const userId = ref(null)
const module = ref(null)

const modules = reactive([
  { name: 'Användare', id: 'users_admin', checked: false },
  { name: 'Roller', id: 'roles', checked: false },
  { name: 'Mitt team', id: 'users', checked: false },
  { name: 'Admin faktura', id: 'suppliers_invoices', checked: false },
  { name: 'Kunder', id: 'clients', checked: false },
  { name: 'Fordonslager', id: 'vehicles', checked: false },
  { name: 'Avtal', id: 'agreements', checked: false },
  { name: 'Dokument', id: 'documents', checked: false },
  { name: 'Mina Värderingar', id: 'notes', checked: false },
  { name: 'Märke', id: 'brands', checked: false },
  { name: 'Modell', id: 'models', checked: false },
  { name: 'Attribut fakturor', id: 'invoices', checked: false },
  { name: 'Valuta', id: 'currencies', checked: false },
  { name: 'Land', id: 'countries', checked: false },
  { name: 'Planer', id: 'plans', checked: false },
  { name: 'Hjälpkategorier', id: 'help_categories', checked: false },
  { name: 'Hjälpvideor', id: 'help_videos', checked: false },
  { name: 'Notifikationer', id: 'notifications', checked: false }
])


const MODULE_PERMISSION_SUBJECTS = {
  users_admin: ['users'],
  roles: ['roles'],
  users: ['my-team'],
  suppliers: ['suppliers'],
  clients: ['clients'],
  billings: ['billings'],
  currencies: ['currencies'],
  invoices: ['invoices'],
  suppliers_invoices: ['suppliers-invoices'],
  vehicles: ['stock', 'sold'],
  agreements: ['agreements'],
  documents: ['signed-documents'],
  payouts: ['payouts'],
  brands: ['brands'],
  models: ['models'],
  notes: ['notes'],
  countries: ['countries'],
  plans: ['plans'],
  help_categories: ['help-categories'],
  help_videos: ['help-videos'],
  notifications: ['notifications']
}

const activityModuleLabels = {
  users: 'Mitt team',
  users_admin: 'Användare',
  roles: 'Roller',
  agreements: 'Avtal',
  billings: 'Fakturor',
  invoices: 'Attribut fakturor',
  clients: 'Kunder',
  suppliers: 'Leverantör',
  suppliers_invoices: 'Admin faktura',
  documents: 'Dokument',
  notes: 'Mina Värderingar',
  comment_notes: 'Mina Värderingar',
  payouts: 'Swish',
  vehicles: 'Fordonslager',
  brands: 'Märke',
  models: 'Modell',
  currencies: 'Valuta',
  countries: 'Land',
  plans: 'Planer',
  help_categories: 'Hjälpkategorier',
  help_videos: 'Hjälpvideor',
  notifications: 'Notifikationer'
}

// Suppliers also have the "users" permission, so these modules need a role check too
const ADMIN_ONLY_MODULES = ['users_admin']

const hasModuleAccess = moduleId => {
  if (ADMIN_ONLY_MODULES.includes(moduleId) && !['SuperAdmin', 'Administrator'].includes(role.value))
    return false

  const subjects = MODULE_PERMISSION_SUBJECTS[moduleId] ?? []

  if (!subjects.length)
    return true

  return subjects.some(subject => canWithPlan('view', subject))
}

const availableModules = computed(() => modules.filter(item => hasModuleAccess(item.id)))

watch(availableModules, currentModules => {
  if (!module.value)
    return

  const isCurrentModuleAllowed = currentModules.some(item => item.id === module.value)

  if (!isCurrentModuleAllowed)
    module.value = null
}, { immediate: true })

// 👉 Computing pagination data
const paginationData = computed(() => {
  const firstIndex = registers.value.length ? (currentPage.value - 1) * rowPerPage.value + 1 : 0
  const lastIndex = registers.value.length + (currentPage.value - 1) * rowPerPage.value

  return `${totalRegisters.value} resultat`;

})

// 👉 watching current page
watchEffect(() => {
  if (currentPage.value > totalPages.value)
    currentPage.value = totalPages.value

    if (!isDialogOpen.value)
        selectedRegister.value = {}
})

watch(searchQuery, () => {
  currentPage.value = 1
}, { flush: 'sync' })

watchEffect(fetchData)

async function fetchData(cleanFilters = false) {

    userData.value = JSON.parse(localStorage.getItem('user_data') || 'null')
    user_id.value = userData.value ? userData.value.id : null

    if(cleanFilters === true) {
        searchQuery.value = ''
        rowPerPage.value = 10
        currentPage.value = 1;
        supplier_id.value = null;
        user_id.value = null;
        userId.value = null;
        module.value = null;
    }

    const searchTerm = searchQuery.value?.trim().toLowerCase()
    const matchingModule = searchTerm
        ? availableModules.value.find(item => item.name.toLowerCase().includes(searchTerm))
        : null

    let data = {
        search: searchQuery.value,
        orderByField: 'id',
        orderBy: 'desc',
        limit: rowPerPage.value,
        page: currentPage.value,
        supplier_id: supplier_id.value,
        user_id: userId.value,
        state_id: 2, //Actives
        action: 'delete',
        module: module.value ?? matchingModule?.id,
    }

    isRequestOngoing.value = searchQuery.value !== '' ? false : true

    role.value = userData.value?.roles?.[0]?.name ?? null

    await activitiesStore.fetchActivities(data)

    registers.value = Array.isArray(activitiesStore.getActivities) ? activitiesStore.getActivities : []
    totalPages.value = activitiesStore.last_page
    totalRegisters.value = activitiesStore.activitiesTotalCount

    if(role.value === 'SuperAdmin' || role.value === 'Administrator') {
        suppliers.value = activitiesStore.getSuppliers
    }

    users.value = activitiesStore.getUsers

    isRequestOngoing.value = false
    hasLoaded.value = true
}

watchEffect(registerEvents)

function registerEvents() {
    emitter.on('cleanFilters', fetchData)
}

const updateStateId = (newModuleId) => {
  const currentModule = modules.find(item => item.id === newModuleId)

  if (!currentModule)
    return

 currentModule.checked = !currentModule.checked

 if (state_id.value === newModuleId) {
    newModuleId = null;
  }

  state_id.value = newModuleId;
  module.value = newModuleId;
  filtreraMobile.value = false;
};

const resolveStatus = deleted_at => {
  
  if (!deleted_at)
    return { class: 'warning', days: 0, text: 'dagar' }

  const deletedDate = new Date(deleted_at)
  const now = new Date()
  const diffInDays = Math.floor((now - deletedDate) / (1000 * 60 * 60 * 24))

  var text = diffInDays > 1 || diffInDays === 0 ? 'dagar' : 'dag'

  if (diffInDays > 5)
    return { class: 'days', days: diffInDays, text: text }
  return { class: 'warning', days: diffInDays, text: text }
}

const showRestoreDialog = registerData => {
  isConfirmRestoreDialogVisible.value = true
  selectedRegister.value = { ...registerData }
}

const restoreRegister = async () => {
  isConfirmRestoreDialogVisible.value = false
  let res = null;
  await activitiesStore.restoreActivity(selectedRegister.value.id)
    .then(r => {
      res = r;
    }).catch(err => {
      res = err;
    });

  selectedRegister.value = {}

  advisor.value = {
    type: res?.data?.success ? 'success' : 'error',
    message: res?.data?.success ? 'Register återställd!' : res?.message,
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
  
const showDeleteDialog = registerData => {
  isConfirmDeleteDialogVisible.value = true
  selectedRegister.value = { ...registerData }
}

const removeRegister = async () => {
  isConfirmDeleteDialogVisible.value = false
  let res = null;
  await activitiesStore.deleteActivity(selectedRegister.value.id)
    .then(r => {
      res = r;
    }).catch(err => {
      res = err;
    });

  selectedRegister.value = {}

  advisor.value = {
    type: res?.data?.success ? 'success' : 'error',
    message: res?.data?.success ? 'Register borttagen!' : (res?.response?.data?.message ?? res?.message),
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

const canBePermanentlyDeleted = registerData => {
  let notForceDelete = [
    'users',
    'users_admin',
    'clients',
  ]
  return !notForceDelete.includes(registerData.entity_type);
}

const showAllDeleteDialog = () => {
  isConfirmAllDeleteDialogVisible.value = true
}

const removeAllRegisters = async () => {
  isConfirmAllDeleteDialogVisible.value = false
  // A failed request rejects with the response body, which carries the reason
  const res = await activitiesStore.deleteAllActivities()
    .catch(error => ({ data: error }))

  const { removed = 0, kept = 0 } = res.data.data ?? {}

  if (!res.data.success)
    advisor.value = { type: 'error', message: res.data.message, show: true }
  else if (kept > 0)
    advisor.value = {
      type: 'warning',
      message: `${removed} register borttagna. ${kept} kunde inte tas bort eftersom andra poster fortfarande använder dem.`,
      show: true
    }
  else
    advisor.value = {
      type: 'success',
      message: removed > 0 ? 'Papperskorgen har tömts!' : 'Papperskorgen är redan tom.',
      show: true
    }

  currentPage.value = 1
  await fetchData()

  setTimeout(() => {
    advisor.value = {
      type: '',
      message: '',
      show: false
    }
  }, 5000)

  return true
}

function formatActivityDateTime(dateString) {
  const date = new Date(dateString)

  if (Number.isNaN(date.getTime()))
    return '-'

  const now = new Date()
  const yesterday = new Date(now)
  yesterday.setDate(now.getDate() - 1)

  const rawDateLabel = date.toDateString() === now.toDateString()
    ? 'Today'
    : date.toDateString() === yesterday.toDateString()
      ? 'Igår'
      : date.toLocaleDateString('sv-SE', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
      })

  const dateLabel = rawDateLabel.replace('.', '')
  const timeLabel = date.toLocaleTimeString('sv-SE', {
    hour: '2-digit',
    minute: '2-digit',
  })

  return `${dateLabel}, ${timeLabel}`
}

// Same label as the table, without the time
const formatActivityDate = dateString => formatActivityDateTime(dateString).split(',')[0]

const canSeeSupplier = computed(() => role.value === 'SuperAdmin' || role.value === 'Administrator')

const deletedSupplierLabel = '(Borttagen)'
const supplierMaxLength = 16

const getSupplierName = register =>
  `${register?.supplier?.user?.name ?? ''} ${register?.supplier?.user?.last_name ?? ''}`.trim()

const isSupplierDeleted = register =>
  !!register?.supplier?.deleted_at || !!register?.supplier?.user?.deleted_at

const getSupplierDisplayText = register => {
  const supplierName = getSupplierName(register)

  return isSupplierDeleted(register)
    ? `${supplierName} ${deletedSupplierLabel}`.trim()
    : supplierName
}

const getSupplierTruncatedName = register => {
  const supplierName = getSupplierName(register)

  // The deleted label takes part of the available space
  const availableLength = isSupplierDeleted(register)
    ? supplierMaxLength - deletedSupplierLabel.length - 1
    : supplierMaxLength

  if (supplierName.length <= availableLength)
    return supplierName

  return `${supplierName.substring(0, Math.max(availableLength - 3, 0))}...`
}

function resizeSectionToRemainingViewport() {
  const el = sectionEl.value;
  if (!el) return;

  const rect = el.getBoundingClientRect();
  const remaining = Math.max(0, window.innerHeight - rect.top - 25);
  el.style.minHeight = `${remaining}px`;
}

onMounted(() => {
  resizeSectionToRemainingViewport();
  window.addEventListener("resize", resizeSectionToRemainingViewport);
});

onBeforeUnmount(() => {
  window.removeEventListener("resize", resizeSectionToRemainingViewport);
});

</script>

<template>
  <section class="page-section bg-white" ref="sectionEl">
    <LoadingOverlay :is-loading="isRequestOngoing" />

    <VSnackbar
      v-model="advisor.show"
      transition="scroll-y-reverse-transition"
      :location="snackbarLocation"
      :color="advisor.type"
      class="snackbar-alert snackbar-dashboard"
    >
      {{ advisor.message }}
    </VSnackbar>

    <VCard class="card-fill">
      <VCardText class="pb-0" v-if="windowWidth < 1024">
        <div class="d-flex flex-column gap-4 flex-1">
          <VBtn
            class="btn-light"
            style="width: 120px;"
            :to="{ name: 'dashboard-settings' }"
          >
            <VIcon icon="custom-return" size="24" />
            Tillbaka
          </VBtn>

          <span class="title-settings pb-4 border-bottom-settings">
            Papperskorg
          </span>
        </div>
      </VCardText>

      <VCardText class="pb-0">
        <div :class="windowWidth < 1024 ? 'pb-4' : 'pb-6'">
          <div class="settings-layout__sidebar">
            <div class="d-flex flex-column gap-4">
              <span class="subtitle-settings">Papperskorg</span>
              <span class="text-settings">
                Borttagna objekt sparas här i 30 dagar innan de tas bort permanent. Du kan återställa dem när som helst under den perioden.
              </span>
            </div>
          </div>
          <div class="settings-layout__content"> </div>
        </div>
      </VCardText>

      <VCardText
        class="d-flex align-center justify-space-between gap-1"
        :class="$vuetify.display.mdAndDown ? 'p-6' : 'pa-4 gap-2'"
      >
        <!-- 👉 Search  -->
        <div class="search">
          <VTextField v-model="searchQuery" placeholder="Sök" clearable />
        </div>

        <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-block'" />

        <VBtn
          v-if="hasLoaded"
          class="btn-white-2 px-3"
          @click="showAllDeleteDialog"
        >
          <VIcon icon="custom-clean" size="24" color="#6E9383"/>
          <span class="text-gunmetal-3 d-none d-md-block">Töm papperskorgen</span>
        </VBtn>

        <VBtn
          class="btn-white-2 px-3"
          @click="filtreraMobile = true"
          v-if="$vuetify.display.mdAndDown"
        >
          <VIcon icon="custom-filter" size="24" />
          <span class="d-none d-md-block">Filtrera efter</span>
        </VBtn>

        <VMenu v-if="!$vuetify.display.mdAndDown">
          <template #activator="{ props }">
            <VBtn class="btn-white-2 px-2" v-bind="props">
              <VIcon icon="custom-filter" size="24" />
              <span class="d-none d-md-block">Filtrera efter</span>
            </VBtn>
          </template>
          <VList>
            <VListItem 
                v-for="module in availableModules"
                :key="module.id"
                @click="updateStateId(module.id)"
            >
              <template #prepend>
                <VListItemAction>
                  <VCheckbox
                    :model-value="module.id === state_id"
                    class="ml-3"
                    true-icon="custom-checked-checkbox"
                    false-icon="custom-unchecked-checkbox"
                /></VListItemAction>
              </template>
              <VListItemTitle>{{ module.name }}</VListItemTitle>
            </VListItem>
          </VList>
        </VMenu>

        <div
          v-if="!$vuetify.display.mdAndDown"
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
        v-if="!$vuetify.display.mdAndDown"
        v-show="registers.length"
        class="px-4 pb-6 text-no-wrap"
      >
        <!-- 👉 table head -->
        <thead>
          <tr>
            <th scope="col"> Typ </th>
            <th scope="col"> Beskrivning </th>
            <th scope="col" class="text-center" v-if="canSeeSupplier"> Leverantör </th>
            <th scope="col" class="text-center"> Borttagen av </th>
            <th scope="col" class="text-center"> Borttagen datum</th>
            <th scope="col" class="text-center"> Status </th>
            <th scope="col" v-if="$can('view', 'trash')"></th>
          </tr>
        </thead>
        <!-- 👉 table body -->
        <tbody v-show="registers.length">
          <tr 
            v-for="register in registers"
            :key="register.id"
            style="height: 3rem;">

            <td> 
              {{ activityModuleLabels[register.entity_type] ?? register.entity_type }} 
            </td>
            <td> 
              <div class="trash-description-text">
                <span class="trash-description-title">{{ register.title }}</span>
                <span v-if="register.description" class="trash-description-subtitle">{{ register.description }}</span>
              </div>
            </td>
            <td class="text-center" style="width: 1%; white-space: nowrap" v-if="canSeeSupplier">
              <VTooltip
                v-if="register.supplier && getSupplierDisplayText(register).length > supplierMaxLength"
                location="bottom"
              >
                <template #activator="{ props }">
                  <span v-bind="props" class="cursor-pointer d-inline-flex gap-1 align-center font-weight-medium text-neutral-3">
                    <span>{{ getSupplierTruncatedName(register) }}</span>
                    <span v-if="isSupplierDeleted(register)" class="text-neutral-25">
                      {{ deletedSupplierLabel }}
                    </span>
                  </span>
                </template>
                <span class="d-inline-flex gap-1 align-center font-weight-medium text-neutral-3">
                  <span>{{ getSupplierName(register) }}</span>
                  <span v-if="isSupplierDeleted(register)" class="text-neutral-25">
                    {{ deletedSupplierLabel }}
                  </span>
                </span>
              </VTooltip>
              <span v-else-if="register.supplier" class="d-inline-flex gap-1 align-center font-weight-medium text-neutral-3">
                <span>{{ getSupplierName(register) }}</span>
                <span v-if="isSupplierDeleted(register)" class="text-neutral-25">
                  {{ deletedSupplierLabel }}
                </span>
              </span>
            </td>
            <td class="text-center"> 
              {{ register.user.name + ' ' + register.user.last_name }} 
            </td>
            <td class="text-center"> 
              {{ formatActivityDateTime(register.metadata.deleted_at ?? register.created_at) }} 
            </td>
            <td class="d-flex justify-center align-center"> 
              <div
                class="status-chip text-neutral-3"
                :class="`status-chip-${resolveStatus(register.metadata.deleted_at ?? register.created_at)?.class}`"
              >
                {{resolveStatus(register.metadata.deleted_at ?? register.created_at)?.days + ' ' + resolveStatus(register.metadata.deleted_at ?? register.created_at)?.text }}
              </div>
            </td> 
            <!-- 👉 Actions -->
            <td class="text-center" style="width: 3rem;" v-if="$can('view', 'trash')">      
              <VMenu>
                <template #activator="{ props }">
                  <VBtn v-bind="props" icon variant="text" class="btn-white">
                    <VIcon icon="custom-dots-vertical" size="22" />
                  </VBtn>
                </template>
                <VList>
                  <VListItem
                      v-if="$can('view', 'trash')"
                      @click="showRestoreDialog(register)">
                    <template #prepend>
                      <VIcon icon="custom-return" size="24" />
                    </template>
                    <VListItemTitle>Återställ</VListItemTitle>
                  </VListItem>
                  <VListItem 
                    v-if="$can('view','trash') && canBePermanentlyDeleted(register)"
                    @click="showDeleteDialog(register)">
                    <template #prepend>
                      <VIcon icon="custom-waste" size="24" />
                    </template>
                    <VListItemTitle>Ta bort</VListItemTitle>
                  </VListItem>
                </VList>
              </VMenu>
            </td>
          </tr>
        </tbody>
      </VTable>

      <!-- 👉 Cards (mobile and tablet) -->
      <div v-if="registers.length && $vuetify.display.mdAndDown" class="activities-cards margin-activities trash-cards px-6 pb-6">
        <div
          v-for="register in registers"
          :key="register.id"
          class="trash-card"
        >
          <div class="trash-card-header">
            <div class="trash-card-meta">
              <span>{{ activityModuleLabels[register.entity_type] ?? register.entity_type }}</span>
              <span class="trash-card-separator"></span>
              <span>{{ formatActivityDateTime(register.metadata.deleted_at ?? register.created_at) }}</span>
            </div>
            <div
              class="status-chip text-neutral-3 trash-card-status"
              :class="`status-chip-${resolveStatus(register.metadata.deleted_at ?? register.created_at).class}`"
            >
              {{ resolveStatus(register.metadata.deleted_at ?? register.created_at).days + ' ' + resolveStatus(register.metadata.deleted_at ?? register.created_at).text }}
            </div>
          </div>

          <div class="trash-card-body">
            <span class="trash-card-title">{{ register.title }}</span>
            <span v-if="register.description" class="trash-card-subtitle">{{ register.description }}</span>
          </div>

          <span class="trash-card-user">
            {{ register.user.name + ' ' + register.user.last_name }}
          </span>

          <div class="trash-card-actions" v-if="$can('view', 'trash')">
            <VBtn class="btn-light" @click="showRestoreDialog(register)">
              <VIcon icon="custom-return" size="24" />
              Återställ
            </VBtn>
            <VBtn
              v-if="canBePermanentlyDeleted(register)"
              class="btn-light"
              @click="showDeleteDialog(register)"
            >
              <VIcon icon="custom-waste" size="24" />
              Ta bort
            </VBtn>
          </div>
        </div>
      </div>

      <div
        v-if="!isRequestOngoing && hasLoaded && !registers.length"
        class="empty-state"
        :class="$vuetify.display.mdAndDown ? 'px-6 py-0' : 'pa-4'"
      >
        <VIcon
          :size="$vuetify.display.mdAndDown ? 80 : 120"
          icon="custom-f-info"
        />
        <div class="empty-state-content">
          <div class="empty-state-title"> Papperskorgen är tom</div>
          <div class="empty-state-text">
            Borttagna objekt visas här i 30 dagar innan de tas bort permanent.
          </div>
        </div>
      </div>

      <VCardText
        v-if="registers.length"
        :class="windowWidth < 1024 ? 'd-block' : 'd-flex'"
        class="align-center flex-wrap gap-4 py-0 px-6"
      >
        <span class="text-pagination-results">
          {{ paginationData }}
        </span>

        <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-block'" />
        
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

    <!-- 👉 Mobile Filter Dialog -->
    <VDialog
      v-model="filtreraMobile"
      transition="dialog-bottom-transition"
      content-class="dialog-bottom-full-width"
    >
      <VCard>
        <!-- There are many modules, so the list scrolls inside the dialog -->
        <VList class="trash-filter-list">
          <VListItem
            v-for="module in availableModules"
            :key="module.id"
            @click="updateStateId(module.id)"
          >
            <template #prepend>
              <VListItemAction>
                <VCheckbox
                  :model-value="module.id === state_id"
                  true-icon="custom-checked-checkbox"
                  false-icon="custom-unchecked-checkbox"
              /></VListItemAction>
            </template>
            <VListItemTitle>{{ module.name }}</VListItemTitle>
          </VListItem>
        </VList>
      </VCard>
    </VDialog>

    <!-- 👉 Confirm Delete -->
    <VDialog
      v-model="isConfirmDeleteDialogVisible"
      persistent
      class="action-dialog" >
      <!-- Dialog close btn -->
        
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isConfirmDeleteDialogVisible = !isConfirmDeleteDialogVisible"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <!-- Dialog Content -->
      <VCard>
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-filled-waste" class="action-icon" />
          <div class="dialog-title">
            Ta bort objekt permanent
          </div>
        </VCardText>
        
        <VCardText class="dialog-text">
          Är du säker att du vill ta bort objekt <strong>{{ selectedRegister.metadata.title ?? selectedRegister.title }}</strong>?
        </VCardText>

        <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
          <VBtn
            class="btn-light"
            @click="isConfirmDeleteDialogVisible = false">
              Avbryt
          </VBtn>
          <VBtn class="btn-gradient" @click="removeRegister">
              Acceptera
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>
    
    <!-- 👉 Confirm Restore -->
    <VDialog
      v-model="isConfirmRestoreDialogVisible"
      persistent
      class="action-dialog" >
      <!-- Dialog close btn -->
        
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isConfirmRestoreDialogVisible = !isConfirmRestoreDialogVisible"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <!-- Dialog Content -->
      <VCard>
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-return" class="action-icon" />
          <div class="dialog-title">
            Återställ objekt
          </div>
        </VCardText>
        
        <VCardText class="dialog-text">
          Är du säker att du vill återställa objekt <strong>{{ selectedRegister.metadata.title ?? selectedRegister.title }}</strong>?
        </VCardText>

        <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
          <VBtn
            class="btn-light"
            @click="isConfirmRestoreDialogVisible = false">
              Avbryt
          </VBtn>
          <VBtn class="btn-gradient" @click="restoreRegister">
              Acceptera
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- 👉 Confirm Delete All -->
    <VDialog
      v-model="isConfirmAllDeleteDialogVisible"
      persistent
      class="action-dialog" >
      <!-- Dialog close btn -->
        
      <VBtn
        icon
        class="btn-white close-btn"
        @click="isConfirmAllDeleteDialogVisible = !isConfirmAllDeleteDialogVisible"
      >
        <VIcon size="16" icon="custom-close" />
      </VBtn>

      <!-- Dialog Content -->
      <VCard>
        <VCardText class="dialog-title-box">
          <VIcon size="32" icon="custom-clean" class="action-icon" />
          <div class="dialog-title">
            Ta bort alla objekt permanent
          </div>
        </VCardText>
        
        <VCardText class="dialog-text">
          Är du säker att du vill ta bort alla objekt i papperskorgen?
        </VCardText>

        <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
          <VBtn
            class="btn-light"
            @click="isConfirmAllDeleteDialogVisible = false">
              Avbryt
          </VBtn>
          <VBtn class="btn-gradient" @click="removeAllRegisters">
              Acceptera
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>
  </section>
</template>

<style lang="scss">

  .trash-description-text {
    display: flex;
    flex-direction: column;
    gap: 4px;
    line-height: 16px;
    letter-spacing: 0;
    color: #454545;
  }

  .trash-description-title {
    color: #454545;
  }

  .trash-description-subtitle {
    color: #878787;
    font-size: 12px;
    line-height: 16px;
  }

  .trash-cards {
    display: flex;
    flex-direction: column;
    gap: 16px;
  }

  .trash-card {
    display: flex;
    flex-direction: column;
    gap: 16px;
    padding: 16px;
    border-radius: 16px;
    background-color: #F6F6F6;
  }

  .trash-card-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 8px;
  }

  .trash-card-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    font-weight: 400;
    font-size: 16px;
    line-height: 16px;
    letter-spacing: 0;
    color: #878787;
  }

  .trash-card-separator {
    width: 1px;
    height: 16px;
    background-color: #BFBFBF;
  }

  .trash-card-status {
    flex-shrink: 0;
    padding-inline: 12px;
  }

  .trash-card-body {
    display: flex;
    flex-direction: column;
    overflow-wrap: anywhere;
  }

  .trash-card-title {
    font-weight: 600;
    font-size: 16px;
    line-height: 16px;
    letter-spacing: 0;
    color: #454545;
  }

  .trash-card-subtitle,
  .trash-card-user {
    font-weight: 400;
    font-size: 14px;
    line-height: 16px;
    letter-spacing: 0;
    color: #878787;
  }

  // One equal column per visible button: a single button takes the full width
  .trash-card-actions {
    display: grid;
    grid-auto-flow: column;
    grid-auto-columns: minmax(0, 1fr);
    gap: 12px;
  }

  .v-select .v-field .v-field__input > input {
    align-self: center !important;
  }

  .supplier-company-logo-avatar {
    .v-img__img {
      object-fit: contain !important;
    }
  }

  .subtitle-text {
    font-weight: 400;
    font-size: 16px;
    line-height: 24px;
    letter-spacing: 0;
  }

  .status-chip-days {
    background-color: #E7E7E7 !important;
    border: 0px;
  }

  .status-chip-warning {
    background-color: #FFEC88 !important;
    border: 0px;
  }

  .trash-filter-list {
    max-height: 70dvh;
    overflow-y: auto;
  }

  // Same checkboxes as the billings filter
  @media (max-width: 991px) {
    .trash-filter-list .v-checkbox-btn .v-selection-control__input .v-icon.iconify--custom {
      block-size: 24px !important;
      font-size: 24px !important;
      inline-size: 24px !important;
      color: #454545 !important;
    }
  }
</style>
<route lang="yaml">
  meta:
    action: view
    subject: trash
</route>