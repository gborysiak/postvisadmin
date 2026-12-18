<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'

type Item = {
  mail_id: string; time: number; sender: string; recipient: string; subject: string
  type: string; delivery: string; outbound: boolean; score: number | null; size: number; ip: string
}
type Stats = {
  by_type: Record<'clean' | 'spam' | 'virus' | 'banned' | 'other', number>
  total: number
  top_senders: { domain: string; count: number; spam: number; score: number | null }[]
  top_ips: { ip: string; count: number; spam: number }[]
}
type Group = '' | 'clean' | 'spam' | 'virus' | 'banned' | 'other'

const PAGE = 25
const days = ref(7)
const group = ref<Group>('')
const field = ref<'sender' | 'recipient' | 'subject'>('sender')
const q = ref('')
const offset = ref(0)
const items = ref<Item[]>([])
const total = ref(0)
const stats = ref<Stats | null>(null)
const sort = ref<'volume' | 'spam'>('volume')
const top = ref(10)
const loading = ref(false)
const error = ref('')

const kpis: { key: Group; label: string; tone: string }[] = [
  { key: '', label: 'Total', tone: 'neutral' },
  { key: 'clean', label: 'Propres', tone: 'good' },
  { key: 'spam', label: 'Spam', tone: 'warn' },
  { key: 'virus', label: 'Virus', tone: 'bad' },
  { key: 'banned', label: 'Interdits', tone: 'bad' },
  { key: 'other', label: 'Autres', tone: 'neutral' },
]
const typeLabel: Record<string, string> = {
  C: 'Propre', S: 'Spam (quarantaine)', s: 'Spam (livré)', Y: 'Spam', V: 'Virus', B: 'Pièce interdite',
  H: 'En-tête invalide', M: 'MIME', O: 'Trop gros', T: 'Erreur', U: 'Non vérifié',
}
const deliveryLabel: Record<string, string> = { P: 'Livré', D: 'Abandonné', B: 'Rejeté', R: 'Refusé', Q: 'Quarantaine', T: 'Erreur temporaire' }

const tone = (t: string) => (t === 'C' ? 'good' : ['S', 's', 'Y'].includes(t) ? 'warn' : ['V', 'B'].includes(t) ? 'bad' : 'neutral')

async function api(url: string) {
  const r = await fetch(url)
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(data.error === 'unauthenticated' ? 'Session expirée, reconnectez-vous.' : 'Erreur serveur')
  return data
}

async function loadList() {
  loading.value = true
  error.value = ''
  try {
    const p = new URLSearchParams({ days: String(days.value), type: group.value, field: field.value, q: q.value, limit: String(PAGE), offset: String(offset.value) })
    const d = await api(`/api/history?${p}`)
    items.value = d.items
    total.value = d.total
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

async function loadStats() {
  try {
    stats.value = await api(`/api/history/stats?days=${days.value}&sort=${sort.value}&top=${top.value}`)
  } catch (e) {
    error.value = (e as Error).message
  }
}

function reload(resetPage = true) {
  if (resetPage) offset.value = 0
  loadList()
}
function changePeriod() {
  loadStats()
  reload()
}
function pick(g: Group) {
  group.value = group.value === g ? '' : g
  reload()
}

const count = (k: Group) => (k === '' ? stats.value?.total : stats.value?.by_type[k]) ?? 0
const date = (t: number) => new Date(t * 1000).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'medium' })
const page = computed(() => offset.value / PAGE + 1)
const pages = computed(() => Math.max(1, Math.ceil(total.value / PAGE)))
const spamPct = (s: { count: number; spam: number }) => (s.count ? Math.round((100 * s.spam) / s.count) : 0)

onMounted(() => { loadStats(); loadList() })
</script>

<template>
  <section class="wrap">
    <div class="card panel">
      <div class="head">
        <div>
          <h2>Historique des mails</h2>
          <p class="muted">Messages traités par Amavis, reçus ou envoyés par votre périmètre.</p>
        </div>
        <select v-model.number="days" aria-label="Période" @change="changePeriod">
          <option :value="1">24 heures</option>
          <option :value="7">7 jours</option>
          <option :value="30">30 jours</option>
          <option :value="90">90 jours</option>
        </select>
      </div>

      <div class="kpis">
        <button v-for="k in kpis" :key="k.key" class="kpi" :class="[k.tone, { on: group === k.key }]" :aria-pressed="group === k.key" @click="pick(k.key)">
          <span class="n">{{ count(k.key) }}</span>
          <span class="l">{{ k.label }}</span>
        </button>
      </div>

      <form class="search" @submit.prevent="reload()">
        <select v-model="field" aria-label="Rechercher dans">
          <option value="sender">Expéditeur</option>
          <option value="recipient">Destinataire</option>
          <option value="subject">Sujet</option>
        </select>
        <input v-model="q" type="search" placeholder="Rechercher…" aria-label="Recherche" />
        <button class="btn-primary">Rechercher</button>
      </form>

      <p v-if="error" class="alert" role="alert">{{ error }}</p>

      <div class="scroll">
        <table>
          <thead>
            <tr><th>Date</th><th></th><th>Expéditeur</th><th>Destinataire</th><th>Sujet</th><th>Type</th><th>Statut</th></tr>
          </thead>
          <tbody>
            <tr v-for="(i, n) in items" :key="`${i.mail_id}-${n}`">
              <td class="nowrap date">{{ date(i.time) }}</td>
              <td class="dir" :title="i.outbound ? 'Envoyé' : 'Reçu'">{{ i.outbound ? '↗' : '↙' }}</td>
              <td class="from">{{ i.sender }}</td>
              <td class="rcpt">{{ i.recipient }}</td>
              <td class="subj">{{ i.subject || '(sans sujet)' }}</td>
              <td class="type">
                <span class="chip" :class="tone(i.type)" :title="i.score !== null ? `Score ${i.score}` : ''">{{ typeLabel[i.type] ?? i.type }}</span>
              </td>
              <td class="status muted">{{ deliveryLabel[i.delivery] ?? i.delivery }}</td>
            </tr>
            <tr v-if="!items.length"><td colspan="7" class="empty">{{ loading ? 'Chargement…' : 'Aucun message sur cette période' }}</td></tr>
          </tbody>
        </table>
      </div>

      <div class="pager">
        <span class="muted">{{ total }} ligne{{ total > 1 ? 's' : '' }} · page {{ page }} / {{ pages }}</span>
        <button :disabled="offset === 0" @click="offset -= PAGE; loadList()">Précédent</button>
        <button :disabled="offset + PAGE >= total" @click="offset += PAGE; loadList()">Suivant</button>
      </div>
    </div>

    <div v-if="stats" class="rank">
      <span class="muted">Classements</span>
      <select v-model="sort" aria-label="Tri" @change="loadStats"><option value="volume">Tri : volume</option><option value="spam">Tri : spams</option></select>
      <select v-model.number="top" aria-label="Nombre de lignes" @change="loadStats"><option :value="10">10 lignes</option><option :value="25">25 lignes</option><option :value="50">50 lignes</option><option :value="100">100 lignes</option></select>
    </div>
    <div v-if="stats" class="tops">
      <div class="card panel">
        <h2>Top expéditeurs</h2>
        <table class="mini">
          <thead><tr><th>Domaine</th><th class="num">Mails</th><th class="num">Spam</th><th class="num">Score</th></tr></thead>
          <tbody>
            <tr v-for="s in stats.top_senders" :key="s.domain">
              <td>{{ s.domain }}</td><td class="num">{{ s.count }}</td>
              <td class="num"><span :class="{ hot: spamPct(s) >= 50 }">{{ spamPct(s) }} %</span></td>
              <td class="num">{{ s.score ?? '–' }}</td>
            </tr>
            <tr v-if="!stats.top_senders.length"><td colspan="4" class="empty">Aucune donnée</td></tr>
          </tbody>
        </table>
      </div>
      <div class="card panel">
        <h2>Top adresses IP</h2>
        <table class="mini">
          <thead><tr><th>IP</th><th class="num">Mails</th><th class="num">Spam</th></tr></thead>
          <tbody>
            <tr v-for="s in stats.top_ips" :key="s.ip">
              <td class="mono">{{ s.ip }}</td><td class="num">{{ s.count }}</td>
              <td class="num"><span :class="{ hot: s.spam > 0 }">{{ s.spam }}</span></td>
            </tr>
            <tr v-if="!stats.top_ips.length"><td colspan="3" class="empty">Aucune donnée</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</template>

<style scoped>
.wrap { display: grid; gap: 1.25rem; }
.panel { padding: 1.5rem; display: grid; gap: 1.1rem; align-content: start; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; }
.head h2, .panel > h2 { font-size: 1.2rem; }
.head p { margin: 0.2rem 0 0; font-size: 0.9rem; }

select {
  padding: 0.55rem 0.7rem; font: inherit; color: var(--text); background: var(--surface);
  border: 1px solid var(--border); border-radius: var(--radius-sm);
}

.kpis { display: grid; grid-template-columns: repeat(6, 1fr); gap: 0.6rem; }
.kpi { display: grid; gap: 0.1rem; justify-items: start; padding: 0.7rem 0.9rem; text-align: left; border-radius: var(--radius-sm); }
.kpi .n { font-size: 1.5rem; font-weight: 650; line-height: 1.1; }
.kpi .l { font-size: 0.78rem; color: var(--muted); font-weight: 500; }
.kpi.good .n { color: var(--ok); }
.kpi.warn .n { color: #b45309; }
.kpi.bad .n { color: var(--danger); }
.kpi.on { border-color: var(--accent); background: var(--accent-soft); box-shadow: 0 0 0 1px var(--accent); }
@media (prefers-color-scheme: dark) { .kpi.warn .n { color: #fbbf24; } }

.search { display: grid; grid-template-columns: auto 1fr auto; gap: 0.6rem; }

.scroll { overflow-x: auto; border: 1px solid var(--border); border-radius: var(--radius-sm); }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); background: var(--surface-2); }
th, td { padding: 0.6rem 0.8rem; vertical-align: top; }
td { border-top: 1px solid var(--border); font-size: 0.88rem; }
tbody tr:hover { background: var(--surface-2); }
.nowrap { white-space: nowrap; }
.dir { color: var(--muted); width: 1%; }
.subj { max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.status { white-space: nowrap; font-size: 0.82rem; }
.empty { text-align: center; color: var(--muted); padding: 2rem; }

.chip { display: inline-block; padding: 0.15rem 0.6rem; border-radius: 999px; font-size: 0.78rem; white-space: nowrap; }
.chip.good { color: var(--ok); background: color-mix(in srgb, var(--ok) 14%, transparent); }
.chip.warn { color: #b45309; background: #fef3c7; }
.chip.bad { color: var(--danger); background: var(--danger-soft); }
.chip.neutral { color: var(--muted); background: var(--surface-2); }
@media (prefers-color-scheme: dark) { .chip.warn { color: #fbbf24; background: #3a2e10; } }

.pager { display: flex; justify-content: flex-end; align-items: center; gap: 0.5rem; }
.pager .muted { margin-right: auto; font-size: 0.85rem; }

.rank { display: flex; align-items: center; gap: 0.6rem; flex-wrap: wrap; margin-bottom: -0.4rem; }
.rank .muted { margin-right: auto; font-weight: 600; }
.tops { display: grid; grid-template-columns: 1fr 1fr; gap: 1.25rem; }
.mini th, .mini td { padding: 0.45rem 0.5rem; }
.mini th { background: transparent; }
.num { text-align: right; }
.mono { font-family: ui-monospace, Consolas, monospace; font-size: 0.82rem; }
.hot { color: var(--danger); font-weight: 600; }

@media (max-width: 860px) {
  .kpis { grid-template-columns: repeat(3, 1fr); }
  .tops { grid-template-columns: 1fr; }
}
@media (max-width: 720px) {
  .panel { padding: 1rem; }
  .search { grid-template-columns: 1fr; }
  /* Journal -> cartes : date, sujet, expéditeur -> destinataire, type + statut */
  .scroll { border: 0; overflow: visible; }
  .scroll thead { display: none; }
  .scroll table, .scroll tbody { display: block; }
  .scroll tbody tr { display: grid; grid-template-columns: 1fr auto; gap: 0.1rem 0.5rem; padding: 0.75rem 0.2rem; border-top: 1px solid var(--border); }
  .scroll td { border: 0; padding: 0; grid-column: 1; }
  .date { grid-row: 1; color: var(--muted); font-size: 0.78rem; }
  .subj { grid-row: 2; max-width: none; font-weight: 500; }
  .from { grid-row: 3; }
  .rcpt { grid-row: 4; color: var(--muted); font-size: 0.8rem; }
  .rcpt::before { content: '→ '; }
  .dir { display: none; }
  .type { grid-row: 5; margin-top: 0.25rem; }
  .scroll .status { grid-column: 2; grid-row: 5; align-self: end; }
  .scroll .empty { grid-column: 1 / -1; }
}
</style>
