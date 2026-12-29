<script setup lang="ts">
import {UrlSlideContent} from "@/models/urlSlideContent.js";

const props = withDefaults(defineProps<{
  content: UrlSlideContent,
  preview: boolean
}>(), {
  preview: false
});

</script>

<template>
  <div class="relative w-full h-full overflow-hidden">
    <object v-if="props.content.address" :data="props.content.address" class="relative z-10"></object>
  </div>
</template>

<style scoped>
object {
  width: 100%;
  height: 100%;
  margin: 0;
  position: relative;
  overflow: hidden;
  z-index: 10;
  pointer-events: auto;
}

</style>
