<script setup>
// Explains why a record can't be deleted: other records still use it
const props = defineProps({
  isDialogVisible: {
    type: Boolean,
    required: true
  },
  title: {
    type: String,
    required: true
  },
  usedBy: {
    type: String,
    default: ''
  }
})

const emit = defineEmits(['update:isDialogVisible'])

const closeDialog = () => emit('update:isDialogVisible', false)
</script>

<template>
  <VDialog
    :model-value="props.isDialogVisible"
    persistent
    class="action-dialog dialog-big-icon"
  >
    <!-- Dialog close btn -->
    <VBtn
      icon
      class="btn-white close-btn"
      @click="closeDialog"
    >
      <VIcon size="16" icon="custom-close" />
    </VBtn>

    <!-- Dialog Content -->
    <VCard>
      <VCardText class="dialog-title-box big-icon justify-center pb-0">
        <VIcon size="72" icon="custom-f-info" />
      </VCardText>
      <VCardText class="dialog-title-box justify-center">
        <div class="dialog-title text-center">{{ props.title }}</div>
      </VCardText>
      <VCardText class="dialog-text text-center">
        Används av: {{ props.usedBy }}.
      </VCardText>
      <VCardText class="d-flex justify-center gap-3 flex-wrap dialog-actions">
        <VBtn
          class="btn-gradient"
          @click="closeDialog"
        >
          Stäng
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>
</template>
