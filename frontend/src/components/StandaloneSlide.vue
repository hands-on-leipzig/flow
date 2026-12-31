<script setup lang="ts">
import {onMounted, ref} from "vue";
import SlideContentRenderer from "./slideTypes/SlideContentRenderer.vue";
import {Slide} from "@/models/slide";
import axios from "axios";
import {useAutoHideCursor} from "../composables/useAutoHideCursor";

const props = defineProps<{
  eventId: number | string,
  slideId: number | string
}>();

const slide = ref(null)
const showSlide = ref(false)
const message = ref('')

const container = ref(null);
useAutoHideCursor(container, 3000);

async function fetchSlide() {
  try {
    const {data} = await axios.get(`/carousel/${props.eventId}/slide/${props.slideId}`);
    slide.value = Slide.fromObject(data);
    showSlide.value = true;
  } catch (e) {
    console.error('Slide could not be loaded:', e);
    message.value = e?.response?.data?.code === 'slide_hidden'
        ? e.response.data.error
        : 'Diese Folie konnte nicht geladen werden.';
  }
}

function autoUpdate() {
  /*setInterval(function () {
    fetchSlide()
  }, 300000)*/
}

// onMounted(autoUpdate)
onMounted(fetchSlide)

</script>

<template>
  <div v-if="showSlide" class="h-screen w-full" ref="container">
    <SlideContentRenderer :slide="slide" :preview="false" :eventId="+props.eventId" :visible="true"/>
  </div>
  <p v-else-if="message" class="h-screen w-full flex items-center justify-center px-6 text-center text-xl text-[var(--color-text-muted)]" role="alert">
    {{ message }}
  </p>
</template>

<style scoped>
.hide-cursor {
  cursor: none;
}
</style>
