<script setup lang="ts">
/**
 * Ausgabe → Digital: shared page header + flexible dual-scroll workspace.
 */
import PresentationSettings from '@/components/molecules/PresentationSettings.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'

defineOptions({name: 'PublishDigital'})
</script>

<template>
  <div class="vol-page vol-page--fill digital-page">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">Digitale Ausgabe</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Erstellen und Testen von Slideshows für den Veranstaltungstag</p>
      </div>
    </header>

    <NoticePane/>

    <PresentationSettings/>
  </div>
</template>

<style scoped>
.digital-page > :deep(.digital-workspace) {
  flex: 1 1 0%;
  min-height: 0;
  min-width: 0;
}
</style>
