<script setup>

import { ref } from "vue";
import { useDisplay } from "vuetify";
import { themeConfig } from '@themeConfig'
import { useContactsStores } from '@/stores/useContacts'
import { openExternalLink } from '@/composables/useExternalLink'
import LoadingOverlay from "@/components/common/LoadingOverlay.vue";
import { openOrDownloadFile } from '@/composables/useFileDownload'
import modalWarningIcon from "@/assets/images/icons/alerts/modal-warning-icon.svg";
import PresetAvatarImage from "@/components/common/PresetAvatarImage.vue";
import ContactsApi from '@/api/contacts'

const { width: windowWidth } = useWindowSize();

const contactsStores = useContactsStores()
const emitter = inject("emitter")

const contacts = ref([])
const searchQuery = ref('')
const fileSearchQuery = ref('')
const order = ref('asc')
const rowPerPage = ref(10)
const currentPage = ref(1)
const totalPages = ref(1)
const totalContacts = ref(0)
const fileCurrentPage = ref(1);
const fileRowPerPage = ref(10);
const fileTotalPages = ref(1);
const totalFiles = ref(0);
const files = ref([]);
const isRequestOngoing = ref(true)
const isDialogOpen = ref(false)
const leaveContext = ref(null); // 'mobile' | 'route' | null
const showSelectedContact = ref(false);
const selectedContact = ref({})
const selectedContactType = ref({})
const selectedFile = ref({})
const hasLoaded = ref(false);
const isMobileActionDialogVisible = ref(false);

const types = ref({
    billings: 'Fakturor',
    agreements: 'Avtal',
    documents: 'Signerade dokumen',
    payouts: 'Swish-utbetalningar'
  });

const sectionEl = ref(null);

const advisor = ref({
  type: '',
  message: '',
  show: false
})

const { mdAndDown } = useDisplay();
const snackbarLocation = computed(() => mdAndDown.value ? "" : "top end");


// 👉 Computing pagination data
const paginationData = computed(() => {
  const firstIndex = contacts.value.length
    ? (currentPage.value - 1) * rowPerPage.value + 1
    : 0;
  const lastIndex =
    contacts.value.length + (currentPage.value - 1) * rowPerPage.value;
  return `${totalContacts.value} resultat`;
});

const filePaginationData = computed(() => {
  const firstIndex = files.value.length
    ? (fileCurrentPage.value - 1) * fileRowPerPage.value + 1
    : 0;
  const lastIndex =
    files.value.length + (fileCurrentPage.value - 1) * fileRowPerPage.value;
  return `${totalFiles.value} resultat`;
});

// 👉 watching current page
watchEffect(() => {
  if (currentPage.value > totalPages.value)
    currentPage.value = totalPages.value

    if (!isDialogOpen.value){
        selectedContact.value = {}
        selectedContactType.value = {}
    }
})
watchEffect(() => {
  if (fileCurrentPage.value > fileTotalPages.value)
    fileCurrentPage.value = fileTotalPages.value

    if (!isDialogOpen.value)
        selectedFile.value = {}
})

watchEffect(fetchData)

async function fetchData(cleanFilters = false) {

  if(cleanFilters === true) {
    searchQuery.value = ''
    fileSearchQuery.value = ''
    rowPerPage.value = -1
    currentPage.value = 1

    showSelectedContact.value = false
    selectedContact.value = {}
    selectedContactType.value = {}
    selectedFile.value = {}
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

watchEffect(fetchFileData)

async function fetchFileData(cleanFilters = false) {
  //No file data
  if(Object.keys(selectedContactType.value).length <= 0) return 

  if(cleanFilters === true) {
    fileSearchQuery.value = ''
    fileRowPerPage.value = 10
    fileCurrentPage.value = 1
  }

  let data = {
    id: selectedContact.value.id,
    file_type: selectedContactType.value.type,
    search: fileSearchQuery.value,
    orderByField: 'name',
    orderBy: order.value,
    limit: fileRowPerPage.value,
    page: fileCurrentPage.value
  }

  isRequestOngoing.value = fileSearchQuery.value !== '' ? false : true

  await contactsStores.fetchContactFiles(data)

  files.value = contactsStores.getFiles
  fileTotalPages.value = contactsStores.filesLastPage
  totalFiles.value = contactsStores.filesTotalCount

  isRequestOngoing.value = false
  hasLoaded.value = true
}

watchEffect(registerEvents)

function registerEvents() {
    emitter.on('cleanFilters', fetchData)
}

function showDownloadFolder(contactType, type) {
  selectedContactType.value = {}
  if (!contactType || !type) return

  showSelectedContact.value = false
  selectedContactType.value = {
    'type': type,
    'contactType': contactType
  }
}

const openLink = async function (selectedFile) {
  await openOrDownloadFile(themeConfig.settings.urlStorage + selectedFile.file)
}

const download = async(selectedFile) => {
  try {
    const response = await fetch(themeConfig.settings.urlbase + 'proxy-image?url=' + themeConfig.settings.urlStorage + selectedFile.file);
    const blob = await response.blob();
    
    const blobUrl = URL.createObjectURL(blob);

    const a = document.createElement('a');
    a.href = blobUrl;
    a.download = selectedFile.name;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);

  } catch (error) {
    console.error('Error:', error);
  }
};

const downloadSelectedZip = async (selContact, type) => {
  if (Object.keys(selContact).length <= 0)
    return

  isRequestOngoing.value = true

  try {
    const response = await ContactsApi.downloadZip({
      id: selContact.id,
      type: type
    })

    const zipBlob = new Blob([response.data], { type: 'application/zip' })
    const zipUrl = URL.createObjectURL(zipBlob)
    const link = document.createElement('a')

    link.href = zipUrl
    link.download = 'files.zip'
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(zipUrl)
  } catch (error) {
    let message = 'Det gick inte att ladda ner valda filer.'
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
  }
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

  fetchData(true)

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
        v-if="windowWidth >= 1024 || windowWidth < 1024 && !showSelectedContact && Object.keys(selectedContactType).length <= 0"
        class="d-flex gap-6 justify-space-between"
        :class="[
          windowWidth < 1024 ? 'flex-column' : 'flex-row',
          $vuetify.display.mdAndDown ? 'px-6 py-2' : 'pa-4'
        ]"
      >
        <div class="align-center font-blauer">
          <h2>Kontoarkiv <span v-if="hasLoaded && false">({{ totalContacts }})</span></h2>
        </div>
      </VCardTitle>

      <VCardText 
        v-if="windowWidth >= 1024 || windowWidth < 1024 && !showSelectedContact && Object.keys(selectedContactType).length <= 0"
        class="d-flex justify-space-between"
        :class="[
          windowWidth < 1024 ? 'flex-column' : 'flex-row',
          $vuetify.display.mdAndDown ? 'px-6 py-2' : 'px-4 py-2'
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

      <VDivider :class="$vuetify.display.mdAndDown ? 'd-none' : 'mt-2 mx-4'" />

      <!-- Mobile Back Button for Selected Contact -->
      <div 
        v-if="$vuetify.display.mdAndDown && Object.keys(selectedContact).length > 0 && showSelectedContact"
        class="to-back pa-4 w-100"
      >
        <VAvatar
          size="38"
          variant="outlined"
          class="border-0 bg-white"
          @click="fetchData(true)"
        >
          <VIcon icon="custom-chevron-left-timer" size="20" />
        </VAvatar>
        <span class="text-to-back ms-4">Kontoarkiv</span>
      </div>

      <!-- Mobile Back Button for Selected Contact Type -->
      <div 
        v-if="$vuetify.display.mdAndDown && Object.keys(selectedContactType).length > 0"
        class="to-back pa-4 w-100"
      >
        <VAvatar
          size="38"
          variant="outlined"
          class="border-0 bg-white"
          @click="selectedContactType = {}; showSelectedContact=true "
        >
          <VIcon icon="custom-chevron-left-timer" size="20" />
        </VAvatar>
        <span class="text-to-back ms-4">{{ selectedContact?.company }}</span>
      </div>

      <div class="col-12 d-flex flex-row">
        <!-- Archived Contacts Card -->
        <VCard 
          v-if="windowWidth >= 1024 || windowWidth < 1024 && !showSelectedContact && Object.keys(selectedContactType).length <= 0"
          class="card-fill ma-4"
          :class="$vuetify.display.mdAndDown ? '' : 'card-list'"
          :style="$vuetify.display.mdAndDown ? 'width: 100%' : 'width: 33.3333%'"
        >
          <VCardText
            class="d-flex align-center justify-space-between"
            :class="$vuetify.display.mdAndDown ? 'p-0' : 'pa-4'"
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
            :class="$vuetify.display.mdAndDown ? 'p-0' : 'px-4 py-0 gap-2'"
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
                      :class="selectedContact?.id === contact.id ? 'border-card-contact-selected' : 'border-card-contact'"
                      @click="selectedContact = contact; showSelectedContact = true; selectedContactType = {}"
                  >
                    <div 
                      class="d-flex align-center w-100 px-2 py-1"
                      :class="selectedContact?.id === contact.id ? 'bg-white' : ''"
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
                            {{ contact.full_name }} · Raderat {{ formatActivityDateTime(contact.deleted_at) }}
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
            class="expansion-panels pb-6 px-0"
            v-if="contacts.length && windowWidth < 1024"
          >
            <VExpansionPanel v-for="contact in contacts" :key="contact.id">
              <VExpansionPanelTitle
                collapse-icon="custom-chevron-right"
                expand-icon="custom-chevron-right"
                @click="selectedContact = contact; showSelectedContact = true; selectedContactType = {}"
              >
                <VCard
                    :key="contact.id"
                    flat
                    style="width: 100%;"
                    class="readonly-form d-flex flex-column pa-0 my-1"
                    :class="selectedContact?.id === contact.id ? 'border-card-contact-selected' : 'border-card-contact'"
                    @click="selectedContact = contact; showSelectedContact = true; selectedContactType = {}"
                >
                  <div 
                    class="d-flex align-center w-100 px-2 py-1"
                    :class="selectedContact?.id === contact.id ? 'bg-white' : ''"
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
                          {{ contact.full_name }} · Raderat {{ formatActivityDateTime(contact.deleted_at) }}
                        </span>
                    </div>
                  </div>
                </VCard>
              </VExpansionPanelTitle>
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
          v-if="Object.keys(selectedContact).length > 0 && showSelectedContact"
          class="card-fill ma-4"
          :style="$vuetify.display.mdAndDown ? 'width: 100%' : 'width: 66.3333%'"
        >
          <div class="d-flex gap-4">
            <div class="d-flex flex-row align-center font-blauer">
              <VIcon 
                v-if="!$vuetify.display.mdAndDown"
                icon="custom-archive" 
                size="24" 
              />
              
              <VAvatar
                v-else
                size="52"
                variant="tonal"
                class="me-3"
                rounded
              >
                <VImg
                  v-if="selectedContact.avatar"
                  style="border-radius: 50%"
                  :src="themeConfig.settings.urlStorage + selectedContact.avatar"
                />
                <PresetAvatarImage
                  v-else
                  :avatar-id="selectedContact?.avatar_id"
                />
              </VAvatar>

              <h2 class="ms-2 text-company-title">{{ selectedContact.company }}</h2>
            </div>
            
            <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-flex'"/>

            <VBtn
              v-if="windowWidth >= 1024"
              id="botonDesktop"
              class="btn-gradient"
              style="max-width: 200px;"
              @click="downloadSelectedZip(selectedContact, null)"
              block
            >
              <VIcon icon="custom-zip" size="24" />
              Ladda ner allt (ZIP)
            </VBtn>
          </div>

          <div class="contact-info-grid mt-2">
            <div 
              class="align-center text-contact-details contact-info-item"
              :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-3'"
            >
              <VIcon class="me-2" icon="custom-id" size="17" />
              Org.nr 
              <span>{{ selectedContact.organization_number }}</span>
            </div>

            <div 
              class="align-center text-contact-details contact-info-item"
              :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-3'"
            >
              <VIcon class="me-2" icon="custom-user-inlined" size="17" />
              <span>{{ selectedContact.full_name }}</span>
            </div>

            <div 
              class="align-center text-contact-details contact-info-item"
              :class="$vuetify.display.mdAndDown ? 'contact-info-col-8' : 'contact-info-col-4'"
            >
              <VIcon class="me-2" icon="custom-waste" size="17" />
              Raderat
              <span>{{ formatActivityDateTime(selectedContact.deleted_at) }}</span>
            </div>

            <div 
              class="align-center text-contact-details contact-info-item"
              :class="$vuetify.display.mdAndDown ? 'contact-info-col-4' : 'contact-info-col-2'"
            >
              <VIcon class="me-2" icon="custom-files" size="17" />
              <span>{{ selectedContact?.files_count }}</span>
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
              <span class="text-clean_at">{{ formatActivityDateTime(selectedContact.retention_until) }}</span>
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
                  @click="showDownloadFolder(selectedContact?.files_by_type?.billings, 'billings')"
                >
                  <VIcon icon="custom-download" size="18" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Fakturor</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.billings?.length ?? 0 }}</span> filer · PDF · 21 MB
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
                  @click="showDownloadFolder(selectedContact?.files_by_type?.agreements, 'agreements')"
                >
                  <VIcon icon="custom-download" size="18" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Avtal</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.agreements?.length ?? 0 }}</span> filer · PDF · 21 MB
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
                  @click="showDownloadFolder(selectedContact?.files_by_type?.documents, 'documents')"
                >
                  <VIcon icon="custom-download" size="18" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Signerade dokument</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.documents?.length ?? 0 }}</span> filer · PDF · 21 MB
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
                  @click="showDownloadFolder(selectedContact?.files_by_type?.payouts, 'payouts')"
                >
                  <VIcon icon="custom-download" size="18" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Swish-utbetalningar</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.payouts?.length ?? 0 }}</span> filer · PDF · 21 MB
                </span>
              </div>
            </VCard>
          </div>

          <div class="d-flex w-100 align-end mt-4">
            <VBtn
              v-if="windowWidth < 1024 "
              id="botonMobile"
              class="btn-gradient w-100"
              @click="downloadSelectedZip(selectedContact, null)"
              block
            >
              <VIcon icon="custom-zip" size="24" />
              Ladda ner allt (ZIP)
            </VBtn>
          </div>
        </VCard>  

        <!-- Archived Contacts Files -->
        <VCard 
          v-if="Object.keys(selectedContactType).length > 0"
          class="card-fill ma-4 pb-0"
          :style="$vuetify.display.mdAndDown ? 'width: 100%' : 'width: 66.3333%'"
          style="border-top-left-radius: 0 !important"
        >
          <div 
            v-if="!$vuetify.display.mdAndDown"
            class="d-flex flex-row gap-2 align-center"
          >  
            <span class="text-breadcrumb"> {{ selectedContact.company }}</span>
            <VIcon icon="custom-chevron-right-timer" size="14" />
            <span class="text-breadcrumb">{{ types[selectedContactType?.type] }}</span>
          </div>

          <div class="d-flex gap-4">
            <div class="d-flex flex-row align-center font-blauer">
              <VIcon icon="custom-dokument-ilager" size="24" />
              <h2 class="ms-2 text-company-title">{{ types[selectedContactType?.type] }}</h2>
              <br />
            </div>
            
            <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-flex'"/>

            <VBtn
              v-if="windowWidth >= 1024"
              class="btn-gradient"
              style="max-width: 200px;"
              @click="downloadSelectedZip(selectedContact, selectedContactType?.type)"
              block
            >
              <VIcon icon="custom-zip" size="24" />
              Ladda ner mapp
            </VBtn>

            
          </div>

          <VCardText
            class="d-flex align-center justify-space-between gap-1"
            :class="$vuetify.display.mdAndDown ? 'py-2 px-0' : 'px-0 py-2'"
          >
            <span class="text-selected-type-desc">{{ files.length }} filer · PDF</span>
          </VCardText>

          <VCardText
            class="d-flex align-center justify-space-between gap-1"
            :class="$vuetify.display.mdAndDown ? 'p-0' : 'py-4 px-0'"
          >
            <!-- 👉 Search  -->
            <div class="search">
              <VTextField v-model="fileSearchQuery" placeholder="Sök" clearable />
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

          <VCard 
            class="card-fill mt-4"
            :class="$vuetify.display.mdAndDown ? '' : 'border-card-files'"
            style="width: 100%;"
          >
            <VTable
                
              v-show="files.length"
              class="px-0 pb-6 text-no-wrap"
            >
              <!-- 👉 table body -->
              <tbody>
                <tr 
                  v-for="file in files"
                  :key="file.id"
                  style="height: 3rem;"
                >

                  <td> 
                    <div class="d-flex flex-row gap-2 align-center my-2 ms-2">
                      <VAvatar
                        size="40"
                        variant="tonal"
                        class=""
                        rounded
                      >
                        <VIcon icon="custom-pdf" size="24" />
                      </VAvatar>

                      <div class="d-flex flex-column gap-1">
                          <span class="text-files">{{ file.name }}</span>
                      </div>
                    </div>

                  </td>

                  <!-- 👉 Actions -->
                  <td style="width: auto;">  
                    <div class="d-flex gap-2 justify-end my-2 me-2">
                      <VBtn 
                        icon variant="text" 
                        class="btn-white"
                        @click="openLink(file)"
                      >
                        <VIcon icon="custom-eye" size="22" />
                      </VBtn>

                      <VBtn 
                        icon variant="text" 
                        class="btn-white"
                        @click="download(file)"
                      >
                        <VIcon icon="custom-download" size="22" />
                      </VBtn>
                    </div>
                  </td>
                </tr>
              </tbody>
            </VTable>

            <VCardText
              v-if="files.length"
              :class="windowWidth < 1024 ? 'd-block' : 'd-flex'"
              class="align-center flex-wrap gap-4 pt-0 px-6"
            >
              <span class="text-pagination-results">
                {{ filePaginationData }}
              </span>

              <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-block'" />

              <VPagination
                v-model="fileCurrentPage"
                size="small"
                :total-visible="4"
                :length="fileTotalPages"
                next-icon="custom-chevron-right"
                prev-icon="custom-chevron-left"
              />
            </VCardText>
          </VCard>

          <div class="d-flex w-100 align-end">
            <VBtn
              v-if="windowWidth < 1024 "
              class="btn-gradient w-100"
              @click="downloadSelectedZip(selectedContact, selectedContactType?.type)"
              block
            >
              <VIcon icon="custom-zip" size="24" />
              Ladda ner mapp
            </VBtn>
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

  .card-fill {
    padding-bottom: 0 !important;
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
  // .contact-info-col-6 {
  //   width: 100%;
  //   grid-template-columns: repeat(12, 1fr);
  // }

  // .contact-info-col-4 {
  //   width: 100%;
  //   grid-template-columns: repeat(12, 1fr);
  // }

  // .contact-info-col-3 {
  //   width: 100%;
  //   grid-template-columns: repeat(12, 1fr);
  // }

  // .contact-info-col-2 {
  //   width: 100%;
  //   grid-template-columns: repeat(12, 1fr);
  // }

  .contact-info-item.contact-info-col-2 {
    grid-column: span 2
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

  .contact-info-item.contact-info-col-8 {
    grid-column: span 8;
  }

  .border-card-comment {
    border: 2px solid #E7E7E7;
    border-radius: 24px !important;
  }

  .border-card-files {
    border: 1.5px solid #E3ECE8;
    border-radius: 20px !important;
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

  .text-breadcrumb {
    font-weight: 500;
    font-size: 13.5px;
    color: #00949B;
  }

  .text-selected-type-desc {
    font-weight: 400;
    font-size: 13.5px;
    color: #4F5D58;
  }

  .text-files {
    font-weight: 500;
    font-size: 14.5px;
    color: #1C2925;
  }

  body .v-layout .v-application__wrap .v-expansion-panels.expansion-panels .v-expansion-panel {
    background-color: #FFFFFF !important;
  }

  .to-back {
    background-color: #EAFBF3;
  }
  .text-to-back {
    font-weight: 500;
    font-size: 15px;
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
    padding-right: 0;
    padding-left: 0;
  }

  
</style>

<route lang="yaml">
  meta:
    action: view
    subject: contacts
</route>