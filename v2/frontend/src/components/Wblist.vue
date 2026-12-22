<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'

type Row = { rid: number; sid: number; wb: 'W' | 'B'; sender: string; recipient: string }

const props = defineProps<{ username: string; role: 'global' | 'domain' | 'user' }>()

const PAGE = 50
const wb = ref<'B' | 'W'>('B')
const rows = ref<Row[]>([])
const offset = ref(0)
const loading = ref(false)
const error = ref('')
const filter = ref('')

// Un utilisateur ne gère que sa propre adresse ; les admins saisissent le destinataire.
const recipient = ref(props.role === 'user' ? props.username : '')
const sender = ref('')

const messages: Record<string, string> = {
  forbidden: "Vous n'avez pas le droit d'agir sur ce destinataire.",
  unknown_recipient: "Destinataire inconnu d'Amavis (il doit avoir reçu au moins un message).",
  invalid_input: 'Adresse invalide.',
  unauthenticated: 'Session expirée, reconnectez-vous.',
}

async function api(url: string, init?: RequestInit) {
  const r = await fetch(url, { ...init, headers: { 'Content-Type': 'application/json' } })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(messages[data.error] ?? 'Erreur serveur')
  return data
}

let request = 0

async function load() {
  const current = ++request // une réponse plus ancienne ne doit pas écraser la dernière
  loading.value = true
  error.value = ''
  try {
    const params = new URLSearchParams({ wb: wb.value, limit: String(PAGE), offset: String(offset.value), q: filter.value.trim() })
    const data = await api(`/api/wblist?${params}`)
    if (current === request) rows.value = data
  } catch (e) {
    if (current === request) error.value = (e as Error).message
  } finally {
    if (current === request) loading.value = false
  }
}

async function add() {
  error.value = ''
  try {
    await api('/api/wblist', {
      method: 'POST',
      body: JSON.stringify({ recipient: recipient.value, sender: sender.value, wb: wb.value }),
    })
    sender.value = ''
    await load()
  } catch (e) {
    error.value = (e as Error).message
  }
}

async function remove(r: Row) {
  if (!confirm(`Supprimer ${r.sender.trim() || '(expéditeur vide)'} pour ${r.recipient} ?`)) return
  error.value = ''
  try {
    await api(`/api/wblist/${r.rid}/${r.sid}`, { method: 'DELETE' })
    await load()
  } catch (e) {
    error.value = (e as Error).message
  }
}

const page = computed(() => offset.value / PAGE + 1)
const isBlack = computed(() => wb.value === 'B')

watch(wb, () => { offset.value = 0; load() })
// Filtre appliqué par le serveur sur toute la liste ; on attend la fin de la frappe.
let typing: ReturnType<typeof setTimeout> | undefined
watch(filter, () => {
  clearTimeout(typing)
  typing = setTimeout(() => { offset.value = 0; load() }, 300)
})
onMounted(load)
</script>

<template>
  <section class="card panel">
    <div class="head">
      <div>
        <h2>Listes d'expéditeurs</h2>
        <p class="muted">Bloquez ou autorisez des expéditeurs, par destinataire.</p>
      </div>
      <div class="seg" role="tablist">
        <button role="tab" :aria-selected="isBlack" :class="{ on: isBlack }" @click="wb = 'B'">Liste noire</button>
        <button role="tab" :aria-selected="!isBlack" :class="{ on: !isBlack }" @click="wb = 'W'">Liste blanche</button>
      </div>
    </div>

    <form class="add" @submit.prevent="add">
      <label>Destinataire
        <input v-model="recipient" :readonly="props.role === 'user'" placeholder="nom@domaine.fr" title="@. = liste globale (super-admin)" required />
      </label>
      <label>Expéditeur
        <input v-model="sender" placeholder="spam@exemple.com ou @exemple.com" required />
      </label>
      <button class="btn-primary">{{ isBlack ? 'Bloquer' : 'Autoriser' }}</button>
    </form>

    <p v-if="error" class="alert" role="alert">{{ error }}</p>

    <div class="toolbar">
      <input v-model="filter" class="filter" type="search" placeholder="Filtrer la liste…" aria-label="Filtrer" />
      <span class="muted count">{{ rows.length }} entrée{{ rows.length > 1 ? 's' : '' }} sur la page</span>
    </div>

    <div class="scroll">
      <table>
        <thead><tr><th>Destinataire</th><th>Expéditeur</th><th class="act"></th></tr></thead>
        <tbody>
          <tr v-for="r in rows" :key="`${r.rid}-${r.sid}`">
            <td>{{ r.recipient }}</td>
            <td><span class="chip" :class="isBlack ? 'bad' : 'good'">{{ r.sender.trim() || '(expéditeur vide)' }}</span></td>
            <td class="act"><button class="btn-danger" @click="remove(r)">Supprimer</button></td>
          </tr>
          <tr v-if="!rows.length">
            <td colspan="3" class="empty">{{ loading ? 'Chargement…' : 'Aucune entrée' }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="pager">
      <span class="muted">Page {{ page }}</span>
      <button :disabled="offset === 0" @click="offset -= PAGE; load()">Précédent</button>
      <button :disabled="rows.length < PAGE" @click="offset += PAGE; load()">Suivant</button>
    </div>
  </section>
</template>

<style scoped>
.panel { padding: 1.5rem; display: grid; gap: 1.1rem; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; }
.head h2 { font-size: 1.2rem; }
.head p { margin: 0.2rem 0 0; font-size: 0.9rem; }

.seg { display: inline-flex; padding: 3px; gap: 2px; background: var(--surface-2); border: 1px solid var(--border); border-radius: 10px; }
.seg button { border: 0; background: transparent; padding: 0.4rem 0.9rem; border-radius: 8px; color: var(--muted); }
.seg button:hover:not(:disabled) { background: transparent; color: var(--text); }
.seg button.on { background: var(--surface); color: var(--text); box-shadow: 0 1px 3px rgba(20, 24, 50, 0.15); }

.add { display: grid; grid-template-columns: 1fr 1.4fr auto; gap: 0.75rem; align-items: end; padding: 1rem; background: var(--surface-2); border-radius: var(--radius-sm); }
.add label { display: grid; gap: 0.3rem; font-size: 0.8rem; font-weight: 500; color: var(--muted); }
.add button { padding: 0.6rem 1.2rem; }

.toolbar { display: flex; align-items: center; gap: 1rem; }
.filter { max-width: 280px; }
.count { margin-left: auto; font-size: 0.85rem; }

.scroll { overflow-x: auto; border: 1px solid var(--border); border-radius: var(--radius-sm); }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); background: var(--surface-2); }
th, td { padding: 0.65rem 0.9rem; }
td { border-top: 1px solid var(--border); }
tbody tr:hover { background: var(--surface-2); }
.act { text-align: right; width: 1%; white-space: nowrap; }
.empty { text-align: center; color: var(--muted); padding: 2rem; }

.chip { display: inline-block; padding: 0.15rem 0.6rem; border-radius: 999px; font-size: 0.85rem; }
.chip.bad { color: var(--danger); background: var(--danger-soft); }
.chip.good { color: var(--ok); background: color-mix(in srgb, var(--ok) 14%, transparent); }

.pager { display: flex; justify-content: flex-end; align-items: center; gap: 0.5rem; }
.pager .muted { margin-right: auto; font-size: 0.85rem; }

@media (max-width: 720px) {
  .panel { padding: 1rem; }
  .add { grid-template-columns: 1fr; }
  .filter { max-width: none; flex: 1; }

  /* Tableau -> cartes : plus de colonne coupée sur mobile */
  .scroll { border: 0; overflow: visible; }
  thead { display: none; }
  table, tbody { display: block; }
  tbody tr { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 0.2rem 0.5rem; padding: 0.7rem 0.2rem; border-top: 1px solid var(--border); }
  td { border: 0; padding: 0; }
  td:first-child { color: var(--muted); font-size: 0.8rem; grid-column: 1; }
  td:nth-child(2) { grid-column: 1; }
  .act { grid-column: 2; grid-row: 1 / span 2; width: auto; }
  .empty { grid-column: 1 / -1; }
}
</style>
