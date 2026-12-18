<script setup lang="ts">
import { onMounted, ref } from 'vue'

type A = { username: string; name: string; role: 'global' | 'domain'; domains: string[]; active: boolean }

const props = defineProps<{ self: string }>()

const errors: Record<string, string> = {
  self: 'Vous ne pouvez pas modifier votre propre rôle.', not_found: 'Cette boîte n’existe pas.',
  unknown_domain: 'Un des domaines n’existe pas.', invalid_domains: 'Choisissez au moins un domaine.',
  forbidden: 'Réservé au super-administrateur.', unauthenticated: 'Session expirée, reconnectez-vous.',
}
const roleLabel = { global: 'Super-admin', domain: 'Admin de domaine' }

const list = ref<A[]>([])
const allDomains = ref<string[]>([])
const candidates = ref<string[]>([])
const username = ref('')
const role = ref<'domain' | 'global'>('domain')
const picked = ref<string[]>([])
const confirming = ref('')
const notice = ref('')
const error = ref('')
const formEl = ref<HTMLFormElement>()

async function api(method: string, url: string, body?: unknown) {
  const r = await fetch(url, { method, headers: body ? { 'Content-Type': 'application/json' } : {}, body: body ? JSON.stringify(body) : undefined })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(errors[data.error] ?? 'Erreur serveur')
  return data
}
const run = async (fn: () => Promise<void>) => {
  notice.value = error.value = ''
  try { await fn() } catch (e) { error.value = (e as Error).message }
}
const load = async () => { list.value = await api('GET', '/api/admins') }
const url = (u: string) => `/api/admins/${encodeURIComponent(u)}`

async function suggest() {
  candidates.value = username.value.trim().length < 2 ? [] : (await api('GET', `/api/admins/candidates?q=${encodeURIComponent(username.value.trim())}`).catch(() => [])).map((c: { username: string }) => c.username)
}

const grant = () => run(async () => {
  if (role.value === 'domain' && !picked.value.length) throw new Error(errors.invalid_domains)
  await api('PUT', url(username.value.trim()), role.value === 'domain' ? { role: 'domain', domains: picked.value } : { role: 'global' })
  notice.value = `Rôle enregistré pour ${username.value.trim()}. Il s’appliquera à sa prochaine connexion.`
  username.value = ''
  picked.value = []
  await load()
})

function edit(a: A) {
  notice.value = error.value = ''
  username.value = a.username
  role.value = a.role
  picked.value = [...a.domains]
  formEl.value?.scrollIntoView({ behavior: 'smooth', block: 'center' })
}

const revoke = (a: A) => {
  if (confirming.value !== a.username) { confirming.value = a.username; return }
  confirming.value = ''
  return run(async () => {
    await api('PUT', url(a.username), { role: 'none' })
    notice.value = `Droits d’administration retirés à ${a.username}.`
    await load()
  })
}

onMounted(() => run(async () => {
  await load()
  allDomains.value = (await api('GET', '/api/domains')).map((d: { domain: string }) => d.domain)
}))
</script>

<template>
  <section class="card panel">
    <div>
      <h2>Administrateurs</h2>
      <p class="muted">Un rôle d’administration se donne à une boîte existante. Les boîtes se créent dans iRedMail.</p>
    </div>

    <p v-if="notice" class="alert ok" role="status">{{ notice }}</p>
    <p v-if="error" class="alert" role="alert">{{ error }}</p>

    <div class="scroll">
      <table>
        <thead><tr><th>Compte</th><th>Rôle</th><th>Domaines</th><th></th></tr></thead>
        <tbody>
          <tr v-for="a in list" :key="a.username">
            <td class="name"><b>{{ a.username }}</b><small v-if="!a.active" class="muted">compte désactivé</small></td>
            <td><span class="chip" :class="a.role">{{ roleLabel[a.role] }}</span></td>
            <td class="doms">{{ a.role === 'global' ? 'Tous' : a.domains.join(', ') || '—' }}</td>
            <td class="act">
              <span v-if="a.username.toLowerCase() === props.self.toLowerCase()" class="muted">vous</span>
              <template v-else>
                <button @click="edit(a)">Modifier</button>
                <button :class="{ 'btn-danger': confirming === a.username }" @click="revoke(a)" @blur="confirming = ''">{{ confirming === a.username ? 'Confirmer' : 'Retirer' }}</button>
              </template>
            </td>
          </tr>
          <tr v-if="!list.length"><td colspan="4" class="empty">Aucun administrateur</td></tr>
        </tbody>
      </table>
    </div>

    <form ref="formEl" class="grant" @submit.prevent="grant">
      <h3>Accorder un rôle</h3>
      <div class="row">
        <label class="field">
          <span>Boîte</span>
          <input v-model="username" list="cands" type="email" required placeholder="prenom.nom@exemple.fr" autocomplete="off" @input="suggest" />
          <datalist id="cands"><option v-for="c in candidates" :key="c" :value="c" /></datalist>
        </label>
        <label class="field">
          <span>Rôle</span>
          <select v-model="role"><option value="domain">Admin de domaine</option><option value="global">Super-admin</option></select>
        </label>
      </div>
      <fieldset v-if="role === 'domain'">
        <legend>Domaines gérés</legend>
        <div class="checks">
          <label v-for="d in allDomains" :key="d" class="check"><input v-model="picked" type="checkbox" :value="d" /> {{ d }}</label>
          <span v-if="!allDomains.length" class="muted">Aucun domaine.</span>
        </div>
      </fieldset>
      <p v-else class="muted hint">Un super-admin gère tous les domaines et les politiques.</p>
      <div><button class="btn-primary">Enregistrer</button></div>
    </form>
  </section>
</template>

<style scoped>
.panel { padding: 1.5rem; display: grid; gap: 1.1rem; }
h2 { font-size: 1.2rem; }
h3 { font-size: 1rem; }
.panel > div > p { margin: 0.2rem 0 0; font-size: 0.9rem; }
.scroll { overflow-x: auto; border: 1px solid var(--border); border-radius: var(--radius-sm); }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); background: var(--surface-2); }
th, td { padding: 0.6rem 0.8rem; vertical-align: middle; }
td { border-top: 1px solid var(--border); font-size: 0.9rem; }
.name { display: grid; }
.name small { font-size: 0.8rem; }
.doms { color: var(--muted); }
.act { white-space: nowrap; text-align: right; }
.act button { margin-left: 0.4rem; padding: 0.35rem 0.7rem; font-size: 0.85rem; }
.empty { text-align: center; color: var(--muted); padding: 2rem; }
.chip { display: inline-block; padding: 0.15rem 0.6rem; border-radius: 999px; font-size: 0.78rem; white-space: nowrap; }
.chip.global { color: var(--accent); background: var(--accent-soft); }
.chip.domain { color: var(--muted); background: var(--surface-2); }
.alert.ok { color: var(--ok); background: color-mix(in srgb, var(--ok) 12%, transparent); border-color: transparent; }
.grant { display: grid; gap: 0.9rem; padding: 1rem 1.1rem; border: 1px solid var(--border); border-radius: var(--radius-sm); }
.row { display: grid; grid-template-columns: 1.6fr 1fr; gap: 0.8rem; }
.field { display: grid; gap: 0.3rem; }
.field span { font-size: 0.82rem; color: var(--muted); font-weight: 500; }
select { padding: 0.55rem 0.7rem; font: inherit; color: var(--text); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-sm); }
fieldset { margin: 0; padding: 0.8rem 1rem; border: 1px solid var(--border); border-radius: var(--radius-sm); min-width: 0; }
legend { padding: 0 0.4rem; font-size: 0.88rem; font-weight: 600; }
.checks { display: flex; flex-wrap: wrap; gap: 0.5rem 1.4rem; }
.check { display: inline-flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; cursor: pointer; }
.check input { width: 1.05rem; height: 1.05rem; accent-color: var(--accent); }
.hint { margin: 0; font-size: 0.85rem; }
@media (max-width: 720px) {
  .panel { padding: 1rem; }
  .row { grid-template-columns: 1fr; }
  .scroll { border: 0; overflow: visible; }
  .scroll thead { display: none; }
  .scroll table, .scroll tbody { display: block; }
  .scroll tbody tr { display: grid; gap: 0.3rem; padding: 0.8rem 0.2rem; border-top: 1px solid var(--border); }
  .scroll td { border: 0; padding: 0; text-align: left; }
  .scroll .act button { margin: 0 0.4rem 0 0; }
}
</style>
