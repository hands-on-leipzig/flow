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

// Focus goes to the window, not to the button: Enter must not close the message unread.
const dialogRef = ref(null)
onMounted(() => dialogRef.value?.focus())

const createdAt = computed(() => new Date(props.news.created_at).toLocaleString('de-DE', {
  year: 'numeric', month: 'long', day: 'numeric', hour: '2-digit', minute: '2-digit',
}))

const mailtoLink = computed(() => {
  const subject = encodeURIComponent(`Frage zu ${props.news.title}`)
  return `mailto:flow@hands-on-technology.org?subject=${subject}`
})
</script>

<template>
  <!-- Blue on purpose, unlike every question: it has to stand out. Closes only with "Gelesen". -->
  <Teleport to="body">
    <div class="glass-scrim fixed inset-0 z-[10900] flex items-center justify-center">
      <div
          ref="dialogRef"
          class="glass-modal news-modal"
          role="dialog"
          aria-modal="true"
          aria-labelledby="news-modal-title"
          tabindex="-1"
      >
        <header class="news-modal__header">
          <i class="bi bi-newspaper news-modal__icon" aria-hidden="true"/>
          <div class="min-w-0">
            <p class="text-sm">Neues von FLOW · {{ createdAt }}</p>
            <h2 id="news-modal-title" class="news-modal__title">{{ news.title }}</h2>
          </div>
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

        <footer class="news-modal__footer">
          <button type="button" class="news-modal__read" @click="handleMarkRead">Gelesen</button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.news-modal {
  --news-blue: #1d4ed8;
  --news-blue-hover: #1e40af;
  --news-link: #1d4ed8;

  display: flex;
  flex-direction: column;
  max-width: 42rem;
  max-height: calc(100dvh - 2rem);
  padding: 0;
  overflow: hidden;
  outline: none;
}

html[data-theme='dark'] .news-modal {
  --news-link: #93c5fd;
}

.news-modal__header {
  display: flex;
  align-items: center;
  gap: 1rem;
  flex-shrink: 0;
  padding: 1.25rem 1.5rem;
  background: var(--news-blue);
  color: #fff;
}

.news-modal__icon {
  font-size: 1.75rem;
  line-height: 1;
}

.news-modal__title {
  font-size: 1.5rem;
  font-weight: 700;
  line-height: 1.25;
  overflow-wrap: anywhere;
}

.news-modal__body {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  min-height: 0;
  padding: 1.5rem;
  overflow-y: auto;
}

.news-modal__link {
  color: var(--news-link);
}

.news-modal__link:hover {
  text-decoration: underline;
}

.news-modal__footer {
  flex-shrink: 0;
  padding: 0 1.5rem 1.5rem;
}

.news-modal__read {
  width: 100%;
  padding: 0.75rem 1rem;
  border-radius: var(--radius);
  background: var(--news-blue);
  color: #fff;
  font-weight: 600;
}

.news-modal__read:hover {
  background: var(--news-blue-hover);
}

.news-modal__read:focus-visible {
  outline: 2px solid var(--news-link);
  outline-offset: 2px;
}
</style>
