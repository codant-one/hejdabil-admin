<script setup>

import { useUsersStores } from '@/stores/useUsers'

const props = defineProps({
  isDrawerOpen: {
    type: Boolean,
    required: true
  },
  user: {
    type: Object,
    required: true
  }
})

const emit = defineEmits([
  'update:isDrawerOpen',
  'alert',
  'data'
])

const { width: windowWidth } = useWindowSize();
const usersStores = useUsersStores()

const advisor = ref({
  type: '',
  message: '',
  show: false
})

const closeUserDeleteDialog = function() {
  emit('update:isDrawerOpen', false)
}

const deleteUser = function() {
  usersStores.deleteUser(props.user.id)
    .then(response => {
      closeUserDeleteDialog()

      window.scrollTo(0, 0)
      
      advisor.value.show = true
      advisor.value.type = 'success'
      advisor.value.message = 'Användare raderad!'
          
      emit('alert', advisor)
      emit('data')

      setTimeout(() => {
        advisor.value.show = false
        advisor.value.type = ''
        advisor.value.message = ''
        emit('alert', advisor)
      }, 5000)
  }).catch(error => {

    closeUserDeleteDialog()
    
    if(error.response.status == 403){
      advisor.value.show = true
      advisor.value.type = 'error'
      advisor.value.message = 'Du har inte tillräckliga behörigheter'
    }

    setTimeout(() => {
      advisor.value.show = false
      advisor.value.type = ''
      advisor.value.message = ''
      emit('alert', advisor)
    }, 5000)
  })  
}
</script>

<template>
  <!-- DIALOG -->
  <VDialog
    :model-value="props.isDrawerOpen"
    :width="windowWidth < 1024 ? '' : 550"
    persistent
    class="action-dialog"
    >
    <!-- Dialog close btn -->
    <VBtn
      icon
      class="btn-transparent close-btn"
      @click="closeUserDeleteDialog"
    >
      <VIcon size="16" icon="custom-close" />
    </VBtn>

    <!-- Dialog Content -->
    <VCard>
      <VCardText class="dialog-title-box">
        <VIcon size="32" icon="custom-filled-waste" class="action-icon" />
        <div class="dialog-title">
          Flytta användare till papperskorgen?
        </div>
      </VCardText>

      <VCardText class="dialog-text">
        Du är på väg att flytta användaren <strong>{{ user.email }}</strong> till papperskorgen.
        Du kan återställa användaren inom 30 dagar. Därefter raderas användaren permanent och åtgärden kan inte ångras.
      </VCardText>

      <VCardText class="d-flex justify-end gap-3 flex-wrap dialog-actions">
        <VBtn
          class="btn-light"
          @click="closeUserDeleteDialog">
            Avbryt
        </VBtn>
        <VBtn class="btn-gradient" @click="deleteUser">
          Ja, flytta till papperskorgen
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>
</template>
