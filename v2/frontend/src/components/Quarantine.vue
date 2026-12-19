<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'

type Item = { mail_id: string; recipient: string; sender: string; subject: string; time: number; size: number; type: string; score: number | null }
type Detail = {
  mail_id: string
  recipients: string[]
  headers: { from: string; to: string; subject: string; date: string; message_id: string }
  received: string[]
  text: string
  has_html: boolean
  truncated: boolean
}

const PAGE = 20
const items = ref<Item[]>([])
const total = ref(0)
const offset = ref(0)
const q = ref('')
const field = ref<'sender' | 'subject'>('sender')
const loading = ref(false)
const error = ref('')

const detail = ref<Detail | null>(null)
const dlg = ref<HTMLDialogElement | null>(null)
const confirming = ref<'delete' | 'release' | ''>('')
const busy = ref(false)
const notice = ref('')

const types: Record<string, string> = { S: 'Spam', Y: 'Spam', V: 'Virus', B: 'Pièce interdite', H: 'En-tête invalide', M: 'MIME', T: 'Erreur', O: 'Autre', U: 'Non vérifié' }
const messages: Record<string, string> = {
  not_found: 'Message introuvable ou déjà traité.',
  forbidden: 'Ce message vise aussi des destinataires hors de votre périmètre.',
  pdp_not_configured: "La libération n'est pas activée sur ce serveur (AMAVIS_PDP).",
  amavis_refused: 'Amavis a refusé la libération du message.',
  unauthenticated: 'Session expirée, reconnectez-vous.',
}

async function api(url: string, init?: RequestInit) {
  const r = await fetch(url, init)
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(messages[data.error] ?? 'Erreur serveur')
  return data
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const p = new URLSearchParams({ limit: String(PAGE), offset: String(offset.value), field: field.value, q: q.value })
    const d = await api(`/api/quarantine?${p}`)
    items.value = d.items
    total.value = d.total
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

function search() {
  offset.value = 0
  notice.value = ''
  load()
}

async function open(i: Item) {
  error.value = ''
  notice.value = ''
  try {
    detail.value = await api(`/api/quarantine/${encodeURIComponent(i.mail_id)}`)
    confirming.value = ''
    dlg.value?.showModal()
  } catch (e) {
    error.value = (e as Error).message
  }
}

function close() {
  dlg.value?.close()
  detail.value = null
  confirming.value = ''
}

// Deux temps : un premier clic demande confirmation, le second exécute.
async function act(action: 'delete' | 'release') {
  if (confirming.value !== action) {
    confirming.value = action
    return
  }
  busy.value = true
  try {
    await api(`/api/quarantine/${encodeURIComponent(detail.value!.mail_id)}/${action}`, { method: 'POST' })
    notice.value = action === 'release' ? 'Message libéré.' : 'Message supprimé.'
    close()
    await load()
  } catch (e) {
    error.value = (e as Error).message
    close()
  } finally {
    busy.value = false
  }
}

const date = (t: number) => new Date(t * 1000).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' })
const size = (b: number) => (b < 1024 * 1024 ? `${Math.max(1, Math.round(b / 1024))} Ko` : `${(b / 1024 / 1024).toFixed(1)} Mo`)
const page = computed(() => offset.value / PAGE + 1)
const pages = computed(() => Math.max(1, Math.ceil(total.value / PAGE)))

onMounted(load)
</script>

<template>
  <section class="card panel">
    <div class="head">
      <div>
        <h2>Quarantaine</h2>
        <p class="muted">Messages retenus par Amavis (spam, virus, pièces interdites).</p>
      </div>
      <span class="muted total">{{ total }} résultat{{ total > 1 ? 's' : '' }}</span>
    </div>

    <form class="search" @submit.prevent="search">
      <select v-model="field" aria-label="Rechercher dans">
        <option value="sender">Expéditeur</option>
        <option value="subject">Sujet</option>
      </select>
      <input v-model="q" type="search" placeholder="Rechercher…" aria-label="Recherche" />
      <button class="btn-primary">Rechercher</button>
    </form>

    <p v-if="notice" class="notice" role="status">{{ notice }}</p>
    <p v-if="error" class="alert" role="alert">{{ error }}</p>

    <div class="scroll">
      <table>
        <thead>
          <tr><th>Date</th><th>Destinataire</th><th>Expéditeur</th><th>Sujet</th><th>Type</th><th class="act"></th></tr>
        </thead>
        <tbody>
          <tr v-for="(i, n) in items" :key="`${i.mail_id}-${n}`">
            <td class="nowrap date">{{ date(i.time) }}</td>
            <td class="rcpt">{{ i.recipient }}</td>
            <td class="from">{{ i.sender }}</td>
            <td class="subj">{{ i.subject || '(sans sujet)' }}</td>
            <td class="type">
              <span class="chip" :class="i.type === 'V' ? 'bad' : 'warn'" :title="i.score !== null ? `Score ${i.score} · ${size(i.size)}` : size(i.size)">
                {{ types[i.type] ?? i.type }}
              </span>
            </td>
            <td class="act"><button @click="open(i)">Voir</button></td>
          </tr>
          <tr v-if="!items.length"><td colspan="6" class="empty">{{ loading ? 'Chargement…' : 'Aucun message en quarantaine' }}</td></tr>
        </tbody>
      </table>
    </div>

    <div class="pager">
      <span class="muted">Page {{ page }} / {{ pages }}</span>
      <button :disabled="offset === 0" @click="offset -= PAGE; load()">Précédent</button>
      <button :disabled="offset + PAGE >= total" @click="offset += PAGE; load()">Suivant</button>
    </div>

    <dialog ref="dlg" @close="detail = null; confirming = ''" @click.self="close">
      <article v-if="detail">
        <header>
          <h2>{{ detail.headers.subject || '(sans sujet)' }}</h2>
          <button class="x" aria-label="Fermer" @click="close">✕</button>
        </header>
        <dl>
          <dt>De</dt><dd>{{ detail.headers.from }}</dd>
          <dt>À</dt><dd>{{ detail.headers.to }}</dd>
          <dt>Date</dt><dd>{{ detail.headers.date }}</dd>
          <dt>ID</dt><dd class="mono">{{ detail.headers.message_id }}</dd>
        </dl>
        <details v-if="detail.received.length">
          <summary>En-têtes de transit ({{ detail.received.length }})</summary>
          <pre class="recv">{{ detail.received.join('\n\n') }}</pre>
        </details>
        <p v-if="detail.has_html" class="muted small">Ce message contient du HTML, non affiché par sécurité : seul le texte est montré.</p>
        <pre class="body">{{ detail.text || '(aucun texte)' }}</pre>
        <p v-if="detail.truncated" class="muted small">Message tronqué (trop volumineux).</p>

        <footer>
          <button :class="confirming === 'delete' ? 'btn-primary danger' : 'btn-danger'" :disabled="busy" @click="act('delete')">
            {{ confirming === 'delete' ? 'Confirmer la suppression' : 'Supprimer' }}
          </button>
          <button :class="confirming === 'release' ? 'btn-primary' : ''" :disabled="busy" @click="act('release')">
            {{ confirming === 'release' ? 'Confirmer la libération' : 'Libérer' }}
          </button>
        </footer>
      </article>
    </dialog>
  </section>
</template>

<style scoped>
.panel { padding: 1.5rem; display: grid; gap: 1.1rem; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; }
.head h2 { font-size: 1.2rem; }
.head p { margin: 0.2rem 0 0; font-size: 0.9rem; }
.total { font-size: 0.85rem; white-space: nowrap; }

.search { display: grid; grid-template-columns: auto 1fr auto; gap: 0.6rem; }
select {
  padding: 0.55rem 0.7rem; font: inherit; color: var(--text); background: var(--surface);
  border: 1px solid var(--border); border-radius: var(--radius-sm);
}
.notice { margin: 0; padding: 0.6rem 0.9rem; border-radius: var(--radius-sm); color: var(--ok); background: color-mix(in srgb, var(--ok) 12%, transparent); font-size: 0.9rem; }

.scroll { overflow-x: auto; border: 1px solid var(--border); border-radius: var(--radius-sm); }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); background: var(--surface-2); }
th, td { padding: 0.65rem 0.9rem; vertical-align: top; }
td { border-top: 1px solid var(--border); font-size: 0.9rem; }
tbody tr:hover { background: var(--surface-2); }
.nowrap { white-space: nowrap; }
.subj { max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.act { text-align: right; width: 1%; white-space: nowrap; }
.empty { text-align: center; color: var(--muted); padding: 2rem; }

.chip { display: inline-block; padding: 0.15rem 0.6rem; border-radius: 999px; font-size: 0.8rem; white-space: nowrap; }
.chip.bad { color: var(--danger); background: var(--danger-soft); }
.chip.warn { color: #b45309; background: #fef3c7; }
@media (prefers-color-scheme: dark) { .chip.warn { color: #fbbf24; background: #3a2e10; } }

.pager { display: flex; justify-content: flex-end; align-items: center; gap: 0.5rem; }
.pager .muted { margin-right: auto; font-size: 0.85rem; }

dialog { width: min(720px, calc(100vw - 2rem)); max-height: 88vh; padding: 0; color: var(--text); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); }
dialog::backdrop { background: rgba(10, 12, 25, 0.55); }
article { display: grid; gap: 0.9rem; padding: 1.3rem; }
article header { display: flex; justify-content: space-between; gap: 1rem; align-items: flex-start; }
article h2 { font-size: 1.1rem; overflow-wrap: anywhere; }
.x { border: 0; background: transparent; padding: 0.2rem 0.5rem; color: var(--muted); }
dl { display: grid; grid-template-columns: auto 1fr; gap: 0.25rem 1rem; margin: 0; font-size: 0.9rem; }
dt { color: var(--muted); }
dd { margin: 0; overflow-wrap: anywhere; }
.mono { font-family: ui-monospace, Consolas, monospace; font-size: 0.8rem; }
summary { cursor: pointer; color: var(--accent); font-size: 0.9rem; }
pre { margin: 0.5rem 0 0; padding: 0.8rem; max-height: 280px; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; background: var(--surface-2); border-radius: var(--radius-sm); font: 0.82rem/1.5 ui-monospace, Consolas, monospace; }
.small { font-size: 0.82rem; margin: 0; }
footer { display: flex; justify-content: flex-end; gap: 0.6rem; border-top: 1px solid var(--border); padding-top: 0.9rem; }
.danger { background: var(--danger); border-color: var(--danger); color: #fff; }
.danger:hover:not(:disabled) { background: var(--danger); filter: brightness(0.92); }

@media (max-width: 720px) {
  .panel { padding: 1rem; }
  .search { grid-template-columns: 1fr; }
  /* Tableau -> cartes : date, sujet, expéditeur, destinataire, type empilés ; bouton à droite */
  .scroll { border: 0; overflow: visible; }
  thead { display: none; }
  table, tbody { display: block; }
  tbody tr { display: grid; grid-template-columns: 1fr auto; gap: 0.1rem 0.5rem; padding: 0.75rem 0.2rem; border-top: 1px solid var(--border); }
  td { border: 0; padding: 0; grid-column: 1; }
  .date { grid-row: 1; }
  .subj { grid-row: 2; }
  .from { grid-row: 3; }
  .rcpt { grid-row: 4; }
  .type { grid-row: 5; }
  .date, .rcpt { color: var(--muted); font-size: 0.78rem; }
  .subj { max-width: none; font-weight: 500; }
  .type { margin-top: 0.25rem; }
  .act { grid-column: 2; grid-row: 1 / span 5; width: auto; align-self: center; }
  .empty { grid-column: 1 / -1; }
}
</style>
