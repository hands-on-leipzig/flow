<script setup>
import { computed, onMounted, ref } from 'vue'

const props = defineProps({
  news: {
    type: Object,
    required: true
  }
})

const emit = defineEmits(['markRead'])

const handleMarkRead = () => {
  emit('markRead', props.news.id)
}

const readBtnRef = ref(null)
onMounted(() => readBtnRef.value?.focus())

const createdAt = computed(() => new Date(props.news.created_at).toLocaleString('de-DE', {
  year: 'numeric', month: 'long', day: 'numeric', hour: '2-digit', minute: '2-digit',
}))

const mailtoLink = computed(() => {
  const subject = encodeURIComponent(`Frage zu ${props.news.title}`)
  return `mailto:flow@hands-on-technology.org?subject=${subject}`
})
</script>

<template>
  <!-- Closes only with "Gelesen", so nobody misses a message by accident. -->
  <Teleport to="body">
    <div class="glass-scrim fixed inset-0 z-[10900] flex items-center justify-center">
      <div
          class="glass-modal news-modal"
          role="dialog"
          aria-modal="true"
          aria-labelledby="news-modal-title"
      >
        <header>
          <h2 id="news-modal-title" class="text-lg font-medium text-[var(--color-text)]">{{ news.title }}</h2>
          <p class="text-sm text-[var(--color-text-muted)]">{{ createdAt }}</p>
        </header>

        <div class="news-modal__body">
          <p class="whitespace-pre-wrap leading-relaxed">{{ news.text }}</p>
          <p v-if="news.link">
            <a :href="news.link" target="_blank" rel="noopener noreferrer" class="news-modal__link">
              <i class="bi bi-box-arrow-up-right" aria-hidden="true"/>
              Mehr erfahren
            </a>
          </p>
          <p class="text-sm text-[var(--color-text-muted)]">
            Fragen gerne per Mail an
            <a :href="mailtoLink" class="news-modal__link">flow@hands-on-technology.org</a>
          </p>
        </div>

        <footer class="flex justify-center">
          <button ref="readBtnRef" type="button" class="glass-btn-accent" @click="handleMarkRead">Gelesen</button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.news-modal {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  max-width: 42rem;
  max-height: calc(100dvh - 2rem);
}

.news-modal__body {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  min-height: 0;
  overflow-y: auto;
}

.news-modal__link {
  color: var(--color-accent);
}

.news-modal__link:hover {
  text-decoration: underline;
}
</style>
