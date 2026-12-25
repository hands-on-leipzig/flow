<script setup lang="ts">
/**
 * Asked with every no-show, in the Cockpit and the Check-In app. Goes into the confirmation dialog.
 */
defineOptions({name: 'NoShowFields'})

const reason = defineModel<string>('reason', {required: true})
const reportedBy = defineModel<string>('reportedBy', {required: true})
</script>

<template>
  <div class="no-show-fields">
    <label for="no-show-reason">Grund (freiwillig)</label>
    <textarea id="no-show-reason" v-model="reason" rows="2" maxlength="1000" class="glass-input"/>
    <label for="no-show-reported-by">Von wem gemeldet? (freiwillig)</label>
    <input id="no-show-reported-by" v-model="reportedBy" type="text" maxlength="255" autocomplete="off" class="glass-input">
  </div>
</template>

<style scoped>
.no-show-fields {
  display: grid;
  gap: 0.35rem;
  margin-bottom: 1.25rem;
  text-align: left;
}

.no-show-fields label {
  font-size: 0.85rem;
  color: var(--color-text-muted);
}

.no-show-fields .glass-input {
  width: 100%;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
}
</style>
