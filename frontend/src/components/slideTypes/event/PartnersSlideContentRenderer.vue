<script setup lang="ts">
import {computed} from "vue";
import type {EventSlideContent} from "@/models/eventSlideContent";

/** All logos of the event on cards of the same size, as large as their number allows. */
const props = defineProps<{ content: EventSlideContent }>();

const logos = computed(() => props.content.logos);

/** Width to height of the area for the content on a 16:9 display, on an upright one, and of a typical logo. */
const LANDSCAPE = 2.45;
const PORTRAIT = 0.75;
const LOGO = 1.6;

/** The number of columns that leaves the most room for each logo; if equal, the one with the fullest rows. */
function columnsFor(count: number, area: number): number {
  let best = {columns: 1, size: 0, empty: 0};
  for (let columns = count; columns > 0; columns--) {
    const rows = Math.ceil(count / columns);
    const size = Math.min(area / columns / LOGO, 1 / rows);
    const empty = rows * columns - count;
    if (size > best.size || (size === best.size && empty < best.empty)) best = {columns, size, empty};
  }
  return best.columns;
}

const gridStyle = computed(() => {
  const count = logos.value.length;
  const wide = columnsFor(count, LANDSCAPE);
  const upright = columnsFor(count, PORTRAIT);
  return {
    '--columns': wide, '--rows': Math.ceil(count / wide),
    '--columns-upright': upright, '--rows-upright': Math.ceil(count / upright),
  };
});
</script>

<template>
  <div v-if="!logos.length" class="partners partners--empty">Noch keine Logos</div>
  <div v-else class="partners" :style="gridStyle">
    <div v-for="logo in logos" :key="logo" class="partners__card">
      <img :src="logo" alt=""/>
    </div>
  </div>
</template>

<style scoped>
/* Flex instead of a grid, so that a last row with fewer logos is centred. */
.partners {
  --gap: 2cqh;
  --c: var(--columns);
  --r: var(--rows);
  display: flex;
  flex-wrap: wrap;
  align-content: center;
  justify-content: center;
  gap: var(--gap);
  height: 100%;
}

.partners--empty {
  align-items: center;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  font-size: 5cqh;
}

.partners__card {
  box-sizing: border-box;
  flex: none;
  /* Rounded down a little, so that a row never breaks early. */
  width: calc((100% - (var(--c) - 1) * var(--gap)) / var(--c) - 0.1px);
  height: calc((100% - (var(--r) - 1) * var(--gap)) / var(--r));
  padding: min(3cqh, 2cqw);
  border-radius: 1.6cqh;
  background: #fff;
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
}

.partners__card img {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

@container (max-aspect-ratio: 1/1) {
  .partners {
    --c: var(--columns-upright);
    --r: var(--rows-upright);
  }
}
</style>
