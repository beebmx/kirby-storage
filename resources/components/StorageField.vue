<script setup>
  import { usePanel, useHelpers, usePanelEvent } from 'kirbyuse'
  import { field } from 'kirbyuse/props'
  import { computed, getCurrentInstance, nextTick, onMounted, ref, watch } from 'vue'

  defineOptions({
    inheritAttrs: false,
  })

  const props = defineProps({
    ...field,
    /**
     * Accepted files for uploads
     */
    accept: String,
    /**
     * Shows the batch select interface
     */
    batch: Boolean,
    /**
     * Name of the disk
     */
    disk: String,
    /**
     * Text for the empty state box
     */
    empty: String,
    /**
     * Layout of the collection
     * @values list, cardlets, cards, table
     */
    layout: {
      type: String,
      default: 'list',
    },
    /**
     * Maximum number of files the folder may hold
     */
    max: Number,
    /**
     * Minimum number of files that have to stay in the folder
     */
    min: Number,
    /**
     * Shows the search button
     */
    searchable: Boolean,
    /**
     * Card size for `layout: cards`
     */
    size: String,
  })

  defineEmits(['focus', 'input', 'submit'])

  const panel = usePanel()
  const helpers = useHelpers()
  const instance = getCurrentInstance()

  const error = ref(null)
  const isLoading = ref(true)
  const isProcessing = ref(false)
  const isSearching = ref(false)
  const isSelecting = ref(false)
  const searchterm = ref(null)
  const selected = ref([])
  const state = ref({
    columns: {},
    deletable: false,
    models: [],
    pagination: { limit: 0, offset: 0, page: null, total: 0 },
    upload: false,
  })

  const canAdd = computed(() => Boolean(state.value.upload))

  const canDrop = computed(() => canAdd.value)

  const canDelete = computed(() => state.value.deletable === true && state.value.pagination.total > (props.min ?? 0))

  const canSelect = computed(() => props.batch === true && canDelete.value && items.value.length > 0)

  const uploadOptions = computed(() => {
    if (!state.value.upload) {
      return null
    }

    return {
      ...state.value.upload,
      url: panel.urls.api + '/' + props.endpoints.field.replace(/^\/+/, '') + '/upload',
    }
  })

  const addButton = computed(() => ({
    icon: 'upload',
    text: panel.t('add'),
    click: () => onAdd(),
    responsive: true,
  }))

  const batchEditingButtons = computed(() => [
    {
      disabled: selected.value.length === 0 || isProcessing.value,
      icon: 'trash',
      text: panel.t('delete') + ` (${selected.value.length})`,
      theme: 'negative',
      click: () => onBatchDeleteConfirm(),
      responsive: true,
    },
    {
      icon: 'cancel',
      text: panel.t('cancel'),
      click: () => onSelectToggle(),
      responsive: true,
    },
  ])

  const batchEditingToggle = computed(() => ({
    icon: 'checklist',
    click: () => onSelectToggle(),
    title: panel.t('select'),
    responsive: true,
  }))

  const buttons = computed(() => {
    if (isSelecting.value === true) {
      return batchEditingButtons.value
    }

    const buttons = []

    if (props.searchable === true) {
      buttons.push({
        icon: 'filter',
        text: panel.t('filter'),
        click: () => onSearchToggle(),
        responsive: true,
      })
    }

    if (canSelect.value === true) {
      buttons.push(batchEditingToggle.value)
    }

    if (canAdd.value === true) {
      buttons.push(addButton.value)
    }

    return buttons
  })

  const emptyProps = computed(() => {
    if (isLoading.value === true) {
      return { icon: 'loader', text: panel.t('loading') }
    }

    if (error.value !== null) {
      return { icon: 'alert', text: error.value }
    }

    if (isSearching.value === true) {
      return { icon: 'folder', text: panel.t('search.results.none') }
    }

    return {
      icon: 'folder',
      text: props.empty ?? panel.t('files.empty'),
    }
  })

  const fields = computed(() => {
    const fields = {}

    for (const name in state.value.columns ?? {}) {
      // table cells must never be editable
      fields[name] = { ...state.value.columns[name], disabled: true }
    }

    return fields
  })

  const items = computed(() =>
    state.value.models.map((file) => ({
      ...file,
      data: { 'data-id': file.id },
      options: fileOptions(file),
      selectable: isSelecting.value && canDelete.value,
      sortable: false,
    })),
  )

  const validator = computed(() => {
    const count = state.value.pagination.total

    if (isLoading.value === true || searchterm.value) {
      return { count }
    }

    return { count, max: props.max, min: props.min }
  })

  function fileOptions(file) {
    const options = []

    if (file.url) {
      options.push({
        icon: 'open',
        text: panel.t('open'),
        link: file.url,
        target: '_blank',
      })
    }

    if (canDelete.value) {
      options.push({
        icon: 'trash',
        text: panel.t('delete'),
        click: 'delete',
      })
    }

    return options
  }

  function onAction(action, file) {
    if (action !== 'delete') {
      return
    }

    panel.dialog.open({
      component: 'k-remove-dialog',
      props: {
        // the translation has HTML and the filename is escaped, so it's trusted
        text: panel.html(panel.t('file.delete.confirm', { filename: helpers.string.escapeHTML(file.filename) })),
      },
      on: {
        submit: async () => {
          panel.dialog.close()
          await deleteFiles([file.id])
        },
      },
    })
  }

  function onAdd() {
    if (canAdd.value === true) {
      panel.upload.pick(uploadOptions.value)
    }
  }

  function onBatchDeleteConfirm() {
    panel.dialog.open({
      component: 'k-remove-dialog',
      props: {
        text: panel.t('files.delete.confirm.selected', { count: selected.value.length }),
      },
      on: {
        submit: async () => {
          panel.dialog.close()

          if (selected.value.length === 0) {
            return
          }

          await deleteFiles(selected.value)
          stopSelecting()
        },
      },
    })
  }

  function onDrop(files) {
    if (canDrop.value === true) {
      panel.upload.open(files, uploadOptions.value)
    }
  }

  function onPaginate(pagination) {
    reload({ page: pagination.page })
  }

  function onRefresh(response) {
    // the view is about to be replaced or reloaded, which
    // refreshes the field through its new timestamp and
    // might hand it a new endpoint (e.g. after the slug changed)
    if (response?.redirect || response?.reload) {
      return
    }

    refresh()
  }

  function onSearchToggle() {
    isSearching.value = !isSearching.value
    searchterm.value = null
  }

  function onSelect(ids) {
    selected.value = ids
  }

  function onSelectToggle() {
    isSelecting.value ? stopSelecting() : startSelecting()
  }

  function startSelecting() {
    isSelecting.value = true
    selected.value = []
    panel.events.emit('selecting', props.name)
  }

  function stopSelecting() {
    isSelecting.value = false
    selected.value = []
  }

  function stopSelectingCollision(name) {
    if (name !== props.name) {
      stopSelecting()
    }
  }

  async function deleteFiles(ids) {
    await request(() => panel.api.delete(props.endpoints.field + '/delete', { ids }))
  }

  async function reload(query = {}) {
    isProcessing.value = true

    try {
      state.value = await panel.api.get(props.endpoints.field, {
        page: state.value.pagination.page,
        searchterm: searchterm.value,
        ...query,
      })
      error.value = null
    } catch (exception) {
      error.value = exception.message
      panel.error(exception)
    } finally {
      isLoading.value = false
      isProcessing.value = false
    }

    await nextTick()
    panel.events.emit('field.loaded', instance.proxy)
  }

  async function request(callback) {
    isProcessing.value = true

    try {
      await callback()
      panel.notification.success()
      stopSelecting()
    } catch (exception) {
      panel.error(exception)
    } finally {
      panel.events.emit('model.update')
      isProcessing.value = false
    }
  }

  const refresh = helpers.debounce(() => reload(), 0)

  const filter = helpers.debounce(() => reload({ page: 1 }), 200)

  watch(() => panel.language.code, refresh)

  watch(() => panel.view.timestamp, refresh)

  watch(() => props.endpoints?.field, refresh)

  watch(searchterm, filter)

  usePanelEvent('file.upload', onRefresh)
  usePanelEvent('model.update', onRefresh)
  usePanelEvent('selecting', stopSelectingCollision)

  onMounted(() => reload())
</script>

<template>
  <k-field
    :id="id"
    :class="['k-modellist-field', 'k-storage-field', $attrs.class]"
    :help="help"
    :input="false"
    :label="label"
    :link="link"
    :name="name"
    :required="Boolean(min)"
    :style="$attrs.style"
    :type="type"
  >
    <template v-if="buttons.length > 0" #options>
      <k-button-group :buttons="buttons" size="xs" variant="filled" />
    </template>

    <k-dropzone :disabled="!canDrop" @drop="onDrop">
      <k-input
        v-if="isSearching"
        :autofocus="true"
        :placeholder="panel.t('filter') + ' …'"
        :value="searchterm"
        class="k-modellist-field-search"
        icon="search"
        type="text"
        @input="searchterm = $event"
        @keydown.esc="onSearchToggle"
      />

      <k-validator v-bind="validator">
        <k-collection
          :columns="state.columns"
          :empty="emptyProps"
          :fields="fields"
          :items="items"
          :layout="layout"
          :pagination="state.pagination"
          :selected="selected"
          :selecting="isSelecting"
          :size="size"
          :sortable="false"
          v-on="canAdd ? { empty: onAdd } : {}"
          @action="onAction"
          @paginate="onPaginate"
          @select="onSelect"
        />
      </k-validator>
    </k-dropzone>
  </k-field>
</template>
