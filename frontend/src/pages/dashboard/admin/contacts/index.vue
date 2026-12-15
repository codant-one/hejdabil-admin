<script setup>

import { ref } from "vue";
import { useDisplay } from "vuetify";
import { themeConfig } from '@themeConfig'
import { useContactsStores } from '@/stores/useContacts'
import { openOrDownloadFile } from '@/composables/useFileDownload'
import { avatarText, formatDateSimple, formatFileSize } from '@/@core/utils/formatters'
import { resolveArchivedFileStatus } from '@/@core/utils/status'
import LoadingOverlay from "@/components/common/LoadingOverlay.vue";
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
const showSelectedContact = ref(false);
const selectedContact = ref({})
const selectedContactType = ref({})
const selectedFile = ref({})
const hasLoaded = ref(false);

const types = ref({
  billings: 'Fakturor',
  agreements: 'Avtal',
  documents: 'E-signering',
  payouts: 'Swish',
  invoices: 'Fakturahistorik'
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

  const refreshedContact = contacts.value.find(contact => contact.id === selectedContact.value.id)
  if (refreshedContact) {
    selectedContact.value = refreshedContact
  } else if (windowWidth.value >= 1024) {
    selectedContact.value = contacts.value[0] ?? {}
    showSelectedContact.value = contacts.value.length > 0
    selectedContactType.value = {}
  }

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
    const sectionName = type === 'documents' ? 'dokument' : types.value[type]
    const fileName = [selContact.full_name, type ? sectionName : null]
      .filter(Boolean)
      .join('-')
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/[^a-z0-9-]/g, '-')
      .replace(/-+/g, '-')
      .replace(/^-|-$/g, '')

    link.download = `${fileName}.zip`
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
    ? 'Idag'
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

    <VCard
      class="card-fill contacts-card d-flex flex-column"
      :class="{
        'contacts-card-content-mobile': mdAndDown && (
          (Object.keys(selectedContact).length > 0 && showSelectedContact)
          || Object.keys(selectedContactType).length > 0
        ),
      }"
    >
      <VCardTitle
        v-if="windowWidth >= 1024 || windowWidth < 1024 && !showSelectedContact && Object.keys(selectedContactType).length <= 0"
        class="d-flex flex-column gap-2"
        :class="[
          $vuetify.display.mdAndDown ? 'pa-6' : 'pa-4'
        ]"
      >
        <div class="align-center font-blauer">
          <h2>Kontoarkiv <span v-if="hasLoaded && false">({{ totalContacts }})</span></h2>
        </div>

        <div class="contact-layout__sidebar">
          <div class="d-flex flex-column gap-4">
            <span class="text-contact">
              Data från raderade konton, sparad per konto och modul.
            </span>
          </div>
        </div>
      </VCardTitle>

      <VDivider :class="$vuetify.display.mdAndDown ? 'd-none' : 'mx-4'" />

      <!-- Mobile Back Button for Selected Contact -->
      <div 
        v-if="$vuetify.display.mdAndDown && Object.keys(selectedContact).length > 0 && showSelectedContact"
        class="to-back pa-4 w-100 d-flex align-center"
      >
        <VAvatar
          size="38"
          variant="flat"
          color="#FFFFFF"
          class="border-0"
          @click="fetchData(true)"
        >
          <VIcon icon="custom-chevron-left-timer" size="20" />
        </VAvatar>
        <span class="text-to-back ms-4">Kontoarkiv</span>
      </div>

      <!-- Mobile Back Button for Selected Contact Type -->
      <div 
        v-if="$vuetify.display.mdAndDown && Object.keys(selectedContactType).length > 0"
        class="to-back pa-4 w-100 d-flex align-center"
      >
        <VAvatar
          size="38"
          variant="flat"
          color="#FFFFFF"
          class="border-0"
          @click="selectedContactType = {}; showSelectedContact=true "
        >
          <VIcon icon="custom-chevron-left-timer" size="20" />
        </VAvatar>
        <span class="text-to-back ms-4">{{ selectedContact?.company }}</span>
      </div>

      <div class="d-flex flex-row flex-grow-1">
        <!-- Archived Contacts Card -->
        <VCard 
          v-if="windowWidth >= 1024 || windowWidth < 1024 && !showSelectedContact && Object.keys(selectedContactType).length <= 0"
          class="card-fill d-flex flex-column"
          :class="$vuetify.display.mdAndDown ? 'mx-4' : 'card-list ma-4'"
          :style="$vuetify.display.mdAndDown ? 'width: 100%' : 'width: 33.3333%'"
        >
          <VCardText
            class="d-flex align-center justify-space-between flex-grow-0"
            :class="$vuetify.display.mdAndDown ? 'p-0' : 'pa-4 pb-2'"
          >
            <!-- 👉 Search  -->
            <div class="search">
              <VTextField v-model="searchQuery" placeholder="Sök" clearable />
            </div>

            <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-block'" />
          </VCardText>

          <VCardText
            class="d-flex align-center justify-space-between gap-1 flex-grow-0"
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
              class="btn-transparent px-3 my-1"
              @click="order = order === 'asc' ? 'desc' : 'asc'"
            >
              <VIcon icon="custom-sort" size="17" color="#6E9383"/>
              <span class="text-gunmetal-3">Senast</span>
            </VBtn>
          </VCardText>

          <VDivider :class="$vuetify.display.mdAndDown ? 'm-0' : 'my-2 mx-4'" />

          <VTable
            v-if="!$vuetify.display.mdAndDown"
            v-show="contacts.length"
            class="px-4 pb-6 text-no-wrap"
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
                <td class="border-0" style="padding: 0 !important;"> 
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
                        variant="flat"
                        class="me-3 contact-avatar"
                        :class="{ 'contact-avatar-selected': selectedContact?.id === contact.id }"
                      >
                        <VImg
                          v-if="contact.avatar"
                          :src="themeConfig.settings.urlStorage + contact.avatar"
                        />
                        <span v-else>{{ avatarText(contact.company || contact.full_name).slice(0, 2) }}</span>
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
            class="empty-state flex-grow-1"
            :class="$vuetify.display.mdAndDown ? 'px-6 py-0' : 'pa-4'"
          >
            <VIcon
              :size="$vuetify.display.mdAndDown ? 80 : 120"
              icon="custom-f-document-car"
            />
            <div class="empty-state-content" :class="windowWidth < 1024 ? 'w-100' : 'w-50'">
              <div class="empty-state-title">Inga kontaktkort hittades</div>
              <div class="empty-state-text">
                Det finns inga kontaktkort att visa i kontoarkivet.
              </div>
            </div>
          </div>

          <VExpansionPanels
            class="expansion-panels px-0 contact-panel-title"
            v-if="contacts.length && windowWidth < 1024"
            style=" border-radius: 0 !important; gap: 0 !important;"
          >
            <VExpansionPanel 
              v-for="contact in contacts" 
              :key="contact.id" 
              class="px-0 border-expansion-panel"
              style=" border-radius: 0 !important;"
            >
              <VExpansionPanelTitle
                collapse-icon="custom-chevron-down"
                expand-icon="custom-chevron-right"
                style=" border-radius: 0 !important;"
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
                      variant="flat"
                      class="me-3 contact-avatar"
                      :class="{ 'contact-avatar-selected': selectedContact?.id === contact.id }"
                    >
                      <VImg
                        v-if="contact.avatar"
                        :src="themeConfig.settings.urlStorage + contact.avatar"
                      />
                      <span v-else>{{ avatarText(contact.company || contact.full_name).slice(0, 2) }}</span>
                    </VAvatar>

                    <div class="d-flex flex-column gap-1">
                        <span class="text-company">{{ contact.company }}</span>
                        <span class="text-supplier">
                          {{ contact.full_name }} · Raderat 
                          <span>
                          {{ mdAndDown
                            ? formatDateSimple(contact.deleted_at).toLowerCase()
                            : formatActivityDateTime(contact.deleted_at) 
                          }}
                          </span>
                        </span>
                    </div>
                  </div>
                </VCard>
              </VExpansionPanelTitle>
            </VExpansionPanel>
          </VExpansionPanels>
      
        </VCard>

        <!-- Archived Contacts Details -->
        <VCard 
          v-if="Object.keys(selectedContact).length > 0 && showSelectedContact"
          class="card-fill ma-4 d-flex flex-column gap-4"
          :class="{ 'contact-content-card-mobile': mdAndDown }"
          :style="$vuetify.display.mdAndDown ? 'width: 100%; margin-bottom: 0 !important;' : 'width: 66.3333%'"
        >
          <div class="d-flex gap-4">
            <div class="d-flex gap-2 align-center">
              <VIcon 
                v-if="!$vuetify.display.mdAndDown"
                icon="custom-archive" 
                size="28" 
              />
              
              <VAvatar
                v-else
                size="52"
                variant="flat"
                class="contact-avatar contact-avatar-selected"
              >
                <VImg
                  v-if="selectedContact.avatar"
                  :src="themeConfig.settings.urlStorage + selectedContact.avatar"
                />
                <span v-else>{{ avatarText(selectedContact.company || selectedContact.full_name).slice(0, 2) }}</span>
              </VAvatar>

              <div class="d-flex flex-column">
                <h2 class="text-company-title">
                  {{ selectedContact.company }}
                </h2>
                <span class="text-selected-type-desc" :class="windowWidth < 1024 ? 'd-flex' : 'd-none'">
                  {{ selectedContact.full_name }}
                </span>
              </div>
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
              <VIcon icon="custom-zip" size="20" />
              Ladda ner allt (ZIP)
            </VBtn>
          </div>

          <div class="d-flex" :class="windowWidth < 1024 ? 'flex-column gap-3' : 'flex-row gap-4'">
            <div class="d-flex gap-4">
              <div  
                class="align-center text-contact-details contact-info-item"
                :class="windowWidth < 1024 ? 'w-50' : ''"
              >
                <VIcon class="me-1" icon="custom-id" size="17" />
                <span :class="windowWidth < 1024 ? 'd-none' : 'me-1'">Org.nr</span>
                <span>{{ selectedContact.organization_number }}</span>
              </div>

              <div 
                class="align-center text-contact-details contact-info-item"
                :class="windowWidth < 1024 ? 'w-50' : ''"
              >
                <VIcon class="me-1" icon="custom-user-inlined" size="17" />
                <span>{{ selectedContact.full_name }}</span>
              </div>
            </div>

            <div class="d-flex gap-4">
              <div 
                class="align-center text-contact-details contact-info-item"
                :class="windowWidth < 1024 ? 'w-50' : ''"
              >
                <VIcon class="me-1" icon="custom-waste" size="17" />
                Raderat
                <span>{{ mdAndDown
                  ? formatDateSimple(selectedContact.deleted_at).toLowerCase()
                  : formatActivityDateTime(selectedContact.deleted_at) }}
                </span>
              </div>

              <div 
                class="align-center text-contact-details contact-info-item"
                :class="windowWidth < 1024 ? 'w-50' : ''"
              >
                <VIcon class="me-1" icon="custom-files" size="17" />
                <span>{{ selectedContact?.files_count }}</span>
                filer
              </div>
            </div>
          </div>

          <VCardText 
            class="contact-retention d-flex gap-2 px-4 py-3 pb-4 align-center flex-grow-0"
            :class="{ 'contact-retention-mobile': mdAndDown }"
          >
            <VIcon
              icon="custom-shield"
              size="19"
              class="flex-shrink-0"
              :class="{ 'align-self-start': mdAndDown }"
            />
            <div :class="mdAndDown ? 'd-block' : 'd-flex gap-2 align-center'">
              <span class="card-list-text">{{ mdAndDown
                ? 'Sparas enligt lagstadgad lagringstid och raderas automatiskt '
                : 'Arkivet sparas enligt lagstadgad lagringstid och raderas automatiskt. ' }}</span> 
                <span class="text-clean_at">
                  <strong>{{ `${formatDateSimple(selectedContact.retention_until).toLowerCase()}.` }}</strong>
                </span>
            </div>
          </VCardText>
          
          <div class="contact-info-grid">
            <VCard
              flat
              class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
              :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
              @click="showDownloadFolder(selectedContact?.files_by_type?.billings, 'billings')"
            >
              <div 
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  color="#F5F8F6"
                  size="52"
                  variant="flat"
                  rounded="lg"
                  class="contact-avatar-icon"
                >
                  <VIcon icon="custom-factura" size="24" color="#6E9383" />
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class="contact-download"
                  @click.stop="downloadSelectedZip(selectedContact, 'billings')"
                >
                  <VIcon icon="custom-download-2" size="18" color="#00624E" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Fakturor</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.billings?.length ?? 0 }}</span> filer · ZIP · {{ formatFileSize(selectedContact?.zip_sizes_by_type?.billings) }}
                </span>
              </div>
            </VCard>

            <VCard
                flat
                class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
                :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
                @click="showDownloadFolder(selectedContact?.files_by_type?.invoices, 'invoices')"
            >
              <div
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  color="#F5F8F6"
                  size="52"
                  variant="flat"
                  rounded="lg"
                  class="contact-avatar-icon"
                >
                  <VIcon icon="custom-factura-outlined" size="24" color="#6E9383" />
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class="contact-download"
                  @click.stop="downloadSelectedZip(selectedContact, 'invoices')"
                >
                  <VIcon icon="custom-download-2" size="18" color="#00624E" />
                </VAvatar>
              </div>

              <div
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">{{ types.invoices }}</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.invoices?.length ?? 0 }}</span> filer · ZIP · {{ formatFileSize(selectedContact?.zip_sizes_by_type?.invoices) }}
                </span>
              </div>
            </VCard>

            <VCard
                flat
                class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
                :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
                @click="showDownloadFolder(selectedContact?.files_by_type?.agreements, 'agreements')"
            >
              <div 
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  color="#F5F8F6"
                  size="52"
                  variant="flat"
                  rounded="lg"
                  class="contact-avatar-icon"
                >
                  <VIcon icon="custom-contract" size="24" color="#6E9383" />
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class="contact-download"
                  @click.stop="downloadSelectedZip(selectedContact, 'agreements')"
                >
                  <VIcon icon="custom-download-2" size="18" color="#00624E" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Avtal</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.agreements?.length ?? 0 }}</span> filer · ZIP · {{ formatFileSize(selectedContact?.zip_sizes_by_type?.agreements) }}
                </span>
              </div>
            </VCard>

            <VCard
                flat
                class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
                :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
                @click="showDownloadFolder(selectedContact?.files_by_type?.documents, 'documents')"
            >
              <div 
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  color="#F5F8F6"
                  size="52"
                  variant="flat"
                  rounded="lg"
                  class="contact-avatar-icon"
                >
                  <VIcon icon="custom-signature" size="24" color="#6E9383" />
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class="contact-download"
                  @click.stop="downloadSelectedZip(selectedContact, 'documents')"
                >
                  <VIcon icon="custom-download-2" size="18" color="#00624E" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">E-signering</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.documents?.length ?? 0 }}</span> filer · ZIP · {{ formatFileSize(selectedContact?.zip_sizes_by_type?.documents) }}
                </span>
              </div>
            </VCard>

            <VCard
                flat
                class="readonly-form pa-4 d-flex flex-column border-card-comment contact-info-item "
                :class="$vuetify.display.mdAndDown ? 'contact-info-col-6' : 'contact-info-col-4'"
                @click="showDownloadFolder(selectedContact?.files_by_type?.payouts, 'payouts')"
            >
              <div 
                class="d-flex justify-between align-top w-100"
              >
                <VAvatar
                  color="#F5F8F6"
                  size="52"
                  variant="flat"
                  rounded="lg"
                  class="contact-avatar-icon"
                >
                  <VIcon icon="custom-swish" size="24" color="#6E9383"/>
                </VAvatar>

                <VAvatar
                  size="38"
                  variant="outlined"
                  class="contact-download"
                  @click.stop="downloadSelectedZip(selectedContact, 'payouts')"
                >
                  <VIcon icon="custom-download-2" size="18" color="#00624E" />
                </VAvatar>
              </div>

              <div 
                class="d-flex flex-column w-100 mt-4"
              >
                <span class="text-doc-type">Swish</span>
                <span class="text-contact-details">
                  <span>{{ selectedContact?.files_by_type?.payouts?.length ?? 0 }}</span> filer · ZIP · {{ formatFileSize(selectedContact?.zip_sizes_by_type?.payouts) }}
                </span>
              </div>
            </VCard>
          </div>

          <div class="d-flex w-100 align-end">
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
          class="card-fill contact-files-card ma-4 pb-0"
          :class="{ 'contact-content-card-mobile': mdAndDown }"
          :style="$vuetify.display.mdAndDown ? 'width: 100%; margin-bottom: 0 !important;' : 'width: 66.3333%'"
        >
          <div 
            v-if="!$vuetify.display.mdAndDown"
            class="d-flex flex-row gap-2 align-center"
          >  
            <button
              type="button"
              class="text-breadcrumb-selector cursor-pointer"
              @click="selectedContactType = {}; showSelectedContact = true"
            >
              {{ selectedContact.company }}
            </button>
            <VIcon icon="custom-chevron-right-timer" size="14" />
            <span class="text-breadcrumb">{{ types[selectedContactType?.type] }}</span>
          </div>

          <div class="d-flex gap-4">
            <div class="d-flex flex-row align-center font-blauer">
              <VIcon icon="custom-dokument-ilager" size="28" color="#00C2CC"/>
              <h2 class="ms-2 text-company-title">
                {{ types[selectedContactType?.type] }}
              </h2>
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
            class="d-flex align-center justify-space-between gap-1 p-0"
          >
            <span class="text-selected-type-desc">{{ files.length }} filer · ZIP · {{ formatFileSize(selectedContact?.zip_sizes_by_type?.[selectedContactType.type]) }}</span>
          </VCardText>

          <VCardText
            class="d-flex align-center justify-space-between gap-1"
            :class="$vuetify.display.mdAndDown ? 'px-0 py-4' : 'py-4 px-0'"
          >
            <!-- 👉 Search  -->
            <div class="search">
              <VTextField v-model="fileSearchQuery" placeholder="Sök" clearable />
            </div>

            <VSpacer :class="windowWidth < 1024 ? 'd-none' : 'd-block'" />

          </VCardText>

          <VCard 
            class="card-fill"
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
                    <div class="d-flex flex-row gap-2 align-center my-2" :class="$vuetify.display.mdAndDown ? 'ms-0' : 'ms-2'">
                      <VAvatar
                        size="40"
                        variant="flat"
                        rounded="lg"
                        color="#F3F6F5"
                      >
                        <VIcon icon="custom-pdf-2" size="20" color="#2F5148" />
                      </VAvatar>

                      <div class="d-flex flex-column gap-1 justify-center">
                        <span class="text-files">{{ file.name }}</span>
                        <span class="text-files-date">{{ formatDateSimple(file.date).toLowerCase() }} · {{ formatFileSize(file.size_bytes) }}</span>
                      </div>
                    </div>

                  </td>

                  <td class="text-center" style="width: 1%;">
                    <div
                      class="status-chip d-inline-flex align-center justify-center gap-1"
                      :class="`status-chip-${resolveArchivedFileStatus(file).class}`"
                    >
                      <VIcon
                        v-if="resolveArchivedFileStatus(file).icon"
                        size="16"
                        :icon="resolveArchivedFileStatus(file).icon"
                        class="action-icon"
                      />
                      {{ resolveArchivedFileStatus(file).name }}
                    </div>
                  </td>

                  <!-- 👉 Actions -->
                  <td style="width: 1%;">  
                    <div class="d-flex gap-1 justify-end align-center my-2 me-2">
                      <VBtn 
                        icon variant="text" 
                        class="btn-white"
                        @click="openLink(file)"
                      >
                        <VIcon icon="custom-eye" size="18" />
                      </VBtn>

                      <VBtn 
                        icon variant="text" 
                        class="btn-white"
                        @click="download(file)"
                      >
                        <VIcon icon="custom-download-2" size="18" />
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

<style lang="scss">

  .contact-panel-title .v-expansion-panel-title__icon, 
  .contact-panel-title .v-expansion-panel-title__icon svg {
    width: 12px;
    height: 12px;
  }
</style>

<style lang="scss" scoped>

  .border-expansion-panel {
    border-bottom: 1px solid #F0F4F2;
    border-radius: 0 !important;
  }

  .contact-layout__sidebar {
    width: 100%;
  }

  @media (min-width: 960px) {
    .contact-layout__sidebar {
      flex: 0 0 45%;
      max-width: 45%;
      padding-right: 24px
    }

    .text-contact {
      font-weight: 400;
      font-size: 16px;
      line-height: 100%;
      letter-spacing: 0;
      color: #878787;
      text-wrap: auto;
    }

       
  .text-company-title {
    font-weight: 700;
    font-size: 26px;
    line-height: 100%;
    letter-spacing: -0.4px;
    color: #1C2925;
  }
  }

  .text-company-title {
    font-weight: 700;
    font-size: 20px;
    line-height: 24px;
    letter-spacing: -0.3px;
    color: #1C2925;
  }

  .text-contact {
    font-weight: 400;
    font-size: 13px;
    line-height: 18.85px;
    letter-spacing: 0px;
    color: #878787;
  }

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

  @media (max-width: 1023px) {
    .contacts-card {
      padding-bottom: calc(60px + var(--safe-area-bottom, 0px)) !important;
      background-image: linear-gradient(#FFFFFF, #FFFFFF);
      background-repeat: no-repeat;
      background-position: bottom;
      background-size: 100% calc(88px + var(--safe-area-bottom, 0px));
    }
  }

  .card-list {
    border-radius: 14px;
    background-color: #F5F8F6;
    contain: size;
    min-height: 0;
  }

  .card-list > :deep(.v-table) {
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
    min-height: 0;
  }

  .card-list :deep(.v-table__wrapper) {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    scrollbar-width: none;

    &::-webkit-scrollbar {
      display: none;
    }
  }

  .card-list-text {
    font-weight: 400;
    font-size: 13.5px;
    line-height: 100%;
    letter-spacing: 0;
    color: #00624E;
  }

  .contacts-card-content-mobile {
    background-color: #EAFBF3;
  }

  .contact-files-card:not(.contact-content-card-mobile) {
    border-top-left-radius: 0 !important;
  }

  .contact-content-card-mobile {
    border-radius: 24px 24px 0 0 !important;
    margin: 0 !important;
    padding: 16px 16px 0 !important;
  }

  .contact-retention {
    border-radius: 14px;
    background-color: #F5F8F6;
  }

  .contact-retention-mobile {
    border-radius: 16px;
    background-color: #EAF4EF;

    .card-list-text,
    .text-clean_at {
      font-weight: 400;
      font-size: 12.5px;
      line-height: 18.13px;
      letter-spacing: 0;
    }
  }

  .search {
    width: 100% !important;
  }

  .v-table{
    background-color: transparent !important;
  }

  .text-company {
    font-weight: 600;
    font-size: 14px;
    line-height: 100%;
    letter-spacing: 0;
    color: #1C2925;
  }

  .contact-avatar {
    border-radius: 11px;
    background-color: #BDD2C8;
    color: #2F5148;
    font-weight: 600;
    font-size: 13.5px;
    line-height: 100%;
    letter-spacing: 0;
  }

  .contact-avatar-selected {
    background-color: #1C2925;
    color: #57F287;
  }

  .text-supplier {
    font-weight: 400;
    font-size: 12.5px;
    line-height: 100%;
    letter-spacing: 0;
    color: #6E9383;
  }

  .text-doc-type {
    font-weight: 600;
    font-size: 16px;
    color: #1C2925;
  }

  .border-card-contact-selected,
  .border-card-contact:hover {
    /* Set your border size and make it transparent */
    border: 1.5px solid transparent;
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
    border: 1.5px solid transparent;
  }

  .border-card-contact:hover > div {
    background-color: #FFFFFF;
  }

  .contact-info-grid {
    display: grid;
    gap: 16px; /* Add some spacing between grid items */
    grid-template-columns: repeat(12, 1fr);
  }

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
    border: 1.5px solid #BDD2C8;
    border-radius: 20px !important;
    cursor: pointer;
  }

  .border-card-comment:hover > :deep(.v-card__overlay) {
    opacity: 0;
  }

  .contact-download:hover {
    background-color: #F5F8F6;
  }

  .border-card-files {
    border: 1.5px solid #E3ECE8;
    border-radius: 20px !important;
  }

  .text-contact-details {
    font-weight: 400;
    font-size: 13px;
    color: #6E9383;
  }

  .text-clean_at {
    font-weight: 600;
    font-size: 13.5px;
    line-height: 100%;
    letter-spacing: 0;
    color: #1C2925;
  }

  .text-breadcrumb-selector {
    font-weight: 500;
    font-size: 13.5px;
    line-height: 100%;
    letter-spacing: 0;
    color: #00949B;
  }

  .text-breadcrumb {
    font-weight: 400;
    font-size: 13.5px;
    line-height: 100%;
    letter-spacing: 0;
    color: #6B7A75;
  }

  .text-selected-type-desc {
    font-weight: 400;
    font-size: 13.5px;
    color: #4F5D58;
  }

  .text-files {
    font-weight: 500;
    font-size: 14.5px;
    line-height: 100%;
    letter-spacing: 0;
    color: #1C2925;
  }

  .text-files-date {
    font-weight: 400;
    font-size: 12.5px;
    line-height: 100%;
    letter-spacing: 0;
    color: #6B7A75;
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