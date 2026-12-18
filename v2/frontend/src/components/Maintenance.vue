<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'

type Preview = { days: number; unfinished: number; quarantined: number; audit: number; audit_days: number; orphans: { msgrcpt: number; quarantine: number; maddr: number } }
type Done = { unfinished: number; quarantined: number; audit: number; msgrcpt: number; quarantine: number; maddr: number }

const days = ref(14)
const preview = ref<Preview | null>(null)
const logs = ref(true)
const quarantine = ref(false)
const audit = ref(false)
const confirming = ref(false)
const busy = ref(false)
const notice = ref('')
const error = ref('')

async function api(method: string, url: string, body?: unknown) {
  const r = await fetch(url, { method, headers: body ? { 'Content-Type': 'application/json' } : {}, body: body ? JSON.stringify(body) : undefined })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(data.error === 'unauthenticated' ? 'Session expirée, reconnectez-vous.' : data.error === 'forbidden' ? 'Réservé au super-administrateur.' : 'Erreur serveur')
  return data
}
async function load() {
  error.value = ''
  try { preview.value = await api('GET', `/api/maintenance?days=${days.value}`) } catch (e) { error.value = (e as Error).message }
}

const orphans = computed(() => (preview.value ? preview.value.orphans.msgrcpt + preview.value.orphans.quarantine + preview.value.orphans.maddr : 0))
// Ce qui serait réellement supprimé avec la sélection actuelle (les orphelins partent toujours avec).
const total = computed(() => (preview.value ? (logs.value ? preview.value.unfinished : 0) + (quarantine.value ? preview.value.quarantined : 0) + (audit.value ? preview.value.audit : 0) + orphans.value : 0))
const tasks = computed(() => [...(logs.value ? ['logs'] : []), ...(quarantine.value ? ['quarantine'] : []), ...(audit.value ? ['audit'] : [])])

async function run() {
  if (!confirming.value) { confirming.value = true; return }
  confirming.value = false
  busy.value = true
  notice.value = error.value = ''
  try {
    const { deleted } = (await api('POST', '/api/maintenance', { tasks: tasks.value, days: days.value })) as { deleted: Done }
    notice.value = `Nettoyage terminé : ${deleted.unfinished} message(s) inachevé(s), ${deleted.quarantined} en quarantaine, ${deleted.audit} d’audit, ${deleted.msgrcpt + deleted.quarantine + deleted.maddr} entrée(s) orpheline(s) supprimé(s).`
    await load()
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    busy.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="card panel">
    <div>
      <h2>Maintenance</h2>
      <p class="muted">Nettoie la base Amavis. L’aperçu indique ce qui sera supprimé ; la suppression est définitive.</p>
    </div>

    <p v-if="notice" class="alert ok" role="status">{{ notice }}</p>
    <p v-if="error" class="alert" role="alert">{{ error }}</p>

    <div v-if="preview" class="tasks">
      <label class="task">
        <input v-model="logs" type="checkbox" @change="confirming = false" />
        <span><b>Journaux</b> : messages jamais terminés depuis plus d’une heure<small class="muted">À supprimer : {{ preview.unfinished }}</small></span>
      </label>
      <label class="task">
        <input v-model="quarantine" type="checkbox" @change="confirming = false" />
        <span>
          <b>Quarantaine</b> : spams et virus mis en quarantaine depuis plus de
          <select v-model.number="days" aria-label="Rétention" @click.stop @change="confirming = false; load()">
            <option :value="7">7 jours</option><option :value="14">14 jours</option><option :value="30">30 jours</option><option :value="90">90 jours</option>
          </select>
          <small class="muted">À supprimer : {{ preview.quarantined }} (les messages déjà livrés ne sont pas touchés)</small>
        </span>
      </label>
      <label class="task">
        <input v-model="audit" type="checkbox" @change="confirming = false" />
        <span><b>Journal d’audit</b> : entrées de plus d’un an ({{ preview.audit_days }} jours)<small class="muted">À supprimer : {{ preview.audit }}</small></span>
      </label>
      <p class="muted orph">Entrées orphelines (destinataires, blocs de quarantaine, adresses) : {{ orphans }} — toujours nettoyées avec les opérations ci-dessus.</p>
    </div>

    <div class="actions">
      <button :class="confirming ? 'btn-danger' : 'btn-primary'" :disabled="busy || !tasks.length" @click="run" @blur="confirming = false">
        {{ confirming ? `Confirmer : supprimer ${total} élément(s)` : 'Nettoyer' }}
      </button>
      <button v-if="confirming" @click="confirming = false">Annuler</button>
    </div>
  </section>
</template>

<style scoped>
.panel { padding: 1.5rem; display: grid; gap: 1.1rem; }
h2 { font-size: 1.2rem; }
.panel > div > p { margin: 0.2rem 0 0; font-size: 0.9rem; }
.tasks { display: grid; gap: 0.7rem; }
.task { display: flex; gap: 0.7rem; align-items: flex-start; padding: 0.8rem 1rem; border: 1px solid var(--border); border-radius: var(--radius-sm); cursor: pointer; }
.task input { width: 1.05rem; height: 1.05rem; margin-top: 0.2rem; accent-color: var(--accent); }
.task span { display: grid; gap: 0.25rem; }
.task small { font-size: 0.84rem; }
.task select { margin: 0 0.2rem; padding: 0.25rem 0.5rem; font: inherit; color: var(--text); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-sm); }
.orph { margin: 0; font-size: 0.85rem; }
.actions { display: flex; gap: 0.6rem; }
.alert.ok { color: var(--ok); background: color-mix(in srgb, var(--ok) 12%, transparent); border-color: transparent; }
@media (max-width: 720px) { .panel { padding: 1rem; } }
</style>
