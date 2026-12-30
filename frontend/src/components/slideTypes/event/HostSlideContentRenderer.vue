<script setup lang="ts">
import {computed} from "vue";
import {DEFAULT_HOST_TEXT, type HostSlideContent} from "@/models/hostSlideContent";

/** Who hosts the event: photo, logo, name, a text and the code of their website. What is missing leaves no gap. */
const props = defineProps<{ content: HostSlideContent }>();

const live = computed(() => props.content.live);
const name = computed(() => props.content.name.trim());
const text = computed(() => props.content.text.trim() || DEFAULT_HOST_TEXT);
</script>

<template>
  <div class="host" :class="{ 'host--plain': !live.photo && !live.qrcode, 'host--full': live.photo && live.qrcode }">
    <img v-if="live.photo" :src="live.photo" alt="" class="host__photo"/>
    <div class="host__main">
      <img v-if="live.logo" :src="live.logo" alt="" class="host__logo"/>
      <p v-if="name" class="host__name" :class="{ 'host__name--long': name.length > 40 }">{{ name }}</p>
      <p class="host__text" :class="{ 'host__text--long': text.length > 130 }">{{ text }}</p>
    </div>
    <div v-if="live.qrcode" class="host__scan">
      <img :src="live.qrcode" alt="" class="host__code"/>
      <p>Lernt uns kennen</p>
    </div>
  </div>
</template>

<style scoped>
.host {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 3cqw;
  box-sizing: border-box;
  height: 100%;
  padding: 3cqh 3cqw;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
}

.host p {
  margin: 0;
}

.host__photo {
  flex: none;
  width: 36cqw;
  height: 100%;
  border-radius: 1.2cqh;
  object-fit: cover;
}

.host__main {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: flex-start;
  gap: 2.5cqh;
  min-width: 0;
  max-height: 100%;
}

.host__logo {
  flex: 0 1 auto;
  min-height: 0;
  max-width: min(100%, 28cqw);
  height: 14cqh;
  object-fit: contain;
  object-position: left center;
}

.host__name {
  max-width: 100%;
  font-size: min(6cqh, 3.4cqw);
  font-weight: 700;
  line-height: 1.2;
  overflow-wrap: break-word;
}

.host__name--long {
  font-size: min(4.6cqh, 2.6cqw);
}

.host__text {
  max-width: 100%;
  font-size: min(3.9cqh, 2.2cqw);
  line-height: 1.4;
  overflow-wrap: break-word;
  white-space: pre-line;
}

.host__text--long {
  font-size: min(3.3cqh, 1.9cqw);
}

.host__scan {
  --code: min(30cqh, 17cqw);
  flex: none;
  width: var(--code);
  font-size: min(2.7cqh, 1.6cqw);
  font-weight: 700;
  line-height: 1.3;
  text-align: center;
}

.host__code {
  display: block;
  width: var(--code);
  height: var(--code);
}

/* Photo and code next to each other leave little room for the text. */
.host--full .host__photo {
  width: 29cqw;
}

.host--full .host__name--long {
  font-size: min(4cqh, 2.3cqw);
}

/* Only name and text: large and in the middle. */
.host--plain .host__main {
  align-items: center;
  text-align: center;
}

.host--plain .host__logo {
  max-width: 50cqw;
  height: 18cqh;
  object-position: center;
}

.host--plain .host__name {
  font-size: min(8.5cqh, 5cqw);
}

.host--plain .host__name--long {
  font-size: min(6cqh, 3.5cqw);
}

.host--plain .host__text {
  max-width: 70cqw;
  font-size: min(4.6cqh, 2.6cqw);
}

@container (max-aspect-ratio: 1/1) {
  .host {
    flex-direction: column;
    gap: 2.5cqh;
  }

  .host__photo,
  .host--full .host__photo {
    flex: 0 1 26cqh;
    width: 100%;
    height: auto;
    min-height: 0;
  }

  .host__main {
    flex: none;
    align-items: center;
    gap: 1.8cqh;
    text-align: center;
  }

  .host__logo,
  .host--plain .host__logo {
    max-width: 60cqw;
    height: 8cqh;
    object-position: center;
  }

  .host__name,
  .host--plain .host__name {
    font-size: min(4cqh, 6.4cqw);
  }

  .host__name--long,
  .host--plain .host__name--long {
    font-size: min(3cqh, 4.8cqw);
  }

  .host__text,
  .host--plain .host__text {
    max-width: 100%;
    font-size: min(2.6cqh, 4.2cqw);
  }

  .host__text--long {
    font-size: min(2cqh, 3.4cqw);
  }

  .host--full .host__logo {
    height: 5.5cqh;
  }

  .host--full .host__name--long {
    font-size: min(2.5cqh, 4.2cqw);
  }

  .host__scan {
    --code: min(12cqh, 32cqw);
    width: auto;
    font-size: min(2cqh, 3.2cqw);
  }

  .host__code {
    margin: 0 auto;
  }
}
</style>
