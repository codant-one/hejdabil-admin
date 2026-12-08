<script setup>

import { ref } from "vue";
import { useDisplay } from "vuetify";
import { themeConfig } from '@themeConfig'
import { useContactsStores } from '@/stores/useContacts'
import { buildPdfTopHeader } from '@/@core/utils/pdfHeaderTemplate'
import { excelParser } from '@/plugins/csv/excelParser'
import { openExternalLink } from '@/composables/useExternalLink'
import AddNewBrandDrawer from './AddNewBrandDrawer.vue' 
import AddNewBrandMobile from './AddNewBrandMobile.vue' 
import LoadingOverlay from "@/components/common/LoadingOverlay.vue";
import InUseDialog from "@/components/dialogs/InUseDialog.vue";
import html2pdf from 'html2pdf.js';
import modalWarningIcon from "@/assets/images/icons/alerts/modal-warning-icon.svg";
import PresetAvatarImage from "@/components/common/PresetAvatarImage.vue";

const { width: windowWidth } = useWindowSize();

const contactsStores = useContactsStores()
const emitter = inject("emitter")

const contacts = ref([])
const searchQuery = ref('')
const order = ref('asc')
const rowPerPage = ref(10)
const currentPage = ref(1)
const totalPages = ref(1)
const totalContacts = ref(0)
const isRequestOngoing = ref(true)
const isAddNewBrandDrawerVisible = ref(false)
const isDialogOpen = ref(false)
const isConfirmDeleteDialogVisible = ref(false)
const isInUseDialogVisible = ref(false)
const inUseBy = ref('')
const isBrandFormEdited = ref(false);
const isConfirmLeaveVisible = ref(false);
const leaveContext = ref(null); // 'mobile' | 'route' | null
const selectedContact = ref({})
const hasLoaded = ref(false);
const isMobileActionDialogVisible = ref(false);
const addNewBrandDrawerRef = ref(null);
const addNewBrandMobileRef = ref(null);
const COMPANY_STORAGE_KEY = 'clients_company_snapshot';

const exporteraMobile = ref(false);

const readCachedCompany = () => {
  try {
    const cached = localStorage.getItem(COMPANY_STORAGE_KEY);
    if (!cached) return {};

    const parsed = JSON.parse(cached);
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
};

const company = ref(readCachedCompany())

const setCompany = (value) => {
  const normalized = value && typeof value === 'object' ? { ...value } : {};
  company.value = normalized;
  localStorage.setItem(COMPANY_STORAGE_KEY, JSON.stringify(normalized));
};

const sectionEl = ref(null);

const advisor = ref({
  type: '',
  message: '',
  show: false
})

const { mdAndDown } = useDisplay();
const snackbarLocation = computed(() => mdAndDown.value ? "" : "top end");

const normalizeLogoPath = value => {
  if (!value || typeof value !== 'string')
    return null

  const trimmed = value.trim()
  if (!trimmed || trimmed === 'null' || trimmed === 'undefined')
    return null

  return trimmed
}

// const getContactLogoUrl = contact => {
//   const normalizedLogo = normalizeLogoPath(contact?.avatar)
//   return normalizedLogo ? `${themeConfig.settings.urlStorage}${normalizedLogo}` : null
// }

// const hasContactLogo = contact => Boolean(getContactLogoUrl(contact))


// 👉 Computing pagination data
const paginationData = computed(() => {
  const firstIndex = contacts.value.length
    ? (currentPage.value - 1) * rowPerPage.value + 1
    : 0;
  const lastIndex =
    contacts.value.length + (currentPage.value - 1) * rowPerPage.value;
  return `${totalContacts.value} resultat`;
});

// 👉 watching current page
watchEffect(() => {
  if (currentPage.value > totalPages.value)
    currentPage.value = totalPages.value

    if (!isAddNewBrandDrawerVisible.value && !isDialogOpen.value)
        selectedContact.value = {}
})

watchEffect(fetchData)

async function fetchData(cleanFilters = false) {

  if(cleanFilters === true) {
    searchQuery.value = ''
    rowPerPage.value = -1
    currentPage.value = 1
  }

  let data = {
    search: searchQuery.value,
    orderByField: 'company',
    orderBy: order.value,
    limit: rowPerPage.value,
    page: currentPage.value
  }

  isRequestOngoing.value = searchQuery.value !== '' ? false : true

  await contactsStores.fetchContacts(data)

  contacts.value = contactsStores.getContacts
  totalPages.value = contactsStores.last_page
  totalContacts.value = contactsStores.contactsTotalCount

  isRequestOngoing.value = false
  hasLoaded.value = true
}

watchEffect(registerEvents)

function registerEvents() {
    emitter.on('cleanFilters', fetchData)
}


const downloadPDF = async () => {
  exporteraMobile.value = false
  isRequestOngoing.value = true
  const pdfFontFamily = "'Gelion Regular', 'DM Sans', sans-serif"

  const escapeHtml = value => String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;')

  let pdfContainer = null

  try {
    const data = {
      limit: -1 ,
      orderByField: "id",
      orderBy: "desc"
    }

    await contactsStores.fetchContacts(data)

    if (document.fonts?.load) {
      await Promise.all([
        document.fonts.load(`400 12px ${pdfFontFamily}`),
        document.fonts.load(`600 32px ${pdfFontFamily}`),
      ])
    }

    const rows = contactsStores.getContacts.map(element => ({
      id: element.id,
      name: element.name,
      url: element.url
    }))

    const { headerMarkup } = await buildPdfTopHeader({
      company: company.value,
      title: 'Märke',
      themeConfig,
      escapeHtml,
      showCompanyDetailsWhenLogo: true,
    })

    const rowsMarkup = rows.map(item => `
      ${(() => {
        return `
      <tr style="height: 48px;">
        <td style="width: 10%; padding: 0 12px; border-bottom: 1px solid #E7E7E7; text-align: center; vertical-align: middle;">${escapeHtml(item.id)}</td>
        <td style="width: 50%; padding: 0 8px; border-bottom: 1px solid #E7E7E7; text-align: center; vertical-align: middle;">${escapeHtml(item.name)}</td>
        <td style="width: 40%; padding: 0 8px; border-bottom: 1px solid #E7E7E7; text-align: center; vertical-align: middle;">${escapeHtml(item.url)}</td>
      </tr>
    `
      })()}
    `).join('')

    pdfContainer = document.createElement('div')
    pdfContainer.innerHTML = `
      <div style="font-family: ${pdfFontFamily} !important; color: #454545; background-color: #FFFFFF; letter-spacing: 0; width: 100%;">
        <table style="width: 100%; border-spacing: 0; border-collapse: separate; font-size: 12px; font-weight: 400;">
          <tbody>
            <tr>
              <td>
                ${headerMarkup}

                <table style="width: 100%; table-layout: fixed; border-spacing: 0; border-collapse: separate; margin-top: 10px; font-family: ${pdfFontFamily} !important; font-size: 12px;">
                  <thead>
                    <tr style="height: 48px;">
                      <td style="text-align: center; width: 10%; padding: 0 12px; border-top-left-radius: 32px; border-bottom-left-radius: 32px; background-color: #F6F6F6; font-weight: 400; vertical-align: middle;">Id</td>
                      <td style="text-align: center; width: 50%; padding: 0 8px; background-color: #F6F6F6; font-weight: 400; vertical-align: middle;">Namn</td>
                      <td style="text-align: center; width: 40%; padding: 0 8px; border-top-right-radius: 32px; border-bottom-right-radius: 32px; background-color: #F6F6F6; font-weight: 400; vertical-align: middle;">Hemsida</td>
                    </tr>
                  </thead>
                  <tbody>
                    ${rowsMarkup}
                  </tbody>
                </table>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    `
    
    document.body.appendChild(pdfContainer)

    await html2pdf()
      .set({
        margin: [12, 10, 12, 10],
        filename: 'märke.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, useCORS: true, backgroundColor: '#FFFFFF' },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' },
        pagebreak: { mode: ['css', 'legacy'] },
      })
      .from(pdfContainer)
      .save()
  } finally {
    if (pdfContainer?.parentNode)
      pdfContainer.parentNode.removeChild(pdfContainer)

    isRequestOngoing.value = false
  }

}

const downloadCSV = async () => {
  exporteraMobile.value = false
  isRequestOngoing.value = true

  let data = { limit: -1 }

  await contactsStores.fetchContacts(data)

  let dataArray = [];
      
  contactsStores.getContacts.forEach(element => {

    let data = {
      ID: element.id,
      NAMN: element.name,
      HEMSIDA: element.url
    }
          
    dataArray.push(data)
  })

  excelParser()
    .exportDataFromJSON(dataArray, "märke", "csv");

  isRequestOngoing.value = false

}

// Intercept mobile dialog outside-click close
const handleMobileDialogUpdate = (val) => {
  if (val === false && isBrandFormEdited.value) {
    // keep dialog open and show confirm
    isDialogOpen.value = true;
    isConfirmLeaveVisible.value = true;
    leaveContext.value = 'mobile';
    return;
  }
  isDialogOpen.value = val;
};

// Guard route changes if client creation form has unsaved changes
onBeforeRouteLeave((to, from, next) => {
  if (isBrandFormEdited.value && (isAddNewBrandDrawerVisible.value || isDialogOpen.value)) {
    isConfirmLeaveVisible.value = true;
    nextRoute = next;
    leaveContext.value = 'route';
  } else {
    next();
  }
});

const confirmLeave = () => {
  isConfirmLeaveVisible.value = false;
  if (leaveContext.value === 'route' && nextRoute) {
    isAddNewBrandDrawerVisible.value = false;
    isDialogOpen.value = false;
    isBrandFormEdited.value = false;
    const go = nextRoute;
    nextRoute = null;
    leaveContext.value = null;
    go();
    return;
  }
  if (leaveContext.value === 'mobile') {
    isDialogOpen.value = false;
    isBrandFormEdited.value = false;
  }
  leaveContext.value = null;
};

const cancelLeave = () => {
  isConfirmLeaveVisible.value = false;
  if (leaveContext.value === 'route' && nextRoute) {
    nextRoute(false);
    nextRoute = null;
  }
  leaveContext.value = null;
};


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
  <section class="page-section" ref="sectionEl">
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
      <VCardTitle
        class="d-flex gap-6 justify-space-between"
        :class="[
          windowWidth < 1024 ? 'flex-column' : 'flex-row',
          $vuetify.display.mdAndDown ? 'pa-6' : 'pa-4'
        ]"
      >
        <div class="align-center font-blauer">
          <h2>Kontoarkiv <span v-if="hasLoaded">({{ totalContacts }})</span></h2>
        </div>
      </VCardTitle>

      <VCardText 
        class="d-flex gap-6 justify-space-between"
        :class="[
          windowWidth < 1024 ? 'flex-column' : 'flex-row',
          $vuetify.display.mdAndDown ? 'px-6' : 'px-4'
        ]"
      >
        <div class="settings-layout__sidebar">
          <div class="d-flex flex-column gap-4">
            <span class="text-settings">
              Visa alla skickade SMS per konto — inklusive status, mottagare, ursprung och avsändare.
            </span>
          </div>
        </div>
        <div class="settings-layout__content"> </div>
      </VCardText>

      <VDivider :class="$vuetify.display.mdAndDown ? 'm-0' : 'mt-2 mx-4'" />

      <div class="col-12 d-flex flex-row">
        <!-- Archived Contacts Card -->
        <VCard 
          class="card-fill card-list ma-4"
          :style="$vuetify.display.mdAndDown ? 'width: 100%' : 'width: 33.3333%'"
        >
          <VCardText
            class="d-flex align-center justify-space-between gap-1"
            :class="$vuetify.display.mdAndDown ? 'p-6' : 'pa-4 gap-2'"
          >
            <!-- 👉 Search  -->
            <div class="search">
              <VTextField v-model="searchQuery" placeholder="Sök" clearable />
            </div>

            <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-block'" />

            <!-- <div
              v-if="!$vuetify.display.mdAndDown"
              class="d-flex align-center visa-select"
            >
              <span class="text-no-wrap pr-4">Visa</span>
              <VSelect
                v-model="rowPerPage"
                class="custom-select-hover"
                :items="[10, 20, 30, 50]"
              />
            </div> -->
          </VCardText>

          <VCardText
            class="d-flex align-center justify-space-between gap-1"
            :class="$vuetify.display.mdAndDown ? 'p-6 pt-0' : 'px-4 py-0 gap-2'"
          >
            <!-- 👉 totals  -->
            <div class="text-gunmetal">
              {{ totalContacts }} konton
            </div>

            <VSpacer class='d-block' />

            <!-- 👉 order  -->
            <VBtn
              v-if="hasLoaded"
              class="btn-transparent px-3"
              @click="order = order === 'asc' ? 'desc' : 'asc'"
            >
              <VIcon icon="custom-sort" size="24" color="#6E9383"/>
              <span class="text-gunmetal-3">Senast</span>
            </VBtn>
          </VCardText>

          <VDivider :class="$vuetify.display.mdAndDown ? 'm-0' : 'mt-2 mx-4'" />

          <VTable
            v-if="!$vuetify.display.mdAndDown"
            v-show="contacts.length"
            class="px-4 pt-4 pb-6 text-no-wrap"
          >
            <!-- 👉 table head -->
            <thead class="d-none">
              <tr>
                <th class="d-flex align-center justify-end w-100" scope="col"> <span class="pe-4">{{ totalContacts }}</span> </th>
              </tr>
            </thead>
            <!-- 👉 table body -->
            <tbody v-show="contacts.length">
              <tr v-for="contact in contacts" :key="contact.id" style="height: 3rem;">
                <td class="border-0"> 
                  <VCard
                      :key="contact.id"
                      flat
                      style="width: 100%;"
                      class="readonly-form d-flex flex-column pa-0 my-1"
                      :class="selectedContact === contact.id ? 'border-card-contact-selected' : 'border-card-contact'"
                      @click="selectedContact = contact.id"
                  >
                    <div 
                      class="d-flex align-center w-100 px-2 py-1"
                      :class="selectedContact === contact.id ? 'bg-white' : ''"
                    >
                      <VAvatar
                        size="38"
                        variant="tonal"
                        class="me-3"
                        rounded
                      >
                        <VImg
                          v-if="contact.avatar"
                          style="border-radius: 50%"
                          :src="themeConfig.settings.urlStorage + contact.avatar"
                        />
                        <PresetAvatarImage
                          v-else
                          :avatar-id="contact?.avatar_id"
                        />
                      </VAvatar>

                      <div class="d-flex flex-column gap-1">
                          <span class="text-company">{{ contact.company }}</span>
                          <span class="text-supplier">
                            {{ contact.full_name }} Raderat {{ formatActivityDateTime(contact.deleted_at) }}
                          </span>
                      </div>
                    </div>
                  </VCard>
                </td>
                
              </tr>
            </tbody>
            <!-- 👉 table footer  -->

          </VTable>

          <div
            v-if="!isRequestOngoing && hasLoaded && !contacts.length"
            class="empty-state"
            :class="$vuetify.display.mdAndDown ? 'px-6 py-0' : 'pa-4'"
          >
            <VIcon
              :size="$vuetify.display.mdAndDown ? 80 : 120"
              icon="custom-f-car-2"
            />
            <div class="empty-state-content">
              <div class="empty-state-title">Inga kontakter har lagts till ännu</div>
              <div class="empty-state-text">
                Lägg till dina kontakter för att enkelt kunna organisera och hantera ditt kontaktnätverk.
              </div>
            </div>
          </div>

          <VExpansionPanels
            class="expansion-panels pb-6 px-6"
            v-if="contacts.length && windowWidth < 1024"
          >
            <VExpansionPanel v-for="contact in contacts" :key="contact.id">
              <VExpansionPanelTitle
                collapse-icon="custom-chevron-right"
                expand-icon="custom-chevron-down"
              >
                <VCard
                    :key="contact.id"
                    flat
                    style="width: 100%;"
                    class="readonly-form d-flex flex-column pa-0 my-1"
                    :class="selectedContact === contact.id ? 'border-card-contact-selected' : 'border-card-contact'"
                    @click="selectedContact = contact.id"
                >
                  <div 
                    class="d-flex align-center w-100 px-2 py-1"
                    :class="selectedContact === contact.id ? 'bg-white' : ''"
                  >
                    <VAvatar
                      size="38"
                      variant="tonal"
                      class="me-3"
                      rounded
                    >
                      <VImg
                        v-if="contact.avatar"
                        style="border-radius: 50%"
                        :src="themeConfig.settings.urlStorage + contact.avatar"
                      />
                      <PresetAvatarImage
                        v-else
                        :avatar-id="contact?.avatar_id"
                      />
                    </VAvatar>

                    <div class="d-flex flex-column gap-1">
                        <span class="text-company">{{ contact.company }}</span>
                        <span class="text-supplier">
                          {{ contact.full_name }} Raderat {{ formatActivityDateTime(contact.deleted_at) }}
                        </span>
                    </div>
                  </div>
                </VCard>
              </VExpansionPanelTitle>
              
              <VExpansionPanelText>
                <div class="mb-6">
                  <div class="expansion-panel-item-label">#ID</div>
                  <div class="expansion-panel-item-value">{{ contact.id }}</div>
                </div>
              </VExpansionPanelText>
            </VExpansionPanel>
          </VExpansionPanels>
        
          <!-- <VCardText
            v-if="contacts.length"
            :class="windowWidth < 1024 ? 'd-block' : 'd-flex'"
            class="align-center flex-wrap gap-4 pt-0 px-6"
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
          
          </VCardText> -->
        </VCard>

        <!-- Archived Contacts Details -->
        <VCard 
          class="card-fill ma-4"
          :style="$vuetify.display.mdAndDown ? 'width: 100%' : 'width: 66.3333%'"
        >
          <div class="d-flex gap-4">
            <div class="d-flex flex-row align-center font-blauer">
              <VIcon icon="custom-archive" size="24" />
              <h2 class="ms-2 text-company-title">Pa Borrar 1</h2>
            </div>
            
            <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-flex'"/>

            <VBtn
              v-if="windowWidth >= 1024"
              class="btn-gradient"
              style="max-width: 200px;"
              block
              :to="{ name: 'dashboard-admin-suppliers-add' }"
            >
              <VIcon icon="custom-zip" size="24" />
              Ladda ner allt (ZIP)
            </VBtn>

            <VBtn
              v-if="windowWidth < 1024 "
              class="btn-gradient"
              block
              :to="{ name: 'dashboard-admin-suppliers-add' }"
            >
              <VIcon icon="custom-zip" size="24" />
              Ladda ner allt (ZIP)
            </VBtn>
          </div>

          <div class="contact-info-grid mt-2">
            <div class="align-center text-contact-details contact-info-item contact-info-col-3">
              <VIcon class="me-2" icon="custom-id" size="17" />
              Org.nr 
              <span>556015-1074</span>
            </div>

            <div class="align-center text-contact-details contact-info-item contact-info-col-3">
              <VIcon class="me-2" icon="custom-user-inlined" size="17" />
              <span>Fatima</span>
            </div>

            <div class="align-center text-contact-details contact-info-item contact-info-col-3">
              <VIcon class="me-2" icon="custom-waste" size="17" />
              Raderat
              <span>27 sep 2026 </span>
            </div>

            <div class="align-center text-contact-details contact-info-item contact-info-col-3">
              <VIcon class="me-2" icon="custom-files" size="17" />
              <span>777</span>
              filer
            </div>
          </div>

          <VCard 
            class="card-fill card-list mt-4 px-4 py-4 pb-4 align-center"
            style="width: 100%;"
          >
            <div class="w-100 pb-4">
              <VIcon class="me-2" icon="custom-shield" size="17" />
              Arkivet sparas enligt lagstadgad lagringstid och raderas automatiskt.
              <span class="text-clean_at">31 dec 2033</span>
            </div>
          </VCard>
          
          <div class="contact-info-grid mt-2">
            <VCard
                flat
                class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
                :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
            >
              <div 
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  size="52"
                  variant="tonal"
                  class=""
                  rounded
                >
                  <VIcon icon="custom-factura" size="24" />
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class=""
                >
                  <VIcon icon="custom-download" size="18" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Fakturor</span>
                <span class="text-contact-details">
                  <span>54</span> filer · PDF · 21 MB
                </span>
              </div>
            </VCard>

            <VCard
                flat
                class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
                :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
            >
              <div 
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  size="52"
                  variant="tonal"
                  class=""
                  rounded
                >
                  <VIcon icon="custom-contract" size="24" />
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class=""
                >
                  <VIcon icon="custom-download" size="18" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Avtal</span>
                <span class="text-contact-details">
                  <span>36</span> filer · PDF · 21 MB
                </span>
              </div>
            </VCard>

            <VCard
                flat
                class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
                :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
            >
              <div 
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  size="52"
                  variant="tonal"
                  class=""
                  rounded
                >
                  <VIcon icon="custom-signature" size="24" />
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class=""
                >
                  <VIcon icon="custom-download" size="18" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Signerade dokument</span>
                <span class="text-contact-details">
                  <span>19</span> filer · PDF · 21 MB
                </span>
              </div>
            </VCard>

            <VCard
                flat
                class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
                :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
            >
              <div 
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  size="52"
                  variant="tonal"
                  class=""
                  rounded
                >
                  <VIcon icon="custom-swish" size="24" />
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class=""
                >
                  <VIcon icon="custom-download" size="18" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Swish-utbetalningar</span>
                <span class="text-contact-details">
                  <span>13</span> filer · PDF · 21 MB
                </span>
              </div>
            </VCard>
          </div>
        </VCard>  
      </div>
    </VCard>


  </section>
</template>

<style lang="scss" scoped>

  :deep(.clients-pending-mobile-fullscreen) {
    inset: 0 !important;
    margin: 0 !important;
    width: 100vw !important;
    height: 100dvh !important;
    max-width: 100vw !important;
    max-height: 100dvh !important;
    border-radius: 0 !important;
  }

  :deep(.clients-pending-mobile-fullscreen > .v-card) {
    width: 100%;
    height: 100%;
    max-height: 100%;
    border-radius: 0 !important;
    overflow-y: auto;
  }

  .bottom-sheet-card {
    border-radius: 20px 20px 0 0;
    width: 100%;
    max-height: 75vh;
    overflow-y: auto;
  }

  .card-list {
    border-radius: 22px;
    background-color: #F5FAF8;
  }

  .search {
    width: 100% !important;
  }

  .v-table{
    background-color: transparent !important;
  }

  .text-company-title {
    font-weight: 700;
    font-size: 29px;
    color: #1C2925;
  }

  .text-company {
    font-weight: 600;
    font-size: 14px;
    color: #1C2925;
  }

  .text-supplier {
    font-weight: 400;
    font-size: 12.5px;
    color: #6E9383;
  }

  .text-doc-type {
    font-weight: 600;
    font-size: 16px;
    color: #1C2925;
  }

  .border-card-contact-selected {
    /* Set your border size and make it transparent */
    border: 2px solid transparent;
    border-radius: 14px !important;
    
    /* Layer 1 (top): Solid inner background color */
    /* Layer 2 (bottom): The actual gradient */
    background-image: linear-gradient( #F5F8F6, #F5F8F6, #F5F8F6), 
                        linear-gradient(to right, #57F287, #00BEB0, #00FFFF);
    
    /* Map backgrounds to the right boxes */
    background-origin: border-box;
    background-clip: padding-box, border-box;
  }

  .border-card-contact{
    background-color: transparent;
    border: 0px solid transparent;
  }

  .contact-info-grid {
    display: grid;
    gap: 8px; /* Add some spacing between grid items */
    grid-template-columns: repeat(12, 1fr);
  }
  .contact-info-col-6 {
    width: 100%;
    grid-template-columns: repeat(12, 1fr);
  }

  .contact-info-col-4 {
    width: 100%;
    grid-template-columns: repeat(12, 1fr);
  }

  .contact-info-col-3 {
    width: 100%;
    grid-template-columns: repeat(12, 1fr);
  }

  .contact-info-col-2 {
    width: 100%;
    grid-template-columns: repeat(12, 1fr);
  }

  .contact-info-item.contact-info-col-3 {
    grid-column: span 3;
  }

  .contact-info-item.contact-info-col-4 {
    grid-column: span 4;
  }

  .contact-info-item.contact-info-col-6 {
    grid-column: span 6;
  }

  .border-card-comment {
    border: 2px solid #E7E7E7;
    border-radius: 24px !important;
  }

  .text-contact-details{
    font-weight: 400;
    font-size: 13px;
    color: #6E9383;
  }

  .text-clean_at {
    font-weight: 600;
    font-size: 13.5px;
    color: #2F5148;
  }

</style>

<style lang="scss">
  .search .v-field__outline {
    z-index: -1;
  }

  .search .v-input.v-text-field .v-input__control .v-field .v-field__outline .v-field__outline__start,
  .search .v-input.v-text-field .v-input__control .v-field .v-field__outline .v-field__outline__end {
    background-color: #FFFFFF !important;
  }
</style>

<route lang="yaml">
  meta:
    action: view
    subject: brands
</route>