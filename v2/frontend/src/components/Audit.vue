<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'

type Row = { id: number; ts: string; actor: string; role: string; action: string; target: string; detail: string | null; ip: string }

const PAGE = 50
const labels: Record<string, string> = {
  login_ok: 'Connexion', login_fail: 'Échec de connexion', login_locked: 'Compte verrouillé',
  wblist_add: 'Liste : ajout', wblist_delete: 'Liste : suppression',
  quarantine_release: 'Quarantaine : libération', quarantine_delete: 'Quarantaine : suppression',
  domain_create: 'Domaine : création', domain_update: 'Domaine : modification', domain_delete: 'Domaine : suppression',
  admin_role: 'Rôle d’admin modifié', policy_create: 'Politique : création', policy_update: 'Politique : modification',
  maintenance: 'Maintenance',
}

const items = ref<Row[]>([])
const actions = ref<string[]>([])
const total = ref(0)
const page = ref(1)
const days = ref(30)
const action = ref('')
const q = ref('')
const loading = ref(false)
const error = ref('')

const pages = computed(() => Math.max(1, Math.ceil(total.value / PAGE)))
const label = (a: string) => labels[a] ?? a

async function load() {
  loading.value = true
  error.value = ''
  try {
    const p = new URLSearchParams({ days: String(days.value), page: String(page.value), action: action.value, q: q.value })
    const r = await fetch(`/api/audit?${p}`)
    const d = await r.json().catch(() => ({}))
    if (!r.ok) throw new Error(d.error === 'audit_table_missing' ? 'La table postvis_audit n’existe pas encore : exécutez v2/sql/audit.sql.' : d.error === 'forbidden' ? 'Réservé au super-administrateur.' : 'Erreur serveur')
    items.value = d.items; total.value = d.total; actions.value = d.actions
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    loading.value = false
  }
}
const search = () => { page.value = 1; load() }
const go = (n: number) => { page.value += n; load() }

onMounted(load)
</script>

<template>
  <section class="card panel">
    <div>
      <h2>Journal d’audit</h2>
      <p class="muted">Connexions et modifications faites par les utilisateurs et les administrateurs. Lecture seule.</p>
    </div>

    <form class="filters" @submit.prevent="search">
      <select v-model.number="days" aria-label="Période" @change="search">
        <option :value="7">7 jours</option><option :value="30">30 jours</option><option :value="90">90 jours</option><option :value="365">1 an</option>
      </select>
      <select v-model="action" aria-label="Action" @change="search">
        <option value="">Toutes les actions</option>
        <option v-for="a in actions" :key="a" :value="a">{{ label(a) }}</option>
      </select>
      <input v-model="q" type="search" placeholder="Utilisateur, cible, détail…" aria-label="Recherche" />
      <button class="btn-primary">Rechercher</button>
    </form>

    <p v-if="error" class="alert" role="alert">{{ error }}</p>

    <div class="scroll">
      <table>
        <thead><tr><th>Date</th><th>Auteur</th><th>Action</th><th>Cible</th><th>Détail</th><th>IP</th></tr></thead>
        <tbody>
          <tr v-for="i in items" :key="i.id">
            <td class="nowrap">{{ i.ts }}</td>
            <td>{{ i.actor || '—' }}<small v-if="i.role" class="muted"> · {{ i.role }}</small></td>
            <td><span class="chip" :class="{ bad: i.action === 'login_fail' || i.action === 'login_locked' }">{{ label(i.action) }}</span></td>
            <td class="wrap">{{ i.target }}</td>
            <td class="wrap detail">{{ i.detail }}</td>
            <td class="nowrap mono">{{ i.ip }}</td>
          </tr>
          <tr v-if="!items.length"><td colspan="6" class="empty">{{ loading ? 'Chargement…' : 'Aucune entrée' }}</td></tr>
        </tbody>
      </table>
    </div>

    <div class="pager">
      <span class="muted">{{ total }} entrée(s) · page {{ page }} / {{ pages }}</span>
      <button :disabled="page <= 1" @click="go(-1)">Précédent</button>
      <button :disabled="page >= pages" @click="go(1)">Suivant</button>
    </div>
  </section>
</template>

<style scoped>
.panel { padding: 1.5rem; display: grid; gap: 1.1rem; }
h2 { font-size: 1.2rem; }
.panel > div > p { margin: 0.2rem 0 0; font-size: 0.9rem; }
.filters { display: grid; grid-template-columns: auto auto 1fr auto; gap: 0.6rem; }
select {
  padding: 0.55rem 0.7rem; font: inherit; color: var(--text); background: var(--surface);
  border: 1px solid var(--border); border-radius: var(--radius-sm);
}
.scroll { overflow-x: auto; border: 1px solid var(--border); border-radius: var(--radius-sm); }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); background: var(--surface-2); }
th, td { padding: 0.6rem 0.9rem; vertical-align: top; }
td { border-top: 1px solid var(--border); font-size: 0.88rem; }
tbody tr:hover { background: var(--surface-2); }
.nowrap { white-space: nowrap; }
.wrap { overflow-wrap: anywhere; }
.detail { max-width: 280px; font: 0.78rem/1.4 ui-monospace, Consolas, monospace; color: var(--muted); }
.mono { font: 0.8rem ui-monospace, Consolas, monospace; }
.empty { text-align: center; color: var(--muted); padding: 2rem; }
.chip { display: inline-block; padding: 0.15rem 0.6rem; border-radius: 999px; font-size: 0.8rem; white-space: nowrap; background: var(--surface-2); }
.chip.bad { color: var(--danger); background: var(--danger-soft); }
.pager { display: flex; justify-content: flex-end; align-items: center; gap: 0.5rem; }
.pager .muted { margin-right: auto; font-size: 0.85rem; }
@media (max-width: 720px) { .panel { padding: 1rem; } .filters { grid-template-columns: 1fr; } }
</style>
